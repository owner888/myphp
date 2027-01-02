<?php

declare(strict_types=1);

namespace MyPHP\Native;

use FFI;

final class iOS
{
    private static ?FFI $ffi = null;

    /**
     * Main-loop snapshot only: no location purpose strings, no background
     * location mode and no current grant. Does not request authorization.
     * This is not a website permission decision.
     */
    public static function locationUndeclaredAndUngranted(): bool
    {
        return self::ffi()->myphp_ios_location_undeclared_and_ungranted() === 1;
    }

    /** Isolated HTTPS capability of this launcher and OS. Null means no URL loads. */
    public static function isolatedURLMode(): ?string
    {
        return match (self::ffi()->myphp_ios_isolated_url_mode()) {
            3 => 'system-location',
            2 => 'standard',
            1 => 'scriptless',
            default => null,
        };
    }

    /** Present a system activity sheet. True means presented, not shared. */
    public static function share(string $item): bool
    {
        return $item !== '' && !str_contains($item, "\0") && self::ffi()->myphp_ios_share($item) === 1;
    }

    /** Install after startup preparation. Connect receives a transient id, UIKit session identifier and untrusted request ticket and builds one Window synchronously. */
    public static function windows(\Closure $connect, \Closure $resign, \Closure $openURL): void
    {
        \MyPHP\Platform\iOS\Backend::windows($connect, $resign, $openURL);
    }

    /** Request a new UIKit session. A request is not a connection. */
    public static function openWindow(string $ticket = ''): bool
    {
        if ($ticket !== '' && !preg_match('/\A[a-f0-9]{32}\z/', $ticket)) {
            throw new \InvalidArgumentException('Use a random 16-byte lowercase hex window ticket');
        }
        return self::ffi()->myphp_ios_open_scene($ticket) === 1;
    }

