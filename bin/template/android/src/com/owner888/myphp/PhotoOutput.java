package com.owner888.myphp;

import android.content.*;
import android.database.Cursor;
import android.net.Uri;
import android.os.ParcelFileDescriptor;
import java.io.*;

/** Only the one temporary file granted to the external camera, never a caller-supplied path. */
public final class PhotoOutput extends ContentProvider {
    private static Uri active;
    private static File file;

    static synchronized Uri begin(Context context) throws IOException {
        file = File.createTempFile("capture-", ".jpg", context.getCacheDir());
        active = new Uri.Builder().scheme("content").authority(context.getPackageName() + ".myphp.camera")
                .appendPath(file.getName()).build();
        return active;
    }

    static synchronized File end(Context context) {
        File tmp = file;
        Uri uri = active;
        file = null;
        active = null;
        if (uri != null) context.revokeUriPermission(uri,
                Intent.FLAG_GRANT_READ_URI_PERMISSION | Intent.FLAG_GRANT_WRITE_URI_PERMISSION);
        return tmp;
    }

    @Override public ParcelFileDescriptor openFile(Uri uri, String mode) throws FileNotFoundException {
        synchronized (PhotoOutput.class) {
            if (!uri.equals(active)) throw new FileNotFoundException("Expired photo output");
            return ParcelFileDescriptor.open(file, ParcelFileDescriptor.parseMode(mode));
        }
    }

    @Override public boolean onCreate() { return true; }
    @Override public String getType(Uri uri) { return "image/jpeg"; }
    @Override public Cursor query(Uri uri, String[] fields, String s, String[] args, String order) { return null; }
    @Override public Uri insert(Uri uri, ContentValues values) { throw new UnsupportedOperationException(); }
    @Override public int delete(Uri uri, String s, String[] args) { throw new UnsupportedOperationException(); }
    @Override public int update(Uri uri, ContentValues v, String s, String[] args) { throw new UnsupportedOperationException(); }
}
