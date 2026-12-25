package com.owner888.myphp;

import android.Manifest;
import android.app.Activity;
import android.content.*;
import android.content.pm.PackageManager;
import android.graphics.*;
import android.media.*;
import android.net.Uri;
import android.os.*;
import android.provider.MediaStore;
import org.json.*;
import java.io.*;
import java.util.*;
import java.util.concurrent.ForkJoinPool;

/** All state is owned by the main looper. Pool jobs return values there, never into PHP. */
public final class PhoneMedia {
    private static final int MIC = 4120, PHOTO = 4121;
    private static final Handler main = new Handler(Looper.getMainLooper());
    private static final ArrayDeque<JSONObject> queue = new ArrayDeque<>();
    private static int requesting = -1;
    private static JSONObject camera;
    private static boolean input, busy;
    private static int recording;
    private static MediaRecorder recorder;
    private static File output;
    private static String recordError;

    static JSONObject object(Object... fields) {
        JSONObject o = new JSONObject();
        try {
            for (int i = 0; i < fields.length; i += 2) o.put((String)fields[i], fields[i+1]);
        } catch (JSONException e) { throw new IllegalArgumentException(e); }
        return o;
    }

    static void send(JSONObject event) {
        queue.add(event);
        MyphpActivity.nativeSignal();
    }

    public static String events() {
        if (queue.isEmpty()) return null;
        // Leave room for modified UTF-8 in the JNI string bridge's 64 KiB buffer.
        JSONArray batch = new JSONArray();
        int units = 0;
        while (!queue.isEmpty()) {
            JSONObject next = queue.getFirst();
            int size = next.toString().length() + 1;
            if (units + size > 20000 && units > 0) break;
            units += size;
            batch.put(queue.removeFirst());
        }
        if (!queue.isEmpty()) MyphpActivity.nativeSignal();
        return batch.toString();
    }

    private static void answer(int ticket, Object value, String error) {
        if (ticket > 0) send(object("ticket", ticket, "value", value, "error", error));
        else MyphpActivity.nativeSignal();
    }

    private static int permission(Activity a) {
        if (a.checkSelfPermission(Manifest.permission.RECORD_AUDIO) == PackageManager.PERMISSION_GRANTED) return 3;
        return a.getSharedPreferences("myphp-permissions", 0).getBoolean("mic", false) ? 2 : 0;
    }

    static void permissionResult(Activity a, int code) {
        if (code != MIC || requesting < 0) return;
        a.getSharedPreferences("myphp-permissions", 0).edit().putBoolean("mic", true).apply();
        int ticket = requesting;
        requesting = -1;
        answer(ticket, permission(a), null);
    }

    private static void request(Activity a, int ticket) throws Exception {
        String[] declared = a.getPackageManager().getPackageInfo(a.getPackageName(),
                PackageManager.GET_PERMISSIONS).requestedPermissions;
        if (declared == null || !Arrays.asList(declared).contains(Manifest.permission.RECORD_AUDIO))
            throw new IllegalStateException("Declare RECORD_AUDIO in android/manifest-permissions.xml");
        if (requesting >= 0) throw new IllegalStateException("Microphone permission pending");
        requesting = ticket;
        try {
            a.requestPermissions(new String[]{Manifest.permission.RECORD_AUDIO}, MIC);
        } catch (RuntimeException e) { requesting = -1; throw e; }
    }

    private static void camera(Activity a, JSONObject req) throws IOException {
        if (camera != null) throw new IllegalStateException("Camera already in use");
        Uri uri = PhotoOutput.begin(a);
        Intent intent = new Intent(MediaStore.ACTION_IMAGE_CAPTURE)
                .putExtra(MediaStore.EXTRA_OUTPUT, uri)
                .addFlags(Intent.FLAG_GRANT_WRITE_URI_PERMISSION | Intent.FLAG_GRANT_READ_URI_PERMISSION);
        intent.setClipData(ClipData.newRawUri("capture", uri));
        camera = req;
        try {
            a.startActivityForResult(intent, PHOTO);
        } catch (RuntimeException e) {
            camera = null;
            PhotoOutput.end(a).delete();
            throw e;
        }
    }

    // Pool only. ImageDecoder applies EXIF orientation and can downsample before allocating pixels.
    static File photoJpeg(ImageDecoder.Source src, File dir, int limit, double quality) throws IOException {
        Bitmap b = ImageDecoder.decodeBitmap(src, (decoder, info, source) -> {
            decoder.setAllocator(ImageDecoder.ALLOCATOR_SOFTWARE);
            int w = info.getSize().getWidth(), h = info.getSize().getHeight();
            double scale = Math.min(1, (double)limit / Math.max(w, h));
            decoder.setTargetSize(Math.max(1, (int)Math.round(w * scale)), Math.max(1, (int)Math.round(h * scale)));
        });
        File dest = null;
        boolean written = false;
        try {
            dest = File.createTempFile("photo-", ".jpg", dir);
            try (FileOutputStream stream = new FileOutputStream(dest)) {
                if (!b.compress(Bitmap.CompressFormat.JPEG, (int)Math.round(100 * quality), stream))
                    throw new IOException("JPEG encoding failed");
            }
            written = true;
            return dest;
        } finally {
            b.recycle();
            if (!written && dest != null) dest.delete();
        }
    }

