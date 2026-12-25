package com.owner888.myphp;

import java.io.*;
import java.net.*;
import java.util.concurrent.*;
import java.util.regex.*;

/** One seekable media resource. Never put these cookies in the process CookieHandler. */
final class MediaRanges {
    // Match the desktop reader's block size. A decoder may ask for a handful of bytes at a time.
    private static final int BLOCK = 256 * 1024;
    private static final Pattern RANGE = Pattern.compile("bytes (\\d+)-(\\d+)/(\\d+)", Pattern.CASE_INSENSITIVE);
    private static final byte[] HLS_MAGIC = "#EXTM3U".getBytes(java.nio.charset.StandardCharsets.US_ASCII);
    private final MediaRequests requests;
    private final byte[] block = new byte[BLOCK];
    private long length = -1, start;
    private int available;
    private volatile boolean closed;
    private volatile FutureTask<Void> pending;

    MediaRanges(MediaRequests requests) { this.requests = requests; }

    // Only preparation may switch paths. A changed format in the middle of a read is a failure.
    static final class Playlist extends IOException {}

    private void fetch(long position) throws IOException {
        long end = position + Math.min(BLOCK - 1L, Long.MAX_VALUE - position);
        if (length >= 0) end = Math.min(end, length - 1);
        available = 0;
        HttpURLConnection request = requests.get(requests.source(), "bytes=" + position + "-" + end);
        try {
            int status = request.getResponseCode();
            if ((status == 200 || status == 206) && MediaRequests.playlist(request)) throw new Playlist();
            if (status == 200 && position == 0) {
                // Extensionless playlists are sometimes served as plain text and ignore Range.
                try (InputStream in = request.getInputStream()) {
                    boolean playlist = true;
                    for (byte expected : HLS_MAGIC) {
                        if (in.read() != expected) { playlist = false; break; }
                    }
                    if (playlist) throw new Playlist();
                }
            }
            if (status != 206) throw new MediaRequests.Rejected("Expected HTTP 206 for protected media, received " + status);
            String field = request.getHeaderField("Content-Range");
            Matcher range = RANGE.matcher(field == null ? "" : field);
            if (!range.matches()) throw new IOException("Missing media byte range");
            long first = Long.parseLong(range.group(1)), last = Long.parseLong(range.group(2));
            long total = Long.parseLong(range.group(3));
            if (first != position || last < first || last > end || last >= total || (length >= 0 && length != total))
                throw new IOException("Inconsistent media byte range");
            int n = (int)(last - first + 1);
            try (DataInputStream input = new DataInputStream(request.getInputStream())) {
                input.readFully(block, 0, n);
            }
            if (closed) throw new IOException("Media source closed");
            if (first == 0 && n >= HLS_MAGIC.length && java.util.Arrays.equals(HLS_MAGIC,
                    java.util.Arrays.copyOf(block, HLS_MAGIC.length)))
                throw new Playlist();
            length = total;
            start = first;
            available = n;
        } catch (NumberFormatException e) {
            throw new IOException("Invalid media byte range");
        } finally {
            request.disconnect();
        }
    }

    void prepare() throws IOException {
        if (MediaRequests.playlist(requests.source())) throw new Playlist();
        fetch(0);
    }
    long size() { return length; }
    void close() {
        closed = true;
        requests.close();
        FutureTask<Void> read = pending;
        if (read != null) read.cancel(false);
    }

    // A player release may wait for a MediaDataSource callback. Unblock it immediately on close;
    // only the current bounded HTTP transfer may finish on the shared pool, never into the caller's buffer.
    private void refill(long position) throws IOException {
        FutureTask<Void> read = new FutureTask<>(() -> { fetch(position); return null; });
        pending = read;
        try {
            if (closed) throw new IOException("Media source closed");
            ForkJoinPool.commonPool().execute(read);
            read.get();
        } catch (InterruptedException e) {
            close();
            Thread.currentThread().interrupt();
            throw new IOException("Media read interrupted");
        } catch (CancellationException | ExecutionException e) {
            throw new IOException("Media range unavailable");
        } finally {
            pending = null;
        }
    }

    // MediaDataSource serializes reads; close may race a pending read.
    int readAt(long position, byte[] out, int offset, int count) throws IOException {
        if (closed || position < 0) throw new IOException("Invalid media read");
        if (count == 0) return 0;
        if (position >= length) return -1;
        if (position < start || position - start >= available) refill(position);
        int index = (int)(position - start);
        int n = Math.min(count, available - index);
        System.arraycopy(block, index, out, offset, n);
        return n;
    }
}
