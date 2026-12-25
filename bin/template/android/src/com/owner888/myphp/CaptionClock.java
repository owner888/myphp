package com.owner888.myphp;

import java.nio.*;
import java.nio.charset.*;
import java.util.*;
import java.util.function.Consumer;

/** Text samples from MediaPlayer.OnSubtitleDataListener, scheduled on the actual media clock. */
final class CaptionClock {
    private static final class Cue {
        final long start, end;
        final String text;
        Cue(long start, long end, String text) { this.start = start; this.end = end; this.text = text; }
    }
    private final ArrayList<Cue> cues = new ArrayList<>();
    private String visible = "";
    private final Consumer<String> send;

    CaptionClock(Consumer<String> send) { this.send = send; }

    void clear() {
        cues.clear();
        show("");
    }

    // Keep even a JSON-escaped caption below the native event bridge's 20k-unit limit.
    void show(String text) {
        if (text == null || text.length() > 3000) text = "";
        if (!visible.equals(text)) {
            visible = text;
            send.accept(text);
        }
    }

    boolean empty() { return cues.isEmpty(); }

    void sample(long startUs, long durationUs, byte[] data) {
        if (startUs < 0 || durationUs <= 0 || durationUs > Long.MAX_VALUE - startUs
            || data.length > 65536 || cues.size() >= 128) return;
        String text = payload(data);
        if (text.isEmpty() || text.length() > 3000) return;
        long start = startUs / 1000, end = (long)Math.ceil((startUs + durationUs) / 1000.0);
        for (Cue cue : cues) {
            if (cue.start == start && cue.end == end && cue.text.equals(text)) return;
        }
        cues.add(new Cue(start, end, text));
    }

    /** Return the next transition in wall milliseconds, or -1 if none remains. */
    long advance(long position, float speed) {
        long next = Long.MAX_VALUE;
        StringJoiner lines = new StringJoiner("\n");
        for (Iterator<Cue> it = cues.iterator(); it.hasNext();) {
            Cue cue = it.next();
            if (position >= cue.end) { it.remove(); continue; }
            if (position < cue.start) {
                next = Math.min(next, cue.start);
            } else {
                lines.add(cue.text);
                next = Math.min(next, cue.end);
            }
        }
        show(lines.toString());
        return next == Long.MAX_VALUE ? -1 : (long)Math.ceil((next - position) / speed);
    }

    private static String payload(byte[] data) {
        ByteBuffer b = ByteBuffer.wrap(data);
        // ISO WebVTT: a vttc cue box contains an optional identifier/settings and a payl box.
        if (data.length >= 8 && b.getInt(4) == 0x76747463) {
            int end = b.getInt();
            if (end < 8 || end > data.length) return "";
            b.position(8);
            boolean found = false;
            while (b.position() <= end - 8) {
                int size = b.getInt(), type = b.getInt();
                if (size < 8 || size - 8 > end - b.position()) return "";
                if (type == 0x7061796c) { b.limit(b.position() + size - 8); found = true; break; }
                b.position(b.position() + size - 8);
            }
            if (!found) return "";
        }
        try {
            String text = StandardCharsets.UTF_8.newDecoder().decode(b).toString();
            if (text.indexOf('\0') >= 0) return "";
            int arrow = text.indexOf("-->");
            if (arrow >= 0) {
                int newline = text.indexOf('\n', arrow);
                if (newline < 0) return "";
                text = text.substring(newline + 1);
            }
            return text.replaceAll("<[^<>\\r\\n]*>", "").replace("&lt;", "<").replace("&gt;", ">")
                .replace("&amp;", "&").trim();
        } catch (CharacterCodingException invalid) {
            return "";
        }
    }
}