    static boolean cameraResult(Activity a, int code, int result) {
        if (code != PHOTO || camera == null) return false;
        JSONObject req = camera;
        camera = null;
        File src = PhotoOutput.end(a);
        int ticket = req.optInt("ticket");
        if (result != Activity.RESULT_OK) {
            src.delete();
            answer(ticket, null, result == Activity.RESULT_CANCELED ? null : "Camera failed: " + result);
            return true;
        }
        ForkJoinPool.commonPool().execute(() -> {
            try {
                File dest = photoJpeg(ImageDecoder.createSource(src), src.getParentFile(),
                    req.getInt("max"), req.getDouble("quality"));
                main.post(() -> answer(ticket, dest.getPath(), null));
            } catch (Exception e) {
                main.post(() -> answer(ticket, null, e.toString()));
            } finally { src.delete(); }
        });
        return true;
    }

    private static void checkInput() {
        if (busy || recording != 0 || input) throw new IllegalStateException("Microphone already in use");
    }

    private static void record(Context context, int ticket, JSONObject req) throws JSONException {
        checkInput();
        File file = new File(req.getString("path"));
        int rate = req.getInt("rate"), id = req.getInt("id");
        busy = true;
        ForkJoinPool.commonPool().execute(() -> {
            MediaRecorder r = null;
            boolean created = false;
            try {
                if (!file.createNewFile()) throw new IOException("Recording exists");
                created = true;
                r = new MediaRecorder(context);
                r.setAudioSource(MediaRecorder.AudioSource.MIC);
                r.setOutputFormat(MediaRecorder.OutputFormat.MPEG_4);
                r.setAudioEncoder(MediaRecorder.AudioEncoder.AAC);
                r.setAudioChannels(1);
                r.setAudioSamplingRate(rate);
                r.setAudioEncodingBitRate(64000);
                r.setOutputFile(file);
                r.setOnErrorListener((bad, what, extra) -> main.post(() -> {
                    if (recorder == bad) recordError = "Recorder failed: " + what + "/" + extra;
                }));
                r.prepare();
                r.start();
                MediaRecorder started = r;
                main.post(() -> {
                    busy = false;
                    recording = id;
                    recorder = started;
                    recordError = null;
                    output = file;
                    answer(ticket, true, null);
                });
            } catch (Exception e) {
                if (r != null) r.release();
                if (created) file.delete();
                main.post(() -> { busy = false; answer(ticket, null, e.toString()); });
            }
        });
    }

    private static void finish(int id, int ticket) {
        if (recording != id || recorder == null) throw new IllegalStateException("No active recording");
        MediaRecorder r = recorder;
        File file = output;
        String error = recordError;
        recording = 0;
        recorder = null;
        busy = true;
        ForkJoinPool.commonPool().execute(() -> {
            String problem = error;
            try { r.stop(); } catch (RuntimeException e) { problem = e.toString(); }
            finally { r.release(); }
            if (problem != null || ticket == 0) file.delete();
            String finalError = problem;
            main.post(() -> { busy = false; answer(ticket, true, finalError); });
        });
    }

    public static String command(String data) {
        try {
            JSONObject req = new JSONObject(data);
            int id = req.optInt("id"), ticket = req.optInt("ticket");
            String op = req.getString("op");
            MyphpActivity a = MyphpActivity.current();
            Object value = null;
            switch (op) {
                case "permission": value = permission(a); break;
                case "request": request(a, ticket); break;
                case "camera": camera(a, req); break;
                case "input": checkInput(); input = true; break;
                case "inputEnd": input = false; break;
                case "record": record(a.getApplicationContext(), ticket, req); break;
                case "level":
                    if (id != recording || recorder == null) throw new IllegalStateException("No active recording");
                    if (recordError != null) throw new IllegalStateException(recordError);
                    value = Math.min(1, recorder.getMaxAmplitude() / 32768.0);
                    break;
                case "discard":
                case "finish": finish(id, ticket); break;
                default: value = PhonePlayer.command(a, id, op, req);
            }
            return object("value", value).toString();
        } catch (Exception e) { return object("error", e.toString()).toString(); }
    }

    static void attach(MyphpActivity a) { PhonePlayer.attach(a); }
    static void detach(MyphpActivity a) { PhonePlayer.detach(a); }
    static boolean back() { return PhonePlayer.back(); }
    static void pause() { PhonePlayer.pauseAll(); }
}
