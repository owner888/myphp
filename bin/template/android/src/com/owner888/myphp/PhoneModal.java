package com.owner888.myphp;

import android.animation.Animator;
import android.animation.AnimatorListenerAdapter;
import android.animation.ValueAnimator;
import android.app.Dialog;
import android.content.Context;
import android.graphics.Insets;
import android.graphics.Rect;
import android.util.TypedValue;
import android.view.Gravity;
import android.view.KeyEvent;
import android.view.MotionEvent;
import android.view.Surface;
import android.view.SurfaceHolder;
import android.view.SurfaceView;
import android.view.animation.DecelerateInterpolator;
import android.view.ViewConfiguration;
import android.view.Window;
import android.view.WindowInsets;
import android.view.WindowManager;
import android.view.WindowMetrics;
import android.widget.OverScroller;

import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;
import java.util.TreeSet;

/** Framework Dialog, not a Material Components dependency. The Activity owns the single UI loop. */
final class PhoneModal extends Dialog implements SurfaceHolder.Callback {
    interface Host {
        void event(int token, int action, Surface surface, int width, int height,
                   int top, int bottom, int left, int right, int ime);
        boolean key(KeyEvent event);
        void back();
    }
    static final int BEGIN = 0, SURFACE = 1, INSETS = 2, DISMISS = 3, WITHDRAW = 4;
    final int token;
    final SurfaceView view;
    private final Context owner;
    private final Host host;
    private final boolean cover;
    private JSONObject options;
    private int[] stops = new int[0];
    private int selected;
    private boolean closed, locked, draggable, tracking, moved;
    private float visibleHeight, touchOrigin;
    private ValueAnimator settling;
    private final int[] location = new int[2];

