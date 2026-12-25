package com.owner888.myphp;

import com.sun.net.httpserver.*;
import java.io.*;
import java.net.*;
import java.nio.charset.StandardCharsets;
import java.util.*;
import java.util.concurrent.*;
import java.util.concurrent.atomic.AtomicInteger;

/** Loopback integration: real HTTP clients on both sides of the Android HLS adapter. */
public final class MediaHlsTest {
    private static final AtomicInteger hits = new AtomicInteger(), live = new AtomicInteger();
    private static final CountDownLatch waiting = new CountDownLatch(1), resume = new CountDownLatch(1);
    private static String base;

    private static void serve(HttpExchange x) throws IOException {
        try {
            hits.incrementAndGet();
            String path = x.getRequestURI().getPath();
            String account = x.getRequestHeaders().getFirst("User-Agent");
            boolean scoped = path.startsWith("/private/") && x.getRequestHeaders().getFirst("Host").startsWith("127.");
            String cookie = x.getRequestHeaders().getFirst("Cookie");
            if (!Objects.equals(scoped ? "account=" + account : null, cookie)) {
                x.sendResponseHeaders(403, -1);
                return;
            }
            String data;
            switch (path) {
                case "/private/master.m3u8":
                    x.getResponseHeaders().set("Location", "/private/dir/start?test=1");
                    x.sendResponseHeaders(302, -1);
                    return;
                case "/private/dir/start":
                    data = "#EXTM3U\n#EXT-X-MEDIA:TYPE=AUDIO,GROUP-ID=\"a\",URI=\"audio\"\n"
                        + "#EXT-X-STREAM-INF:BANDWIDTH=640000,AUDIO=\"a\"\nvideo?ticket=fixture\n";
                    break;
                case "/private/dir/audio":
                    data = "#EXTM3U\n#EXTINF:2,\naudio.aac\n";
                    break;
                case "/private/dir/video":
                    assert "ticket=fixture".equals(x.getRequestURI().getQuery());
                    data = "#EXTM3U\r\n#EXT-X-KEY:METHOD=AES-128,URI=\"/keys/example.key\"\r\n"
                        + "#EXT-X-MAP:URI=\"init.mp4\"\r\n#EXTINF:2,\r\n#EXT-X-BYTERANGE:3@1\r\npart.m4s\r\n"
                        + "#EXTINF:2,\r\n../redirect.ts\r\n#EXT-X-ENDLIST\r\n";
                    break;
                case "/private/dir/audio.aac": data = "audio-" + account; break;
                case "/private/dir/init.mp4": data = "init-" + account; break;
                case "/keys/example.key": data = "key"; break;
                case "/private/redirect.ts":
                    x.getResponseHeaders().set("Location", base.replace("127.0.0.1", "localhost") + "/private/final.ts");
                    x.sendResponseHeaders(302, -1);
                    return;
                case "/private/final.ts": data = "redirected"; break;
                case "/private/dir/part.m4s":
                    if (!"bytes=1-3".equals(x.getRequestHeaders().getFirst("Range"))) {
                        x.sendResponseHeaders(416, -1);
                        return;
                    }
                    x.getResponseHeaders().set("Content-Range", "bytes 1-3/5");
                    x.sendResponseHeaders(206, 3);
                    x.getResponseBody().write(new byte[]{1, 2, 3});
                    return;
                case "/private/live.m3u8":
                    data = "#EXTM3U\n#EXTINF:1,\n" + live.incrementAndGet() + ".ts\n";
                    break;
                case "/private/1.ts": data = "first"; break;
                case "/private/2.ts": data = "second"; break;
                case "/private/3.ts":
                    waiting.countDown();
                    try { resume.await(5, TimeUnit.SECONDS); } catch (InterruptedException e) { throw new IOException(); }
                    data = "third";
                    break;
                case "/private/bad.m3u8": data = "#EXTM3U\n#EXT-X-KEY:METHOD=AES-128,URI=\"file:///key\"\n"; break;
                default: x.sendResponseHeaders(404, -1); return;
            }
            byte[] body = data.getBytes(StandardCharsets.UTF_8);
            x.sendResponseHeaders(200, body.length);
            x.getResponseBody().write(body);
        } finally { x.close(); }
    }

