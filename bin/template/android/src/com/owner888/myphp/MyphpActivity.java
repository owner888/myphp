package com.owner888.myphp;

import android.app.Activity;
import android.app.AlertDialog;
import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.bluetooth.BluetoothAdapter;
import android.bluetooth.BluetoothClass;
import android.bluetooth.BluetoothDevice;
import android.bluetooth.BluetoothManager;
import android.bluetooth.BluetoothProfile;
import android.bluetooth.BluetoothSocket;
import android.bluetooth.le.BluetoothLeScanner;
import android.bluetooth.le.ScanCallback;
import android.bluetooth.le.ScanRecord;
import android.bluetooth.le.ScanResult;
import android.bluetooth.le.ScanSettings;
import android.content.BroadcastReceiver;
import android.content.ClipData;
import android.content.ClipboardManager;
import android.content.Context;
import android.content.Intent;
import android.content.IntentFilter;
import android.content.pm.PackageManager;
import android.content.res.Configuration;
import android.graphics.Insets;
import android.media.AudioAttributes;
import android.media.AudioManager;
import android.media.AudioPlaybackConfiguration;
import android.net.ConnectivityManager;
import android.net.NetworkCapabilities;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.ParcelFileDescriptor;
import android.os.ParcelUuid;
import android.provider.MediaStore;
import android.provider.OpenableColumns;
import android.text.InputType;
import android.util.DisplayMetrics;
import android.util.Log;
import android.view.Choreographer;
import android.view.Gravity;
import android.view.KeyEvent;
import android.view.MotionEvent;
import android.view.ScaleGestureDetector;
import android.view.Surface;
import android.view.SurfaceHolder;
import android.view.SurfaceView;
import android.view.View;
import android.view.ViewGroup;
import android.view.ViewTreeObserver;
import android.view.WindowInsets;
import android.view.WindowManager;
import android.webkit.JavascriptInterface;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.FrameLayout;
import android.view.inputmethod.BaseInputConnection;
import android.view.inputmethod.EditorInfo;
import android.view.inputmethod.InputConnection;
import android.view.inputmethod.InputMethodManager;

import java.io.File;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.lang.reflect.Constructor;
import java.util.Arrays;
import java.util.HashMap;
import java.util.List;
import java.util.Map;
import java.util.Set;
import java.util.concurrent.ConcurrentLinkedQueue;

public class MyphpActivity extends Activity implements SurfaceHolder.Callback, PhoneModal.Host {
    private static final String TAG = "MyPHP_Java";
    private static MyphpActivity sInstance = null;

    static MyphpActivity current() { return sInstance; }
    FrameLayout mediaRoot() { return mRootLayout; }

    static {
        try {
            try {
                System.loadLibrary("app");
            } catch (UnsatisfiedLinkError ignored) {
                // Development builds (`myphp run`) carry source assets instead of libapp.so
            }
            System.loadLibrary("php");
            System.loadLibrary("myphp");
            Log.i(TAG, "Native libraries loaded successfully");
        } catch (UnsatisfiedLinkError e) {
            Log.e(TAG, "Failed to load native libraries", e);
        }
    }

    private FrameLayout mRootLayout;
    private SurfaceView surfaceView;
    // The SurfaceView gets its own surface during traversal. Only defer the Activity's first draw.
    private static final long SPLASH_TIMEOUT_MS = 5000;
    private final ViewTreeObserver.OnPreDrawListener mSplashGate = () -> false;
    private boolean mAwaitingFirstFrame = true;
    private final Runnable mSplashTimeout = () -> {
        if (!mAwaitingFirstFrame) return;
        Log.w(TAG, "First frame timed out; releasing the system splash");
        // A SurfaceView punches a hole through the window background even without an EGL buffer.
        surfaceView.setForeground(new android.graphics.drawable.ColorDrawable(getColor(R.color.splash_background)));
        releaseSplash();
        mRootLayout.invalidate();
    };

    /** TalkBack's elements of PHP's frames. */
    private PhoneModal modal;
    private WebView mMainWebView;
    private boolean mResumed;
    private final PhoneAlert mViewDialog = new PhoneAlert(MyphpActivity::nativeDialogResult);
    private static final Map<Integer, WebView> sWebViews = new HashMap<>();
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        sInstance = this;

        // Edge to edge: the content under the status and navigation bars, which are transparent, their insets the
        // safe area PHP keeps out of (Context::$safeArea); the bars' icons dark or light with the theme (notifyConfiguration)
        getWindow().setDecorFitsSystemWindows(false);
        getWindow().setStatusBarColor(android.graphics.Color.TRANSPARENT);
        getWindow().setNavigationBarColor(android.graphics.Color.TRANSPARENT);
        getWindow().setNavigationBarContrastEnforced(false);
        try {
            WindowManager.LayoutParams lp = getWindow().getAttributes();
            lp.preferredRefreshRate = 120.0f;
            getWindow().setAttributes(lp);
        } catch (Exception ignored) {}

