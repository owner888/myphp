package com.owner888.myphp;

import java.io.*;
import java.net.*;
import java.nio.*;
import java.nio.channels.*;
import java.nio.charset.StandardCharsets;
import java.util.*;
import java.util.concurrent.*;
import java.util.regex.*;

/**
 * MediaPlayer needs URLs, not a MediaDataSource, to follow HLS playlists.
 * This per-player loopback listener serves only opaque routes from its playlists.
 * Android owns rendition selection, timing, decoding and display.
 */
final class MediaHls implements AutoCloseable {
    static final String HOST = "127.0.0.1";
    private static final String HLS = "application/vnd.apple.mpegurl";
    private static final int MAX_PLAYLIST = 2 * 1024 * 1024;
    // Keep a malicious or broken playlist from retaining unbounded local routes or idle sockets.
    private static final int MAX_REFERENCES = 16384;
    private static final int MAX_CLIENTS = 12;
    private static final Pattern REQUEST_RANGE = Pattern.compile("bytes=([0-9]+)-([0-9]*)");
    private static final Pattern RESPONSE_RANGE = Pattern.compile("bytes ([0-9]+)-([0-9]+)/([0-9]+)");
    private static final Pattern SUFFIX = Pattern.compile("\\.(ts|m4s|mp4|aac|ac3|vtt|mp3|key)$", Pattern.CASE_INSENSITIVE);
    private static final Pattern URI_ATTRIBUTE = Pattern.compile("[:,]URI=\"([^\"]+)\"");
    private final MediaRequests requests;
    private final AsynchronousServerSocketChannel listener;
    private final Set<AsynchronousSocketChannel> clients = ConcurrentHashMap.newKeySet();
    private final Map<String, Resource> routes = new ConcurrentHashMap<>();
    private final String authority;
    private final Resource root;

    private static final class Resource {
        final URL remote;
        final String path;
        final boolean playlist;
        Map<String, Resource> current = Collections.emptyMap(), previous = Collections.emptyMap();

        Resource(URL remote, boolean playlist) {
            this.remote = remote;
            this.playlist = playlist;
            Matcher suffix = SUFFIX.matcher(remote.getPath());
            path = "/" + UUID.randomUUID() + (playlist ? ".m3u8" : suffix.find() ? suffix.group() : "");
        }
    }

    MediaHls(MediaRequests requests) throws IOException {
        this.requests = requests;
        root = new Resource(requests.source(), true);
        routes.put(root.path, root);
        listener = AsynchronousServerSocketChannel.open();
        try {
            listener.bind(new InetSocketAddress(HOST, 0), MAX_CLIENTS);
            authority = HOST + ":" + ((InetSocketAddress)listener.getLocalAddress()).getPort();
            accept();
        } catch (IOException | RuntimeException e) {
            listener.close();
            throw e;
        }
    }

    String url() { return "http://" + authority + root.path; }

    private void accept() {
        listener.accept(null, new CompletionHandler<AsynchronousSocketChannel, Void>() {
            @Override public void completed(AsynchronousSocketChannel client, Void ignored) {
                if (clients.size() >= MAX_CLIENTS) {
                    drop(client);
                } else {
                    clients.add(client);
                    if (listener.isOpen()) ForkJoinPool.commonPool().execute(() -> serve(client));
                    else drop(client);
                }
                if (listener.isOpen()) accept();
            }
            @Override public void failed(Throwable error, Void ignored) { close(); }
        });
    }

    private void drop(AsynchronousSocketChannel client) {
        clients.remove(client);
        try { client.close(); } catch (IOException ignored) {}
    }

    @Override public void close() {
        requests.close();
        try { listener.close(); } catch (IOException ignored) {}
        for (AsynchronousSocketChannel client : clients) drop(client);
        routes.clear();
    }