    PhoneModal(Context owner, int token, SurfaceView view, Host host, boolean cover) {
        super(owner, theme(cover));
        this.owner = owner;
        this.host = host;
        this.token = token;
        this.view = view;
        this.cover = cover;
        requestWindowFeature(Window.FEATURE_NO_TITLE);
        Window window = getWindow();
        if (cover) {
            window.setDecorFitsSystemWindows(false);
            MyphpActivity.colorBars(window);
        }
        // The view always is a text editor: a window that resizes would open the keyboard for it. PHP asks once a field has the focus.
        window.setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE
            | WindowManager.LayoutParams.SOFT_INPUT_STATE_HIDDEN);
        view.getHolder().addCallback(this);
        view.setOnApplyWindowInsetsListener((v, insets) -> {
            if (!closed) {
                Insets bars = cover ? insets.getInsets(WindowInsets.Type.systemBars() | WindowInsets.Type.displayCutout()) : Insets.NONE;
                int ime = insets.getInsets(WindowInsets.Type.ime()).bottom;
                if (ime > 0 && !cover) {
                    // A floating window may already have moved clear of the IME.
                    Rect bounds = owner.getSystemService(WindowManager.class).getCurrentWindowMetrics().getBounds();
                    v.getLocationOnScreen(location);
                    ime = Math.max(0, Math.min(v.getHeight(), location[1] + v.getHeight() - (bounds.bottom - ime)));
                }
                // Moved clear, the window has nothing covered though the keyboard is up: the width tells PHP that it is.
                int up = insets.isVisible(WindowInsets.Type.ime()) ? 1 : 0;
                host.event(token, INSETS, null, up, 0, bars.top, bars.bottom, bars.left, bars.right, ime);
            }
            return insets;
        });
        setContentView(view);
        setOnDismissListener(dialog -> finish(DISMISS));
    }

    private static int theme(boolean cover) {
        if (MyphpActivity.dark()) return cover ? android.R.style.Theme_DeviceDefault_NoActionBar : android.R.style.Theme_DeviceDefault_Dialog;
        return cover ? android.R.style.Theme_DeviceDefault_Light_NoActionBar : android.R.style.Theme_DeviceDefault_Light_Dialog;
    }

    /** The system draws the dialog's frame, its corners and shadow with it; the surface in it is square. */
    float cornerRadius() {
        TypedValue radius = new TypedValue();
        return !cover && getContext().getTheme().resolveAttribute(android.R.attr.dialogCornerRadius, radius, true)
            ? radius.getDimension(owner.getResources().getDisplayMetrics()) : 0;
    }

    void configure(JSONObject spec) throws JSONException {
        boolean first = options == null;
        options = spec;
        locked = spec.optBoolean("locked");
        setCanceledOnTouchOutside(!cover && !locked);
        setCancelable(!locked);
        place();
        if (first) {
            host.event(token, BEGIN, null, 0, 0, 0, 0, 0, 0, 0);
            show();
            view.requestFocus();
        }
    }

    void resize() {
        try {
            place();
        } catch (JSONException error) {
            android.util.Log.e("MyPHP", "Cannot resize modal content", error);
            dismiss();
        }
    }

    void place() throws JSONException {
        if (closed || options == null) return;
        stopMotion();
        Window window = getWindow();
        if (cover) {
            window.setLayout(WindowManager.LayoutParams.MATCH_PARENT, WindowManager.LayoutParams.MATCH_PARENT);
            return;
        }
        WindowMetrics metrics = owner.getSystemService(WindowManager.class).getCurrentWindowMetrics();
        Insets bars = metrics.getWindowInsets().getInsets(WindowInsets.Type.systemBars() | WindowInsets.Type.displayCutout());
        Rect bounds = metrics.getBounds();
        int width = Math.max(1, bounds.width() - bars.left - bars.right);
        int height = Math.max(1, bounds.height() - bars.top - bars.bottom);
        float density = owner.getResources().getDisplayMetrics().density;
        boolean regular = bounds.width() >= 600 * density && bounds.height() >= 500 * density;
        WindowManager.LayoutParams p = window.getAttributes();
        p.x = p.y = 0;
        if (regular && "popover".equals(options.getString("kind"))) {
            draggable = false;
            JSONArray a = options.getJSONArray("anchor"), size = options.getJSONArray("size");
            // A floating system dialog may inset its content inside the requested window.
            android.view.View decor = window.getDecorView();
            p.width = Math.min(width, (int)Math.ceil(size.getDouble(0) * density)
                + decor.getPaddingLeft() + decor.getPaddingRight());
            p.height = Math.min(height, (int)Math.ceil(size.getDouble(1) * density)
                + decor.getPaddingTop() + decor.getPaddingBottom());
            int x = (int)Math.round(a.getDouble(0) * density) - bars.left;
            int y = (int)Math.round(a.getDouble(1) * density) - bars.top;
            int w = (int)Math.round(a.getDouble(2) * density);
            int h = (int)Math.round(a.getDouble(3) * density);
            String edge = options.optString("edge");
            boolean horizontal = edge.equals("leading") || edge.equals("trailing");
            boolean right = edge.equals("leading") != options.optBoolean("rtl");
            boolean above = edge.equals("bottom");
            p.gravity = Gravity.TOP | Gravity.LEFT;
            p.x = horizontal ? beside(x, w, p.width, width, !right) : x + (w - p.width) / 2;
            p.y = horizontal ? y + (h - p.height) / 2 : beside(y, h, p.height, height, above);
            p.x = Math.max(0, Math.min(width - p.width, p.x));
            p.y = Math.max(0, Math.min(height - p.height, p.y));
        } else {
            JSONArray levels = options.optJSONArray("detents");
            TreeSet<Integer> heights = new TreeSet<>();
            for (int i = 0; levels != null && i < levels.length(); ++i) {
                JSONArray pair = levels.getJSONArray(i);
                String kind = pair.getString(0);
                if (kind.equals("medium") && bounds.height() < 500 * density) continue;
                double scale = kind.equals("height") ? density : height;
                heights.add((int)Math.max(1, Math.min(height, Math.round(pair.getDouble(1) * scale))));
            }
            if (heights.isEmpty()) heights.add(height);
            boolean wasLargest = stops.length > 1 && selected == stops.length - 1;
            stops = new int[heights.size()];
            int i = 0;
            for (int stop : heights) stops[i++] = stop;
            selected = wasLargest ? stops.length - 1 : Math.min(selected, stops.length - 1);
            boolean page = regular && levels != null && levels.length() == 0;
            draggable = !page;
            p.gravity = page ? Gravity.CENTER : Gravity.BOTTOM | Gravity.CENTER_HORIZONTAL;
            p.width = regular ? Math.min(width, Math.round(700 * density)) : width;
            p.height = stops[selected];
            visibleHeight = p.height;
        }
        window.setAttributes(p);
    }

    private static int beside(int start, int span, int size, int limit, boolean before) {
        int after = limit - start - span;
        if (before ? start < size && after > start : after < size && start > after) before = !before;
        return before ? start - size : start + span;
    }

    @Override public void onBackPressed() {
        if (!closed) host.back(); // Dialog's system Back callback, including API 33+.
    }

    @Override public boolean dispatchKeyEvent(KeyEvent event) {
        return !closed && (host.key(event) || super.dispatchKeyEvent(event));
    }

    boolean draggable() { return draggable; }

    // The surface moves under a stationary finger. Keep DOWN in content coordinates and
    // measure subsequent displacement on screen, independent of window layout latency.
    float touchY(MotionEvent event) {
        if (event.getActionMasked() == MotionEvent.ACTION_DOWN) {
            touchOrigin = event.getRawY() - event.getY();
        }
        return event.getRawY() - touchOrigin;
    }

    /** PHP routes a single finger after hit testing its own controls and scrollers.
     * MOVE returns the signed pixels consumed by the sheet, not the list. */
    float drag(int action, float value) {
        if (closed || !draggable || !isShowing()) return 0;
        if (action == MotionEvent.ACTION_DOWN) {
            interrupt();
            tracking = true;
            moved = false;
            return 1;
        }
        if (!tracking) return 0;
        if (action == MotionEvent.ACTION_MOVE) {
            float next = Math.max(locked ? stops[0] : 0,
                Math.min(stops[stops.length - 1], visibleHeight - value));
            float used = visibleHeight - next;
            if (used != 0) {
                moved = true;
                displayHeight(next);
            }
            return used;
        }
        tracking = false;
        int target = selected;
        if (action == MotionEvent.ACTION_UP && moved) target = destination(value);
        if (target >= 0) selected = target;
        settle(target < 0 ? 0 : stops[selected]);
        return 0;
    }

    private int destination(float velocity) {
        float projected = visibleHeight;
        ViewConfiguration config = ViewConfiguration.get(owner);
        if (Math.abs(velocity) >= config.getScaledMinimumFlingVelocity()) {
            int limit = config.getScaledMaximumFlingVelocity();
            int speed = Math.round(Math.max(-limit, Math.min(velocity, limit)));
            OverScroller fling = new OverScroller(owner);
            fling.fling(0, Math.round(visibleHeight), 0, -speed, 0, 0, 0, stops[stops.length - 1]);
            projected = fling.getFinalY();
        }
        // A fling from a higher stop may collapse to the first, but never skip it to dismiss.
        if (!locked && visibleHeight < stops[0] && projected < stops[0] / 2f) return -1;
        int nearest = selected;
        for (int i = 0; i < stops.length; ++i) {
            if (Math.abs(stops[i] - projected) < Math.abs(stops[nearest] - projected)) nearest = i;
        }
        return nearest;
    }

    private void displayHeight(float height) {
        visibleHeight = height;
        Window window = getWindow();
        WindowManager.LayoutParams p = window.getAttributes();
        // Below the lowest stop slide the whole dialog out, never squeeze content to zero.
        int pixels = Math.max(stops[0], Math.round(height));
        if (pixels != p.height) window.setLayout(p.width, pixels);
        window.getDecorView().setTranslationY(Math.max(0, stops[0] - height));
    }

    private void settle(int height) {
        if (visibleHeight == height || !ValueAnimator.areAnimatorsEnabled()) {
            displayHeight(height);
            if (height == 0) cancel();
            return;
        }
        ValueAnimator animation = ValueAnimator.ofFloat(visibleHeight, height);
        settling = animation;
        animation.setDuration(owner.getResources().getInteger(android.R.integer.config_shortAnimTime));
        animation.setInterpolator(new DecelerateInterpolator());
        animation.addUpdateListener(a -> displayHeight((float) a.getAnimatedValue()));
        animation.addListener(new AnimatorListenerAdapter() {
            @Override public void onAnimationEnd(Animator a) {
                if (settling != a) return; // cancel() also calls onAnimationEnd.
                settling = null;
                if (height == 0) cancel();
            }
        });
        animation.start();
    }

    private void interrupt() {
        ValueAnimator old = settling;
        settling = null;
        if (old != null) old.cancel();
    }

    private void stopMotion() {
        interrupt();
        tracking = false;
        if (draggable) getWindow().getDecorView().setTranslationY(0);
    }

    @Override protected void onStop() {
        stopMotion();
        super.onStop();
    }

    private void finish(int action) {
        if (closed) return;
        closed = true;
        stopMotion();
        view.getHolder().removeCallback(this);
        host.event(token, action, null, 0, 0, 0, 0, 0, 0, 0);
    }

    void withdraw() {
        finish(WITHDRAW);
        dismiss();
    }

    @Override public void surfaceCreated(SurfaceHolder holder) {}
    @Override public void surfaceChanged(SurfaceHolder holder, int format, int width, int height) {
        if (!closed) host.event(token, SURFACE, holder.getSurface(), width, height, 0, 0, 0, 0, 0);
    }
    @Override public void surfaceDestroyed(SurfaceHolder holder) {
        if (!closed) host.event(token, SURFACE, null, 0, 0, 0, 0, 0, 0, 0);
    }
}
