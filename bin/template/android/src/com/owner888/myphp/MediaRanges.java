package com.owner888.myphp;

import java.io.*;
import java.net.*;
import java.util.*;
import java.util.concurrent.*;
import java.util.regex.*;

/** One seekable media resource. Never put these cookies in the process CookieHandler. */
final class MediaRanges {
    interface Open { HttpURLConnection connect(URL url) throws IOException; }

    /** Only fixed diagnostics (never a URL, credential or transport exception) may cross into app state. */
    static final class Rejected extends IOException {
        Rejected(String message) { super(message); }
    }

    static final class Cookie {
        final String name, value, domain, path;
        final boolean secure;
        final long expires;

        Cookie(String name, String value, String domain, String path, boolean secure, long expires) {
            this.name = name;
            this.value = value;
            this.domain = domain;
            this.path = path;
            this.secure = secure;
            this.expires = expires;
        }

        boolean matches(URL url, long now) {
            if (expires <= now || (secure && !"https".equals(url.getProtocol()))) return false;
            String host = url.getHost().toLowerCase(Locale.ROOT);
            if (host.startsWith("[") && host.endsWith("]")) host = host.substring(1, host.length() - 1);
            if (domain.startsWith(".")) {
                if (!host.equals(domain.substring(1)) && !host.endsWith(domain)) return false;
            } else if (!host.equals(domain)) return false;
            String target = url.getPath().isEmpty() ? "/" : url.getPath();
            return target.equals(path) || (target.startsWith(path) &&
                (path.endsWith("/") || target.charAt(path.length()) == '/'));
        }
    }

    // Match the desktop reader's block size. A decoder may ask for a handful of bytes at a time.
    private static final int BLOCK = 256 * 1024;
    private static final Pattern RANGE = Pattern.compile("bytes (\\d+)-(\\d+)/(\\d+)", Pattern.CASE_INSENSITIVE);
    private final Open open;
    private final URL source;
    private final String agent;
    private final ArrayList<Cookie> cookies;
    private final byte[] block = new byte[BLOCK];
    private long length = -1, start;
    private int available;
    private volatile boolean closed;
    private volatile FutureTask<Void> pending;

    MediaRanges(Open open, URL source, String agent, List<Cookie> cookies) {
        this.open = open;
        this.source = source;
        this.agent = agent;
        this.cookies = new ArrayList<>(cookies);
        this.cookies.sort((a, b) -> Integer.compare(b.path.length(), a.path.length()));
    }

    private String cookieHeader(URL url) {
        StringJoiner header = new StringJoiner("; ");
        long now = System.currentTimeMillis() / 1000;
        for (Cookie c : cookies) if (c.matches(url, now)) header.add(c.name + "=" + c.value);
        return header.toString();
    }

    private static void validate(URL url) throws IOException {
        if (!("http".equals(url.getProtocol()) || "https".equals(url.getProtocol())) || url.getUserInfo() != null)
            throw new IOException("Invalid media URL");
        try {
            URI uri = url.toURI();
            if (uri.getHost() == null || !uri.getHost().equalsIgnoreCase(url.getHost()))
                throw new IOException("Invalid media host");
        } catch (URISyntaxException e) {
            throw new IOException("Invalid media URL");
        }
        String path = url.getPath().toLowerCase(Locale.ROOT);
        if (path.endsWith(".m3u8") || path.endsWith(".m3u"))
            throw new Rejected("Scoped cookies require a direct media file, not HLS");
        // Do not match a cookie against a path the HTTP stack will then shorten.
        for (String part : path.split("/")) {
            String decoded = part.replace("%2e", ".");
            if (decoded.equals(".") || decoded.equals("..")) throw new IOException("Ambiguous media path");
        }
    }

    private void fetch(long position) throws IOException {
        URL url = source;
        long end = position + Math.min(BLOCK - 1L, Long.MAX_VALUE - position);
        if (length >= 0) end = Math.min(end, length - 1);
        available = 0;
        for (int hop = 0; hop < 8; hop++) {
            if (closed) throw new IOException("Media source closed");
            validate(url);
            HttpURLConnection request = open.connect(url);
            try {
                request.setInstanceFollowRedirects(false);
                request.setConnectTimeout(30000);
                request.setReadTimeout(20000);
                request.setRequestProperty("Range", "bytes=" + position + "-" + end);
                request.setRequestProperty("Accept-Encoding", "identity");
                if (agent != null) request.setRequestProperty("User-Agent", agent);
                String header = cookieHeader(url);
                if (!header.isEmpty()) request.setRequestProperty("Cookie", header);
                int status = request.getResponseCode();
                if (status == 301 || status == 302 || status == 303 || status == 307 || status == 308) {
                    String target = request.getHeaderField("Location");
                    if (target == null) throw new IOException("Missing media redirect");
                    URL next = new URL(url, target);
                    if ("https".equals(url.getProtocol()) && !"https".equals(next.getProtocol()))
                        throw new IOException("Insecure media redirect");
                    url = next;
                    continue;
                }
                String type = request.getContentType();
                if (type != null && type.toLowerCase(Locale.ROOT).contains("mpegurl"))
                    throw new Rejected("Scoped cookies require a direct media file, not HLS");
                if (status != 206) throw new Rejected("Expected HTTP 206 for protected media, received " + status);
                String encoding = request.getContentEncoding();
                if (encoding != null && !"identity".equalsIgnoreCase(encoding))
                    throw new Rejected("Expected uncompressed media byte ranges");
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
                if (first == 0 && n >= 7 && new String(block, 0, 7, java.nio.charset.StandardCharsets.US_ASCII).equals("#EXTM3U"))
                    throw new Rejected("Scoped cookies require a direct media file, not HLS");
                length = total;
                start = first;
                available = n;
                return;
            } catch (NumberFormatException e) {
                throw new IOException("Invalid media byte range");
            } finally {
                request.disconnect();
            }
        }
        throw new IOException("Too many media redirects");
    }

    void prepare() throws IOException { fetch(0); }
    long size() { return length; }
    void close() {
        closed = true;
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