    private static String[] headers(AsynchronousSocketChannel client) throws Exception {
        ByteBuffer buffer = ByteBuffer.allocate(8192);
        long deadline = System.nanoTime() + TimeUnit.SECONDS.toNanos(5);
        while (buffer.hasRemaining()) {
            int start = buffer.position();
            if (client.read(buffer).get(deadline - System.nanoTime(), TimeUnit.NANOSECONDS) < 0) break;
            for (int i = Math.max(0, start - 3); i <= buffer.position() - 4; i++) {
                if (buffer.getInt(i) == 0x0d0a0d0a)
                    return new String(buffer.array(), 0, i, StandardCharsets.US_ASCII).split("\r\n");
            }
        }
        throw new IOException("Missing HLS request headers");
    }

    private static void write(AsynchronousSocketChannel client, byte[] bytes, int n) throws Exception {
        ByteBuffer chunk = ByteBuffer.wrap(bytes, 0, n);
        while (chunk.hasRemaining()) client.write(chunk).get(20, TimeUnit.SECONDS);
    }

    private static void reply(AsynchronousSocketChannel client, String status, String fields) throws Exception {
        byte[] head = ("HTTP/1.0 " + status + "\r\nConnection: close\r\nCache-Control: no-store\r\n"
            + fields + "\r\n").getBytes(StandardCharsets.US_ASCII);
        write(client, head, head.length);
    }

    private void serve(AsynchronousSocketChannel client) {
        HttpURLConnection upstream = null;
        boolean started = false;
        try {
            String[] lines = headers(client);
            String[] request = lines[0].split(" ");
            boolean head = request[0].equals("HEAD");
            Resource resource = request.length == 3 ? routes.get(request[1]) : null;
            if (resource == null || (!head && !request[0].equals("GET"))) {
                reply(client, "404 Not Found", "");
                return;
            }
            String range = null, host = null;
            for (int i = 1; i < lines.length; ++i) {
                int colon = lines[i].indexOf(':');
                if (colon <= 0) throw new IOException();
                String name = lines[i].substring(0, colon), value = lines[i].substring(colon + 1).trim();
                if ("Host".equalsIgnoreCase(name)) host = value;
                if ("Range".equalsIgnoreCase(name)) {
                    if (range != null || !REQUEST_RANGE.matcher(value).matches()) throw new IOException();
                    range = value;
                }
            }
            if (!authority.equals(host)) throw new IOException();
            upstream = requests.get(resource.remote, resource.playlist ? null : range);
            int status = upstream.getResponseCode();
            if (resource.playlist) {
                if (status != 200) throw new IOException();
                byte[] body = rewrite(resource, upstream);
                started = true;
                reply(client, "200 OK", "Content-Type: " + HLS + "\r\nContent-Length: " + body.length + "\r\n");
                if (!head) write(client, body, body.length);
            } else {
                if ((status != 200 && status != 206) || MediaRequests.playlist(upstream)) throw new IOException();
                String type = upstream.getContentType();
                if (type == null || !type.matches("[a-zA-Z0-9.+_-]+/[a-zA-Z0-9.+_-]+")) type = "application/octet-stream";
                String fields = "Content-Type: " + type + "\r\n";
                long size = upstream.getContentLengthLong();
                if (size >= 0) fields += "Content-Length: " + size + "\r\n";
                if (status == 206) {
                    String part = upstream.getHeaderField("Content-Range");
                    Matcher expected = REQUEST_RANGE.matcher(range == null ? "" : range);
                    Matcher actual = RESPONSE_RANGE.matcher(part == null ? "" : part);
                    if (!expected.matches() || !actual.matches()) throw new IOException();
                    long first = Long.parseLong(actual.group(1)), last = Long.parseLong(actual.group(2));
                    if (first != Long.parseLong(expected.group(1)) || last < first || last >= Long.parseLong(actual.group(3))
                        || (!expected.group(2).isEmpty() && last > Long.parseLong(expected.group(2)))
                        || (size >= 0 && size != last - first + 1)) throw new IOException();
                    fields += "Content-Range: " + part + "\r\n";
                }
                started = true;
                reply(client, status == 206 ? "206 Partial Content" : "200 OK", fields);
                if (head) return;
                try (InputStream in = upstream.getInputStream()) {
                    byte[] buffer = new byte[64 * 1024];
                    for (int n; client.isOpen() && (n = in.read(buffer)) != -1;) write(client, buffer, n);
                }
            }
        } catch (Exception e) {
            // Never mirror an upstream response, redirect, exception or credential to the local player.
            if (!started && client.isOpen()) {
                try { reply(client, "502 Bad Gateway", ""); } catch (Exception ignored) {}
            }
        } finally {
            drop(client);
            if (upstream != null) upstream.disconnect();
        }
    }

