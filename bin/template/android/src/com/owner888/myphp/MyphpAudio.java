package com.owner888.myphp;

import android.media.AudioAttributes;
import android.media.AudioFormat;
import android.media.AudioRecord;
import android.media.AudioTrack;
import android.media.MediaRecorder;
import android.util.Base64;
import android.util.Log;
import java.io.ByteArrayOutputStream;

/**
 * Minimal Android 16 kHz PCM16 AudioRecord capture + 24 kHz PCM16 AudioTrack playback
 * bridge for MyPHP JNI. Safe to poll from the main pthread stack.
 */
public final class MyphpAudio {
    private static final String TAG = "MyPHP_Java";
    private static final int IN_RATE = 16000;
    private static final int OUT_RATE = 24000;
    private static final int MAX_PENDING_BYTES = IN_RATE * 2 * 2; // 2 seconds cap

    private static final Object LOCK = new Object();
    private static AudioRecord recorder;
    private static Thread captureThread;
    private static volatile boolean recording = false;
    private static final ByteArrayOutputStream pending = new ByteArrayOutputStream();
    private static AudioTrack player;

    public static boolean startCapture() {
        stopCapture();
        int minBuf = AudioRecord.getMinBufferSize(IN_RATE, AudioFormat.CHANNEL_IN_MONO, AudioFormat.ENCODING_PCM_16BIT);
        if (minBuf <= 0) minBuf = 6400;
        int bufSize = Math.max(minBuf * 2, 12800);
        try {
            AudioRecord rec = new AudioRecord(
                MediaRecorder.AudioSource.VOICE_COMMUNICATION,
                IN_RATE,
                AudioFormat.CHANNEL_IN_MONO,
                AudioFormat.ENCODING_PCM_16BIT,
                bufSize
            );
            if (rec.getState() != AudioRecord.STATE_INITIALIZED) {
                rec.release();
                rec = new AudioRecord(
                    MediaRecorder.AudioSource.MIC,
                    IN_RATE,
                    AudioFormat.CHANNEL_IN_MONO,
                    AudioFormat.ENCODING_PCM_16BIT,
                    bufSize
                );
            }
            if (rec.getState() != AudioRecord.STATE_INITIALIZED) {
                rec.release();
                Log.e(TAG, "MyphpAudio: AudioRecord failed to initialize");
                return false;
            }
            synchronized (LOCK) { pending.reset(); }
            recorder = rec;
            recording = true;
            rec.startRecording();
            final AudioRecord activeRec = rec;
            captureThread = new Thread(new Runnable() {
                @Override
                public void run() {
                    byte[] chunk = new byte[3200]; // 100 ms
                    while (recording) {
                        int n = activeRec.read(chunk, 0, chunk.length);
                        if (n > 0) {
                            synchronized (LOCK) {
                                if (pending.size() + n > MAX_PENDING_BYTES) {
                                    pending.reset();
                                }
                                pending.write(chunk, 0, n);
                            }
                        } else if (n < 0) {
                            break;
                        }
                    }
                }
            }, "MyphpAudioCapture");
            captureThread.start();
            return true;
        } catch (Throwable t) {
            Log.e(TAG, "MyphpAudio startCapture error: " + t.getMessage());
            stopCapture();
            return false;
        }
    }

    public static String readBase64() {
        byte[] data;
        synchronized (LOCK) {
            if (pending.size() == 0) return "";
            data = pending.toByteArray();
            pending.reset();
        }
        return Base64.encodeToString(data, Base64.NO_WRAP);
    }

    public static void stopCapture() {
        recording = false;
        AudioRecord rec = recorder;
        recorder = null;
        if (rec != null) {
            try { rec.stop(); } catch (Throwable ignored) {}
            try { rec.release(); } catch (Throwable ignored) {}
        }
        Thread t = captureThread;
        captureThread = null;
        if (t != null) {
            try { t.join(200); } catch (InterruptedException ignored) {}
        }
        synchronized (LOCK) { pending.reset(); }
    }

    public static void playBase64(String b64) {
        if (b64 == null || b64.isEmpty()) return;
        byte[] pcm;
        try { pcm = Base64.decode(b64, Base64.DEFAULT); }
        catch (Throwable t) { return; }
        if (pcm.length == 0) return;
        try {
            if (player == null) {
                int minBuf = AudioTrack.getMinBufferSize(OUT_RATE, AudioFormat.CHANNEL_OUT_MONO, AudioFormat.ENCODING_PCM_16BIT);
                int bufSize = Math.max(minBuf * 2, 19200);
                player = new AudioTrack.Builder()
                    .setAudioAttributes(new AudioAttributes.Builder()
                        .setUsage(AudioAttributes.USAGE_MEDIA)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SPEECH)
                        .build())
                    .setAudioFormat(new AudioFormat.Builder()
                        .setEncoding(AudioFormat.ENCODING_PCM_16BIT)
                        .setSampleRate(OUT_RATE)
                        .setChannelMask(AudioFormat.CHANNEL_OUT_MONO)
                        .build())
                    .setBufferSizeInBytes(bufSize)
                    .setTransferMode(AudioTrack.MODE_STREAM)
                    .build();
                player.play();
            }
            player.write(pcm, 0, pcm.length, AudioTrack.WRITE_NON_BLOCKING);
        } catch (Throwable t) {
            Log.w(TAG, "MyphpAudio playBase64 error: " + t.getMessage());
        }
    }

    public static void stopPlayback() {
        AudioTrack p = player;
        player = null;
        if (p != null) {
            try { p.pause(); p.flush(); p.release(); } catch (Throwable ignored) {}
        }
    }
}