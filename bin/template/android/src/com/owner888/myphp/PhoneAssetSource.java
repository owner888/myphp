package com.owner888.myphp;

import android.content.Context;
import android.media.MediaDataSource;
import android.net.http.HttpEngine;
import android.security.NetworkSecurityPolicy;
import java.io.IOException;
import java.net.*;
import java.util.*;
import org.json.*;

/** Loaded only with the platform HttpEngine. Decode, audio, timing and display stay in MediaPlayer. */
final class PhoneAssetSource extends MediaDataSource {
    // The system engine uses neither the process CookieHandler nor a persistent HTTP cache.
    // Share its connection pool for the lifetime of the app, not any asset credentials.
    private static HttpEngine engine;
    private static synchronized HttpEngine engine(Context app) {
        if (engine == null) engine = new HttpEngine.Builder(app).build();
        return engine;
    }

    private final MediaRequests requests;
    private final MediaRanges ranges;
    private MediaHls relay;
    private boolean closed;

    PhoneAssetSource(Context app, JSONObject req) throws Exception {
        JSONArray values = req.getJSONArray("cookies");
        ArrayList<MediaRequests.Cookie> cookies = new ArrayList<>();
        for (int i = 0; i < values.length(); i++) {
            JSONObject c = values.getJSONObject(i);
            cookies.add(new MediaRequests.Cookie(c.getString("name"), c.getString("value"),
                c.getString("domain"), c.getString("path"), c.getBoolean("secure"),
                c.isNull("expires") ? Long.MAX_VALUE : c.getLong("expires")));
        }
        requests = new MediaRequests(url -> {
            if ("http".equals(url.getProtocol()) &&
                !NetworkSecurityPolicy.getInstance().isCleartextTrafficPermitted(url.getHost()))
                throw new MediaRequests.Rejected("Cleartext media not permitted");
            return (HttpURLConnection) engine(app).openConnection(url);
        }, new URL(req.getString("source")), req.optString("userAgent", null), cookies);
        ranges = new MediaRanges(requests);
    }

    /** Null selects the seekable file interface; only playlists need a local URL. */
    String prepare() throws IOException {
        try {
            ranges.prepare();
            return null;
        } catch (MediaRanges.Playlist playlist) {
            if (!NetworkSecurityPolicy.getInstance().isCleartextTrafficPermitted(MediaHls.HOST))
                throw new MediaRequests.Rejected("Protected HLS requires 127.0.0.1 in android.cleartextDomains");
            MediaHls hls = new MediaHls(requests);
            synchronized (this) {
                if (closed) {
                    hls.close();
                    throw new IOException("Media source closed");
                }
                relay = hls;
            }
            return hls.url();
        }
    }
    @Override public long getSize() { return ranges.size(); }
    @Override public int readAt(long position, byte[] buffer, int offset, int size) throws IOException {
        return ranges.readAt(position, buffer, offset, size);
    }
    @Override public synchronized void close() {
        if (closed) return;
        closed = true;
        ranges.close();
        if (relay != null) relay.close();
    }
}
