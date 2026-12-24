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

/** MediaPlayer owns the network and codecs. All control and TextureView work runs on the main looper. */
final class PhonePlayer implements TextureView.SurfaceTextureListener, MediaController.MediaPlayerControl {
    private static final Map<Integer,PhonePlayer> live = new HashMap<>();
    private static PhonePlayer full;
    private final int id;
    private final MediaPlayer player;
    private final AudioManager audio;
    private final AudioFocusRequest focus;
    private final Context app;
    private boolean hasFocus, ready, desired, seeking, buffering, failed, ended, closed, noisy;
    private int width, height, originalOrientation, buffered;
    private long start;
    private float speed = 1;
    private String state;
    private JSONArray rect = new JSONArray();
    private FrameLayout box;
    private TextureView texture;
    private Surface surface;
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

    private void event(String next, String error) {
        if (closed || next.equals(state)) return;
        state = next;
        PhoneMedia.send(PhoneMedia.object("id", id, "state", next, "error", error));
    }

    private void fail(String message) {
        if (closed || failed) return;
        failed = true;
        if (full == this) fullscreen(MyphpActivity.current(), false);
        removeView();
        ready = desired = false;
        abandon();
        event("failed", message);
    }

    private void open(JSONObject req) throws Exception {
        desired = req.getBoolean("autoplay");
        start = Math.round(1000 * req.getDouble("startAt"));
        event("loading", null);
        player.setOnBufferingUpdateListener((p, percent) -> buffered = percent);
        player.setOnErrorListener((p, what, extra) -> { fail("MediaPlayer error " + what + "/" + extra); return true; });
        player.setOnPreparedListener(p -> {
            if (closed || failed) return;
            ready = true;
            event("ready", null);
            if (start > 0) seek(start);
            else if (desired) start();
        });
        player.setOnSeekCompleteListener(p -> {
            if (closed || failed) return;
            seeking = false;
            if (desired) start(); else event("paused", null);
        });
        player.setOnCompletionListener(p -> {
            if (closed || failed || seeking) return;
            desired = false;
            ended = true;
            abandon();
            event("ended", null);
        });
        player.setOnInfoListener((p, what, extra) -> {
            if (!ready || closed || failed) return false;
            if (what == MediaPlayer.MEDIA_INFO_BUFFERING_START || what == MediaPlayer.MEDIA_INFO_BUFFERING_END) {
                buffering = what == MediaPlayer.MEDIA_INFO_BUFFERING_START;
                if (desired) event(buffering ? "buffering" : "playing", null);
            }
            return false;
        });
        player.setOnVideoSizeChangedListener((p, w, h) -> { width = w; height = h; fit(); });
        player.setDataSource(req.getString("source"));
        player.prepareAsync();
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
            if (speed != 1) player.setPlaybackParams(player.getPlaybackParams().setSpeed(speed));
            if (box != null) box.setKeepScreenOn(true);
            event(buffering ? "buffering" : "playing", null);
        } catch (RuntimeException e) { fail(e.toString()); }
    }

    @Override public void pause() {
        desired = false;
        if (closed || failed || !ready || ended) return;
        try {
            if ("playing".equals(state) || "buffering".equals(state)) player.pause();
            abandon();
            event("paused", null);
        } catch (RuntimeException e) { fail(e.toString()); }
    }

    private void seek(long ms) {
        start = ms;
        if (closed || failed || !ready) return;
        ended = false;
        seeking = true;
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
        if (texture == null || width <= 0 || height <= 0 || box.getWidth() <= 0 || box.getHeight() <= 0) return;
        float scale = Math.min((float)box.getWidth()/width, (float)box.getHeight()/height);
        texture.setLayoutParams(new FrameLayout.LayoutParams(Math.round(width*scale), Math.round(height*scale), Gravity.CENTER));
    }

    @Override public void onSurfaceTextureAvailable(SurfaceTexture st, int w, int h) {
        if (closed || failed) return;
        surface = new Surface(st);
        player.setSurface(surface);
    }
    @Override public boolean onSurfaceTextureDestroyed(SurfaceTexture st) {
        clearSurface();
        return true;
    }
    private void clearSurface() {
        if (surface != null) {
            if (!closed && !failed) player.setSurface(null);
            surface.release();
            surface = null;
        }
    }
    @Override public void onSurfaceTextureUpdated(SurfaceTexture st) {}
    @Override public void onSurfaceTextureSizeChanged(SurfaceTexture st, int w, int h) {}

    private void removeView() {
        if (box == null) return;
        controls.hide();
        texture.setSurfaceTextureListener(null);
        clearSurface();
        ((ViewGroup)box.getParent()).removeView(box);
        texture = null; box = null; controls = null; done = null;
    }

    private void layout(MyphpActivity a) {
        boolean fullscreen = full == this;
        if (!fullscreen && rect.length() == 0) { removeView(); return; }
        if (closed || failed) return;
        if (box != null && box.getContext() != a) removeView();
        if (box == null) {
            box = new FrameLayout(a);
            box.setBackgroundColor(Color.BLACK);
            texture = new TextureView(a);
            texture.setSurfaceTextureListener(this);
            box.addView(texture);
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
            box.setOnClickListener(v -> { if (controls.isShowing()) controls.hide(); else controls.show(); });
            box.setKeepScreenOn(desired);
            a.mediaRoot().addView(box);
        }
        done.setVisibility(fullscreen ? View.VISIBLE : View.GONE);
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
        if (!clip.intersect(0, 0, r[2], r[3])) clip.setEmpty();
        box.setClipBounds(clip);
    }

    private void fullscreen(MyphpActivity a, boolean yes) {
        if ((full == this) == yes) return;
        if (yes && full != null) full.fullscreen(a, false);
        if (yes) originalOrientation = a.getRequestedOrientation();
        full = yes ? this : null;
        a.setRequestedOrientation(yes ? ActivityInfo.SCREEN_ORIENTATION_SENSOR_LANDSCAPE : originalOrientation);
        WindowInsetsController bars = a.getWindow().getInsetsController();
        if (bars != null) {
            if (yes) bars.hide(WindowInsets.Type.systemBars());
            else bars.show(WindowInsets.Type.systemBars());
        }
        layout(a);
        PhoneMedia.send(PhoneMedia.object("id",id,"fullscreen",yes));
    }

    static boolean back() {
        if (full == null) return false;
        full.fullscreen(MyphpActivity.current(), false);
        return true;
    }
    static void pauseAll() {
        for (PhonePlayer p : live.values()) if (p.desired) p.pause();
    }
    static void attach(MyphpActivity a) {
        for (PhonePlayer p : live.values()) p.layout(a);
    }
    static void detach(MyphpActivity a) {
        for (PhonePlayer p : live.values()) if (p.box != null && p.box.getContext() == a) p.removeView();
    }

    private void close(MyphpActivity a) {
        if (full == this) fullscreen(a, false);
        abandon();
        removeView();
        ready = false;
        closed = true;
        player.release();
        live.remove(id);
    }

    static Object command(MyphpActivity a, int id, String op, JSONObject req) throws Exception {
        PhonePlayer p = live.get(id);
        if ("open".equals(op)) {
            p = new PhonePlayer(a, id);
            live.put(id, p);
            try { p.open(req); }
            catch (Exception e) { p.fail(e.toString()); }
            return null;
        }
        if (p == null) throw new IllegalStateException("Player closed");
        switch (op) {
            case "play": p.start(); break;
            case "pause": p.pause(); break;
            case "seek": p.seek(Math.round(req.getDouble("value") * 1000)); break;
            case "position": return p.getCurrentPosition()/1000.0;
            case "duration": return p.getDuration()/1000.0;
            case "speed":
                p.speed = (float)req.getDouble("value");
                if (p.isPlaying()) p.player.setPlaybackParams(p.player.getPlaybackParams().setSpeed(p.speed));
                break;
            case "place": p.rect = req.getJSONArray("rect"); p.layout(a); break;
            case "fullscreen": p.fullscreen(a, req.getDouble("value") != 0); break;
            case "close": p.close(a); break;
            default: throw new IllegalArgumentException("Unknown media operation");
        }
        return null;
    }
}
