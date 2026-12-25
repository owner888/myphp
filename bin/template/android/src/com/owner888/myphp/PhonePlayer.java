package com.owner888.myphp;

import android.content.*;
import android.content.pm.ActivityInfo;
import android.graphics.*;
import android.media.*;
import android.os.*;
import android.view.*;
import android.widget.*;
import java.util.*;
import org.json.*;

/** MediaPlayer owns the network and codecs. Keep video buffers out of the app's SDR GPU pipeline. */
final class PhonePlayer implements SurfaceHolder.Callback, MediaController.MediaPlayerControl {
    private static final Map<Integer,PhonePlayer> live = new HashMap<>();
    private static PhonePlayer full, pip;
    private boolean displayed;
    private final ArrayList<View> hidden = new ArrayList<>();
    private final int id;
    private final MediaPlayer player;
    private PhoneAssetSource scoped;
    private final AudioManager audio;
    private final AudioFocusRequest focus;
    private final Context app;
    private boolean hasFocus, ready, desired, seeking, buffering, failed, ended, closed, noisy;
    private int width, height, originalOrientation, buffered;
    private float speed = 1;
    private final BoundaryClock boundaries = new BoundaryClock();
    private final CaptionClock captions = new CaptionClock(this::showCaption);
    private int subtitleIndex = -1;

    private void showCaption(String text) {
        PhoneMedia.send(PhoneMedia.object("id", id, "state", "caption", "caption", text));
    }

    private static boolean legible(MediaPlayer.TrackInfo track) {
        if (track.getTrackType() == MediaPlayer.TrackInfo.MEDIA_TRACK_TYPE_TIMEDTEXT) return true;
        if (track.getTrackType() != MediaPlayer.TrackInfo.MEDIA_TRACK_TYPE_SUBTITLE) return false;
        MediaFormat format = track.getFormat();
        String mime = format == null ? null : format.getString(MediaFormat.KEY_MIME);
        return "text/vtt".equals(mime) || "application/x-subrip".equals(mime);
    }
    private final Handler main = new Handler(Looper.getMainLooper());
    private final Runnable boundaryWake = this::updateBoundaries;

    private void crossed(int token) {
        PhoneMedia.send(PhoneMedia.object("id", id, "boundary", token));
    }

    // Only arm the next media deadline. Confirm the actual position after stalls or rate changes.
    private void updateBoundaries() {
        main.removeCallbacks(boundaryWake);
        if (closed || failed || !ready || seeking || ended || (boundaries.empty() && captions.empty())) return;
        long position = getCurrentPosition();
        boundaries.advance(position, this::crossed);
        long delay = boundaries.delay(speed);
        if (!captions.empty()) {
            long next = captions.advance(position, speed);
            if (delay < 0 || (next >= 0 && next < delay)) delay = next;
        }
        if (desired && !buffering && delay >= 0) main.postDelayed(boundaryWake, delay);
    }
    private String state;
    private JSONArray rect = new JSONArray();
    private FrameLayout box;
    private SurfaceView video;
    private boolean systemControls;
    private MediaController controls;
    private Button done;

    private final BroadcastReceiver unplug = new BroadcastReceiver() {
        @Override public void onReceive(Context c, Intent i) {
            if (AudioManager.ACTION_AUDIO_BECOMING_NOISY.equals(i.getAction())) pause();
        }
    };