    private String link(Resource parent, Map<String, Resource> next, URL base, String ref, boolean playlist) throws IOException {
        if (playlist && parent != root) throw new IOException("Nested HLS master");
        URL resolved = MediaRequests.resolve(base, ref);
        String key = (playlist ? "playlist:" : "media:") + resolved.toExternalForm();
        Resource child = next.get(key);
        if (child == null) child = parent.current.get(key);
        if (child == null) child = parent.previous.get(key);
        if (child == null) child = new Resource(resolved, playlist);
        next.put(key, child);
        return "http://" + authority + child.path;
    }

    private void retire(Resource resource) {
        if (routes.remove(resource.path) == null) return;
        if (!resource.playlist) return;
        synchronized (resource) {
            for (Resource child : resource.current.values()) retire(child);
            for (Resource child : resource.previous.values()) retire(child);
        }
    }

    private byte[] rewrite(Resource parent, HttpURLConnection response) throws IOException {
        URL base = response.getURL();
        ByteArrayOutputStream bytes = new ByteArrayOutputStream();
        try (InputStream in = response.getInputStream()) {
            byte[] buffer = new byte[8192];
            for (int n; (n = in.read(buffer)) != -1;) {
                if (bytes.size() + n > MAX_PLAYLIST) throw new IOException("HLS playlist too large");
                bytes.write(buffer, 0, n);
            }
        }
        String text = StandardCharsets.UTF_8.newDecoder().decode(ByteBuffer.wrap(bytes.toByteArray())).toString();
        if (!(text.startsWith("#EXTM3U\n") || text.startsWith("#EXTM3U\r"))
            || text.contains("{$") || text.indexOf('\0') >= 0) throw new IOException();
        // One previous window remains valid while MediaPlayer consumes the last live playlist.
        synchronized (parent) {
            Map<String, Resource> next = new HashMap<>();
            StringBuilder out = new StringBuilder();
            boolean variant = false;
            for (String raw : text.split("\r\n|\n|\r")) {
                String line = raw.trim();
                if (!line.isEmpty() && !line.startsWith("#")) {
                    line = link(parent, next, base, line, variant);
                    variant = false;
                } else if (line.startsWith("#EXT-X-STREAM-INF:")) {
                    if (line.contains("URI=")) throw new IOException();
                    variant = true;
                } else if (line.startsWith("#EXT-X-") && line.contains("URI=")) {
                    boolean playlist = line.startsWith("#EXT-X-MEDIA:") || line.startsWith("#EXT-X-I-FRAME-STREAM-INF:");
                    if (!playlist && !line.startsWith("#EXT-X-MAP:") && !line.startsWith("#EXT-X-KEY:")
                        && !line.startsWith("#EXT-X-SESSION-KEY:")) throw new IOException("Unsupported HLS reference");
                    Matcher m = URI_ATTRIBUTE.matcher(line);
                    if (!m.find() || line.indexOf("URI=") != m.start() + 1 || line.indexOf("URI=", m.end()) != -1)
                        throw new IOException();
                    line = line.substring(0, m.start(1)) + link(parent, next, base, m.group(1), playlist)
                        + line.substring(m.end(1));
                }
                out.append(line).append('\n');
                if (out.length() > MAX_PLAYLIST || next.size() > MAX_REFERENCES) throw new IOException("Too many HLS references");
            }
            if (variant || !listener.isOpen() || routes.get(parent.path) != parent) throw new IOException();
            for (Map.Entry<String, Resource> old : parent.previous.entrySet())
                if (!next.containsKey(old.getKey()) && !parent.current.containsKey(old.getKey())) retire(old.getValue());
            for (Resource child : next.values()) routes.put(child.path, child);
            parent.previous = parent.current;
            parent.current = next;
            return out.toString().getBytes(StandardCharsets.UTF_8);
        }
    }
}
