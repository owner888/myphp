package com.owner888.myphp;

import android.app.AlertDialog;
import android.content.Context;
import android.content.DialogInterface;
import android.util.Log;
import android.view.LayoutInflater;
import android.widget.ListView;
import android.widget.TextView;

import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

/** Activity-owned, UI thread only. No listener calls into PHP; the launcher queues the result. */
final class PhoneAlert {
    interface Result { void post(int id, int index); }

    // A dismissal without a choice is not a press of the cancel button.
    private static final int DISMISSED = -1;
    private final Result result;
    private AlertDialog current;
    private int id;
    private String payload;

    PhoneAlert(Result result) {
        this.result = result;
    }

    void show(Context context, int token, String json) {
        dismiss();
        id = token;
        payload = json;
        try {
            JSONObject spec = new JSONObject(json);
            String title = spec.getString("title");
            String message = spec.getString("message");
            JSONArray labels = spec.getJSONArray("labels");
            int cancel = spec.getInt("cancel");
            int focus = spec.getInt("focus");
            // DialogSession puts Cancel last. All other indices are the original PHP response indices.
            int choices = cancel < 0 ? labels.length() : cancel;
            AlertDialog.Builder builder = new AlertDialog.Builder(context, MyphpActivity.alertTheme());
            if (!title.isEmpty()) builder.setTitle(title);
            builder.setOnCancelListener(dialog -> finish(dialog, cancel));
            builder.setOnDismissListener(dialog -> finish(dialog, DISMISSED));
            if (cancel >= 0) {
                builder.setNegativeButton(labels.getString(cancel), (dialog, which) -> finish(dialog, cancel));
            }
            boolean list = choices > 2;
            if (list) {
                String[] items = new String[choices];
                for (int i = 0; i < choices; i++) items[i] = labels.getString(i);
                builder.setItems(items, (dialog, position) -> {
                    ListView view = ((AlertDialog) dialog).getListView();
                    finish(dialog, position - view.getHeaderViewsCount());
                });
            } else {
                if (!message.isEmpty()) builder.setMessage(message);
                if (choices > 0) builder.setPositiveButton(labels.getString(0), (dialog, which) -> finish(dialog, 0));
                if (choices > 1) builder.setNeutralButton(labels.getString(1), (dialog, which) -> finish(dialog, 1));
            }
            AlertDialog alert = current = builder.create();
            if (list && !message.isEmpty()) {
                // AlertController uses the message INSTEAD of a list. A non-selectable system row keeps both.
                ListView view = alert.getListView();
                TextView header = (TextView) LayoutInflater.from(builder.getContext())
                    .inflate(android.R.layout.simple_list_item_1, view, false);
                header.setText(message);
                view.addHeaderView(header, null, false);
            }
            alert.show();
            if (focus == cancel && cancel >= 0) {
                alert.getButton(DialogInterface.BUTTON_NEGATIVE).requestFocus();
            } else if (list) {
                ListView view = alert.getListView();
                if (view.requestFocus()) view.setSelection(focus + view.getHeaderViewsCount());
            } else {
                alert.getButton(focus == 1 ? DialogInterface.BUTTON_NEUTRAL : DialogInterface.BUTTON_POSITIVE).requestFocus();
            }
        } catch (JSONException | RuntimeException failure) {
            Log.e("MyPHP_Java", "Cannot present view dialog", failure);
            dismiss();
            result.post(token, DISMISSED);
        }
    }

    private void finish(DialogInterface source, int index) {
        if (current != source) return;
        current = null;
        payload = null;
        result.post(id, index);
    }

    void configurationChanged(Context context) {
        if (current != null && current.isShowing()) show(context, id, payload);
    }

    void dismiss(int token) {
        if (token == id) dismiss();
    }

    void dismiss() {
        AlertDialog old = current;
        current = null;
        payload = null;
        if (old != null) old.dismiss();
    }
}