    public static function ffi(): FFI
    {
        return self::$ffi ??= FFI::cdef('
            typedef struct {
                int type;
                float x;
                float y;
                float factor;
                double timestamp;
            } MyphpTouchEvent;

            typedef struct {
                int type;
                int from, to;
                char *text;
            } MyphpInputEvent;

            typedef struct {
                int64_t id;
                float x, y, w, h, radius, alpha;
                int32_t kind, dark;
            } MyphpMaterialPlace;

            typedef struct {
                int64_t id;
                int action;
                int index;
            } MyphpAccessAction;

            int myphp_ios_get_screen_width(void);
            int myphp_ios_get_screen_height(void);
            float myphp_ios_get_screen_scale(void);
            int myphp_ios_location_undeclared_and_ungranted(void);
            int myphp_ios_get_device_idiom(void);
            void myphp_ios_get_safe_insets(float *top, float *bottom, float *left, float *right);
            void myphp_ios_attach_page(int page_id, int token);
            int myphp_ios_next_scene(int after);
            int myphp_ios_current_scene(void);
            int myphp_ios_select_scene(int token);
            int myphp_ios_scene_active(void);
            const char *myphp_ios_scene_session(void);
            int myphp_ios_scene_resigned(void);
            int myphp_ios_multiple_scenes(void);
            int myphp_ios_open_scene(const char *ticket);
            const char *myphp_ios_scene_request(void);
            int myphp_ios_move_page(int page_id, int from, int to);
            void* myphp_ios_get_view(void);
            void myphp_ios_request_render(void);
            int myphp_ios_take_needs_render(void);
            typedef struct myphp_lookup myphp_lookup;
            myphp_lookup *myphp_lookup_start(const char *host);
            int myphp_lookup_done(myphp_lookup *job);
            const char *myphp_lookup_error(myphp_lookup *job);
            void myphp_lookup_free(myphp_lookup *job);
int myphp_ios_poll_memory_warning(void);
            int myphp_ios_poll_touch_event(MyphpTouchEvent *ev);
            void myphp_ios_toolbar_buttons(const double *rects, int count);
            int myphp_ios_poll_input_event(MyphpInputEvent *ev);
            int myphp_ios_poll_open_url(char *out, int max_len);
            void myphp_ios_haptic_feedback(int style);
            void myphp_ios_show_message(const char *title, const char *message, const char **buttons, int button_count, const unsigned char *destructive, int cancel, int preferred, int callback_id);
            int myphp_ios_get_dialog_result(int callback_id);
            int myphp_ios_present_dialog(const char *json, double x, double y, double w, double h);
            void myphp_ios_move_dialog(double x, double y, double w, double h);
            int myphp_ios_dialog_answer(void);
            void myphp_ios_end_dialog(int scene);
            int myphp_ios_create_sheet(const char *kind);
            int myphp_ios_sheet_compact(int horizontal);
            void myphp_ios_configure_sheet(const char *json);
            int myphp_ios_sheet_dismissed(void);
            void myphp_ios_end_sheet(int token);
            void myphp_ios_command_letters(const char *letters);
            void myphp_ios_drop_regions(const char *regions, int revision);
            int myphp_ios_prompt(int token, const char *title, const char *detail, const char *value, const char *ok, const char *cancel);
            int myphp_ios_prompt_state(int token);
            const char *myphp_ios_prompt_text(int token);
            void myphp_ios_prompt_check(int token, const char *text, const char *message, int valid);
            void myphp_ios_prompt_close(int token);
            void myphp_ios_pick_files(const char **extensions, int count, int multiple, int photos, int callback_id, int max_dimension, double quality);
            int myphp_ios_take_files_result(int callback_id, char *out, int max_len);
            float myphp_ios_get_keyboard_height(void);
            void myphp_ios_set_caret_rect(float x, float y, float w, float h);
            void myphp_ios_set_edit_commands(int mask);
            void myphp_ios_edit_menu(int how, float x, float y, float w, float h);
            int myphp_ios_is_dark(void);
            void* myphp_ios_get_over_view(void);
            void myphp_ios_log(int level, const char *message);
            void myphp_ios_place_materials(const MyphpMaterialPlace *places, int count);
            float myphp_ios_text_scale(void);
            int myphp_ios_reduce_motion(void);
            void myphp_ios_access_update(const char *json);
            int myphp_ios_poll_access_on(void);
            int myphp_ios_poll_access_action(MyphpAccessAction *out);
            int myphp_ios_share(const char *item);
            char *myphp_ios_clipboard_get_text(void);
            void myphp_ios_clipboard_set_text(const char *text);
            uint8_t *myphp_ios_clipboard_get_image(int *out_len);
            void myphp_ios_clipboard_set_image(const uint8_t *png, int len);
            void myphp_ios_free_string(char *s);
            void myphp_ios_open_url(const char *url);
            void myphp_ios_set_idle_timer_disabled(int disabled);
            void myphp_ios_set_interface_style(int style);
            int myphp_ios_symbol_exists(const char *name);
            int myphp_ios_draw_symbol(const char *name, float size, float weight, int rgb, float scale, int *out_w, int *out_h, uint8_t *out, int max_bytes);
            void myphp_ios_show_notification(const char *title, const char *body, const char *identifier);
            void myphp_ios_remove_notification(const char *identifier);
            void myphp_ios_remove_all_notifications(void);
            int myphp_ios_poll_notification_click(char *out, int max_len);
            int myphp_ios_is_network_connected(void);
            int myphp_ios_is_network_cellular(void);
            int myphp_ios_is_network_expensive(void);
            int myphp_ios_poll_network_changed(void);
            int myphp_ios_poll_theme_changed(void);
            int myphp_ios_poll_locale_changed(void);
            void myphp_ios_signal(void);
            const char* myphp_ios_media_command(const char *request);
            const char* myphp_ios_media_events(void);
            int myphp_ios_stream_fd(int id);
            int myphp_ios_watch_socket(int fd, int mask);
            int myphp_ios_is_app_active(void);
            int myphp_ios_begin_background_task(long long token, const char *name);
            void myphp_ios_end_background_task(long long token);
            double myphp_ios_background_time_remaining(void);
            int myphp_ios_register_job(const char *identifier);
            int myphp_ios_submit_job(const char *identifier, int processing, int network, int power, double earliest);
            void myphp_ios_cancel_job(const char *identifier);
            const char *myphp_ios_job_identifier(long long token, int *processing);
            void myphp_ios_finish_job(long long token, int success);
            int myphp_ios_poll_activity(void);
            void myphp_ios_finish_resign_active(int generation);
            int myphp_ios_poll_memory_warning(void);
            void myphp_ios_compile_rules(int ticket, const char *name, const char *identifier, const char *rules);
            int myphp_ios_poll_rules(int ticket, char **error);
            void myphp_ios_release_rules(int ticket);
            int myphp_ios_set_content_rules(int page_id, const int *tickets, int count);
            void myphp_ios_create_page(int page_id, int isolated);
            void myphp_ios_make_web_view_transparent(int page_id);
            void myphp_ios_create_scriptless_page(int page_id);
            void myphp_ios_enable_file_uploads(int page_id);
            int myphp_ios_popup_context(int page_id, const char *url);
            int myphp_ios_allow_popup(int page_id, int context);
            void myphp_ios_content_modes(int page_id, const char *modes);
            void myphp_ios_link_download_label(int page_id, const char *label);
            void myphp_ios_link_menu(int page_id, const char *open, const char *new_tab, const char *background, const char *copy);
            void myphp_ios_repost_prompt(int page_id, const char *message, const char *cancel, const char *send);
            int myphp_ios_thumbnail(int page_id, const char *target, int call_id);
            int myphp_ios_article(int page_id, const char *target, int call_id);
            int myphp_ios_print(int page_id, const char *target);
            void myphp_ios_save_pdf(int page_id, const char *target);
            void myphp_ios_export_download(int page_id, const char *target);
            int myphp_ios_cancel_download(int page_id, int identifier);
            int myphp_ios_control_download(int page_id, int identifier, int resume);
            int myphp_ios_defer_download(int page_id, int identifier);
            char *myphp_ios_certificate_chain(int page_id, const char *address);
            int myphp_ios_media_context(int page_id, const char *address, int *policy);
            int myphp_ios_change_media(int page_id, int context, int policy);
            void myphp_ios_stop_capture(int page_id, int kind);
            void myphp_ios_create_session_page(int page_id, int scriptless, int store_id);
            void myphp_ios_drop_web_store(int store_id);
            int myphp_ios_create_named_page(int page_id, int scriptless, const char *uuid);
            int myphp_ios_clear_named_store(int ticket, const char *uuid);
            int myphp_ios_store_cleared(int ticket);
            void myphp_ios_web_records(int page_id, int ticket, const char *remove_name);
            int myphp_ios_poll_web_records(int ticket, char **result);
            int myphp_ios_isolated_url_mode(void);
            void myphp_ios_resolve_navigation(int page_id, int ticket, int allow, const char *replacement);
            void myphp_ios_enable_history_swipes(int page_id);
            void myphp_ios_show_history_hosts(int page_id);
            void myphp_ios_allow_cross_redirects(int page_id);
            void myphp_ios_allow_form_return(int page_id);
            void myphp_ios_form_return_limit(int page_id, int limit);
            void myphp_ios_allow_cross_frames(int page_id);
            void myphp_ios_allow_download_redirects(int page_id);
            void myphp_ios_navigate(int page_id, int action);
            void myphp_ios_favicon_requests(int page_id, int enabled);
            void myphp_ios_set_page_zoom(int page_id, double factor);
            double myphp_ios_page_zoom(int page_id);
            int myphp_ios_find(int page_id, int ticket, const char *text, int match_case, int backward, int next);
            void myphp_ios_stop_find(int page_id);
            void myphp_ios_destroy_web_view(int page_id);
            void myphp_ios_set_user_scripts(int page_id, const char **scripts, const int *all_frames, int count);
            void myphp_ios_load_url(int page_id, const char *url);
            void myphp_ios_load_html(int page_id, const char *html, const char *base_url);
            void myphp_ios_eval_js(int page_id, const char *script);
            void myphp_ios_call_async(int page_id, const char *body, int call_id);
            int myphp_ios_poll_eval_result(int call_id, char **out_val, char **out_err);
            void myphp_ios_web_input(int page_id, const double *rects, int count);
            void myphp_ios_place_web_view(int page_id, float x, float y, float w, float h, int visible);
            char *myphp_ios_poll_page_event(int *out_page_id, int *out_native);
            void myphp_ios_free_web_message(char *msg);
            void myphp_ios_set_text_traits(int keyboard, int return_key, int autocapitalization, int secure, const char *content_type, int autocorrection);
            void myphp_ios_set_text_document(int on, const char *text, int from, int to, int acked);
            void myphp_ios_show_keyboard(void);
            void myphp_ios_hide_keyboard(void);
        ');
    }
}