    private PhonePlayer(MyphpActivity a, int id) {
        this.id = id;
        player = new MediaPlayer();
        app = a.getApplicationContext();
        audio = app.getSystemService(AudioManager.class);
        AudioAttributes attr = new AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_MEDIA)
                .setContentType(AudioAttributes.CONTENT_TYPE_MOVIE).build();
        player.setAudioAttributes(attr);
        focus = new AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN).setAudioAttributes(attr)
                .setOnAudioFocusChangeListener(change -> { if (!closed && change < 0) pause(); }).build();
    }

    // Capabilities only. Neither MediaPlayer nor the display tells us which decoder is active.
    private static JSONArray hardwareCodecs() {
        Set<String> mimes = new LinkedHashSet<>();
        for (MediaCodecInfo info : new MediaCodecList(MediaCodecList.REGULAR_CODECS).getCodecInfos()) {
            if (info.isEncoder() || !info.isHardwareAccelerated()) continue;
            for (String type : info.getSupportedTypes()) {
                if (type.startsWith("video/")) mimes.add(type.toLowerCase(Locale.ROOT));
            }
        }
        return new JSONArray(mimes);
    }

    private static JSONArray hdrModes(MyphpActivity a) {
        JSONArray modes = new JSONArray();
        // The active display's advertised types, not a claim about the selected stream or codec.
        Display display = a.getDisplay();
        Display.HdrCapabilities caps = display == null ? null : display.getHdrCapabilities();
        if (caps != null) {
            for (int type : caps.getSupportedHdrTypes()) {
                switch (type) {
                    case Display.HdrCapabilities.HDR_TYPE_HDR10: modes.put("HDR10"); break;
                    case Display.HdrCapabilities.HDR_TYPE_HLG: modes.put("HLG"); break;
                    case Display.HdrCapabilities.HDR_TYPE_DOLBY_VISION: modes.put("Dolby Vision"); break;
                    case Display.HdrCapabilities.HDR_TYPE_HDR10_PLUS: modes.put("HDR10+"); break;
                }
            }
        }
        return modes;
    }

    private void event(String next, String error) {
        if (closed || next.equals(state)) return;
        state = next;
        PhoneMedia.send(PhoneMedia.object("id", id, "state", next, "error", error));
    }

    private void fail(String message) {
        if (closed || failed) return;
        failed = true;
        captions.clear();
        closeSource();
        main.removeCallbacks(boundaryWake);
        if (pip == this) restoreInline(MyphpActivity.current());
        if (full == this) fullscreen(MyphpActivity.current(), false);
        removeView();
        ready = desired = false;
        abandon();
        event("failed", message);
    }

    private void prepared() {
        if (closed || failed) return;
        ready = true;
        event("ready", null);
    }

    // Confirm an audio-only result independently before falling back. Never probe remote URLs
    // or open a second decoder. A Matroska container might really contain only audio.
    private void checkLocalVideo(String source) {
        for (MediaPlayer.TrackInfo track : player.getTrackInfo()) {
            if (track.getTrackType() == MediaPlayer.TrackInfo.MEDIA_TRACK_TYPE_VIDEO) {
                prepared();
                return;
            }
        }
        java.util.concurrent.ForkJoinPool.commonPool().execute(() -> {
            try (java.io.FileInputStream input = new java.io.FileInputStream(source)) {
                MediaExtractor extractor = new MediaExtractor();
                try {
                    extractor.setDataSource(input.getFD());
                    for (int i = 0; i < extractor.getTrackCount(); ++i) {
                        String mime = extractor.getTrackFormat(i).getString(MediaFormat.KEY_MIME);
                        if (mime != null && mime.startsWith("video/")) {
                            main.post(() -> fail("MediaPlayer could not prepare the video track"));
                            return;
                        }
                    }
                } finally { extractor.release(); }
            } catch (java.io.IOException | RuntimeException e) {
                main.post(() -> {
                    if (!closed && !failed) PhoneMedia.send(PhoneMedia.object("id", id,
                        "warning", "Could not verify local video tracks; keeping the prepared player"));
                });
            }
            main.post(this::prepared);
        });
    }

    private void open(JSONObject req) throws Exception {
        String source = req.getString("source");
        boolean alternate = req.optBoolean("hasFallback");
        player.setOnBufferingUpdateListener((p, percent) -> buffered = percent);
        player.setOnErrorListener((p, what, extra) -> { fail("MediaPlayer error " + what + "/" + extra); return true; });
        player.setOnPreparedListener(p -> {
            if (closed || failed) return;
            if (alternate && source.startsWith("/") && p.getVideoWidth() == 0) {
                String path = source.toLowerCase(Locale.ROOT);
                if (path.endsWith(".mkv") || path.endsWith(".webm")) {
                    checkLocalVideo(source);
                    return;
                }
            }
            prepared();
        });
        player.setOnSeekCompleteListener(p -> {
            if (closed || failed) return;
            boundaries.reset(getCurrentPosition());
            seeking = false;
            if (desired) start(); else { updateBoundaries(); event("paused", null); }
        });
        player.setOnCompletionListener(p -> {
            if (closed || failed || seeking) return;
            desired = false;
            main.removeCallbacks(boundaryWake);
            if (!boundaries.empty()) boundaries.advance(Math.max(getCurrentPosition(), getDuration()), this::crossed);
            ended = true;
            captions.clear();
            abandon();
            event("ended", null);
        });
        player.setOnInfoListener((p, what, extra) -> {
            if (closed || failed) return false;
            if (alternate && (what == MediaPlayer.MEDIA_INFO_VIDEO_NOT_PLAYING || what == MediaPlayer.MEDIA_INFO_AUDIO_NOT_PLAYING)) {
                fail("MediaPlayer cannot play a media track (" + what + ")");
                return true;
            }
            if (what == MediaPlayer.MEDIA_INFO_VIDEO_RENDERING_START) displayed = true;
            if (what == MediaPlayer.MEDIA_INFO_BUFFERING_START || what == MediaPlayer.MEDIA_INFO_BUFFERING_END) {
                buffering = what == MediaPlayer.MEDIA_INFO_BUFFERING_START;
                updateBoundaries();
                if (desired) event(buffering ? "buffering" : "playing", null);
            }
            return false;
        });
        player.setOnVideoSizeChangedListener((p, w, h) -> { width = w; height = h; fit(); });
        player.setOnTimedTextListener((p, cue) -> {
            if (!closed && !failed && ready && !seeking && subtitleIndex < 0
                && p.getSelectedTrack(MediaPlayer.TrackInfo.MEDIA_TRACK_TYPE_TIMEDTEXT) >= 0)
                captions.show(cue == null ? "" : cue.getText());
        });
        player.setOnSubtitleDataListener((p, sample) -> {
            if (closed || failed || !ready || ended || sample.getTrackIndex() != subtitleIndex || subtitleIndex < 0) return;
            captions.sample(sample.getStartTimeUs(), sample.getDurationUs(), sample.getData());
            updateBoundaries();
        });
        if (req.has("cookies")) {
            if (Build.VERSION.SDK_INT < 34 && android.os.ext.SdkExtensions.getExtensionVersion(31) < 7) {
                fail("Isolated media cookies require Android 14 or Android S extension 7");
                return;
            }
            openScoped(req);
            return;
        }
        if (req.has("userAgent")) {
            player.setDataSource(app, android.net.Uri.parse(source),
                Collections.singletonMap("User-Agent", req.getString("userAgent")));
        } else {
            player.setDataSource(source);
        }
        player.prepareAsync();
    }

    private void openScoped(JSONObject req) {
        try {
            PhoneAssetSource source = new PhoneAssetSource(app, req);
            scoped = source;
            java.util.concurrent.ForkJoinPool.commonPool().execute(() -> {
                String playlist;
                try {
                    playlist = source.prepare();
                } catch (Exception | LinkageError e) {
                    String message = e instanceof MediaRequests.Rejected ? e.getMessage() : "Cannot read protected media";
                    main.post(() -> fail(message));
                    return;
                }
                main.post(() -> {
                    if (closed || failed) return;
                    try {
                        if (playlist == null) player.setDataSource(source);
                        else player.setDataSource(playlist);
                        player.prepareAsync();
                    } catch (Exception e) {
                        fail("MediaPlayer rejected the protected media source");
                    }
                });
            });
        } catch (Exception | LinkageError e) {
            fail("Cannot create an isolated Android media source");
        }
    }

    private void closeSource() {
        if (scoped == null) return;
        scoped.close();
        scoped = null;
    }

    private void abandon() {
        if (hasFocus) { audio.abandonAudioFocusRequest(focus); hasFocus = false; }
        if (noisy) { app.unregisterReceiver(unplug); noisy = false; }
        if (box != null) box.setKeepScreenOn(false);
    }

    @Override public void start() {
        desired = true;
        if (closed || failed || !ready || seeking) return;
        if (ended) { seek(0); return; }
        try {
            if (!hasFocus && audio.requestAudioFocus(focus) != AudioManager.AUDIOFOCUS_REQUEST_GRANTED) {
                fail("Audio focus unavailable");
                return;
            }
            hasFocus = true;
            if (!noisy) {
                IntentFilter filter = new IntentFilter(AudioManager.ACTION_AUDIO_BECOMING_NOISY);
                if (Build.VERSION.SDK_INT >= 33) app.registerReceiver(unplug, filter, Context.RECEIVER_NOT_EXPORTED);
                else app.registerReceiver(unplug, filter);
                noisy = true;
            }
            player.start();
            if (player.getPlaybackParams().getSpeed() != speed) player.setPlaybackParams(player.getPlaybackParams().setSpeed(speed));
            updateBoundaries();
            if (box != null) box.setKeepScreenOn(true);
            event(buffering ? "buffering" : "playing", null);
        } catch (RuntimeException e) { fail(e.toString()); }
    }

    @Override public void pause() {
        desired = false;
        if (closed || failed || !ready || ended) return;
        try {
            if ("playing".equals(state) || "buffering".equals(state)) player.pause();
            updateBoundaries();
            abandon();
            event("paused", null);
        } catch (RuntimeException e) { fail(e.toString()); }
    }

    private void seek(long ms) {
        if (closed || failed || !ready) return;
        ended = false;
        seeking = true;
        captions.clear();
        main.removeCallbacks(boundaryWake);
        try {
            player.seekTo(ms, MediaPlayer.SEEK_CLOSEST);
        } catch (RuntimeException e) { fail(e.toString()); }
    }

    @Override public void seekTo(int ms) { seek(ms); }
    @Override public boolean isPlaying() { return ready && player.isPlaying(); }
    @Override public int getDuration() { return ready ? Math.max(0, player.getDuration()) : 0; }
    @Override public int getCurrentPosition() { return ready ? Math.max(0, player.getCurrentPosition()) : 0; }
    @Override public int getBufferPercentage() { return buffered; }
    @Override public boolean canPause() { return true; }
    @Override public boolean canSeekBackward() { return getDuration() > 0; }
    @Override public boolean canSeekForward() { return getDuration() > 0; }
    @Override public int getAudioSessionId() { return player.getAudioSessionId(); }

    private void fit() {
        if (video == null || width <= 0 || height <= 0 || box.getWidth() <= 0 || box.getHeight() <= 0) return;
        float scale = Math.min((float)box.getWidth()/width, (float)box.getHeight()/height);
        video.setLayoutParams(new FrameLayout.LayoutParams(Math.round(width*scale), Math.round(height*scale), Gravity.CENTER));
    }

    @Override public void surfaceCreated(SurfaceHolder holder) {
        if (!closed && !failed) player.setDisplay(holder);
    }
    @Override public void surfaceChanged(SurfaceHolder holder, int format, int w, int h) {}
    @Override public void surfaceDestroyed(SurfaceHolder holder) {
        if (!closed && !failed) player.setDisplay(null);
    }

    private void removeView() {
        if (box == null) return;
        controls.hide();
        video.getHolder().removeCallback(this);
        if (!closed && !failed) player.setDisplay(null);
        ((ViewGroup)box.getParent()).removeView(box);
        box = null; video = null; controls = null; done = null;
    }

    private void layout(MyphpActivity a) {
        boolean fullscreen = full == this || pip == this;
        if (!fullscreen && rect.length() == 0) { removeView(); return; }
        if (closed || failed) return;
        if (box != null && box.getContext() != a) removeView();
        if (box == null) {
            box = new FrameLayout(a);
            if (full != null && !fullscreen) box.setVisibility(View.INVISIBLE);
            // EGL sits above the decoder. Its punched hole clips the movie and its controls
            // draw after the hole, so even a partially visible movie stays on the HDR path.
            video = new SurfaceView(a);
            video.getHolder().addCallback(this);
            box.addView(video);
            box.addOnLayoutChangeListener((v,l,t,r,b,ol,ot,or,ob) -> {
                if (r-l != or-ol || b-t != ob-ot) fit();
            });
            done = new Button(a);
            done.setText(android.R.string.ok);
            done.setOnClickListener(v -> fullscreen(a, false));
            FrameLayout.LayoutParams button = new FrameLayout.LayoutParams(-2, -2, Gravity.TOP|Gravity.END);
            button.topMargin = Math.round(24*a.getResources().getDisplayMetrics().density);
            box.addView(done, button);
            controls = new MediaController(a);
            controls.setMediaPlayer(this);
            controls.setAnchorView(box);
            box.setKeepScreenOn(desired);
            a.mediaRoot().addView(box);
        }
        boolean nativeBar = full == this && systemControls;
        done.setVisibility(nativeBar ? View.VISIBLE : View.GONE);
        if (nativeBar != box.isClickable()) {
            if (!nativeBar) controls.hide();
            box.setOnClickListener(nativeBar ? v -> {
                if (controls.isShowing()) controls.hide(); else controls.show();
            } : null);
            box.setClickable(nativeBar);
        }
        if (fullscreen) {
            box.setLayoutParams(new FrameLayout.LayoutParams(-1, -1));
            box.setClipBounds(null);
            box.bringToFront();
            return;
        }
        float density = a.getResources().getDisplayMetrics().density;
        int[] r = new int[8];
        for (int i=0; i<8; ++i) r[i] = (int)Math.round(rect.optDouble(i) * density);
        FrameLayout.LayoutParams lp = new FrameLayout.LayoutParams(r[2], r[3], Gravity.TOP|Gravity.LEFT);
        lp.leftMargin = r[0]; lp.topMargin = r[1];
        box.setLayoutParams(lp);
        Rect clip = new Rect(r[4]-r[0], r[5]-r[1], r[4]-r[0]+r[6], r[5]-r[1]+r[7]);
        if (!clip.intersect(0, 0, r[2], r[3])) {
            removeView();
            return;
        }
        boolean clipped = clip.width() < r[2] || clip.height() < r[3];
        box.setClipBounds(clipped ? clip : null);
    }

    private void fullscreen(MyphpActivity a, boolean yes) {
        if ((full == this) == yes) return;
        if (yes && full != null) full.fullscreen(a, false);
        if (yes) originalOrientation = a.getRequestedOrientation();
        full = yes ? this : null;
        for (PhonePlayer other : live.values()) {
            if (other != this && other.box != null) other.box.setVisibility(yes ? View.INVISIBLE : View.VISIBLE);
        }
        a.setRequestedOrientation(yes ? ActivityInfo.SCREEN_ORIENTATION_SENSOR_LANDSCAPE : originalOrientation);
        WindowInsetsController bars = a.getWindow().getInsetsController();
        if (bars != null) {
            if (yes) bars.hide(WindowInsets.Type.systemBars());
            else bars.show(WindowInsets.Type.systemBars());
        }
        layout(a);
        PhoneMedia.send(PhoneMedia.object("id",id,"fullscreen",yes));
    }

    private static boolean pipSupported(MyphpActivity a) {
        if (!a.getPackageManager().hasSystemFeature(android.content.pm.PackageManager.FEATURE_PICTURE_IN_PICTURE))
            return false;
        try {
            Bundle options = a.getPackageManager().getActivityInfo(a.getComponentName(),
                android.content.pm.PackageManager.GET_META_DATA).metaData;
            return options != null && options.getBoolean("myphp.pictureInPicture");
        } catch (android.content.pm.PackageManager.NameNotFoundException missing) {
            return false;
        }
    }

    private boolean displayReady() {
        return ready && !closed && !failed && displayed && video != null && video.isShown()
            && video.getHolder().getSurface().isValid();
    }

    private boolean canEnter(MyphpActivity a) {
        return displayReady() && full == null && pip == null
            && !a.isInPictureInPictureMode() && pipSupported(a);
    }

    private void enterPicture(MyphpActivity a) {
        if (!canEnter(a)) throw new IllegalStateException("Picture in picture unavailable");
        pip = this;
        FrameLayout root = a.mediaRoot();
        for (int i = 0; i < root.getChildCount(); i++) {
            View child = root.getChildAt(i);
            if (child != box && child.getVisibility() == View.VISIBLE) {
                hidden.add(child);
                child.setVisibility(View.INVISIBLE);
            }
        }
        boolean success = false;
        try {
            layout(a);
            android.app.PictureInPictureParams.Builder params = new android.app.PictureInPictureParams.Builder();
            if (width > 0 && height > 0 && width <= 2.39 * height && height <= 2.39 * width)
                params.setAspectRatio(new android.util.Rational(width, height));
            success = a.enterPictureInPictureMode(params.build());
            if (!success) throw new IllegalStateException("System declined picture in picture");
        } finally {
            if (!success) restoreInline(a);
        }
    }

    static void restoreInline(MyphpActivity a) {
        PhonePlayer current = pip;
        if (current == null) return;
        pip = null;
        for (View child : current.hidden) child.setVisibility(View.VISIBLE);
        current.hidden.clear();
        current.layout(a);
    }

    static void stopBackgroundVideo(MyphpActivity a) {
        if (pip != null && !a.isChangingConfigurations()) pip.pause();
    }

    static boolean back() {
        if (full == null) return false;
        full.fullscreen(MyphpActivity.current(), false);
        return true;
    }
    static void pauseAll() {
        for (PhonePlayer p : live.values()) if (p.desired && p != pip) p.pause();
    }
    static void attach(MyphpActivity a) {
        for (PhonePlayer p : live.values()) p.layout(a);
    }
    static void detach(MyphpActivity a) {
        if (pip != null && pip.box != null && pip.box.getContext() == a) restoreInline(a);
        for (PhonePlayer p : live.values()) if (p.box != null && p.box.getContext() == a) p.removeView();
    }

    private void close(MyphpActivity a) {
        if (pip == this) restoreInline(a);
        if (full == this) fullscreen(a, false);
        abandon();
        removeView();
        ready = false;
        closed = true;
        main.removeCallbacks(boundaryWake);
        closeSource();
        player.release();
        live.remove(id);
    }

    static Object command(MyphpActivity a, int id, String op, JSONObject req) throws Exception {
        if ("hardwareCodecs".equals(op)) return hardwareCodecs();
        if ("hdrModes".equals(op)) return hdrModes(a);
        if ("pipSupported".equals(op)) return pipSupported(a);
        PhonePlayer p = live.get(id);
        if ("open".equals(op) || "openScoped".equals(op)) {
            p = new PhonePlayer(a, id);
            live.put(id, p);
            try { p.open(req); }
            catch (Exception e) { p.fail(e.toString()); }
            return null;
        }
        if (p == null) throw new IllegalStateException("Player closed");
        switch (op) {
            case "displayReady": return p.displayReady();
            case "pipActive": return pip == p && a.isInPictureInPictureMode();
            case "pipPossible": return p.canEnter(a);
            case "pip":
                if (req.getDouble("value") != 0) p.enterPicture(a);
                else if (pip == p) a.startActivity(new Intent(a, MyphpActivity.class)
                    .addFlags(Intent.FLAG_ACTIVITY_REORDER_TO_FRONT | Intent.FLAG_ACTIVITY_SINGLE_TOP));
                break;
            case "play": p.start(); break;
            case "pause": p.pause(); break;
            case "seek": p.seek(Math.round(req.getDouble("value") * 1000)); break;
            case "boundary":
                if (p.ready && !p.seeking) {
                    if (p.boundaries.empty()) p.boundaries.reset(p.getCurrentPosition());
                    else p.updateBoundaries();
                }
                p.boundaries.add(req.getInt("token"), Math.round(req.getDouble("value") * 1000));
                p.updateBoundaries();
                break;
            case "removeBoundary":
                p.boundaries.remove(req.getInt("token"));
                p.updateBoundaries();
                break;
            case "mediaGroup":
            case "selectedOption":
            case "selectOption": {
                boolean audio = "audible".equals(req.getString("type"));
                int type = audio ? MediaPlayer.TrackInfo.MEDIA_TRACK_TYPE_AUDIO : MediaPlayer.TrackInfo.MEDIA_TRACK_TYPE_TIMEDTEXT;
                int selected = p.player.getSelectedTrack(type);
                if (!audio && selected < 0) {
                    int sub = p.player.getSelectedTrack(MediaPlayer.TrackInfo.MEDIA_TRACK_TYPE_SUBTITLE);
                    if (sub >= 0) {
                        MediaPlayer.TrackInfo[] available = p.player.getTrackInfo();
                        if (sub < available.length && legible(available[sub])) selected = p.subtitleIndex = sub;
                    }
                }
                if ("selectedOption".equals(op)) return selected;
                MediaPlayer.TrackInfo[] tracks = p.player.getTrackInfo();
                if ("mediaGroup".equals(op)) {
                    JSONArray options = new JSONArray();
                    for (int i = 0; i < tracks.length; i++) {
                        if (audio ? tracks[i].getTrackType() != type : !legible(tracks[i])) continue;
                        String language = tracks[i].getLanguage();
                        if ("und".equals(language) || language == null) language = "";
                        options.put(PhoneMedia.object("index", i, "language", language, "playable", true,
                            "name", language.isEmpty() ? Integer.toString(i+1) : language,
                            "default", i == selected));
                    }
                    return PhoneMedia.object("empty", !audio, "options", options);
                }
                int index = req.getInt("index");
                if (index == -1 && !audio) {
                    if (selected >= 0) p.player.deselectTrack(selected);
                } else {
                    if (index < 0 || index >= tracks.length ||
                        (audio ? tracks[index].getTrackType() != type : !legible(tracks[index])))
                        throw new IllegalArgumentException("Invalid media selection");
                    if (selected != index) {
                        if (!audio && selected >= 0 && selected < tracks.length
                            && tracks[index].getTrackType() != tracks[selected].getTrackType())
                            p.player.deselectTrack(selected);
                        p.player.selectTrack(index);
                    }
                    if (audio && p.player.getSelectedTrack(type) != index)
                        throw new IllegalStateException("System player could not switch this audio track");
                }
                if (!audio) {
                    p.subtitleIndex = index >= 0 && tracks[index].getTrackType() == MediaPlayer.TrackInfo.MEDIA_TRACK_TYPE_SUBTITLE
                        ? index : -1;
                    p.captions.clear();
                    p.updateBoundaries();
                }
                break;
            }
            case "position": return p.getCurrentPosition()/1000.0;
            case "duration": return p.getDuration()/1000.0;
            case "size": return new JSONArray().put(p.player.getVideoWidth()).put(p.player.getVideoHeight());
            case "volume":
                float volume = (float)req.getDouble("value");
                p.player.setVolume(volume, volume);
                break;
            case "speed":
                p.speed = (float)req.getDouble("value");
                if (p.isPlaying()) p.player.setPlaybackParams(p.player.getPlaybackParams().setSpeed(p.speed));
                p.updateBoundaries();
                break;
            case "place": p.rect = req.getJSONArray("rect"); p.layout(a); break;
            case "fullscreen":
                p.systemControls = req.getBoolean("systemControls");
                p.fullscreen(a, req.getDouble("value") != 0);
                break;
            case "close": p.close(a); break;
            default: throw new IllegalArgumentException("Unknown media operation");
        }
        return null;
    }
}