        surfaceView = createSurfaceView();
        surfaceView.getHolder().addCallback(this);
        mRootLayout = new FrameLayout(this);
        mRootLayout.setOnApplyWindowInsetsListener((v, windowInsets) -> {
            notifyConfiguration(windowInsets);
            return windowInsets;
        });
        mRootLayout.addOnLayoutChangeListener((v, l, t, r, b, oldL, oldT, oldR, oldB) -> {
            if (modal != null && (r - l != oldR - oldL || b - t != oldB - oldT)) modal.resize();
        });
        mRootLayout.addView(surfaceView, new FrameLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT,
            ViewGroup.LayoutParams.MATCH_PARENT
        ));
        setContentView(mRootLayout);
        mRootLayout.getViewTreeObserver().addOnPreDrawListener(mSplashGate);
        mRootLayout.postDelayed(mSplashTimeout, SPLASH_TIMEOUT_MS);

        registerReceiver(new BroadcastReceiver() {
            @Override
            public void onReceive(Context context, Intent intent) {
                String text = intent.getStringExtra("text");
                if (text != null) {
                    nativeImeCommit(text);
                }
            }
        }, new IntentFilter("com.owner888.myphp.IME_COMMIT"), Context.RECEIVER_EXPORTED);

        String installed = installTime();
        copyAssetsToFilesDir(installed);
        // What PHP compiled in earlier starts, of this install alone. The system empties the folder as the app is updated.
        File code = new File(getCodeCacheDir(), "myphp-" + installed);
        // Reading the system's certificates takes longer than PHP's own start: beside it, once there is a file to trust meanwhile.
        File certificates = new File(getFilesDir(), "cacerts.pem");
        boolean first = !certificates.exists();
        if (first) writeCaCertificates(certificates);
        new Thread(() -> {
            android.os.Process.setThreadPriority(android.os.Process.THREAD_PRIORITY_BACKGROUND);
            if (!first) writeCaCertificates(certificates);
            removeOldCode(code);
        }, "myphp-start").start();

        DisplayMetrics dm = getResources().getDisplayMetrics();
        float density = dm.density;

        File filesDir = getFilesDir();
        File cacheDir = getCacheDir();
        nativeInit(filesDir.getAbsolutePath(), cacheDir.getAbsolutePath(), code.getAbsolutePath(), density);
        registerBack();
    }

    private SurfaceView createSurfaceView() {
        SurfaceView surfaceView = new SurfaceView(this) {
            private final MyphpAccess access = new MyphpAccess(this);
            @Override
            public InputConnection onCreateInputConnection(EditorInfo outAttrs) {
                Log.i(TAG, "onCreateInputConnection called!");
                outAttrs.inputType = sInputType;
                outAttrs.imeOptions = sImeOptions;
                return new MyphpInputConnection(this, false);
            }

            @Override
            public boolean onCheckIsTextEditor() {
                return true;
            }

            @Override
            public void onWindowFocusChanged(boolean hasWindowFocus) {
                super.onWindowFocusChanged(hasWindowFocus);
                // Posted: the system applies the window's soft input state after this, which hides the keyboard as a sheet opens.
                if (hasWindowFocus && sKeyboardFor == this) post(MyphpActivity::showSoftKeyboard);
            }

            // TalkBack's elements are PHP's (MyphpAccess): the virtual views of the surface, found under the finger as it explores
            @Override
            public android.view.accessibility.AccessibilityNodeProvider getAccessibilityNodeProvider() {
                return access != null ? access : super.getAccessibilityNodeProvider();
            }

            @Override
            public boolean dispatchHoverEvent(MotionEvent event) {
                return (access != null && access.onHover(event)) || super.dispatchHoverEvent(event);
            }
        };
        surfaceView.setFocusable(true);
        surfaceView.setFocusableInTouchMode(true);
        surfaceView.setOnTouchListener((v, event) -> {
            if (v != inputSurface()) return true;
            int action = event.getActionMasked();
            if (action == MotionEvent.ACTION_DOWN && !v.hasFocus()) v.requestFocus();
            return onTouchEvent(event);
        });
        // Keep the decoder below the GPU view. The EGL config already has 8 alpha bits;
        // an opaque SurfaceView would discard the video holes at composition.
        surfaceView.setZOrderMediaOverlay(true);
        surfaceView.getHolder().setFormat(android.graphics.PixelFormat.RGBA_8888);
        return surfaceView;
    }

    private SurfaceView inputSurface() {
        return modal == null ? surfaceView : modal.view;
    }

    @Override public void event(int token, int action, Surface surface, int width, int height,
                                int top, int bottom, int left, int right, int ime) {
        if (modal == null || modal.token != token) return;
        if (action == PhoneModal.DISMISS || action == PhoneModal.WITHDRAW) {
            ((MyphpAccess) modal.view.getAccessibilityNodeProvider()).release();
            modal = null;
        }
        nativeModal(token, action, surface, width, height, top, bottom, left, right, ime);
    }

    @Override public void back() { nativeBack(); }

    public static boolean configureModal(int token, String json) {
        MyphpActivity owner = sInstance;
        if (owner == null || !owner.mResumed || owner.isFinishing() || owner.isDestroyed()) return false;
        try {
            org.json.JSONObject spec = new org.json.JSONObject(json);
            if (owner.modal == null) {
                owner.modal = new PhoneModal(owner, token, owner.createSurfaceView(), owner,
                    "fullScreen".equals(spec.getString("kind")));
            }
            if (owner.modal.token != token) return false;
            owner.modal.configure(spec);
            return true;
        } catch (org.json.JSONException | RuntimeException error) {
            Log.e(TAG, "Cannot present modal content", error);
            dismissModal(token);
            return false;
        }
    }

    /** How far the system rounds the corners of the sheet's window, in pixels: PHP's picture leaves them out. */
    public static float modalCornerRadius() {
        return sInstance == null || sInstance.modal == null ? 0 : sInstance.modal.cornerRadius();
    }

    public static float dragModal(int token, int action, float value) {
        MyphpActivity owner = sInstance;
        PhoneModal dialog = owner == null ? null : owner.modal;
        return dialog != null && dialog.token == token ? dialog.drag(action, value) : 0;
    }

    public static void dismissModal(int token) {
        MyphpActivity owner = sInstance;
        if (owner != null && owner.modal != null && owner.modal.token == token) owner.modal.withdraw();
    }

    private void releaseSplash() {
        mRootLayout.removeCallbacks(mSplashTimeout);
        ViewTreeObserver observer = mRootLayout.getViewTreeObserver();
        if (observer.isAlive()) observer.removeOnPreDrawListener(mSplashGate);
    }

    // PHP runs on the UI thread. Never wait for this callback from onCreate or surfaceCreated.
    public static void onFirstFrame() {
        MyphpActivity activity = sInstance;
        if (activity == null || !activity.mAwaitingFirstFrame) return;
        activity.mAwaitingFirstFrame = false;
        activity.surfaceView.setForeground(null); // also uncover a late frame after the timeout
        activity.releaseSplash();
        activity.mRootLayout.invalidate();
    }

    @Override
    protected void onDestroy() {
        mViewDialog.dismiss();
        if (modal != null) modal.withdraw();
        ((MyphpAccess) surfaceView.getAccessibilityNodeProvider()).release();
        mAwaitingFirstFrame = false;
        releaseSplash();
        PhoneMedia.detach(this);
        super.onDestroy();
    }

    @Override
    protected void onPause() {
        super.onPause();
        Log.i(TAG, "onPause");
        mResumed = false;
        mViewDialog.dismiss();
        if (modal != null) modal.withdraw();
        for (WebView webView : sWebViews.values()) webView.onPause();
        PhoneMedia.pause();
        nativePause();
    }

    @Override
    public void onPictureInPictureModeChanged(boolean active, Configuration config) {
        super.onPictureInPictureModeChanged(active, config);
        if (!active) PhonePlayer.restoreInline(this);
    }

    @Override
    protected void onStop() {
        nativeStop();
        PhonePlayer.stopBackgroundVideo(this);
        super.onStop();
    }

    @Override
    protected void onResume() {
        super.onResume();
        Log.i(TAG, "onResume");
        mResumed = true;
        for (WebView webView : sWebViews.values()) webView.onResume();
        notifyConfiguration(null);
        PhoneMedia.attach(this);
        nativeResume();
    }

    @Override
    public void onConfigurationChanged(Configuration newConfig) {
        super.onConfigurationChanged(newConfig);
        Log.i(TAG, "onConfigurationChanged");
        notifyConfiguration(null);
        mViewDialog.configurationChanged(this);
        if (modal != null) modal.resize();
    }

    // The system's Back goes to PHP (Window::back: the keyboard, then a dialog, then the page, then
    // the task goes into the background); on API 33+ through OnBackInvokedDispatcher, which the predictive gesture needs
    // (android:enableOnBackInvokedCallback in the manifest), before that through onBackPressed.
    private void registerBack() {
        if (Build.VERSION.SDK_INT >= 33) {
            getOnBackInvokedDispatcher().registerOnBackInvokedCallback(
                android.window.OnBackInvokedDispatcher.PRIORITY_DEFAULT, this::handleBack);
        }
    }

    @Override
    public void onBackPressed() {
        if (Build.VERSION.SDK_INT >= 33) {
            super.onBackPressed();
            return;
        }
        handleBack();
    }

    private void handleBack() {
        if (PhoneMedia.back()) return;
        if (mMainWebView != null && mMainWebView.getVisibility() == View.VISIBLE && mMainWebView.canGoBack()) {
            mMainWebView.goBack();
        } else {
            nativeBack();
        }
    }

    @Override
    public boolean dispatchKeyEvent(KeyEvent event) {
        if (mMainWebView != null && mMainWebView.getVisibility() == View.VISIBLE) return super.dispatchKeyEvent(event);
        for (WebView webView : sWebViews.values()) {
            if (webView.isShown() && webView.hasFocus()) return super.dispatchKeyEvent(event);
        }
        return key(event) || super.dispatchKeyEvent(event);
    }

    @Override public boolean key(KeyEvent event) {
        int code = event.getKeyCode();
        int action = event.getAction();
        if (action == KeyEvent.ACTION_DOWN || action == KeyEvent.ACTION_UP) {
            switch (code) {
                case KeyEvent.KEYCODE_DPAD_UP:
                case KeyEvent.KEYCODE_DPAD_DOWN:
                case KeyEvent.KEYCODE_DPAD_LEFT:
                case KeyEvent.KEYCODE_DPAD_RIGHT:
                case KeyEvent.KEYCODE_DPAD_CENTER:
                case KeyEvent.KEYCODE_ENTER:
                case KeyEvent.KEYCODE_NUMPAD_ENTER:
                case KeyEvent.KEYCODE_SPACE:
                case KeyEvent.KEYCODE_TAB:
                case KeyEvent.KEYCODE_ESCAPE:
                    nativeKeyEvent(code, action, event.getMetaState());
                    return true;
            }
        }
        return false;
    }

    /** Unhandled Back at the root: leave PHP running just as when the user presses Home. */
    public static void backgroundTask() {
        new android.os.Handler(android.os.Looper.getMainLooper()).post(() -> {
            MyphpActivity activity = sInstance;
            if (activity != null && activity.mResumed && !activity.isFinishing()) {
                activity.moveTaskToBack(true);
            }
        });
    }

    /** PHP has shut down. End the process so the next launch starts a fresh Embed SAPI. */
    public static void finishActivity() {
        boolean posted = new android.os.Handler(android.os.Looper.getMainLooper()).post(() -> {
            try {
                if (sInstance != null) sInstance.finishAndRemoveTask();
            } finally {
                android.os.Process.killProcess(android.os.Process.myPid());
            }
        });
        if (!posted) android.os.Process.killProcess(android.os.Process.myPid());
    }

    /**
     * Whether the app draws dark, once it has drawn. Its theme can differ from the system's night mode; what the system draws
     * over it follows the app: dialogs, sheets and the icons of the bars.
     */
    private static Boolean sDark;

    public static void setAppearance(boolean dark) {
        sDark = dark;
        if (sInstance != null) colorBars(sInstance.getWindow());
    }

    static boolean dark() {
        return sDark != null ? sDark : sInstance != null && sInstance.night();
    }

    private boolean night() {
        return (getResources().getConfiguration().uiMode & Configuration.UI_MODE_NIGHT_MASK) == Configuration.UI_MODE_NIGHT_YES;
    }

    /** Dark icons on a light app's bars, light ones on a dark app's. */
    static void colorBars(android.view.Window window) {
        android.view.WindowInsetsController bars = window.getInsetsController();
        if (bars == null) return;
        int light = android.view.WindowInsetsController.APPEARANCE_LIGHT_STATUS_BARS | android.view.WindowInsetsController.APPEARANCE_LIGHT_NAVIGATION_BARS;
        bars.setSystemBarsAppearance(dark() ? 0 : light, light);
    }

    static int alertTheme() {
        return dark() ? android.R.style.Theme_DeviceDefault_Dialog_Alert : android.R.style.Theme_DeviceDefault_Light_Dialog_Alert;
    }

    private void notifyConfiguration(WindowInsets windowInsets) {
        boolean isDark = night();
        colorBars(getWindow());
        if (windowInsets == null && mRootLayout != null) {
            windowInsets = mRootLayout.getRootWindowInsets();
        }
        if (windowInsets == null && getWindow() != null && getWindow().getDecorView() != null) {
            windowInsets = getWindow().getDecorView().getRootWindowInsets();
        }
        int top = 0, bottom = 0, left = 0, right = 0, keyboard = 0;
        if (windowInsets != null) {
            // the safe area (status and navigation bars, the cutout) apart from the keyboard: a tab bar
            // extends into the first, what the keyboard covers moves for the second (Context::$safeArea, $keyboard)
            Insets insets = windowInsets.getInsets(WindowInsets.Type.systemBars() | WindowInsets.Type.displayCutout());
            top = insets.top;
            bottom = insets.bottom;
            left = insets.left;
            right = insets.right;
            keyboard = windowInsets.getInsets(WindowInsets.Type.ime()).bottom;
        }
        if (top <= 0) {
            int resId = getResources().getIdentifier("status_bar_height", "dimen", "android");
            if (resId > 0) {
                top = getResources().getDimensionPixelSize(resId);
            }
        }
        // The user's text size (Settings > Display > Font size) and "Remove animations", which sets the animator scale to 0: the theme follows them (Preferences::$textScale, $reduceMotion).
        float fontScale = getResources().getConfiguration().fontScale;
        boolean reduceMotion = android.provider.Settings.Global.getFloat(getContentResolver(), android.provider.Settings.Global.ANIMATOR_DURATION_SCALE, 1f) == 0f;
        if (mMainWebView != null) {
            FrameLayout.LayoutParams lp = (FrameLayout.LayoutParams) mMainWebView.getLayoutParams();
            int bottomInset = Math.max(bottom, keyboard);
            if (lp.width != ViewGroup.LayoutParams.MATCH_PARENT || lp.height != ViewGroup.LayoutParams.MATCH_PARENT ||
                    lp.leftMargin != left || lp.topMargin != top || lp.rightMargin != right || lp.bottomMargin != bottomInset) {
                lp.width = ViewGroup.LayoutParams.MATCH_PARENT;
                lp.height = ViewGroup.LayoutParams.MATCH_PARENT;
                lp.setMargins(left, top, right, bottomInset);
                mMainWebView.setLayoutParams(lp);
            }
        }
        nativeConfigurationChanged(isDark, top, bottom, left, right, keyboard, fontScale, reduceMotion);
    }

    /**
     * The certificates the system trusts (its own and the user's), as one PEM file for the app's
     * OpenSSL (libcurl.so, PHP's openssl): the launcher sets SSL_CERT_FILE to it. Written at every
     * start, so that a certificate added or revoked since shows; a failure is a failure, HTTPS would
     * trust nothing.
     */
    private void writeCaCertificates(File out) {
        try {
            java.security.KeyStore ks = java.security.KeyStore.getInstance("AndroidCAStore");
            ks.load(null, null);
            StringBuilder pem = new StringBuilder();
            java.util.Enumeration<String> aliases = ks.aliases();
            while (aliases.hasMoreElements()) {
                java.security.cert.Certificate c = ks.getCertificate(aliases.nextElement());
                if (c == null) continue;
                pem.append("-----BEGIN CERTIFICATE-----\n");
                pem.append(android.util.Base64.encodeToString(c.getEncoded(), android.util.Base64.NO_WRAP));
                pem.append("\n-----END CERTIFICATE-----\n");
            }
            File tmp = new File(out.getPath() + ".tmp");
            try (FileOutputStream os = new FileOutputStream(tmp)) {
                os.write(pem.toString().getBytes("UTF-8"));
            }
            if (!tmp.renameTo(out)) {
                throw new IOException("cannot rename " + tmp + " to " + out);
            }
        } catch (Exception e) {
            Log.e(TAG, "writeCaCertificates", e);
            throw new RuntimeException("writing the CA certificates failed: " + e, e);
        }
    }

    private static String readAssetText(InputStream in) throws IOException {
        if (Build.VERSION.SDK_INT >= 33) {
            return new String(in.readAllBytes(), "UTF-8");
        }
        java.io.ByteArrayOutputStream out = new java.io.ByteArrayOutputStream();
        byte[] buf = new byte[8192];
        int len;
        while ((len = in.read(buf)) != -1) {
            out.write(buf, 0, len);
        }
        return out.toString("UTF-8");
    }

    /** When this package was installed or last updated: it tells what an earlier one left behind. */
    private String installTime() {
        try {
            return Long.toString(getPackageManager().getPackageInfo(getPackageName(), 0).lastUpdateTime);
        } catch (PackageManager.NameNotFoundException e) {
            throw new RuntimeException("the app's own package is not found: " + e, e);
        }
    }

    /** What PHP compiled of earlier installs, should the system have left it. */
    private static void removeOldCode(File code) {
        File[] kept = code.getParentFile().listFiles((dir, name) -> name.startsWith("myphp-") && !name.equals(code.getName()));
        for (File old : kept == null ? new File[0] : kept) deleteTree(old);
    }

    private static void deleteTree(File file) {
        File[] inside = file.listFiles();
        for (File f : inside == null ? new File[0] : inside) deleteTree(f);
        if (!file.delete()) Log.w(TAG, "Cannot delete " + file);
    }

    /**
     * The APK's PHP into the app's files, once an install: the files keep what myphp run's hot reload copied over
     * them, however the app is started again (myphp run's R, the launcher, after a crash), until the next install.
     */
    private void copyAssetsToFilesDir(String installed) {
        File targetDir = getFilesDir();
        File mark = new File(targetDir, ".myphp-assets");
        if (mark.exists()) {
            try (InputStream in = new java.io.FileInputStream(mark)) {
                if (readAssetText(in).equals(installed)) {
                    return;
                }
            } catch (IOException e) {
                throw new RuntimeException("reading " + mark + " failed: " + e, e);
            }
        }
        String manifest = null;
        try (InputStream in = getAssets().open(".myphp-assets-list")) {
            manifest = readAssetText(in);
        } catch (IOException ignored) {
            // Legacy APK without .myphp-assets-list
        }
        if (manifest != null) {
            for (String rel : manifest.split("\n")) {
                String path = rel.trim();
                if (!path.isEmpty()) {
                    copyAssetFile(path, new File(targetDir, path));
                }
            }
        } else {
            copyAssetFolder("", targetDir);
        }
        try (FileOutputStream os = new FileOutputStream(mark)) {
            os.write(installed.getBytes("UTF-8"));
        } catch (IOException e) {
            throw new RuntimeException("writing " + mark + " failed: " + e, e);
        }
    }

    private void copyAssetFolder(String assetPath, File targetDir) {
        try {
            String[] list = getAssets().list(assetPath);
            if (list == null || list.length == 0) {
                if (!assetPath.isEmpty()) {
                    copyAssetFile(assetPath, new File(targetDir, assetPath));
                }
                return;
            }

            File dir = assetPath.isEmpty() ? targetDir : new File(targetDir, assetPath);
            if (!dir.exists()) {
                dir.mkdirs();
            }

            for (String file : list) {
                String subPath = assetPath.isEmpty() ? file : (assetPath + "/" + file);
                String[] subList = getAssets().list(subPath);
                if (subList != null && subList.length > 0) {
                    copyAssetFolder(subPath, targetDir);
                } else {
                    copyAssetFile(subPath, new File(targetDir, subPath));
                }
            }
        } catch (IOException e) {
            Log.e(TAG, "Failed to copy assets", e);
        }
    }

    private void copyAssetFile(String assetPath, File destFile) {
        // Overwrite to make sure app.php updates take effect
        File parent = destFile.getParentFile();
        if (parent != null && !parent.exists()) {
            parent.mkdirs();
        }

        try (InputStream in = getAssets().open(assetPath);
             OutputStream out = new FileOutputStream(destFile)) {
            byte[] buf = new byte[8192];
            int len;
            while ((len = in.read(buf)) > 0) {
                out.write(buf, 0, len);
            }
            Log.i(TAG, "Copied asset: " + assetPath + " -> " + destFile.getAbsolutePath());
        } catch (IOException e) {
            Log.e(TAG, "Error copying asset file: " + assetPath, e);
        }
    }

    @Override
    public void surfaceCreated(SurfaceHolder holder) {
        try {
            if (holder.getSurface() != null && holder.getSurface().isValid()) {
                holder.getSurface().setFrameRate(120.0f, Surface.FRAME_RATE_COMPATIBILITY_DEFAULT);
            }
        } catch (Exception ignored) {}
        notifyConfiguration(null);
        nativeSurfaceCreated(holder.getSurface());
    }

    @Override
    public void surfaceChanged(SurfaceHolder holder, int format, int width, int height) {
        try {
            if (holder.getSurface() != null && holder.getSurface().isValid()) {
                holder.getSurface().setFrameRate(120.0f, Surface.FRAME_RATE_COMPATIBILITY_DEFAULT);
            }
        } catch (Exception ignored) {}
        notifyConfiguration(null);
        nativeSurfaceChanged(holder.getSurface(), width, height);
    }

    @Override
    public void surfaceDestroyed(SurfaceHolder holder) {
        nativeSurfaceDestroyed();
    }

    private ScaleGestureDetector pinch;
    private boolean multiTouch, cancellingScale;

    private ScaleGestureDetector pinchDetector() {
        ScaleGestureDetector detector = new ScaleGestureDetector(this, new ScaleGestureDetector.SimpleOnScaleGestureListener() {
            @Override public boolean onScaleBegin(ScaleGestureDetector d) {
                nativeMagnify(1, d.getFocusX(), d.getFocusY(), 1, d.getEventTime());
                return true;
            }

            @Override public boolean onScale(ScaleGestureDetector d) {
                nativeMagnify(4, d.getFocusX(), d.getFocusY(), d.getScaleFactor(), d.getEventTime());
                return true;
            }

            @Override public void onScaleEnd(ScaleGestureDetector d) {
                nativeMagnify(cancellingScale ? 16 : 8, d.getFocusX(), d.getFocusY(), 1, d.getEventTime());
            }
        });
        detector.setQuickScaleEnabled(false); // leave double-tap zoom to the view
        detector.setStylusScaleEnabled(false);
        return detector;
    }

    // ViewRootImpl can deliver batched moves in Choreographer's input phase.
    // Share its animation phase with all other frame requests. The callback
    // belongs to the main Looper, not an Activity that can be recreated.
    private static boolean framePosted;
    private static final Choreographer.FrameCallback frameCallback = frameTimeNanos -> {
        framePosted = false;
        nativeFrame(frameTimeNanos);
    };

    private static void postFrame() {
        if (framePosted) return;
        Choreographer.getInstance().postFrameCallback(frameCallback);
        framePosted = true;
    }

    private static final int ACTION_HISTORY = -1; // Native\Android::ACTION_HISTORY

    @Override
    public boolean onTouchEvent(MotionEvent event) {
        int action = event.getActionMasked();
        if (pinch == null) pinch = pinchDetector();
        if (action == MotionEvent.ACTION_DOWN) multiTouch = false;
        if (action == MotionEvent.ACTION_POINTER_DOWN && !multiTouch) {
            // End the primary press before scaling. The last finger's lift
            // must not turn into a tap, drag or fling, even below scale slop.
            multiTouch = true;
            nativeTouchEvent(MotionEvent.ACTION_CANCEL, event.getX(), event.getY(), event.getEventTime());
        }
        cancellingScale = action == MotionEvent.ACTION_CANCEL;
        pinch.onTouchEvent(event);
        if (!multiTouch) {
            float y = modal != null && modal.draggable() ? modal.touchY(event) : event.getY();
            // A batch holds every point since the last frame. The newest moves the page; PHP needs the others for the speed at
            // the lift: at rest the display draws so rarely that a short flick is two or three batches.
            for (int i = 0; i < event.getHistorySize(); i++) {
                nativeTouchEvent(ACTION_HISTORY, event.getHistoricalX(i), event.getHistoricalY(i) + y - event.getY(),
                    event.getHistoricalEventTime(i));
            }
            nativeTouchEvent(action, event.getX(), y, event.getEventTime());
        }
        if (action == MotionEvent.ACTION_MOVE) postFrame();
        return true;
    }

    public static float[] shapeText(String text, float textSize, int style) {
        return PhoneText.shapeText(text, textSize, style);
    }

    public static byte[] rasterizeGlyph(int glyphId, float textSize, int face, int[] outMetrics) {
        return PhoneText.rasterizeGlyph(glyphId, textSize, face, outMetrics);
    }

    // What the field with the keyboard asks of it (PHP's Android\Window::editorInfo): the EditorInfo the view gives the keyboard
    private static int sInputType = InputType.TYPE_CLASS_TEXT;
    private static int sImeOptions = EditorInfo.IME_ACTION_DONE | EditorInfo.IME_FLAG_NO_FULLSCREEN;

    public static void setTextInputTraits(int inputType, int imeOptions) {
        if (sInstance == null || sInstance.inputSurface() == null) return;
        sInstance.runOnUiThread(() -> {
            if (inputType == sInputType && imeOptions == sImeOptions) return;
            sInputType = inputType;
            sImeOptions = imeOptions;
            InputMethodManager imm = (InputMethodManager) sInstance.getSystemService(Context.INPUT_METHOD_SERVICE);
            if (imm != null && sInstance.inputSurface().hasFocus()) {
                imm.restartInput(sInstance.inputSurface()); // the keyboard asks the view again, as it is up for another field
            }
        });
    }

    /** The surface PHP asked the keyboard for before its window had the focus, as a sheet whose field has it from the start. */
    private static View sKeyboardFor;

    public static void showSoftKeyboard() {
        if (sInstance != null && sInstance.inputSurface() != null) {
            sInstance.runOnUiThread(() -> {
                SurfaceView surface = sInstance.inputSurface();
                surface.requestFocus();
                sKeyboardFor = surface.hasWindowFocus() ? null : surface;
                if (sKeyboardFor != null) return; // ignored now: shown once the window has it
                InputMethodManager imm = (InputMethodManager) sInstance.getSystemService(Context.INPUT_METHOD_SERVICE);
                if (imm != null) {
                    imm.restartInput(surface);
                    imm.showSoftInput(surface, InputMethodManager.SHOW_IMPLICIT);
                }
            });
        }
    }

    public static void hideSoftKeyboard() {
        if (sInstance != null && sInstance.inputSurface() != null) {
            sInstance.runOnUiThread(() -> {
                sKeyboardFor = null;
                InputMethodManager imm = (InputMethodManager) sInstance.getSystemService(Context.INPUT_METHOD_SERVICE);
                if (imm != null) {
                    imm.hideSoftInputFromWindow(sInstance.inputSurface().getWindowToken(), 0);
                }
            });
        }
    }

    public static String getClipboardText() {
        if (sInstance == null) return "";
        try {
            ClipboardManager cm = (ClipboardManager) sInstance.getSystemService(Context.CLIPBOARD_SERVICE);
            if (cm != null && cm.hasPrimaryClip()) {
                ClipData data = cm.getPrimaryClip();
                if (data != null && data.getItemCount() > 0) {
                    CharSequence cs = data.getItemAt(0).getText();
                    if (cs != null) return cs.toString();
                }
            }
        } catch (Exception e) {
            Log.e(TAG, "getClipboardText error", e);
        }
        return "";
    }

    public static void setClipboardText(String text) {
        if (sInstance == null) return;
        sInstance.runOnUiThread(() -> {
            try {
                ClipboardManager cm = (ClipboardManager) sInstance.getSystemService(Context.CLIPBOARD_SERVICE);
                if (cm != null) {
                    cm.setPrimaryClip(ClipData.newPlainText("text", text));
                }
            } catch (Exception e) {
                Log.e(TAG, "setClipboardText error", e);
            }
        });
    }

    private static Boolean sIsPlayStoreBuild = null;

    public static boolean isPlayStoreBuild() {
        // BEGIN_PLAY_CHANNEL_FLAG
        boolean playBuild = false;
        // END_PLAY_CHANNEL_FLAG
        if (playBuild) return true;
        if (sIsPlayStoreBuild != null) return sIsPlayStoreBuild;
        if (sInstance == null) return false;
        try {
            android.content.pm.PackageManager pm = sInstance.getPackageManager();
            String pkg = sInstance.getPackageName();
            android.content.pm.PackageInfo pi = pm.getPackageInfo(pkg, 0);
            if (pi.splitNames != null && pi.splitNames.length > 0) {
                return sIsPlayStoreBuild = true;
            }
            android.content.pm.InstallSourceInfo isi = pm.getInstallSourceInfo(pkg);
            String installer = isi != null ? isi.getInstallingPackageName() : null;
            if ("com.android.vending".equals(installer) || "com.google.android.feedback".equals(installer)) {
                return sIsPlayStoreBuild = true;
            }
            return sIsPlayStoreBuild = false;
        } catch (Exception ignored) {
        }
        return false;
    }

    public static void openUrl(String url) {
        if (sInstance == null || url == null || url.isEmpty()) return;
        sInstance.runOnUiThread(() -> {
            try {
                // BEGIN_APK_SELF_UPDATE
                if (url.startsWith("file://") && url.endsWith(".apk")) {
                    installApkFile(new File(Uri.parse(url).getPath()));
                    return;
                }
                // END_APK_SELF_UPDATE
                Intent intent = new Intent(Intent.ACTION_VIEW, Uri.parse(url));
                intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                sInstance.startActivity(intent);
            } catch (Exception e) {
                Log.e(TAG, "openUrl error: " + url, e);
            }
        });
    }

    // BEGIN_APK_SELF_UPDATE
    private static volatile int sApkUpgradeProgress = -2; // -2 idle, 0..100 downloading, 101 installing, -1 failed

    private static volatile String sApkInstallMessage = "";

    public static int getApkUpgradeProgress() {
        return sApkUpgradeProgress;
    }

    /** Why the installer refused the update (-3 from getApkUpgradeProgress), as the system words it. */
    public static String getApkInstallMessage() {
        return sApkInstallMessage == null ? "" : sApkInstallMessage;
    }

    public static void startApkUpgrade(String urlStr) {
        if (sInstance == null || urlStr == null || urlStr.isEmpty()) return;
        if (sApkUpgradeProgress >= 0 && sApkUpgradeProgress <= 100) return;
        sApkUpgradeProgress = 0;
        final File outFile = new File(sInstance.getCacheDir(), "Linking_update.apk");
        new Thread(() -> {
            java.net.HttpURLConnection conn = null;
            try {
                String currentUrl = urlStr;
                for (int redirects = 0; redirects < 8; redirects++) {
                    java.net.URL u = new java.net.URL(currentUrl);
                    conn = (java.net.HttpURLConnection) u.openConnection();
                    conn.setInstanceFollowRedirects(false);
                    conn.setConnectTimeout(15000);
                    conn.setReadTimeout(60000);
                    conn.setRequestProperty("User-Agent", "Linking-MyPHP-Updater");
                    int code = conn.getResponseCode();
                    if (code == 301 || code == 302 || code == 303 || code == 307 || code == 308) {
                        String loc = conn.getHeaderField("Location");
                        conn.disconnect();
                        if (loc == null || loc.isEmpty()) break;
                        currentUrl = loc;
                        continue;
                    }
                    break;
                }
                if (conn == null || conn.getResponseCode() < 200 || conn.getResponseCode() >= 300) {
                    sApkUpgradeProgress = -1;
                    return;
                }
                long total = conn.getContentLengthLong();
                try (java.io.InputStream in = conn.getInputStream();
                     java.io.FileOutputStream out = new java.io.FileOutputStream(outFile)) {
                    byte[] buf = new byte[32768];
                    long downloaded = 0;
                    int n;
                    while ((n = in.read(buf)) != -1) {
                        out.write(buf, 0, n);
                        downloaded += n;
                        if (total > 0) {
                            sApkUpgradeProgress = (int) Math.min(99, (downloaded * 100L) / total);
                        } else {
                            sApkUpgradeProgress = Math.min(95, sApkUpgradeProgress + 1);
                        }
                    }
                    out.flush();
                }
                if (outFile.exists() && outFile.length() > 100000) {
                    sApkUpgradeProgress = 100;
                    sApkUpgradeProgress = 101;
                    installApkFile(outFile);
                } else {
                    sApkUpgradeProgress = -1;
                }
            } catch (Exception e) {
                Log.e(TAG, "startApkUpgrade error", e);
                sApkUpgradeProgress = -1;
            } finally {
                if (conn != null) {
                    try { conn.disconnect(); } catch (Exception ignored) {}
                }
            }
        }, "MyPHP-ApkUpdater").start();
    }

    /** Installs the update already downloaded, again: after the permission to install was given, or the installer was dismissed. */
    public static void installDownloadedApk() {
        if (sInstance == null) return;
        File apk = new File(sInstance.getCacheDir(), "Linking_update.apk");
        if (apk.exists() && apk.length() > 100000) {
            sApkUpgradeProgress = 101;
            new Thread(() -> installApkFile(apk), "MyPHP-ApkInstall").start();
        }
    }

    private static void installApkFile(File apkFile) {
        if (sInstance == null || apkFile == null || !apkFile.exists()) return;
        try {
            if (!sInstance.getPackageManager().canRequestPackageInstalls()) {
                sInstance.runOnUiThread(() -> {
                    try {
                        Intent permIntent = new Intent(
                            android.provider.Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                            Uri.parse("package:" + sInstance.getPackageName())
                        );
                        permIntent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                        sInstance.startActivity(permIntent);
                    } catch (Exception e) {
                        Log.e(TAG, "ACTION_MANAGE_UNKNOWN_APP_SOURCES error", e);
                    }
                });
                return;
            }
            android.content.pm.PackageInstaller installer = sInstance.getPackageManager().getPackageInstaller();
            android.content.pm.PackageInstaller.SessionParams params =
                new android.content.pm.PackageInstaller.SessionParams(
                    android.content.pm.PackageInstaller.SessionParams.MODE_FULL_INSTALL
                );
            int sessionId = installer.createSession(params);
            try (android.content.pm.PackageInstaller.Session session = installer.openSession(sessionId)) {
                // the stream is closed before the commit, which the system refuses ("Files still open") while it is not
                try (java.io.FileInputStream in = new java.io.FileInputStream(apkFile);
                     java.io.OutputStream out = session.openWrite("base.apk", 0, apkFile.length())) {
                    byte[] buf = new byte[65536];
                    int n;
                    while ((n = in.read(buf)) != -1) {
                        out.write(buf, 0, n);
                    }
                    session.fsync(out);
                }
                String action = sInstance.getPackageName() + ".INSTALL_COMMIT_" + sessionId;
                sInstance.registerReceiver(new BroadcastReceiver() {
                    @Override
                    public void onReceive(Context context, Intent intent) {
                        try { sInstance.unregisterReceiver(this); } catch (Exception ignored) {}
                        int status = intent.getIntExtra(android.content.pm.PackageInstaller.EXTRA_STATUS, -1);
                        if (status == android.content.pm.PackageInstaller.STATUS_PENDING_USER_ACTION) {
                            Intent confirm = intent.getParcelableExtra(Intent.EXTRA_INTENT);
                            if (confirm != null) {
                                confirm.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK);
                                sInstance.startActivity(confirm);
                            }
                        } else if (status != android.content.pm.PackageInstaller.STATUS_SUCCESS) {
                            // the installer refused (another signature, a lower version, not enough room): say so, rather than a tap that does nothing
                            sApkInstallMessage = intent.getStringExtra(android.content.pm.PackageInstaller.EXTRA_STATUS_MESSAGE);
                            Log.e(TAG, "APK install failed: status " + status + " " + sApkInstallMessage);
                            sApkUpgradeProgress = -3;
                        }
                    }
                }, new IntentFilter(action), Context.RECEIVER_EXPORTED);
                Intent broadcastIntent = new Intent(action).setPackage(sInstance.getPackageName());
                android.app.PendingIntent pi = android.app.PendingIntent.getBroadcast(
                    sInstance,
                    sessionId,
                    broadcastIntent,
                    android.app.PendingIntent.FLAG_UPDATE_CURRENT | android.app.PendingIntent.FLAG_MUTABLE
                );
                session.commit(pi.getIntentSender());
            }
        } catch (Exception e) {
            Log.e(TAG, "installApkFile error", e);
            sApkInstallMessage = String.valueOf(e.getMessage());
            sApkUpgradeProgress = -3;
        }
    }
    // END_APK_SELF_UPDATE

    public static void setKeepScreenOn(boolean on) {
        if (sInstance == null) return;
        sInstance.runOnUiThread(() -> {
            if (on) {
                sInstance.getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
            } else {
                sInstance.getWindow().clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
            }
        });
    }

    /** Plays one of View.HapticFeedbackConstants on the surface view, honoring the user's haptics setting (MyPHP\Haptics). */
    public static void performHaptic(int constant) {
        if (sInstance == null || sInstance.surfaceView == null) return;
        sInstance.runOnUiThread(() -> sInstance.surfaceView.performHapticFeedback(constant));
    }

    // Called on the UI thread after the PHP frame, separate from the blocking Dialog::message API.
    public static void showViewDialog(int id, String json) {
        MyphpActivity owner = sInstance;
        if (owner == null || !owner.mResumed || owner.isFinishing() || owner.isDestroyed()) {
            nativeDialogResult(id, -1);
            return;
        }
        owner.mViewDialog.show(owner, id, json);
    }

    public static void dismissViewDialog(int id) {
        MyphpActivity owner = sInstance;
        if (owner != null) owner.mViewDialog.dismiss(id);
    }

    public static void showAlertDialog(String title, String message, String[] buttons, int callbackId) {
        if (sInstance == null) return;
        sInstance.runOnUiThread(() -> {
            try {
                AlertDialog.Builder builder = new AlertDialog.Builder(sInstance, alertTheme());
                if (title != null && !title.isEmpty()) {
                    builder.setTitle(title);
                }
                if (message != null && !message.isEmpty()) {
                    builder.setMessage(message);
                }
                if (buttons != null && buttons.length > 0) {
                    builder.setPositiveButton(buttons[0], (dialog, which) -> {
                        nativeDialogResult(callbackId, 0);
                    });
                    if (buttons.length > 1) {
                        builder.setNegativeButton(buttons[1], (dialog, which) -> {
                            nativeDialogResult(callbackId, 1);
                        });
                    }
                    if (buttons.length > 2) {
                        builder.setNeutralButton(buttons[2], (dialog, which) -> {
                            nativeDialogResult(callbackId, 2);
                        });
                    }
                } else {
                    builder.setPositiveButton(android.R.string.ok, (dialog, which) -> {
                        nativeDialogResult(callbackId, 0);
                    });
                }
                builder.setOnCancelListener(dialog -> {
                    nativeDialogResult(callbackId, -1);
                });
                builder.show();
            } catch (Exception e) {
                Log.e(TAG, "showAlertDialog error", e);
                nativeDialogResult(callbackId, -1);
            }
        });
    }

    // Dialog::open and Dialog::save (see src/Platform/Android/Dialogs.php): the system's document
    // picker (SAF), or the photo picker when every type asked for is an image or a video. What is
    // chosen is copied into the cache under its own name, as iOS's picker does, and the paths go to
    // PHP one per line; "" when the user cancelled, "!message" when it failed. A saved file is
    // /proc/self/fd/N of the descriptor SAF opened, which PHP writes through.
    private static final int REQUEST_PICK_FILES = 0x4d50;
    private static final int REQUEST_SAVE_FILE = 0x4d51;
    private static int sFilesCallbackId = 0, sPhotoLimit;
    private static double sPhotoQuality;

    public static void pickFiles(String[] mimeTypes, boolean multiple, boolean photos, int callbackId,
                                 int maxDimension, double quality) {
        if (sInstance == null) return;
        sInstance.runOnUiThread(() -> {
            if (sFilesCallbackId != 0) {
                nativeFilesResult(callbackId, "!File picker already open");
                return;
            }
            Intent intent;
            if (photos && Build.VERSION.SDK_INT >= 33) {
                intent = new Intent(MediaStore.ACTION_PICK_IMAGES);
                if (multiple) {
                    intent.putExtra(MediaStore.EXTRA_PICK_IMAGES_MAX, MediaStore.getPickImagesMaxLimit());
                }
                if (mimeTypes.length == 1) {
                    intent.setType(mimeTypes[0]); // "image/*" or "video/*"; both: unset, the picker shows both
                }
            } else {
                // API 31–32 have no photo picker: the document picker, limited to the image and video types
                intent = new Intent(Intent.ACTION_OPEN_DOCUMENT);
                intent.addCategory(Intent.CATEGORY_OPENABLE);
                intent.setType("*/*");
                if (mimeTypes.length > 0) {
                    intent.putExtra(Intent.EXTRA_MIME_TYPES, mimeTypes);
                }
                intent.putExtra(Intent.EXTRA_ALLOW_MULTIPLE, multiple);
            }
            sFilesCallbackId = callbackId;
            sPhotoLimit = maxDimension;
            sPhotoQuality = quality;
            try {
                sInstance.startActivityForResult(intent, REQUEST_PICK_FILES);
            } catch (Exception e) {
                sFilesCallbackId = 0;
                Log.e(TAG, "pickFiles", e);
                nativeFilesResult(callbackId, "!" + e);
            }
        });
    }

    public static void saveFile(String mimeType, String name, int callbackId) {
        if (sInstance == null) return;
        sInstance.runOnUiThread(() -> {
            if (sFilesCallbackId != 0) {
                nativeFilesResult(callbackId, "!File picker already open");
                return;
            }
            Intent intent = new Intent(Intent.ACTION_CREATE_DOCUMENT);
            intent.addCategory(Intent.CATEGORY_OPENABLE);
            intent.setType(mimeType.isEmpty() ? "application/octet-stream" : mimeType);
            if (!name.isEmpty()) {
                intent.putExtra(Intent.EXTRA_TITLE, name);
            }
            sFilesCallbackId = callbackId;
            try {
                sInstance.startActivityForResult(intent, REQUEST_SAVE_FILE);
            } catch (Exception e) {
                sFilesCallbackId = 0;
                Log.e(TAG, "saveFile", e);
                nativeFilesResult(callbackId, "!" + e);
            }
        });
    }

    @Override
    public void onRequestPermissionsResult(int code, String[] permissions, int[] results) {
        super.onRequestPermissionsResult(code, permissions, results);
        PhoneMedia.permissionResult(this, code);
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        if (PhoneMedia.cameraResult(this, requestCode, resultCode)) return;
        if (requestCode != REQUEST_PICK_FILES && requestCode != REQUEST_SAVE_FILE) return;
        int callbackId = sFilesCallbackId;
        sFilesCallbackId = 0;
        if (callbackId == 0) return;
        if (resultCode != RESULT_OK || data == null) {
            nativeFilesResult(callbackId, "");
            return;
        }
        try {
            if (requestCode == REQUEST_SAVE_FILE) {
                ParcelFileDescriptor pfd = getContentResolver().openFileDescriptor(data.getData(), "rwt");
                nativeFilesResult(callbackId, "/proc/self/fd/" + pfd.detachFd());
                return;
            }
            java.util.List<Uri> uris = new java.util.ArrayList<>();
            ClipData clip = data.getClipData();
            if (clip != null) {
                for (int i = 0; i < clip.getItemCount(); i++) uris.add(clip.getItemAt(i).getUri());
            } else if (data.getData() != null) {
                uris.add(data.getData());
            }
            if (sPhotoLimit > 0) {
                compressPhotos(callbackId, uris, sPhotoLimit, sPhotoQuality);
                return;
            }
            File dir = new File(getCacheDir(), "open/" + callbackId);
            dir.mkdirs();
            StringBuilder out = new StringBuilder();
            for (Uri uri : uris) {
                File f = new File(dir, displayName(uri));
                try (InputStream in = getContentResolver().openInputStream(uri);
                     OutputStream os = new FileOutputStream(f)) {
                    byte[] buf = new byte[65536];
                    int n;
                    while ((n = in.read(buf)) > 0) os.write(buf, 0, n);
                }
                if (out.length() > 0) out.append('\n');
                out.append(f.getAbsolutePath());
            }
            nativeFilesResult(callbackId, out.toString());
        } catch (Exception e) {
            Log.e(TAG, "onActivityResult", e);
            nativeFilesResult(callbackId, "!" + e);
        }
    }

    private void compressPhotos(int callbackId, java.util.List<Uri> uris, int limit, double quality) {
        // Decode one at a time in selection order, without copying originals out of the provider.
        java.util.concurrent.ForkJoinPool.commonPool().execute(() -> {
            java.util.List<String> paths = new java.util.ArrayList<>();
            try {
                for (Uri uri : uris) {
                    File file = PhoneMedia.photoJpeg(android.graphics.ImageDecoder.createSource(getContentResolver(), uri),
                        getCacheDir(), limit, quality);
                    paths.add(file.getAbsolutePath());
                }
                runOnUiThread(() -> nativeFilesResult(callbackId, String.join("\n", paths)));
            } catch (Exception e) {
                for (String path : paths) new File(path).delete();
                runOnUiThread(() -> nativeFilesResult(callbackId, "!" + e));
            }
        });
    }

    private String displayName(Uri uri) {
        try (android.database.Cursor c = getContentResolver().query(uri, new String[]{OpenableColumns.DISPLAY_NAME}, null, null, null)) {
            if (c != null && c.moveToFirst()) {
                String name = c.getString(0);
                if (name != null && !name.isEmpty()) return name.replace('/', '_');
            }
        }
        String last = uri.getLastPathSegment();
        return last == null ? "file" : last.replace('/', '_').replace(':', '_');
    }

    private static final String NOTIF_CHANNEL_ID = "myphp_notifications";

    public static void showNotification(String title, String body, int id) {
        if (sInstance == null) return;
        sInstance.runOnUiThread(() -> {
            try {
                NotificationManager nm = (NotificationManager) sInstance.getSystemService(Context.NOTIFICATION_SERVICE);
                if (nm == null) return;

                NotificationChannel channel = new NotificationChannel(
                    NOTIF_CHANNEL_ID,
                    "Notifications",
                    NotificationManager.IMPORTANCE_DEFAULT
                );
                nm.createNotificationChannel(channel);

                Notification.Builder builder = new Notification.Builder(sInstance, NOTIF_CHANNEL_ID)
                    .setContentTitle(title != null ? title : "")
                    .setContentText(body != null ? body : "")
                    .setSmallIcon(android.R.drawable.ic_dialog_info)
                    .setAutoCancel(true);

                nm.notify(id, builder.build());
            } catch (Exception e) {
                Log.e(TAG, "showNotification error", e);
            }
        });
    }

    public static boolean isNetworkConnected() {
        if (sInstance == null) return false;
        try {
            ConnectivityManager cm = (ConnectivityManager) sInstance.getSystemService(Context.CONNECTIVITY_SERVICE);
            if (cm == null) return false;
            android.net.Network net = cm.getActiveNetwork();
            if (net == null) return false;
            NetworkCapabilities caps = cm.getNetworkCapabilities(net);
            return caps != null && caps.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET);
        } catch (Exception e) {
            return false;
        }
    }

    public static void createWebView(int pageId) {
        if (sInstance == null) return;
        sInstance.runOnUiThread(() -> {
            try {
                WebView wv = new WebView(sInstance);
                WebSettings settings = wv.getSettings();
                settings.setJavaScriptEnabled(true);
                settings.setDomStorageEnabled(true);
                settings.setAllowFileAccess(true);

                wv.addJavascriptInterface(new Object() {
                    @JavascriptInterface
                    public void postMessage(String message) {
                        wv.post(() -> nativeOnWebMessage(pageId, message));
                    }
                }, "__myphp_native");

                wv.setWebViewClient(new WebViewClient() {
                    @Override
                    public void onPageFinished(WebView view, String url) {
                        if (sInstance != null && view == sInstance.mMainWebView) return;
                        String bridgeJs = "if(!window.myphp){"
                            + "window.myphp={"
                            + "  __send:function(m){window.__myphp_native.postMessage(JSON.stringify(m));},"
                            + "  __deliver:function(m){window.dispatchEvent(new CustomEvent('myphp-message',{detail:m}));}"
                            + "};"
                            + "}";
                        view.evaluateJavascript(bridgeJs, null);
                    }
                });

                FrameLayout.LayoutParams lp = new FrameLayout.LayoutParams(0, 0);
                wv.setVisibility(View.GONE);
                sInstance.mRootLayout.addView(wv, lp);
                sWebViews.put(pageId, wv);
                if (!sInstance.mResumed) wv.onPause();
            } catch (Exception e) {
                Log.e(TAG, "createWebView error", e);
            }
        });
    }

    // Main page: ordinary browser content, with no JavaScript-to-PHP interface or local file access.
    public static void setMainWebView(int pageId, boolean visible) {
        if (sInstance == null) return;
        sInstance.runOnUiThread(() -> {
            WebView wv = sWebViews.get(pageId);
            if (wv == null) return;
            sInstance.mMainWebView = wv;
            wv.removeJavascriptInterface("__myphp_native");
            wv.getSettings().setAllowFileAccess(false);
            wv.getSettings().setAllowContentAccess(false);
            sInstance.surfaceView.setVisibility(View.INVISIBLE);
            wv.setVisibility(visible ? View.VISIBLE : View.GONE);
            sInstance.notifyConfiguration(null);
            if (visible) {
                onFirstFrame(); // HTML-only windows draw through Android, never eglSwapBuffers
                wv.requestFocus();
            }
        });
    }

    public static void destroyWebView(int pageId) {
        if (sInstance == null) return;
        sInstance.runOnUiThread(() -> {
            WebView wv = sWebViews.remove(pageId);
            if (wv != null) {
                if (wv == sInstance.mMainWebView) {
                    sInstance.mMainWebView = null;
                    sInstance.surfaceView.setVisibility(View.VISIBLE);
                }
                if (wv.getParent() instanceof FrameLayout) {
                    FrameLayout parent = (FrameLayout) wv.getParent();
                    parent.removeView(wv);
                    if (parent != sInstance.mRootLayout) sInstance.mRootLayout.removeView(parent);
                }
                wv.destroy();
            }
        });
    }

    public static void loadUrl(int pageId, String url) {
        if (sInstance == null || url == null) return;
        sInstance.runOnUiThread(() -> {
            WebView wv = sWebViews.get(pageId);
            if (wv != null) {
                wv.loadUrl(url);
            }
        });
    }

    public static void loadHtml(int pageId, String html, String baseUrl) {
        if (sInstance == null || html == null) return;
        sInstance.runOnUiThread(() -> {
            WebView wv = sWebViews.get(pageId);
            if (wv != null) {
                wv.loadDataWithBaseURL(baseUrl != null && !baseUrl.isEmpty() ? baseUrl : null, html, "text/html", "UTF-8", null);
            }
        });
    }

    public static void evalJs(int pageId, String script) {
        if (sInstance == null || script == null) return;
        sInstance.runOnUiThread(() -> {
            WebView wv = sWebViews.get(pageId);
            if (wv != null) {
                wv.evaluateJavascript(script, null);
            }
        });
    }

    public static void placeWebView(int pageId, int x, int y, int w, int h, int cx, int cy, int cw, int ch) {
        if (sInstance == null) return;
        sInstance.runOnUiThread(() -> {
            WebView wv = sWebViews.get(pageId);
            if (wv == null || wv == sInstance.mMainWebView) return;
            FrameLayout root = sInstance.mRootLayout;
            FrameLayout parent = (FrameLayout) wv.getParent();
            if (cw <= 0 || ch <= 0 || w <= 0 || h <= 0) {
                (parent == root ? wv : parent).setVisibility(View.GONE);
                return;
            }
            // The outer frame clips both drawing and touch dispatch. Never resize the
            // browser viewport to the intersection: that would reflow the HTML on scroll.
            if (parent == root) {
                int index = root.indexOfChild(wv);
                root.removeView(wv);
                parent = new FrameLayout(sInstance);
                parent.setClipChildren(true);
                root.addView(parent, index, new FrameLayout.LayoutParams(cw, ch));
                parent.addView(wv);
            }
            FrameLayout.LayoutParams outer = new FrameLayout.LayoutParams(cw, ch, Gravity.TOP | Gravity.LEFT);
            outer.leftMargin = cx;
            outer.topMargin = cy;
            parent.setLayoutParams(outer);
            FrameLayout.LayoutParams inner = new FrameLayout.LayoutParams(w, h, Gravity.TOP | Gravity.LEFT);
            inner.leftMargin = x - cx;
            inner.topMargin = y - cy;
            wv.setLayoutParams(inner);
            parent.setVisibility(View.VISIBLE);
            wv.setVisibility(View.VISIBLE);
        });
    }

    private static class MyphpInputConnection extends BaseInputConnection {
        private final View target;
        public MyphpInputConnection(View targetView, boolean fullEditor) {
            super(targetView, fullEditor);
            target = targetView;
        }

        private boolean active() {
            return sInstance != null && sInstance.inputSurface() == target;
        }

        @Override
        public boolean commitText(CharSequence text, int newCursorPosition) {
            if (!active()) return false;
            if (text != null && text.length() > 0) {
                nativeImeCommit(text.toString());
            }
            return true;
        }

        @Override
        public boolean setComposingText(CharSequence text, int newCursorPosition) {
            if (!active()) return false;
            nativeImeCompose(text != null ? text.toString() : "");
            return true;
        }

        @Override
        public boolean finishComposingText() {
            if (!active()) return false;
            nativeImeCompose("");
            return true;
        }

        @Override
        public boolean deleteSurroundingText(int beforeLength, int afterLength) {
            if (!active()) return false;
            for (int i = 0; i < beforeLength; i++) {
                nativeImeDelete();
            }
            return true;
        }

        @Override
        public boolean sendKeyEvent(KeyEvent event) {
            if (!active()) return false;
            // IME-forwarded navigation keys may bypass Activity.dispatchKeyEvent.
            if (event.getAction() == KeyEvent.ACTION_DOWN || event.getAction() == KeyEvent.ACTION_UP) {
                switch (event.getKeyCode()) {
                    case KeyEvent.KEYCODE_DPAD_UP:
                    case KeyEvent.KEYCODE_DPAD_DOWN:
                    case KeyEvent.KEYCODE_DPAD_LEFT:
                    case KeyEvent.KEYCODE_DPAD_RIGHT:
                    case KeyEvent.KEYCODE_DPAD_CENTER:
                    case KeyEvent.KEYCODE_ENTER:
                    case KeyEvent.KEYCODE_NUMPAD_ENTER:
                    case KeyEvent.KEYCODE_TAB:
                    case KeyEvent.KEYCODE_ESCAPE:
                        nativeKeyEvent(event.getKeyCode(), event.getAction(), event.getMetaState());
                        return true;
                }
            }
            if (event.getAction() == KeyEvent.ACTION_DOWN) {
                if (event.getKeyCode() == KeyEvent.KEYCODE_DEL) {
                    nativeImeDelete();
                    return true;
                }
                int unicode = event.getUnicodeChar();
                if (unicode > 0) {
                    nativeImeCommit(String.valueOf((char) unicode));
                    return true;
                }
            } else if (event.getAction() == KeyEvent.ACTION_UP) {
                // The IME may already have committed text on key-down (or through commitText).
                // Releasing a printable key never inserts another character.
                if (event.getUnicodeChar() > 0 && event.getKeyCode() != KeyEvent.KEYCODE_DEL && event.getKeyCode() != KeyEvent.KEYCODE_ENTER) {
                    return true;
                }
            }
            return super.sendKeyEvent(event);
        }
    }

    // --- Bluetooth (AirPods BLE 0x004C + Classic L2CAP PSM 0x1001) ---
    private static final String AACP_UUID_STR = "74ec2172-0bad-4d01-8f77-997b2be0722a";
    private static volatile BluetoothSocket sBtSocket = null;
    private static volatile Thread sBtReaderThread = null;
    private static volatile boolean sL2capConnecting = false;
    private static volatile String sLastBtError = "";
    private static volatile byte[] sLastAppleBlePayload = null;
    private static volatile int sLastBleRssi = -100;
    private static volatile String sLastBleMac = "";
    private static volatile String sPairState = "idle";
    private static volatile boolean sLocalAudioPlaying = false;
    private static volatile int sAudioStartSeq = 0;
    private static volatile int sAclConnectSeq = 0;
    private static volatile boolean sBleScanning = false;
    private static volatile boolean sBtReceiverRegistered = false;
    private static final ConcurrentLinkedQueue<byte[]> sBtRxQueue = new ConcurrentLinkedQueue<>();

    private static final ScanCallback sBleScanCallback = new ScanCallback() {
        @Override
        public void onScanResult(int callbackType, ScanResult result) {
            if (result == null) return;
            ScanRecord record = result.getScanRecord();
            if (record == null) return;
            byte[] appleData = record.getManufacturerSpecificData(0x004C);
            if (appleData != null && appleData.length >= 27 && (appleData[0] & 0xFF) == 0x07 && (appleData[1] & 0xFF) == 0x19) {
                sLastAppleBlePayload = Arrays.copyOf(appleData, 27);
                sLastBleRssi = result.getRssi();
                if (result.getDevice() != null && result.getDevice().getAddress() != null) {
                    sLastBleMac = result.getDevice().getAddress();
                }
                nativeSignal();
            }
        }
    };

    private static final BroadcastReceiver sBtReceiver = new BroadcastReceiver() {
        @Override
        public void onReceive(Context context, Intent intent) {
            if (intent == null || intent.getAction() == null) return;
            String action = intent.getAction();
            BluetoothDevice dev = intent.getParcelableExtra(BluetoothDevice.EXTRA_DEVICE);
            if (dev == null) return;

            try {
                if (BluetoothDevice.ACTION_FOUND.equals(action)) {
                    String name = dev.getName() != null ? dev.getName() : "";
                    short rssi = intent.getShortExtra(BluetoothDevice.EXTRA_RSSI, (short) -100);
                    BluetoothClass btClass = dev.getBluetoothClass();
                    int devClass = btClass != null ? btClass.getDeviceClass() : 0;
                    boolean isAudioHeadphone = (devClass == BluetoothClass.Device.AUDIO_VIDEO_WEARABLE_HEADSET
                        || devClass == BluetoothClass.Device.AUDIO_VIDEO_HEADPHONES
                        || devClass == BluetoothClass.Device.AUDIO_VIDEO_HANDSFREE);
                    boolean looksLikeAirPods = name.toLowerCase().contains("airpods")
                        || (isAudioHeadphone && rssi >= -68);

                    Log.i(TAG, "ACTION_FOUND: name=" + name + " addr=" + dev.getAddress() + " rssi=" + rssi + " class=" + devClass);
                    if ("searching".equals(sPairState) && looksLikeAirPods) {
                        sPairState = "bonding:" + (name.isEmpty() ? dev.getAddress() : name);
                        BluetoothManager bm = (BluetoothManager) context.getSystemService(Context.BLUETOOTH_SERVICE);
                        BluetoothAdapter adapter = bm != null ? bm.getAdapter() : null;
                        if (adapter != null && adapter.isDiscovering()) {
                            adapter.cancelDiscovery();
                        }
                        if (dev.getBondState() == BluetoothDevice.BOND_NONE) {
                            dev.createBond();
                        } else if (dev.getBondState() == BluetoothDevice.BOND_BONDED) {
                            sPairState = "bonded:" + dev.getAddress();
                            connectAudioProfiles(context, dev);
                        }
                        nativeSignal();
                    }
                } else if (BluetoothDevice.ACTION_BOND_STATE_CHANGED.equals(action)) {
                    int state = intent.getIntExtra(BluetoothDevice.EXTRA_BOND_STATE, BluetoothDevice.BOND_NONE);
                    Log.i(TAG, "ACTION_BOND_STATE_CHANGED: addr=" + dev.getAddress() + " state=" + state);
                    if (state == BluetoothDevice.BOND_BONDING) {
                        sPairState = "bonding:" + dev.getAddress();
                    } else if (state == BluetoothDevice.BOND_BONDED) {
                        sPairState = "bonded:" + dev.getAddress();
                        dev.fetchUuidsWithSdp();
                        connectAudioProfiles(context, dev);
                    } else if (state == BluetoothDevice.BOND_NONE && sPairState.startsWith("bonding")) {
                        sPairState = "failed";
                    }
                    nativeSignal();
                } else if (BluetoothDevice.ACTION_ACL_CONNECTED.equals(action)) {
                    sAclConnectSeq++;
                    nativeSignal();
                } else if (BluetoothDevice.ACTION_ACL_DISCONNECTED.equals(action)) {
                    Log.i(TAG, "ACTION_ACL_DISCONNECTED: addr=" + dev.getAddress());
                    btDisconnect();
                    nativeSignal();
                } else if (BluetoothDevice.ACTION_UUID.equals(action)) {
                    nativeSignal();
                }
            } catch (Exception e) {
                Log.e(TAG, "sBtReceiver error", e);
            }
        }
    };

    private static void ensureBtReceiverRegistered() {
        if (sInstance == null || sBtReceiverRegistered) return;
        try {
            IntentFilter filter = new IntentFilter();
            filter.addAction(BluetoothDevice.ACTION_FOUND);
            filter.addAction(BluetoothDevice.ACTION_BOND_STATE_CHANGED);
            filter.addAction(BluetoothDevice.ACTION_ACL_CONNECTED);
            filter.addAction(BluetoothDevice.ACTION_ACL_DISCONNECTED);
            filter.addAction(BluetoothDevice.ACTION_UUID);
            sInstance.registerReceiver(sBtReceiver, filter, Context.RECEIVER_EXPORTED);

            AudioManager am = (AudioManager) sInstance.getSystemService(Context.AUDIO_SERVICE);
            if (am != null) {
                sLocalAudioPlaying = am.isMusicActive();
                am.registerAudioPlaybackCallback(new AudioManager.AudioPlaybackCallback() {
                    @Override
                    public void onPlaybackConfigChanged(List<AudioPlaybackConfiguration> configs) {
                        boolean playing = am.isMusicActive();
                        if (!playing && configs != null) {
                            for (AudioPlaybackConfiguration cfg : configs) {
                                AudioAttributes attr = cfg.getAudioAttributes();
                                if (attr != null) {
                                    int usage = attr.getUsage();
                                    if (usage == AudioAttributes.USAGE_MEDIA
                                        || usage == AudioAttributes.USAGE_GAME
                                        || usage == AudioAttributes.USAGE_VOICE_COMMUNICATION) {
                                        playing = true;
                                        break;
                                    }
                                }
                            }
                        }
                        if (playing && !sLocalAudioPlaying) {
                            sAudioStartSeq++;
                            Log.i(TAG, "AudioPlaybackCallback: local audio playback started (seq=" + sAudioStartSeq + ")");
                        }
                        sLocalAudioPlaying = playing;
                        nativeSignal();
                    }
                }, null);
            }
            sBtReceiverRegistered = true;
        } catch (Exception e) {
            Log.e(TAG, "ensureBtReceiverRegistered error", e);
        }
    }

    private static void setAudioProfilesConnected(Context context, BluetoothDevice device, boolean connect) {
        try {
            if (connect) {
                btStopBleScan();
            }
            BluetoothManager bm = (BluetoothManager) context.getSystemService(Context.BLUETOOTH_SERVICE);
            BluetoothAdapter adapter = bm != null ? bm.getAdapter() : null;
            if (adapter == null || device == null) return;
            if (connect) {
                try {
                    java.lang.reflect.Method setAct = adapter.getClass().getMethod("setActiveDevice", BluetoothDevice.class, int.class);
                    setAct.setAccessible(true);
                    setAct.invoke(adapter, device, 0); // ACTIVE_DEVICE_AUDIO
                } catch (Exception ignored) {}
            }
            String methodName = connect ? "connect" : "disconnect";
            int[] profiles = new int[]{BluetoothProfile.A2DP, BluetoothProfile.HEADSET};
            for (int prof : profiles) {
                adapter.getProfileProxy(context, new BluetoothProfile.ServiceListener() {
                    @Override
                    public void onServiceConnected(int profile, BluetoothProfile proxy) {
                        try {
                            java.lang.reflect.Method m = proxy.getClass().getDeclaredMethod(methodName, BluetoothDevice.class);
                            m.setAccessible(true);
                            m.invoke(proxy, device);
                            Log.i(TAG, "Profile " + profile + " " + methodName + "(" + device.getAddress() + ") OK");
                        } catch (Exception e) {
                            Log.w(TAG, "Profile " + profile + " " + methodName + " reflection: " + e.getMessage());
                        }
                        if (connect && profile == BluetoothProfile.A2DP) {
                            new android.os.Handler(android.os.Looper.getMainLooper()).postDelayed(() -> {
                                try {
                                    if (proxy.getConnectionState(device) != BluetoothProfile.STATE_CONNECTED) {
                                        java.lang.reflect.Method m2 = proxy.getClass().getDeclaredMethod("connect", BluetoothDevice.class);
                                        m2.setAccessible(true);
                                        m2.invoke(proxy, device);
                                    }
                                    java.lang.reflect.Method setAct = adapter.getClass().getMethod("setActiveDevice", BluetoothDevice.class, int.class);
                                    setAct.setAccessible(true);
                                    setAct.invoke(adapter, device, 0);
                                } catch (Exception ignored) {}
                                adapter.closeProfileProxy(profile, proxy);
                                nativeSignal();
                            }, 450);
                        } else {
                            adapter.closeProfileProxy(profile, proxy);
                            nativeSignal();
                        }
                    }
                    @Override
                    public void onServiceDisconnected(int profile) {}
                }, prof);
            }
        } catch (Exception e) {
            Log.e(TAG, "setAudioProfilesConnected error", e);
        }
    }

    private static void connectAudioProfiles(Context context, BluetoothDevice device) {
        setAudioProfilesConnected(context, device, true);
    }

    public static void btSetAudioConnected(String mac, boolean connect) {
        if (sInstance == null || mac == null || mac.isEmpty() || !hasBluetoothPermissions()) return;
        sInstance.runOnUiThread(() -> {
            try {
                BluetoothManager bm = (BluetoothManager) sInstance.getSystemService(Context.BLUETOOTH_SERVICE);
                BluetoothAdapter adapter = bm != null ? bm.getAdapter() : null;
                if (adapter == null || !adapter.isEnabled()) return;
                BluetoothDevice device = adapter.getRemoteDevice(mac);
                setAudioProfilesConnected(sInstance, device, connect);
            } catch (Exception e) {
                Log.e(TAG, "btSetAudioConnected error", e);
            }
        });
    }

    public static boolean hasBluetoothPermissions() {
        if (sInstance == null) return false;
        return sInstance.checkSelfPermission("android.permission.BLUETOOTH_CONNECT") == PackageManager.PERMISSION_GRANTED
            && sInstance.checkSelfPermission("android.permission.BLUETOOTH_SCAN") == PackageManager.PERMISSION_GRANTED;
    }

    public static void btRequestPermissions() {
        if (sInstance == null) return;
        sInstance.runOnUiThread(() -> {
            try {
                if (!hasBluetoothPermissions()
                    || sInstance.checkSelfPermission("android.permission.ACCESS_FINE_LOCATION") != PackageManager.PERMISSION_GRANTED) {
                    sInstance.requestPermissions(new String[]{
                        "android.permission.BLUETOOTH_CONNECT",
                        "android.permission.BLUETOOTH_SCAN",
                        "android.permission.ACCESS_FINE_LOCATION",
                        "android.permission.ACCESS_COARSE_LOCATION"
                    }, 1001);
                }
                BluetoothManager bm = (BluetoothManager) sInstance.getSystemService(Context.BLUETOOTH_SERVICE);
                BluetoothAdapter adapter = bm != null ? bm.getAdapter() : null;
                if (adapter != null && !adapter.isEnabled() && hasBluetoothPermissions()) {
                    Intent enableIntent = new Intent(BluetoothAdapter.ACTION_REQUEST_ENABLE);
                    sInstance.startActivity(enableIntent);
                }
            } catch (Exception e) {
                Log.e(TAG, "btRequestPermissions error", e);
            }
        });
    }

    public static void btStartPairing() {
        if (sInstance == null) return;
        if (!hasBluetoothPermissions()) {
            btRequestPermissions();
            return;
        }
        ensureBtReceiverRegistered();
        sInstance.runOnUiThread(() -> {
            try {
                BluetoothManager bm = (BluetoothManager) sInstance.getSystemService(Context.BLUETOOTH_SERVICE);
                BluetoothAdapter adapter = bm != null ? bm.getAdapter() : null;
                if (adapter == null || !adapter.isEnabled()) {
                    sPairState = "bt_off";
                    nativeSignal();
                    return;
                }
                // Check if already bonded
                ParcelUuid aacpUuid = ParcelUuid.fromString(AACP_UUID_STR);
                Set<BluetoothDevice> bonded = adapter.getBondedDevices();
                if (bonded != null) {
                    for (BluetoothDevice dev : bonded) {
                        String dName = dev.getName() != null ? dev.getName() : "";
                        boolean hasAacp = false;
                        ParcelUuid[] uuids = dev.getUuids();
                        if (uuids != null) {
                            for (ParcelUuid u : uuids) {
                                if (aacpUuid.equals(u)) { hasAacp = true; break; }
                            }
                        }
                        if (hasAacp || dName.toLowerCase().contains("airpods")) {
                            sPairState = "bonded:" + dev.getAddress();
                            connectAudioProfiles(sInstance, dev);
                            nativeSignal();
                            return;
                        }
                    }
                }
                if (adapter.isDiscovering()) {
                    adapter.cancelDiscovery();
                }
                sPairState = "searching";
                adapter.startDiscovery();
                nativeSignal();
            } catch (Exception e) {
                Log.e(TAG, "btStartPairing error", e);
                sPairState = "error:" + e.getMessage();
                nativeSignal();
            }
        });
    }

    public static String btGetStatus() {
        int sdk = Build.VERSION.SDK_INT;
        String release = Build.VERSION.RELEASE != null ? Build.VERSION.RELEASE : "";
        String buildId = Build.ID != null ? Build.ID : "";
        boolean perm = hasBluetoothPermissions();
        boolean btOn = false;
        boolean aclConnected = false;
        String bondedMac = "";
        String bondedName = "";
        String localMac = "";

        if (sInstance != null) {
            ensureBtReceiverRegistered();
            try {
                AudioManager am = (AudioManager) sInstance.getSystemService(Context.AUDIO_SERVICE);
                if (am != null) {
                    boolean active = am.isMusicActive();
                    if (active && !sLocalAudioPlaying) {
                        sAudioStartSeq++;
                    }
                    sLocalAudioPlaying = active || sLocalAudioPlaying;
                }
            } catch (Exception ignored) {}
            try {
                String secMac = android.provider.Settings.Secure.getString(sInstance.getContentResolver(), "bluetooth_address");
                if (secMac != null && !secMac.isEmpty() && !"02:00:00:00:00:00".equals(secMac)) {
                    localMac = secMac.toUpperCase();
                }
            } catch (Exception ignored) {}
            try {
                BluetoothManager bm = (BluetoothManager) sInstance.getSystemService(Context.BLUETOOTH_SERVICE);
                BluetoothAdapter adapter = bm != null ? bm.getAdapter() : null;
                btOn = adapter != null && adapter.isEnabled();
                if (btOn && perm) {
                    ParcelUuid aacpUuid = ParcelUuid.fromString(AACP_UUID_STR);
                    Set<BluetoothDevice> bonded = adapter.getBondedDevices();
                    if (bonded != null) {
                        for (BluetoothDevice dev : bonded) {
                            String dName = dev.getName() != null ? dev.getName() : "";
                            ParcelUuid[] uuids = dev.getUuids();
                            boolean hasAacp = false;
                            if (uuids != null) {
                                for (ParcelUuid u : uuids) {
                                    if (aacpUuid.equals(u)) {
                                        hasAacp = true;
                                        break;
                                    }
                                }
                            }
                            if (hasAacp || dName.toLowerCase().contains("airpods")) {
                                bondedMac = dev.getAddress();
                                bondedName = dName;
                                try {
                                    java.lang.reflect.Method isConn = dev.getClass().getMethod("isConnected");
                                    Object r = isConn.invoke(dev);
                                    if (r instanceof Boolean) {
                                        aclConnected = (Boolean) r;
                                    }
                                } catch (Exception ignored) {}
                                break;
                            }
                            if (bondedMac.isEmpty()) {
                                bondedMac = dev.getAddress();
                                bondedName = dName;
                            }
                        }
                    }
                }
            } catch (Exception e) {
                Log.e(TAG, "btGetStatus error", e);
            }
        }
        return "sdk=" + sdk
            + "|release=" + release
            + "|build=" + buildId
            + "|perm=" + (perm ? "1" : "0")
            + "|btOn=" + (btOn ? "1" : "0")
            + "|localMac=" + localMac
            + "|mac=" + bondedMac
            + "|name=" + bondedName.replace("|", " ")
            + "|bleMac=" + sLastBleMac
            + "|rssi=" + sLastBleRssi
            + "|audio=" + (sLocalAudioPlaying ? "1" : "0")
            + "|audioSeq=" + sAudioStartSeq
            + "|acl=" + (aclConnected ? "1" : "0")
            + "|aclSeq=" + sAclConnectSeq
            + "|connecting=" + (sL2capConnecting ? "1" : "0")
            + "|pair=" + sPairState.replace("|", " ")
            + "|err=" + sLastBtError.replace("|", " ");
    }

    public static void btStopBleScan() {
        if (sInstance == null || !sBleScanning) return;
        try {
            BluetoothManager bm = (BluetoothManager) sInstance.getSystemService(Context.BLUETOOTH_SERVICE);
            BluetoothAdapter adapter = bm != null ? bm.getAdapter() : null;
            if (adapter != null && adapter.isEnabled()) {
                BluetoothLeScanner scanner = adapter.getBluetoothLeScanner();
                if (scanner != null) {
                    scanner.stopScan(sBleScanCallback);
                }
            }
        } catch (Exception ignored) {}
        sBleScanning = false;
    }

    public static byte[] btScanBle() {
        if (sInstance == null || !hasBluetoothPermissions() || btIsConnected() || sL2capConnecting) return sLastAppleBlePayload;
        try {
            BluetoothManager bm = (BluetoothManager) sInstance.getSystemService(Context.BLUETOOTH_SERVICE);
            BluetoothAdapter adapter = bm != null ? bm.getAdapter() : null;
            if (adapter != null && adapter.isEnabled() && !sBleScanning) {
                BluetoothLeScanner scanner = adapter.getBluetoothLeScanner();
                if (scanner != null) {
                    ScanSettings settings = new ScanSettings.Builder()
                        .setScanMode(ScanSettings.SCAN_MODE_BALANCED)
                        .build();
                    scanner.startScan(null, settings, sBleScanCallback);
                    sBleScanning = true;
                }
            }
        } catch (Exception e) {
            Log.e(TAG, "btScanBle error", e);
        }
        return sLastAppleBlePayload;
    }

    public static boolean btConnectL2capSocket(Object sockObj) {
        if (btIsConnected() || sL2capConnecting) {
            return true;
        }
        btStopBleScan();
        btDisconnect();
        sLastBtError = "";
        if (!(sockObj instanceof BluetoothSocket)) {
            sLastBtError = "Invalid BluetoothSocket instance";
            return false;
        }
        final BluetoothSocket socket = (BluetoothSocket) sockObj;
        sL2capConnecting = true;
        sBtReaderThread = new Thread(() -> {
            try {
                socket.connect();
                sBtSocket = socket;
                sL2capConnecting = false;
                sBtRxQueue.clear();
                nativeSignal();

                // Send initial AACP handshake burst on background thread so UI never blocks
                OutputStream out = socket.getOutputStream();
                out.write(new byte[]{0,0,4,0,1,0,2,0,0,0,0,0,0,0,0,0}); // 0x0001 Handshake
                out.flush();
                Thread.sleep(60);
                out.write(new byte[]{4,0,4,0,0x4d,0,(byte)0xff,0,0,0,0,0,0,0}); // 0x004D Capabilities
                out.write(new byte[]{4,0,4,0,0x0f,0,(byte)0xff,(byte)0xff,(byte)0xfe,(byte)0xff}); // 0x000F Notifications
                out.write(new byte[]{4,0,4,0,0x29,0,0,(byte)0xff,(byte)0xff,(byte)0xff,(byte)0xff,(byte)0xff,(byte)0xff,(byte)0xff}); // 0x0029 Ext Caps
                out.write(new byte[]{4,0,4,0,0x30,0,0x05,0}); // 0x0030 Request Proximity Keys (IRK + ENC_KEY)
                out.flush();

                byte[] buf = new byte[4096];
                InputStream in = socket.getInputStream();
                while (sBtSocket == socket && socket.isConnected()) {
                    int n = in.read(buf);
                    if (n <= 0) break;
                    sBtRxQueue.add(Arrays.copyOf(buf, n));
                    nativeSignal();
                }
            } catch (Exception e) {
                Log.e(TAG, "btConnectL2capSocket async error", e);
                sLastBtError = e.getClass().getSimpleName() + ": " + (e.getMessage() != null ? e.getMessage() : "connect failed");
            } finally {
                sL2capConnecting = false;
                if (sBtSocket == socket) {
                    sBtSocket = null;
                }
                try {
                    socket.close();
                } catch (Exception ignored) {}
                nativeSignal();
            }
        }, "MyPHP-AACP-Reader");
        sBtReaderThread.setDaemon(true);
        sBtReaderThread.start();
        return true;
    }

    public static void btDisconnect() {
        BluetoothSocket sock = sBtSocket;
        sBtSocket = null;
        if (sock != null) {
            try {
                sock.close();
            } catch (Exception ignored) {}
        }
        sBtRxQueue.clear();
    }

    public static boolean btIsConnected() {
        BluetoothSocket sock = sBtSocket;
        return sock != null && sock.isConnected();
    }

    public static boolean btSend(byte[] data) {
        BluetoothSocket sock = sBtSocket;
        if (sock == null || !sock.isConnected() || data == null) return false;
        try {
            OutputStream out = sock.getOutputStream();
            out.write(data);
            out.flush();
            return true;
        } catch (Exception e) {
            sLastBtError = "L2CAP send failed: " + e.getMessage();
            btDisconnect();
            nativeSignal();
            return false;
        }
    }

    public static byte[] btPoll() {
        return sBtRxQueue.poll();
    }

    public static String btGetLastError() {
        return sLastBtError != null ? sLastBtError : "";
    }

    // Only the native decoder runs on the shared pool. Completion wakes the
    // main Looper; no PHP or view callbacks run on a pool thread.
    private static void submitDecode(long job) {
        java.util.concurrent.ForkJoinPool.commonPool().execute(() -> nativeDecode(job));
    }

    private static native void nativeDecode(long job);
    private static native void nativeInit(String filesDir, String cacheDir, String codeDir, float density);
    private static native void nativeSurfaceCreated(Surface surface);
    private static native void nativeSurfaceChanged(Surface surface, int width, int height);
    private static native void nativeSurfaceDestroyed();
    private static native void nativeFrame(long frameTimeNanos);
    private static native void nativeTouchEvent(int action, float x, float y, long time);
    private static native void nativeMagnify(int phase, float x, float y, float factor, long time);
    private static native void nativeImeCommit(String text);
    private static native void nativeImeCompose(String text);
    private static native void nativeImeDelete();
    private static native void nativeKeyEvent(int keyCode, int action, int metaState);
    private static native void nativePause();
    private static native void nativeStop();
    private static native void nativeResume();
    private static native void nativeConfigurationChanged(boolean isDark, int insetTop, int insetBottom, int insetLeft, int insetRight, int keyboard, float fontScale, boolean reduceMotion);
    private static native void nativeDialogResult(int callbackId, int buttonIndex);
    private static native void nativeFilesResult(int callbackId, String paths);
    private static native void nativeBack();
    private static native void nativeModal(int token, int action, Surface surface, int width, int height,
        int top, int bottom, int left, int right, int ime);
    private static native void nativeOnWebMessage(int pageId, String message);
    static native void nativeSignal();
    private static native void nativeAccessOn();
    private static native void nativeAccessAction(long node, int action, int index);

    /** A screen reader is on: PHP describes its frames from now on (MyphpAccess). */
    static void accessOn() { nativeAccessOn(); }

    /** An action of TalkBack on the element of node $node, an AccessNode action, for PHP. */
    static void accessAction(long node, int action, int index) { nativeAccessAction(node, action, index); }

    /** A touch, as a finger's: TalkBack's tap on a text field, which brings its keyboard. */
    static void touch(int action, float x, float y, long time) { nativeTouchEvent(action, x, y, time); }

    /** PHP's elements of a frame, as JSON (UI\AccessElements::encode), applied on the UI thread. */
    public static void setAccessTree(byte[] json) {
        if (sInstance == null) { return; }
        SurfaceView view = sInstance.inputSurface();
        sInstance.runOnUiThread(() -> {
            if (sInstance != null && sInstance.inputSurface() == view) {
                ((MyphpAccess) view.getAccessibilityNodeProvider()).apply(json);
            }
        });
    }
}
