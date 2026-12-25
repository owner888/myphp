package com.owner888.myphp;

import com.sun.net.httpserver.*;
import java.io.*;
import java.net.*;
import java.util.*;
import java.util.concurrent.*;
import java.util.concurrent.atomic.AtomicInteger;

/** Host test for the exact byte reader used by Android MediaDataSource, without an Android runtime. */
public final class MediaRangesTest {
    private static final byte[] film = new byte[700001];
    private static final AtomicInteger requests = new AtomicInteger();
    private static final CountDownLatch stalled = new CountDownLatch(1), resume = new CountDownLatch(1);
    private static String base;

    private static void respond(HttpExchange x) throws IOException {
        try {
            requests.incrementAndGet();
            String path = x.getRequestURI().getPath();
            String account = x.getRequestHeaders().getFirst("User-Agent");
            String cookie = x.getRequestHeaders().getFirst("Cookie");
            boolean protectedPath = path.startsWith("/movies/") && x.getRequestHeaders().getFirst("Host").startsWith("127.");
            if (!Objects.equals(cookie, protectedPath ? "account=" + account : null)) {
                x.sendResponseHeaders(403, -1);
                return;
            }
            if (path.endsWith("redirect") || path.endsWith("host")) {
                x.getResponseHeaders().set("Location", path.endsWith("host")
                    ? base.replace("127.0.0.1", "localhost") + "/movies/ok" : "/movies-other/ok");
                x.sendResponseHeaders(302, -1);
                return;
            }
            if (path.endsWith("ignore")) { x.sendResponseHeaders(200, -1); return; }
            if (path.endsWith("plain")) {
                x.sendResponseHeaders(200, 8);
                x.getResponseBody().write("#EXTM3U\n".getBytes(java.nio.charset.StandardCharsets.US_ASCII));
                return;
            }
            String[] range = x.getRequestHeaders().getFirst("Range").substring(6).split("-");
            int from = Integer.parseInt(range[0]), to = Math.min(Integer.parseInt(range[1]), film.length - 1);
            if (path.endsWith("stall") && from > 0) {
                stalled.countDown();
                try { resume.await(5, TimeUnit.SECONDS); }
                catch (InterruptedException e) { throw new IOException(e); }
            }
            if (path.endsWith("wrong")) from++;
            if (path.endsWith("compressed")) x.getResponseHeaders().set("Content-Encoding", "gzip");
            if (path.endsWith("live")) x.getResponseHeaders().set("Content-Type", "application/vnd.apple.mpegurl");
            x.getResponseHeaders().set("Content-Range", "bytes " + from + "-" + to + "/" + film.length);
            x.sendResponseHeaders(206, to - from + 1);
            x.getResponseBody().write(film, from, to - from + 1);
        } finally {
            x.close();
        }
    }

    private static MediaRanges source(String path, String account) throws Exception {
        List<MediaRequests.Cookie> cookies = List.of(
            new MediaRequests.Cookie("account", account, "127.0.0.1", "/movies", false, Long.MAX_VALUE),
            new MediaRequests.Cookie("expired", "old", "127.0.0.1", "/", false, 0),
            new MediaRequests.Cookie("secure", "only", "127.0.0.1", "/", true, Long.MAX_VALUE));
        MediaRanges r = new MediaRanges(new MediaRequests(url -> (HttpURLConnection)url.openConnection(),
            new URL(base + "/movies/" + path), account, cookies));
        r.prepare();
        return r;
    }

    private static void read(String account) throws Exception {
        MediaRanges r = source("ok", account);
        assert r.size() == film.length;
        byte[] b = new byte[48];
        for (int at : new int[]{0, 20, 620000, 400, film.length - 12}) {
            int n = r.readAt(at, b, 2, 39);
            assert n == Math.min(39, film.length - at);
            for (int i = 0; i < n; i++) assert film[at + i] == b[2 + i];
        }
        assert r.readAt(film.length, b, 0, 1) == -1;
        assert r.readAt(film.length, b, 0, 0) == 0;
        r.close();
    }

    public static void main(String[] args) throws Exception {
        new Random(1).nextBytes(film);
        MediaRequests.Cookie domain = new MediaRequests.Cookie("id", "a", ".example.org", "/movies", true, 10);
        assert domain.matches(new URL("https://cdn.example.org/movies/a"), 9);
        assert !domain.matches(new URL("https://badexample.org/movies/a"), 9);
        assert !domain.matches(new URL("https://example.org/movies/a"), 10);
        assert !domain.matches(new URL("https://example.org/movies-other"), 9);
        HttpServer server = HttpServer.create(new InetSocketAddress("127.0.0.1", 0), 0);
        server.createContext("/", MediaRangesTest::respond);
        base = "http://127.0.0.1:" + server.getAddress().getPort();
        server.start();
        ExecutorService workers = Executors.newFixedThreadPool(2);
        try {
            Future<?> a = workers.submit(() -> { read("A"); return null; });
            Future<?> b = workers.submit(() -> { read("B"); return null; });
            a.get(10, TimeUnit.SECONDS);
            b.get(10, TimeUnit.SECONDS);
            assert requests.get() == 8 : requests.get();
            source("redirect", "A").close();
            source("host", "B").close();
            for (String invalid : List.of("ignore", "wrong", "compressed", "%2e%2e/file")) {
                try { source(invalid, "A"); throw new AssertionError(invalid); }
                catch (IOException expected) {}
            }
            for (String playlist : List.of("live", "plain", "index.m3u8")) {
                try { source(playlist, "A"); throw new AssertionError(playlist); }
                catch (MediaRanges.Playlist expected) {}
            }
            MediaRanges r = source("stall", "A");
            Future<Integer> wait = workers.submit(() -> r.readAt(400000, new byte[1], 0, 1));
            assert stalled.await(5, TimeUnit.SECONDS);
            r.close();
            try { wait.get(1, TimeUnit.SECONDS); throw new AssertionError("read completed after close"); }
            catch (ExecutionException expected) { assert expected.getCause() instanceof IOException; }
        } finally {
            resume.countDown();
            workers.shutdownNow();
            server.stop(0);
        }
    }
}
