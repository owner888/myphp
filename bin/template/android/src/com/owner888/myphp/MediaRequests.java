package com.owner888.myphp;

import java.io.*;
import java.net.*;
import java.util.*;

/** Network policy for a single asset, including every nested playlist request and redirect. */
final class MediaRequests {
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

    private final Open open;
    private final URL source;
    private final String agent;
    private final ArrayList<Cookie> cookies;
    private volatile boolean closed;

    MediaRequests(Open open, URL source, String agent, List<Cookie> cookies) {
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
        // Do not match a cookie against a path the HTTP stack will then shorten.
        for (String part : path.split("/")) {
            String decoded = part.replace("%2e", ".");
            if (decoded.equals(".") || decoded.equals("..")) throw new IOException("Ambiguous media path");
        }
    }

    void close() { closed = true; }
    URL source() { return source; }

    static boolean playlist(URL url) {
        String path = url.getPath().toLowerCase(Locale.ROOT);
        return path.endsWith(".m3u8") || path.endsWith(".m3u");
    }

    static boolean playlist(HttpURLConnection request) {
        String type = request.getContentType();
        return playlist(request.getURL()) || (type != null && type.toLowerCase(Locale.ROOT).contains("mpegurl"));
    }

    static URL resolve(URL base, String target) throws IOException {
        URL next = new URL(base, target);
        validate(next);
        if ("https".equals(base.getProtocol()) && !"https".equals(next.getProtocol()))
            throw new Rejected("Insecure media redirect or playlist reference");
        return next;
    }

    // Never forward the local player's headers. The caller owns the returned connection.
    HttpURLConnection get(URL url, String range) throws IOException {
        for (int hop = 0; hop < 8; hop++) {
            if (closed) throw new IOException("Media source closed");
            validate(url);
            HttpURLConnection request = open.connect(url);
            boolean returned = false;
            try {
                request.setInstanceFollowRedirects(false);
                request.setConnectTimeout(30000);
                request.setReadTimeout(20000);
                if (range != null) request.setRequestProperty("Range", range);
                request.setRequestProperty("Accept-Encoding", "identity");
                if (agent != null) request.setRequestProperty("User-Agent", agent);
                String header = cookieHeader(url);
                if (!header.isEmpty()) request.setRequestProperty("Cookie", header);
                int status = request.getResponseCode();
                if (closed) throw new IOException("Media source closed");
                if (status == 301 || status == 302 || status == 303 || status == 307 || status == 308) {
                    String target = request.getHeaderField("Location");
                    if (target == null) throw new IOException("Missing media redirect");
                    url = resolve(url, target);
                    continue;
                }
                String encoding = request.getContentEncoding();
                if (encoding != null && !"identity".equalsIgnoreCase(encoding))
                    throw new Rejected("Expected uncompressed media");
                returned = true;
                return request;
            } finally {
                if (!returned) request.disconnect();
            }
        }
        throw new IOException("Too many media redirects");
    }
}