    private static MediaHls player(String name, String account) throws Exception {
        MediaRequests requests = new MediaRequests(url -> (HttpURLConnection)url.openConnection(),
            new URL(base + "/private/" + name + ".m3u8"), account,
            List.of(new MediaRequests.Cookie("account", account, "127.0.0.1", "/private/", false, Long.MAX_VALUE)));
        return new MediaHls(requests);
    }

    private static String get(String url) throws Exception {
        HttpURLConnection c = (HttpURLConnection)new URL(url).openConnection();
        c.setConnectTimeout(2000);
        c.setReadTimeout(4000);
        c.setRequestProperty("Cookie", "unrelated=local");
        try (InputStream in = c.getInputStream()) {
            return new String(in.readAllBytes(), StandardCharsets.UTF_8);
        } finally { c.disconnect(); }
    }

    private static String uri(String tag) { return tag.split("URI=\"")[1].split("\"")[0]; }

    private static void play(MediaHls player, String account) throws Exception {
        String master = get(player.url());
        assert !master.contains("private") && !master.contains("ticket");
        String[] lines = master.split("\n");
        String audio = uri(lines[1]);
        assert get(get(audio).split("\n")[2]).equals("audio-" + account);
        String[] media = get(lines[3]).split("\n");
        assert get(uri(media[1])).equals("key");
        assert get(uri(media[2])).equals("init-" + account);
        HttpURLConnection range = (HttpURLConnection)new URL(media[5]).openConnection();
        range.setRequestProperty("Range", "bytes=1-3");
        assert range.getResponseCode() == 206 && "bytes 1-3/5".equals(range.getHeaderField("Content-Range"));
        try (InputStream in = range.getInputStream()) { assert Arrays.equals(in.readAllBytes(), new byte[]{1, 2, 3}); }
        finally { range.disconnect(); }
        assert get(media[7]).equals("redirected");
        assert master.equals(get(player.url()));
    }

    public static void main(String[] args) throws Exception {
        HttpServer server = HttpServer.create(new InetSocketAddress("127.0.0.1", 0), 0);
        server.createContext("/", MediaHlsTest::serve);
        base = "http://127.0.0.1:" + server.getAddress().getPort();
        server.start();
        ExecutorService workers = Executors.newFixedThreadPool(2);
        try (MediaHls a = player("master", "A"); MediaHls b = player("master", "B");
             MediaHls bad = player("bad", "A"); MediaHls stream = player("live", "B")) {
            Future<?> first = workers.submit(() -> { play(a, "A"); return null; });
            Future<?> second = workers.submit(() -> { play(b, "B"); return null; });
            first.get(10, TimeUnit.SECONDS);
            second.get(10, TimeUnit.SECONDS);
            int before = hits.get();
            String other = new URL(new URL(a.url()), new URL(b.url()).getPath()).toString();
            try { get(other);
                throw new AssertionError("another player's route accepted"); } catch (FileNotFoundException expected) {}
            assert hits.get() == before;
            try { get(bad.url()); throw new AssertionError("non-HTTP key accepted"); } catch (IOException expected) {}
            String old = get(stream.url()).split("\n")[2];
            String next = get(stream.url()).split("\n")[2];
            assert get(old).equals("first");
            String last = get(stream.url()).split("\n")[2];
            try { get(old); throw new AssertionError("expired route survived"); } catch (FileNotFoundException expected) {}
            assert get(next).equals("second");
            Future<?> read = workers.submit(() -> { try { get(last); throw new AssertionError(); } catch (IOException expected) {} return null; });
            assert waiting.await(3, TimeUnit.SECONDS);
            stream.close();
            read.get(2, TimeUnit.SECONDS);
            try { get(stream.url()); throw new AssertionError("closed playlist"); } catch (IOException expected) {}
        } finally {
            resume.countDown();
            workers.shutdownNow();
            server.stop(0);
        }
    }
}
