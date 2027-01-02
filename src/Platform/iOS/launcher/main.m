#import <UIKit/UIKit.h>
#import <BackgroundTasks/BackgroundTasks.h>
#import <MetalKit/MetalKit.h>
#import <UserNotifications/UserNotifications.h>
#import <Network/Network.h>
#import <Security/Security.h>
#import <CommonCrypto/CommonDigest.h>
#import "WebNavigation.h"
#import "WebContinuation.h"
#import "WebRules.h"
#import "LocationAccess.h"
#import <PhotosUI/PhotosUI.h>
#import <ImageIO/ImageIO.h>
#import <UniformTypeIdentifiers/UniformTypeIdentifiers.h>
#import <os/log.h>
#import <objc/message.h>
#include <stdatomic.h>

#include <main/php.h>
#include <sapi/embed/php_embed.h>
#include <Zend/zend.h>
#include "../../../Native/app_image.h"
#include "../../../Native/phone_embed.h"
#include "../../../Native/phone_lookup.h"

typedef struct {
    int type; // 0..3 touch down/move/up/cancel, 4..5 hover/exit, 6..8 wheel start/delta/end, 9..12 pinch begin/change/end/cancel
    float x;
    float y;
    float factor;
    double timestamp;
} MyphpTouchEvent;

typedef struct {
    int type; // 0: insert text, 1: backspace, 2: the text being composed ("" none), 3: text replacing from..to, 4: from..to selected,
              // 5: an edit menu's command (cut, copy, selectAll, select), 6: the edit menu's Paste, text what the pasteboard held, 7: Command, 8: Shift-Command, 9: copy drop
    int from, to; // 3 and 4: UTF-16 offsets in the document (myphp_ios_set_text_document)
    char *text; // strdup'ed, whole (a paste, dictation, Writing Tools' rewrite run long): PHP frees it (myphp_ios_free_string)
} MyphpInputEvent;

#define TOUCH_QUEUE_SIZE 256
#define INPUT_QUEUE_SIZE 128
#define OPEN_URL_QUEUE_SIZE 16
typedef struct {
    int64_t id;
    int action; // an AccessNode action: PRESS 0, FOCUS 1, INCREMENT 2, DECREMENT 3, SCROLL_INTO_VIEW 5, SHOW_MENU 10, CUSTOM 11, DISMISS 12
    int index;  // CUSTOM's: which of the element's custom actions
} MyphpAccessAction;

#define ACCESS_QUEUE_SIZE 64

// One host per connection, not per persistent session. A reconnect must never inherit
// queued input, outstanding drops or accessibility actions from its previous view.
@interface MyphpSceneHost : NSObject {
@public
    int token;
    NSString *request;
    BOOL active, foreground, resigned;
    MyphpTouchEvent touch_queue[TOUCH_QUEUE_SIZE];
    int touch_head;
    int touch_tail;
    MyphpInputEvent input_queue[INPUT_QUEUE_SIZE];
    int input_head;
    int input_tail;
    char open_url_queue[OPEN_URL_QUEUE_SIZE][512];
    int open_url_head;
    int open_url_tail;
    float safe_top;
    float safe_bottom;
    float safe_left;
    float safe_right;
    UIWindow *window;
    MTKView *view;
    int needs_render;
    int wants_keyboard;
    int keyboard_presenting;
    double keyboard_attempt_at;
    int input_pushed;
    float keyboard_height;
    CGRect caret_rect;
    MTKView *over_view;
    NSMutableDictionary<NSNumber *, UIVisualEffectView *> *materials;
    UIKeyboardType keyboard_type;
    UIReturnKeyType return_key;
    UITextAutocapitalizationType autocapitalization;
    BOOL secure_entry;
    UITextContentType content_type;
    UITextAutocorrectionType autocorrection;
    BOOL doc_on;
    int edit_commands;
    BOOL edit_menu_shown;
    BOOL edit_menu_at_touch;
    CGRect edit_menu_rect;
    NSData *toolbar_buttons;
    NSArray *drop_regions;
    int drop_revision;
    NSUInteger drop_sequence;
    MyphpAccessAction access_queue[ACCESS_QUEUE_SIZE];
    int access_head, access_tail;
    int access_asked;
    NSArray *access_list;
    NSMutableDictionary<NSNumber *, id> *access_elements;
    int64_t access_top, access_focus;
    NSArray<UIKeyCommand *> *commands;
    UIAlertController *viewDialog;
    int dialogAnswer;
    int sheetOwner, sheetToken;
    BOOL sheetDismissed;
    UIViewController *sheetController;
}
@end

@implementation MyphpSceneHost
- (void)dealloc {
    while (input_tail != input_head) {
        free(input_queue[input_tail].text);
        input_tail = (input_tail + 1) % INPUT_QUEUE_SIZE;
    }
}
@end

// UIKit and the embedded PHP executor share the main thread. Selection is for
// synchronous PHP -> native calls only. UIKit delegates use their own host, and
// queued work captures its original host before returning to PHP.
static NSMutableDictionary<NSNumber *, MyphpSceneHost *> *scene_hosts;
static MyphpSceneHost *selected_host;
static UIViewController *host_controller(MyphpSceneHost *host) {
    return host->sheetOwner ? host->sheetController : host->window.rootViewController;
}
static MyphpSceneHost *idle_host(void) {
    static MyphpSceneHost *idle;
    if (!idle) idle = [MyphpSceneHost new];
    return idle;
}
static MyphpSceneHost *current_host(void) {
    return selected_host ?: idle_host();
}

int myphp_ios_select_scene(int token) {
    selected_host = scene_hosts[@(token)];
    return selected_host != nil;
}

int myphp_ios_next_scene(int after) {
    int next = 0;
    for (NSNumber *key in scene_hosts) {
        int token = key.intValue;
        if (token > 0 && token > after && (!next || token < next)) next = token;
    }
    return next;
}

int myphp_ios_current_scene(void) { return selected_host ? selected_host->token : 0; }

int myphp_ios_scene_resigned(void) {
    MyphpSceneHost *host = current_host();
    BOOL resigned = host->resigned;
    host->resigned = NO;
    return resigned;
}

const char *myphp_ios_scene_session(void) {
    return current_host()->window.windowScene.session.persistentIdentifier.UTF8String;
}

int myphp_ios_scene_active(void) {
    return current_host()->active;
}

int myphp_ios_multiple_scenes(void) { return UIApplication.sharedApplication.supportsMultipleScenes; }

static NSString *scene_activity(void) {
    return [NSBundle.mainBundle.bundleIdentifier stringByAppendingString:@".new-window"];
}

const char *myphp_ios_scene_request(void) {
    return (current_host()->request ?: @"").UTF8String;
}

int myphp_ios_open_scene(const char *ticket) {
    UIApplication *app = UIApplication.sharedApplication;
    if (!app.supportsMultipleScenes || !current_host()->active) return 0;
    void (^failed)(NSError *) = ^(NSError *error) {
        os_log_error(OS_LOG_DEFAULT, "Scene activation failed (%ld)", (long)error.code);
    };
    NSUserActivity *activity = nil;
    if (ticket && *ticket) {
        activity = [[NSUserActivity alloc] initWithActivityType:scene_activity()];
        activity.eligibleForHandoff = NO;
        activity.eligibleForSearch = NO;
        activity.eligibleForPublicIndexing = NO;
        activity.userInfo = @{@"request": @(ticket)};
    }
    if (@available(iOS 17.0, *)) {
        UISceneSessionActivationRequest *request = [UISceneSessionActivationRequest request];
        request.userActivity = activity;
        [app activateSceneSessionForRequest:request errorHandler:failed];
    } else {
        [app requestSceneSessionActivation:nil userActivity:activity options:nil errorHandler:failed];
    }
    return 1;
}

static MyphpSceneHost *keyboard_host(void) {
    for (MyphpSceneHost *host in scene_hosts.allValues) {
        if (host->active && host->window.isKeyWindow && host->view.isFirstResponder) return host;
    }
    return idle_host();
}



#define MAX_DIALOG_RESULTS 32
static struct {
    int callback_id;
    int button_index;
} g_dialog_results[MAX_DIALOG_RESULTS];
static int g_dialog_result_count = 0;

// A page's messages, whole and in order, strdup'ed in a list: PHP takes the next with
// myphp_ios_poll_page_event and frees it with myphp_ios_free_web_message. Destroy retires unread events.
typedef struct MyphpWebMsg {
    int page_id;
    int native; // out-of-band: page IPC cannot forge a native event
    char *msg;
    struct MyphpWebMsg *next;
} MyphpWebMsg;
static MyphpWebMsg *g_web_msg_first = NULL, *g_web_msg_last = NULL;


static int g_network_connected = 1;
static int g_network_is_cellular = 0;
static int g_network_is_expensive = 0;
static volatile int g_network_changed = 0;
static nw_path_monitor_t g_path_monitor = NULL;
static volatile int g_theme_changed = 0;
static volatile int g_locale_changed = 0;
static volatile int g_app_paused = 0;
// Each transition advances a generation: odd is active, even is inactive. PHP consumes them in order.
static atomic_int g_activity_generation = 0;
static int g_activity_seen = 0; // main thread only
static UIBackgroundTaskIdentifier g_resign_task; // main thread only; initialized at launch
static int g_resign_generation = 0;
static volatile int g_memory_warning = 0;

static CADisplayLink *g_display_link = NULL;
static BOOL g_php_started, g_wake_pending, g_frame_pending;
static dispatch_source_t g_timer;
static NSMutableDictionary<NSNumber *, dispatch_source_t> *g_sockets;

static void phone_wake(void) {
    if (g_wake_pending) return;
    g_wake_pending = YES;
    dispatch_async(dispatch_get_main_queue(), ^{
        g_wake_pending = NO;
        phone_turn(0, -1);
    });
}

void myphp_ios_signal(void) {
    phone_wake();
}

static void phone_wake_ui(void) { // phone_wake's flag is the main thread's
    dispatch_async(dispatch_get_main_queue(), ^{ phone_wake(); });
}

static void update_host(MyphpSceneHost *host) {
    host->needs_render = 1;
    phone_wake();
}

static void request_update(void) {
    for (MyphpSceneHost *host in scene_hosts.allValues) host->needs_render = 1;
    phone_wake();
}

static void phone_schedule(int64_t delay_ns) {
    static BOOL armed;
    if (delay_ns < 0 && !armed) return;
    if (!g_timer) {
        g_timer = dispatch_source_create(DISPATCH_SOURCE_TYPE_TIMER, 0, 0, dispatch_get_main_queue());
        dispatch_source_set_event_handler(g_timer, ^{ phone_turn(0, -2); });
        dispatch_activate(g_timer);
    }
    armed = delay_ns >= 0;
    dispatch_time_t at = delay_ns < 0 ? DISPATCH_TIME_FOREVER : dispatch_time(DISPATCH_TIME_NOW, delay_ns);
    dispatch_source_set_timer(g_timer, at, DISPATCH_TIME_FOREVER, 0);
}

int myphp_ios_stream_fd(int id) {
    return phone_stream_fd(id);
}

// PHP or curl owns the socket and may close/reuse its number immediately. Each source
// watches a duplicate until its asynchronous cancellation actually finishes.
int myphp_ios_watch_socket(int fd, int mask) {
    if (!g_sockets) g_sockets = [NSMutableDictionary dictionary];
    for (int i = 0; i < 2; i++) {
        NSNumber *key = @(fd * 2 + i);
        dispatch_source_t source = g_sockets[key];
        if (mask & (1 << i)) {
            if (source) continue;
            int copy = dup(fd);
            if (copy < 0) { os_log_error(OS_LOG_DEFAULT, "Cannot watch socket"); return 0; }
            source = dispatch_source_create(i ? DISPATCH_SOURCE_TYPE_WRITE : DISPATCH_SOURCE_TYPE_READ,
                                            copy, 0, dispatch_get_main_queue());
            dispatch_source_set_event_handler(source, ^{ phone_turn(0, fd); });
            dispatch_source_set_cancel_handler(source, ^{ close(copy); });
            g_sockets[key] = source;
            dispatch_activate(source);
        } else if (source) {
            dispatch_source_cancel(source);
            [g_sockets removeObjectForKey:key];
        }
    }
    return 1;
}
static void myphp_log_line(os_log_type_t type, const char *tag, const char *line);

#define NOTIF_CLICK_QUEUE_SIZE 16
static char g_notif_click_queue[NOTIF_CLICK_QUEUE_SIZE][256];
static int g_notif_click_head = 0;
static int g_notif_click_tail = 0;

static void push_notif_click(const char *ident) {
    if (!ident) return;
    int next = (g_notif_click_head + 1) % NOTIF_CLICK_QUEUE_SIZE;
    if (next != g_notif_click_tail) {
        strncpy(g_notif_click_queue[g_notif_click_head], ident, 255);
        g_notif_click_queue[g_notif_click_head][255] = '\0';
        g_notif_click_head = next;
    }
    request_update();
}

// Window-space input clip followed by controls painted over this page.
// No JS round trip or synchronous call into PHP from UIKit hit testing.
static NSMutableDictionary<NSNumber *, NSData *> *g_web_input;
static NSMutableDictionary<NSNumber *, WKWebView *> *g_webviews = nil;
static NSMutableDictionary<NSNumber *, MyphpWebNavigation *> *g_navigation = nil;

static void push_touch_event(MyphpSceneHost *host, int type, float x, float y, double ts, float factor) {
    int next = (host->touch_head + 1) % TOUCH_QUEUE_SIZE;
    if (next != host->touch_tail) {
        host->touch_queue[host->touch_head].type = type;
        host->touch_queue[host->touch_head].x = x;
        host->touch_queue[host->touch_head].y = y;
        host->touch_queue[host->touch_head].factor = factor;
        host->touch_queue[host->touch_head].timestamp = ts;
        host->touch_head = next;
    }
    phone_wake();
}

// The input events queued since the start, which PHP counts as it takes them: it tells the document again once it has
// taken all (myphp_ios_set_text_document's acked), and one it tells before that is not of what the keyboard did.

static void push_input_event_at(MyphpSceneHost *host, int type, int from, int to, const char *text) {
    int next = (host->input_head + 1) % INPUT_QUEUE_SIZE;
    if (next != host->input_tail) {
        host->input_queue[host->input_head].type = type;
        host->input_queue[host->input_head].from = from;
        host->input_queue[host->input_head].to = to;
        host->input_queue[host->input_head].text = strdup(text ? text : "");
        host->input_head = next;
        host->input_pushed++;
    }
    phone_wake();
}

static void push_input_event(MyphpSceneHost *host, int type, const char *text) {
    push_input_event_at(host, type, 0, 0, text);
}

static int input_pushed(MyphpSceneHost *host) {
    int n = host->input_pushed;
    return n;
}

static void push_open_url_event(MyphpSceneHost *host, const char *url) {
    if (!url) return;
    int next = (host->open_url_head + 1) % OPEN_URL_QUEUE_SIZE;
    if (next != host->open_url_tail) {
        strncpy(host->open_url_queue[host->open_url_head], url, 511);
        host->open_url_queue[host->open_url_head][511] = '\0';
        host->open_url_head = next;
    }
    phone_wake();
}

static void push_web_msg(int page_id, int native, const char *msg) {
    if (!msg || !g_webviews[@(page_id)]) return;
    MyphpWebMsg *m = malloc(sizeof(MyphpWebMsg));
    m->page_id = page_id;
    m->native = native;
    m->msg = strdup(msg);
    m->next = NULL;
    if (g_web_msg_last) g_web_msg_last->next = m; else g_web_msg_first = m;
    g_web_msg_last = m;
    if (native) request_update(); else phone_wake();
}

static void set_dialog_result(int callback_id, int btn_idx) {
    if (g_dialog_result_count < MAX_DIALOG_RESULTS) {
        g_dialog_results[g_dialog_result_count].callback_id = callback_id;
        g_dialog_results[g_dialog_result_count].button_index = btn_idx;
        g_dialog_result_count++;
    }
    phone_wake();
}

@interface MyphpWebBridge : NSObject <WKScriptMessageHandler>
@property (nonatomic, assign) int pageId;
@end

@implementation MyphpWebBridge
- (void)userContentController:(WKUserContentController *)userContentController didReceiveScriptMessage:(WKScriptMessage *)message {
    if ([message.body isKindOfClass:[NSString class]]) {
        push_web_msg(self.pageId, 0, [(NSString *)message.body UTF8String]);
    } else if ([message.body isKindOfClass:[NSDictionary class]] || [message.body isKindOfClass:[NSArray class]]) {
        NSData *data = [NSJSONSerialization dataWithJSONObject:message.body options:0 error:nil];
        if (data) {
            NSString *str = [[NSString alloc] initWithData:data encoding:NSUTF8StringEncoding];
            push_web_msg(self.pageId, 0, [str UTF8String]);
        }
    }
}
@end

// C exports for PHP ext-ffi
int myphp_ios_get_screen_width(void) {
    return (int)[[UIScreen mainScreen] bounds].size.width;
}

int myphp_ios_get_screen_height(void) {
    return (int)[[UIScreen mainScreen] bounds].size.height;
}

float myphp_ios_get_screen_scale(void) {
    return (float)[[UIScreen mainScreen] scale];
}

int myphp_ios_location_undeclared_and_ungranted(void) {
    return location_undeclared_and_ungranted();
}

int myphp_ios_get_device_idiom(void) {
    UIUserInterfaceIdiom idiom = [UIDevice currentDevice].userInterfaceIdiom;
    if (idiom == UIUserInterfaceIdiomPad) return 1;
    if (idiom == UIUserInterfaceIdiomTV) return 2;
    return 0;
}

void myphp_ios_get_safe_insets(float *top, float *bottom, float *left, float *right) {
    if (top) *top = current_host()->safe_top;
    if (bottom) *bottom = current_host()->safe_bottom;
    if (left) *left = current_host()->safe_left;
    if (right) *right = current_host()->safe_right;
}

// How high the keyboard stands over the window's bottom, in points (UIKeyboardWillChangeFrameNotification); 0 hidden.

float myphp_ios_get_keyboard_height(void) {
    MyphpSceneHost *host = current_host();
    if (!host->sheetOwner) return host->keyboard_height;
    if (!host->wants_keyboard || !host->view.window) return 0;
    // A floating sheet can move clear of the keyboard after the will-change
    // notification. Use its current local overlap, not the old window frame.
    UIView *container = host->view.superview;
    CGRect frame = container.keyboardLayoutGuide.layoutFrame;
    return (float)CGRectGetHeight(CGRectIntersection(frame, container.bounds));
}

// Where the caret of the field taking the keyboard is, in the Metal view's points (Platform\iOS\Window::placeCaret, each
// frame): what the text input's geometry gives, so a hardware keyboard's candidates show by it, not at the screen's corner.

void myphp_ios_set_caret_rect(float x, float y, float w, float h) {
    current_host()->caret_rect = CGRectMake(x, y, w, h);
}

void* myphp_ios_get_view(void) {
    return (__bridge void*)current_host()->view;
}

// The view over the materials (Platform\iOS\Window::paintOver): what a material's node holds paints in it, over the
// UIVisualEffectViews, which blur the page the Metal view shows under them. Clear, and it takes no touches: they go on to
// the Metal view, which hit-tests the nodes. Made with the Metal view (loadView).

void* myphp_ios_get_over_view(void) {
    return (__bridge void*)current_host()->over_view;
}

// A system material where a frame placed one (Node::systemMaterial), in points from the window's top left: kind 0 and 1
// glass and clear glass, else a UIBlurEffectStyle; dark -1 the app's appearance, 0 light, 1 dark.
typedef struct {
    int64_t id;
    float x, y, w, h, radius, alpha;
    int32_t kind, dark;
} MyphpMaterialPlace;


// iOS 26's Liquid Glass (UIGlassEffect, looked up at run time so the launcher builds with an older SDK too), or before
// it the blurs UIKit's bars had: the chrome material for glass, the ultra-thin one for clear glass.
static UIVisualEffect *myphp_material_effect(int kind) {
    if (kind == 0 || kind == 1) {
        Class glass = NSClassFromString(@"UIGlassEffect");
        if (glass != nil) {
            return ((UIVisualEffect *(*)(id, SEL, NSInteger))objc_msgSend)(glass, sel_registerName("effectWithStyle:"), kind); // UIGlassEffectStyleRegular 0, Clear 1
        }
        return [UIBlurEffect effectWithStyle:kind == 0 ? UIBlurEffectStyleSystemChromeMaterial : UIBlurEffectStyleSystemUltraThinMaterial];
    }
    return [UIBlurEffect effectWithStyle:(UIBlurEffectStyle)kind];
}

// Shows the materials a frame placed, each a UIVisualEffectView over the Metal view and under the view over the
// materials, and takes away those it no longer has. Applied after the frame.
void myphp_ios_place_materials(const MyphpMaterialPlace *places, int count) {
    NSData *data = [NSData dataWithBytes:places length:sizeof(MyphpMaterialPlace) * (size_t)(count > 0 ? count : 0)];
    MyphpSceneHost *host = current_host();
    dispatch_async(dispatch_get_main_queue(), ^{
        if (!host->materials) host->materials = [NSMutableDictionary dictionary];
        const MyphpMaterialPlace *p = data.bytes;
        NSMutableSet<NSNumber *> *shown = [NSMutableSet set];
        [CATransaction begin];
        [CATransaction setDisableActions:YES];
        for (int i = 0; i < count; i++) {
            NSNumber *key = @(p[i].id);
            UIVisualEffectView *v = host->materials[key];
            if (v != nil && v.tag != p[i].kind) { // another material on the same node
                [v removeFromSuperview];
                v = nil;
            }
            if (v == nil) {
                v = [[UIVisualEffectView alloc] initWithEffect:myphp_material_effect(p[i].kind)];
                v.tag = p[i].kind;
                v.userInteractionEnabled = NO; // the Metal view under it takes the touches
                v.clipsToBounds = YES;
                v.layer.cornerCurve = kCACornerCurveContinuous;
                host->materials[key] = v;
                if (host->over_view != nil) {
                    [host->view insertSubview:v belowSubview:host->over_view];
                } else {
                    [host->view addSubview:v];
                }
            }
            v.frame = CGRectMake(p[i].x, p[i].y, p[i].w, p[i].h);
            v.layer.cornerRadius = p[i].radius;
            v.alpha = p[i].alpha;
            v.overrideUserInterfaceStyle = p[i].dark < 0 ? UIUserInterfaceStyleUnspecified : (p[i].dark ? UIUserInterfaceStyleDark : UIUserInterfaceStyleLight);
            [shown addObject:key];
        }
        for (NSNumber *key in host->materials.allKeys) {
            if (![shown containsObject:key]) {
                [host->materials[key] removeFromSuperview];
                [host->materials removeObjectForKey:key];
            }
        }
        [CATransaction commit];
    });
}

void myphp_ios_request_render(void) {
    g_frame_pending = YES;
    if (!g_app_paused) g_display_link.paused = NO;
}

int myphp_ios_poll_memory_warning(void) {
    if (g_memory_warning) {
        g_memory_warning = 0;
        return 1;
    }
    return 0;
}

int myphp_ios_take_needs_render(void) {
    if (current_host()->needs_render) {
        current_host()->needs_render = 0;
        return 1;
    }
    return 0;
}

int myphp_ios_poll_touch_event(MyphpTouchEvent *ev) {
    if (!ev) return 0;
    int has = 0;
    if (current_host()->touch_head != current_host()->touch_tail) {
        *ev = current_host()->touch_queue[current_host()->touch_tail];
        current_host()->touch_tail = (current_host()->touch_tail + 1) % TOUCH_QUEUE_SIZE;
        has = 1;
    }
    return has;
}

int myphp_ios_poll_input_event(MyphpInputEvent *ev) {
    if (!ev) return 0;
    int has = 0;
    if (current_host()->input_head != current_host()->input_tail) {
        *ev = current_host()->input_queue[current_host()->input_tail];
        current_host()->input_tail = (current_host()->input_tail + 1) % INPUT_QUEUE_SIZE;
        has = 1;
    }
    return has;
}

int myphp_ios_poll_open_url(char *out, int max_len) {
    if (!out || max_len <= 0) return 0;
    int has = 0;
    if (current_host()->open_url_head != current_host()->open_url_tail) {
        strncpy(out, current_host()->open_url_queue[current_host()->open_url_tail], max_len - 1);
        out[max_len - 1] = '\0';
        current_host()->open_url_tail = (current_host()->open_url_tail + 1) % OPEN_URL_QUEUE_SIZE;
        has = 1;
    }
    return has;
}

// Haptic feedback by code (Platform\iOS\Shell::CODES): 0-4 an impact of
// UIImpactFeedbackGenerator's styles light, medium, heavy, soft, rigid;
// 10 a selection change; 20-22 a notification of success, warning, error.
void myphp_ios_haptic_feedback(int style) {
    dispatch_async(dispatch_get_main_queue(), ^{
        if (style == 10) {
            UISelectionFeedbackGenerator *gen = [[UISelectionFeedbackGenerator alloc] init];
            [gen prepare];
            [gen selectionChanged];
            return;
        }
        if (style >= 20 && style <= 22) {
            UINotificationFeedbackType t = UINotificationFeedbackTypeSuccess;
            if (style == 21) t = UINotificationFeedbackTypeWarning;
            else if (style == 22) t = UINotificationFeedbackTypeError;
            UINotificationFeedbackGenerator *gen = [[UINotificationFeedbackGenerator alloc] init];
            [gen prepare];
            [gen notificationOccurred:t];
            return;
        }
        UIImpactFeedbackStyle s = UIImpactFeedbackStyleLight;
        if (style == 1) s = UIImpactFeedbackStyleMedium;
        else if (style == 2) s = UIImpactFeedbackStyleHeavy;
        else if (style == 3) s = UIImpactFeedbackStyleSoft;
        else if (style == 4) s = UIImpactFeedbackStyleRigid;
        UIImpactFeedbackGenerator *gen = [[UIImpactFeedbackGenerator alloc] initWithStyle:s];
        [gen prepare];
        [gen impactOccurred];
    });
}

// A view modifier belongs to one connected scene. UIKit callbacks never call PHP directly.
void myphp_ios_end_dialog(int scene) {
    MyphpSceneHost *host = scene_hosts[@(scene)];
    if (!host || !host->viewDialog) return;
    UIAlertController *alert = host->viewDialog;
    host->viewDialog = nil;
    if (alert.presentingViewController && !alert.isBeingDismissed)
        [alert dismissViewControllerAnimated:NO completion:nil];
}

int myphp_ios_dialog_answer(void) {
    MyphpSceneHost *host = current_host();
    if (!host->viewDialog || host->dialogAnswer < 0) return -1;
    host->viewDialog = nil;
    return host->dialogAnswer;
}

void myphp_ios_move_dialog(double x, double y, double w, double h) {
    MyphpSceneHost *host = current_host();
    UIPopoverPresentationController *popover = host->viewDialog.popoverPresentationController;
    popover.sourceView = host->view;
    popover.sourceRect = CGRectMake(x, y, w, h);
}

// 1: presented, 0: retry when UIKit wakes this scene, -1: the presenter is unavailable.
int myphp_ios_present_dialog(const char *json, double x, double y, double w, double h) {
    MyphpSceneHost *host = current_host();
    UIViewController *root = host_controller(host);
    if (!host->active) return 0;
    if (!root.viewIfLoaded.window || !host->view.window || root.isBeingDismissed || host->viewDialog) return -1;
    UIViewController *other = root.presentedViewController;
    if (other) {
        if (other.isBeingDismissed && [other.transitionCoordinator animateAlongsideTransition:nil
            completion:^(id<UIViewControllerTransitionCoordinatorContext> context) { update_host(host); }]) return 0;
        return -1;
    }
    NSDictionary *spec = [NSJSONSerialization JSONObjectWithData:[NSData dataWithBytes:json length:strlen(json)]
        options:0 error:nil];
    BOOL sheet = [spec[@"sheet"] boolValue];
    NSString *message = spec[@"message"];
    UIAlertController *alert = [UIAlertController alertControllerWithTitle:sheet ? nil : spec[@"title"]
        message:message.length ? message : nil
        preferredStyle:sheet ? UIAlertControllerStyleActionSheet : UIAlertControllerStyleAlert];
    __weak MyphpSceneHost *owner = host;
    __weak UIAlertController *dialog = alert;
    NSArray<NSString *> *buttons = spec[@"buttons"];
    for (int i = 0; i < buttons.count; ++i) {
        UIAlertActionStyle style = i == [spec[@"cancel"] intValue] ? UIAlertActionStyleCancel :
            ([spec[@"destructive"] containsObject:@(i)] ? UIAlertActionStyleDestructive : UIAlertActionStyleDefault);
        UIAlertAction *action = [UIAlertAction actionWithTitle:buttons[i] style:style handler:^(UIAlertAction *sender) {
            MyphpSceneHost *target = owner;
            if (!target || !target->viewDialog || target->viewDialog != dialog || target->dialogAnswer >= 0) return;
            target->dialogAnswer = i;
            phone_wake();
        }];
        [alert addAction:action];
        if (!sheet && style == UIAlertActionStyleDefault && i == [spec[@"preferred"] intValue])
            alert.preferredAction = action;
    }
    host->dialogAnswer = -1;
    host->viewDialog = alert;
    if (sheet) myphp_ios_move_dialog(x, y, w, h);
    [root presentViewController:alert animated:YES completion:nil];
    return 1;
}

// One prompt at a time, anchored to its initiating scene. UIKit callbacks only notify the PHP run loop;
// validation runs in the suspended caller's task, never inside UIKit.
static UIAlertController *g_prompt;
static int g_prompt_id, g_prompt_state; // waiting, changed, accepted, cancelled
static void finish_prompt(UIAlertController *alert, int state) {
    if (!alert || alert != g_prompt || g_prompt_state >= 2) return;
    g_prompt_state = state;
    phone_wake();
}

int myphp_ios_prompt(int token, const char *title, const char *detail, const char *value, const char *ok, const char *cancel) {
    UIViewController *root = host_controller(current_host());
    if (g_prompt || !root.viewIfLoaded.window || root.presentedViewController || root.isBeingDismissed ||
        current_host()->window.windowScene.activationState != UISceneActivationStateForegroundActive) return 0;

    UIAlertController *alert = [UIAlertController alertControllerWithTitle:@(title)
        message:@(detail) preferredStyle:UIAlertControllerStyleAlert];
    __weak UIAlertController *owner = alert;
    UIAlertAction *accept = [UIAlertAction actionWithTitle:@(ok) style:UIAlertActionStyleDefault handler:^(UIAlertAction *action) {
        finish_prompt(owner, 2);
    }];
    accept.enabled = NO;
    [alert addAction:[UIAlertAction actionWithTitle:@(cancel) style:UIAlertActionStyleCancel handler:^(UIAlertAction *action) {
        finish_prompt(owner, 3);
    }]];
    [alert addAction:accept];
    alert.preferredAction = accept;
    [alert addTextFieldWithConfigurationHandler:^(UITextField *field) {
        field.text = @(value);
        field.autocorrectionType = UITextAutocorrectionTypeNo;
        field.autocapitalizationType = UITextAutocapitalizationTypeNone;
        [field addAction:[UIAction actionWithHandler:^(UIAction *action) {
            accept.enabled = NO;
            finish_prompt(owner, 1);
        }] forControlEvents:UIControlEventEditingChanged];
    }];
    g_prompt_id = token;
    g_prompt_state = 1;
    g_prompt = alert;
    [root presentViewController:alert animated:YES completion:nil];
    return 1;
}

int myphp_ios_prompt_state(int token) {
    return g_prompt && token == g_prompt_id ? g_prompt_state : 3;
}

const char *myphp_ios_prompt_text(int token) {
    if (token != g_prompt_id || !g_prompt) return NULL;
    NSString *text = g_prompt.textFields.firstObject.text;
    const char *bytes = text.UTF8String;
    // A value containing NUL cannot round-trip across a C string.
    return bytes && strlen(bytes) == [text lengthOfBytesUsingEncoding:NSUTF8StringEncoding] ? bytes : NULL;
}

void myphp_ios_prompt_check(int token, const char *text, const char *message, int valid) {
    if (myphp_ios_prompt_state(token) != 1 || ![g_prompt.textFields.firstObject.text isEqualToString:@(text)]) return;
    g_prompt.message = @(message);
    g_prompt.preferredAction.enabled = valid != 0;
    g_prompt_state = 0;
}

void myphp_ios_prompt_close(int token) {
    if (!g_prompt || token != g_prompt_id) return;
    if (g_prompt_state != 2 && g_prompt.presentingViewController && !g_prompt.isBeingDismissed)
        [g_prompt dismissViewControllerAnimated:NO completion:nil];
    g_prompt = nil;
}

void myphp_ios_show_message(const char *title, const char *message, const char **buttons, int button_count, const unsigned char *destructive, int cancel, int preferred, int callback_id) {
    NSString *t = title ? [NSString stringWithUTF8String:title] : @"";
    NSString *m = message ? [NSString stringWithUTF8String:message] : @"";
    // The FFI arrays live only for this call. Copy both before dispatch.
    NSMutableArray<NSString *> *btnList = [NSMutableArray array];
    NSMutableIndexSet *danger = [NSMutableIndexSet indexSet];
    for (int i = 0; i < button_count; i++) {
        [btnList addObject:[NSString stringWithUTF8String:buttons[i]]];
        if (destructive[i]) [danger addIndex:i];
    }
    MyphpSceneHost *host = current_host();
    dispatch_async(dispatch_get_main_queue(), ^{
        UIAlertController *alert = [UIAlertController alertControllerWithTitle:t message:m preferredStyle:UIAlertControllerStyleAlert];
        for (int i = 0; i < button_count; i++) {
            int btn_idx = i;
            UIAlertActionStyle style = [danger containsIndex:i] ? UIAlertActionStyleDestructive
                : (i == cancel ? UIAlertActionStyleCancel : UIAlertActionStyleDefault);
            UIAlertAction *act = [UIAlertAction actionWithTitle:btnList[i] style:style handler:^(UIAlertAction * _Nonnull action) {
                set_dialog_result(callback_id, btn_idx);
            }];
            [alert addAction:act];
            if (i == preferred && style != UIAlertActionStyleDestructive) alert.preferredAction = act;
        }
        if (button_count == 0) {
            UIAlertAction *act = [UIAlertAction actionWithTitle:@"OK" style:UIAlertActionStyleDefault handler:^(UIAlertAction * _Nonnull action) {
                set_dialog_result(callback_id, 0);
            }];
            [alert addAction:act];
        }
        UIViewController *root = host_controller(host);
        while (root.presentedViewController) {
            root = root.presentedViewController;
        }
        [root presentViewController:alert animated:YES completion:nil];
    });
}

int myphp_ios_get_dialog_result(int callback_id) {
    int res = -1;
    for (int i = 0; i < g_dialog_result_count; i++) {
        if (g_dialog_results[i].callback_id == callback_id) {
            res = g_dialog_results[i].button_index;
            g_dialog_results[i] = g_dialog_results[g_dialog_result_count - 1];
            g_dialog_result_count--;
            break;
        }
    }
    return res;
}

// Dialog::open (src/Platform/iOS/Dialogs.php): UIDocumentPickerViewController, as a copy of each
// file into tmp/open/<id>/ under its name, or PHPickerViewController when the filters name only
// pictures and films. The answer waits here by callback id until PHP takes it: paths one per line,
// "" cancelled, "!message" failed.
#define MAX_FILES_RESULTS 8
static struct { int callback_id; char *paths; } g_files_results[MAX_FILES_RESULTS];
static NSMutableDictionary<NSNumber *, id> *g_pickers = nil; // the delegates, alive while their picker shows

static void set_files_result(int callback_id, NSString *paths) {
    for (int i = 0; i < MAX_FILES_RESULTS; i++) {
        if (g_files_results[i].paths == NULL) {
            g_files_results[i].callback_id = callback_id;
            g_files_results[i].paths = strdup([paths UTF8String]);
            break;
        }
    }
    [g_pickers removeObjectForKey:@(callback_id)];
    request_update();
}

static NSURL *files_dir(int callback_id) {
    NSString *dir = [NSTemporaryDirectory() stringByAppendingFormat:@"open/%d", callback_id];
    [[NSFileManager defaultManager] createDirectoryAtPath:dir withIntermediateDirectories:YES attributes:nil error:nil];
    return [NSURL fileURLWithPath:dir isDirectory:YES];
}

// Shared by the camera and opted-in photo picker. Only called on system worker queues.
static NSString *photoJPEG(UIImage *photo, CGFloat limit, CGFloat quality, NSError **error) {
    if (!photo) return nil;
    CGSize size = photo.size;
    CGFloat edge = MAX(size.width, size.height);
    if (edge <= 0) return nil;
    CGFloat scale = MIN(photo.scale, limit / edge);
    CGSize pixels = CGSizeMake(MAX(1, round(size.width * scale)), MAX(1, round(size.height * scale)));
    UIGraphicsImageRendererFormat *format = [UIGraphicsImageRendererFormat defaultFormat];
    format.scale = 1;
    format.opaque = YES;
    UIGraphicsImageRenderer *renderer = [[UIGraphicsImageRenderer alloc] initWithSize:pixels format:format];
    NSData *data = [renderer JPEGDataWithCompressionQuality:quality actions:^(UIGraphicsImageRendererContext *ctx) {
        [photo drawInRect:(CGRect){CGPointZero, pixels}]; // normalize camera orientation
    }];
    NSString *path = [NSTemporaryDirectory() stringByAppendingPathComponent:
        [NSUUID.UUID.UUIDString stringByAppendingPathExtension:@"jpg"]];
    return data.length && [data writeToFile:path options:NSDataWritingAtomic error:error] ? path : nil;
}

static UIImage *photoThumbnail(NSURL *url, int limit) {
    CGImageSourceRef source = CGImageSourceCreateWithURL((__bridge CFURLRef)url, NULL);
    if (!source) return nil;
    NSDictionary *options = @{
        (__bridge NSString *)kCGImageSourceCreateThumbnailFromImageAlways: @YES,
        (__bridge NSString *)kCGImageSourceCreateThumbnailWithTransform: @YES,
        (__bridge NSString *)kCGImageSourceThumbnailMaxPixelSize: @(limit)
    };
    CGImageRef thumbnail = CGImageSourceCreateThumbnailAtIndex(source, 0, (__bridge CFDictionaryRef)options);
    CFRelease(source);
    if (!thumbnail) return nil;
    UIImage *photo = [UIImage imageWithCGImage:thumbnail];
    CGImageRelease(thumbnail);
    return photo;
}

@interface MyphpPicker : NSObject <UIDocumentPickerDelegate, PHPickerViewControllerDelegate>
@property (nonatomic) int photoLimit;
@property (nonatomic) double photoQuality;
@property (nonatomic, assign) int callbackId;
@end

@implementation MyphpPicker
- (void)documentPicker:(UIDocumentPickerViewController *)controller didPickDocumentsAtURLs:(NSArray<NSURL *> *)urls {
    // asCopy:YES: the URLs are the app's own copies in tmp; moved under open/<id>/ so they are kept together
    NSMutableArray<NSString *> *paths = [NSMutableArray array];
    NSURL *dir = files_dir(self.callbackId);
    for (NSURL *u in urls) {
        NSURL *to = [dir URLByAppendingPathComponent:u.lastPathComponent];
        NSError *err = nil;
        [[NSFileManager defaultManager] removeItemAtURL:to error:nil];
        if (![[NSFileManager defaultManager] moveItemAtURL:u toURL:to error:&err]) {
            set_files_result(self.callbackId, [NSString stringWithFormat:@"!%@", err.localizedDescription]);
            return;
        }
        [paths addObject:to.path];
    }
    set_files_result(self.callbackId, [paths componentsJoinedByString:@"\n"]);
}

- (void)documentPickerWasCancelled:(UIDocumentPickerViewController *)controller {
    set_files_result(self.callbackId, @"");
}

// One provider at a time bounds memory and preserves selection order even for identically named images.
- (void)compressPhotos:(NSArray<PHPickerResult *> *)results paths:(NSMutableArray<NSString *> *)paths {
    NSItemProvider *provider = results[paths.count].itemProvider;
    [provider loadFileRepresentationForTypeIdentifier:UTTypeImage.identifier completionHandler:^(NSURL *url, NSError *error) {
        @autoreleasepool {
            // The provider URL expires when this completion handler returns.
            NSError *failure = error;
            NSString *path = url ? photoJPEG(photoThumbnail(url, self.photoLimit), self.photoLimit,
                                             self.photoQuality, &failure) : nil;
            if (!path) {
                for (NSString *file in paths) [NSFileManager.defaultManager removeItemAtPath:file error:NULL];
                NSString *why = [@"!" stringByAppendingString:failure.localizedDescription ?: @"Cannot encode photo"];
                dispatch_async(dispatch_get_main_queue(), ^{ set_files_result(self.callbackId, why); });
                return;
            }
            [paths addObject:path];
            dispatch_async(dispatch_get_main_queue(), ^{
                if (paths.count < results.count) [self compressPhotos:results paths:paths];
                else set_files_result(self.callbackId, [paths componentsJoinedByString:@"\n"]);
            });
        }
    }];
}

- (void)picker:(PHPickerViewController *)picker didFinishPicking:(NSArray<PHPickerResult *> *)results {
    [picker dismissViewControllerAnimated:YES completion:nil];
    if (results.count == 0) {
        set_files_result(self.callbackId, @"");
        return;
    }
    if (self.photoLimit > 0) {
        [self compressPhotos:results paths:[NSMutableArray array]];
        return;
    }
    NSURL *dir = files_dir(self.callbackId);
    NSMutableArray<NSString *> *paths = [NSMutableArray array];
    __block int left = (int)results.count;
    __block NSString *failed = nil;
    int cb = self.callbackId;
    for (PHPickerResult *r in results) {
        NSItemProvider *p = r.itemProvider;
        NSString *type = [p hasItemConformingToTypeIdentifier:UTTypeMovie.identifier] ? UTTypeMovie.identifier : UTTypeImage.identifier;
        [p loadFileRepresentationForTypeIdentifier:type completionHandler:^(NSURL *url, NSError *error) {
            // the file at url lives only during this handler: copied out
            NSString *path = nil;
            NSError *fail = error;
            if (url) {
                NSURL *to = [dir URLByAppendingPathComponent:url.lastPathComponent];
                [[NSFileManager defaultManager] removeItemAtURL:to error:nil];
                if ([[NSFileManager defaultManager] copyItemAtURL:url toURL:to error:&fail]) {
                    path = to.path;
                }
            }
            @synchronized (paths) {
                if (path) [paths addObject:path];
                else if (!failed) failed = fail ? fail.localizedDescription : @"no file";
                if (--left == 0) {
                    NSString *answer = failed ? [NSString stringWithFormat:@"!%@", failed] : [paths componentsJoinedByString:@"\n"];
                    dispatch_async(dispatch_get_main_queue(), ^{ set_files_result(cb, answer); });
                }
            }
        }];
    }
}
@end

int myphp_ios_share(const char *item) {
    if (!item || !*item || !NSThread.isMainThread) return 0;
    UIViewController *root = host_controller(current_host());
    if (!root.view.window || root.presentedViewController || root.isBeingDismissed ||
        UIApplication.sharedApplication.applicationState != UIApplicationStateActive) return 0;
    NSString *text = [NSString stringWithUTF8String:item];
    if (!text.length) return 0;
    // Share only ordinary web links as URLs. A path or file: string never grants file access.
    NSURL *url = [NSURL URLWithString:text];
    BOOL link = url.host.length && !url.user && !url.password &&
        ([@[@"https", @"http"] containsObject:url.scheme.lowercaseString]);
    UIActivityViewController *sheet = [[UIActivityViewController alloc]
        initWithActivityItems:@[link ? (id)url : text] applicationActivities:nil];
    UIPopoverPresentationController *popover = sheet.popoverPresentationController;
    popover.sourceView = root.view;
    popover.sourceRect = CGRectMake(CGRectGetMidX(root.view.bounds), CGRectGetMidY(root.view.bounds), 1, 1);
    popover.permittedArrowDirections = 0;
    [root presentViewController:sheet animated:YES completion:nil];
    return 1;
}

static UIViewController *top_view_controller(MyphpSceneHost *host) {
    UIViewController *root = host_controller(host);
    while (root.presentedViewController) root = root.presentedViewController;
    return root;
}

void myphp_ios_pick_files(const char **extensions, int count, int multiple, int photos, int callback_id,
                          int max_dimension, double quality) {
    NSMutableArray<NSString *> *exts = [NSMutableArray array];
    for (int i = 0; i < count; i++) [exts addObject:[NSString stringWithUTF8String:extensions[i]]];
    MyphpSceneHost *host = current_host();
    dispatch_async(dispatch_get_main_queue(), ^{
        if (!g_pickers) g_pickers = [NSMutableDictionary dictionary];
        MyphpPicker *d = [MyphpPicker new];
        d.callbackId = callback_id;
        d.photoLimit = max_dimension;
        d.photoQuality = quality;
        g_pickers[@(callback_id)] = d;
        UIViewController *vc;
        if (photos) {
            PHPickerConfiguration *conf = [[PHPickerConfiguration alloc] init]; // the picker's own library access: no Photos framework, no permission of the app's
            conf.selectionLimit = multiple ? 0 : 1;
            BOOL images = NO, videos = NO;
            for (NSString *e in exts) {
                UTType *t = [UTType typeWithFilenameExtension:e];
                if ([t conformsToType:UTTypeMovie]) videos = YES; else images = YES;
            }
            conf.filter = images && videos ? [PHPickerFilter anyFilterMatchingSubfilters:@[PHPickerFilter.imagesFilter, PHPickerFilter.videosFilter]]
                        : videos ? PHPickerFilter.videosFilter : PHPickerFilter.imagesFilter;
            PHPickerViewController *p = [[PHPickerViewController alloc] initWithConfiguration:conf];
            p.delegate = d;
            vc = p;
        } else {
            NSMutableArray<UTType *> *types = [NSMutableArray array];
            for (NSString *e in exts) {
                UTType *t = [UTType typeWithFilenameExtension:e];
                if (t) [types addObject:t];
            }
            if (types.count == 0) [types addObject:UTTypeItem];
            UIDocumentPickerViewController *p = [[UIDocumentPickerViewController alloc] initForOpeningContentTypes:types asCopy:YES];
            p.allowsMultipleSelection = multiple ? YES : NO;
            p.delegate = d;
            vc = p;
        }
        [top_view_controller(host) presentViewController:vc animated:YES completion:nil];
    });
}

// The paths of callback_id into out (NUL-terminated, truncated to max_len), their length; -1 when none yet.
int myphp_ios_take_files_result(int callback_id, char *out, int max_len) {
    int len = -1;
    for (int i = 0; i < MAX_FILES_RESULTS; i++) {
        if (g_files_results[i].paths != NULL && g_files_results[i].callback_id == callback_id) {
            len = (int)strlen(g_files_results[i].paths);
            if (out && max_len > 0) {
                strncpy(out, g_files_results[i].paths, max_len - 1);
                out[max_len - 1] = 0;
            }
            free(g_files_results[i].paths);
            g_files_results[i].paths = NULL;
            break;
        }
    }
    return len;
}

void myphp_ios_show_notification(const char *title, const char *body, const char *identifier) {
    NSString *t = title ? [NSString stringWithUTF8String:title] : @"";
    NSString *b = body ? [NSString stringWithUTF8String:body] : @"";
    NSString *ident = identifier ? [NSString stringWithUTF8String:identifier] : [NSString stringWithFormat:@"myphp_%f", [[NSDate date] timeIntervalSince1970]];

    UNUserNotificationCenter *center = [UNUserNotificationCenter currentNotificationCenter];
    [center requestAuthorizationWithOptions:(UNAuthorizationOptionAlert | UNAuthorizationOptionSound | UNAuthorizationOptionBadge) completionHandler:^(BOOL granted, NSError * _Nullable error) {
        if (granted) {
            UNMutableNotificationContent *content = [[UNMutableNotificationContent alloc] init];
            content.title = t;
            content.body = b;
            content.sound = [UNNotificationSound defaultSound];

            UNTimeIntervalNotificationTrigger *trigger = [UNTimeIntervalNotificationTrigger triggerWithTimeInterval:0.1 repeats:NO];
            UNNotificationRequest *request = [UNNotificationRequest requestWithIdentifier:ident content:content trigger:trigger];
            [center addNotificationRequest:request withCompletionHandler:nil];
        }
    }];
}

void myphp_ios_remove_notification(const char *identifier) {
    if (identifier) {
        NSString *ident = [NSString stringWithUTF8String:identifier];
        [[UNUserNotificationCenter currentNotificationCenter] removeDeliveredNotificationsWithIdentifiers:@[ident]];
        [[UNUserNotificationCenter currentNotificationCenter] removePendingNotificationRequestsWithIdentifiers:@[ident]];
    }
}

void myphp_ios_remove_all_notifications(void) {
    [[UNUserNotificationCenter currentNotificationCenter] removeAllDeliveredNotifications];
    [[UNUserNotificationCenter currentNotificationCenter] removeAllPendingNotificationRequests];
}

int myphp_ios_poll_notification_click(char *out, int max_len) {
    if (!out || max_len <= 0) return 0;
    int has = 0;
    if (g_notif_click_head != g_notif_click_tail) {
        strncpy(out, g_notif_click_queue[g_notif_click_tail], max_len - 1);
        out[max_len - 1] = '\0';
        g_notif_click_tail = (g_notif_click_tail + 1) % NOTIF_CLICK_QUEUE_SIZE;
        has = 1;
    }
    return has;
}

int myphp_ios_is_network_connected(void) {
    return g_network_connected;
}

int myphp_ios_is_network_cellular(void) {
    return g_network_is_cellular;
}

int myphp_ios_is_network_expensive(void) {
    return g_network_is_expensive;
}

int myphp_ios_poll_network_changed(void) {
    if (g_network_changed) {
        g_network_changed = 0;
        return 1;
    }
    return 0;
}

int myphp_ios_poll_theme_changed(void) {
    if (g_theme_changed) {
        g_theme_changed = 0;
        return 1;
    }
    return 0;
}

int myphp_ios_poll_locale_changed(void) {
    if (g_locale_changed) {
        g_locale_changed = 0;
        return 1;
    }
    return 0;
}

int myphp_ios_is_app_active(void) {
    return atomic_load(&g_activity_generation) & 1;
}

// PHP tokens are unique even if UIKit reuses a task identifier. All access is on the main queue.
static NSMutableDictionary<NSNumber *, NSNumber *> *backgroundTasks;

void myphp_ios_end_background_task(long long token) {
    NSNumber *task = backgroundTasks[@(token)];
    if (!task) return;
    [backgroundTasks removeObjectForKey:@(token)];
    [UIApplication.sharedApplication endBackgroundTask:task.unsignedIntegerValue];
}

int myphp_ios_begin_background_task(long long token, const char *name) {
    NSString *reason = name ? [NSString stringWithUTF8String:name] : nil;
    UIBackgroundTaskIdentifier task = [UIApplication.sharedApplication beginBackgroundTaskWithName:reason expirationHandler:^{
        if (!backgroundTasks[@(token)]) return;
        // -3 is an expiry-only turn, not a frame or a timer. Never re-enter an active PHP call.
        if (phone_busy) {
            dispatch_async(dispatch_get_main_queue(), ^{ phone_turn(token, -3); });
        } else {
            phone_turn(token, -3);
        }
        // Even if PHP was busy or bailed out, release before returning to UIKit.
        myphp_ios_end_background_task(token);
    }];
    if (task == UIBackgroundTaskInvalid) return 0;
    if (!backgroundTasks) backgroundTasks = [NSMutableDictionary dictionary];
    backgroundTasks[@(token)] = @(task);
    return 1;
}

double myphp_ios_background_time_remaining(void) {
    return UIApplication.sharedApplication.backgroundTimeRemaining;
}

// Registration has to finish inside didFinishLaunching. The scene and its Metal
// view are optional: a background launch can run and finish without either.
static BOOL jobRegistrationOpen;
static NSMutableDictionary<NSNumber *, BGTask *> *scheduledJobs;

void myphp_ios_finish_job(long long token, int success) {
    BGTask *task = scheduledJobs[@(token)];
    if (!task) return;
    [scheduledJobs removeObjectForKey:@(token)];
    task.expirationHandler = nil;
    [task setTaskCompletedWithSuccess:success != 0];
}

const char *myphp_ios_job_identifier(long long token, int *processing) {
    BGTask *task = scheduledJobs[@(token)];
    *processing = [task isKindOfClass:BGProcessingTask.class];
    return task.identifier.UTF8String;
}

static void launch_job(BGTask *task) {
    static long long nextToken;
    long long token = ++nextToken;
    if (!scheduledJobs) scheduledJobs = [NSMutableDictionary dictionary];
    scheduledJobs[@(token)] = task;
    task.expirationHandler = ^{
        // Expiration may originate off the main queue. Never enter PHP there.
        dispatch_async(dispatch_get_main_queue(), ^{
            if (!scheduledJobs[@(token)]) return;
            phone_turn(token, -5);
            myphp_ios_finish_job(token, 0); // also covers a stopped host
        });
    };
    if (phone_callback && !phone_busy) phone_turn(token, -4);
    else myphp_ios_finish_job(token, 0);
}

int myphp_ios_register_job(const char *identifier) {
    if (!jobRegistrationOpen) return 0;
    NSString *name = [NSString stringWithUTF8String:identifier];
    NSArray *allowed = [NSBundle.mainBundle objectForInfoDictionaryKey:@"BGTaskSchedulerPermittedIdentifiers"];
    if (![allowed containsObject:name]) return 0;
    return [BGTaskScheduler.sharedScheduler registerForTaskWithIdentifier:name
        usingQueue:dispatch_get_main_queue() launchHandler:^(BGTask *task) { launch_job(task); }];
}

int myphp_ios_submit_job(const char *identifier, int processing, int network, int power, double earliest) {
    NSString *name = [NSString stringWithUTF8String:identifier];
    BGTaskRequest *request;
    if (processing) {
        BGProcessingTaskRequest *job = [[BGProcessingTaskRequest alloc] initWithIdentifier:name];
        job.requiresNetworkConnectivity = network != 0;
        job.requiresExternalPower = power != 0;
        request = job;
    } else {
        request = [[BGAppRefreshTaskRequest alloc] initWithIdentifier:name];
    }
    if (!isnan(earliest)) request.earliestBeginDate = [NSDate dateWithTimeIntervalSince1970:earliest];
    NSError *error = nil;
    if ([BGTaskScheduler.sharedScheduler submitTaskRequest:request error:&error]) return 0;
    return error.code ? (int)error.code : -1;
}

void myphp_ios_cancel_job(const char *identifier) {
    if (identifier) {
        [BGTaskScheduler.sharedScheduler cancelTaskRequestWithIdentifier:[NSString stringWithUTF8String:identifier]];
    } else {
        [BGTaskScheduler.sharedScheduler cancelAllTaskRequests];
    }
}

int myphp_ios_poll_activity(void) {
    return g_activity_seen < atomic_load(&g_activity_generation) ? ++g_activity_seen : 0;
}

// Main thread: a delayed acknowledgement must not end a newer background task.
static void finish_resign_task(int generation) {
    if (g_resign_generation == generation && g_resign_task != UIBackgroundTaskInvalid) {
        UIBackgroundTaskIdentifier task = g_resign_task;
        g_resign_task = UIBackgroundTaskInvalid;
        [[UIApplication sharedApplication] endBackgroundTask:task];
    }
}

void myphp_ios_finish_resign_active(int generation) {
    dispatch_async(dispatch_get_main_queue(), ^{ finish_resign_task(generation); });
}

// An entry is pending (NSNull), a diagnostic, or a retained WKContentRuleList.
// PHP owns the ticket; queued installs retain the lists, not borrowed IDs.
static NSMutableDictionary<NSNumber *, id> *g_rule_lists;
void myphp_ios_compile_rules(int ticket, const char *name, const char *identifier, const char *rules) {
    if (!g_rule_lists) g_rule_lists = [NSMutableDictionary dictionary];
    NSNumber *key = @(ticket);
    g_rule_lists[key] = NSNull.null;
    web_compile_rules(@(name), @(identifier), [NSString stringWithUTF8String:rules],
        ^(WKContentRuleList *list, NSString *error) {
            if (!g_rule_lists[key]) return;
            g_rule_lists[key] = list ?: (id)error;
            phone_wake();
        });
}

int myphp_ios_poll_rules(int ticket, char **error) {
    id value = g_rule_lists[@(ticket)];
    if (value == NSNull.null) return 0;
    if ([value isKindOfClass:WKContentRuleList.class]) return 1;
    *error = strdup([(value ?: @"Missing WebKit rule ticket") UTF8String]);
    return -1;
}

void myphp_ios_release_rules(int ticket) {
    [g_rule_lists removeObjectForKey:@(ticket)];
}

int myphp_ios_set_content_rules(int page_id, const int *tickets, int count) {
    NSMutableArray<WKContentRuleList *> *lists = [NSMutableArray arrayWithCapacity:count];
    for (int i = 0; i < count; i++) {
        id list = g_rule_lists[@(tickets[i])];
        if (![list isKindOfClass:WKContentRuleList.class]) return 0;
        [lists addObject:list];
    }
    // Same FIFO as create_page and load_*: the first request cannot pass
    // installation. Resolve the entire replacement before changing anything.
    dispatch_async(dispatch_get_main_queue(), ^{
        web_set_rules(g_webviews[@(page_id)], lists);
    });
    return 1;
}

static void discard_page_results(int page_id);

// Session generation -> ephemeral store. Creation, attachment and final
// release use the same FIFO main queue as WebView creation and destruction.
static NSMutableDictionary<NSNumber *, WKWebsiteDataStore *> *g_web_stores;

#import "WebRecords.h"

void myphp_ios_web_records(int page_id, int ticket, const char *remove_name) {
    request_web_records(page_id, ticket, remove_name);
}

int myphp_ios_poll_web_records(int ticket, char **result) {
    NSString *json = g_record_results[@(ticket)];
    if (!json) return 0;
    *result = strdup(json.UTF8String);
    [g_record_results removeObjectForKey:@(ticket)];
    return 1;
}

void myphp_ios_drop_web_store(int store_id) {
    dispatch_async(dispatch_get_main_queue(), ^{
        [g_web_stores removeObjectForKey:@(store_id)];
    });
}

static void create_web_page(int page_id, int isolated, BOOL scriptless, int store_id, WKWebsiteDataStore *named) {
    dispatch_async(dispatch_get_main_queue(), ^{
        if (!g_webviews) g_webviews = [NSMutableDictionary dictionary];
        if (!g_navigation) g_navigation = [NSMutableDictionary dictionary];
        MyphpWebNavigation *nav = [MyphpWebNavigation new];
        nav.isolated = isolated;
        nav.scriptless = scriptless;
        nav.send = ^(NSArray *event) {
            if ([event.firstObject isEqual:@"gone"]) discard_page_results(page_id);
            NSData *data = [NSJSONSerialization dataWithJSONObject:event options:0 error:nil];
            NSString *json = [[NSString alloc] initWithData:data encoding:NSUTF8StringEncoding];
            push_web_msg(page_id, 1, json.UTF8String);
        };
        MyphpWebBridge *bridge = isolated ? nil : [MyphpWebBridge new];
        bridge.pageId = page_id;
        WKWebViewConfiguration *config = [nav configurationWithBridge:bridge session:g_web_stores[@(store_id)]];
        if (isolated && named) config.websiteDataStore = named;
        if (isolated && store_id > 0) {
            if (!g_web_stores) g_web_stores = [NSMutableDictionary dictionary];
            g_web_stores[@(store_id)] = config.websiteDataStore;
        }

        WKWebView *wv = [[WKWebView alloc] initWithFrame:CGRectZero configuration:config];
        wv.hidden = YES;
        // WebKit paints the document canvas by default, including pages without author CSS.
        wv.opaque = YES;

        g_webviews[@(page_id)] = wv;
        g_navigation[@(page_id)] = nav;
        [nav attach:wv];
    });
}

// Called by the owning native Window after page construction, before first navigation.
void myphp_ios_attach_page(int page_id, int token) {
    MyphpSceneHost *host = scene_hosts[@(token)];
    if (!host) return;
    dispatch_async(dispatch_get_main_queue(), ^{
        WKWebView *wv = g_webviews[@(page_id)];
        UIView *surface = g_navigation[@(page_id)].historyViewport ?: wv;
        if (!wv || surface.superview || !host->window) return;
        host->view.opaque = NO;
        host->view.backgroundColor = UIColor.clearColor;
        [host->view.superview insertSubview:surface atIndex:0];
    });
}

// Queued after creation and before the first load/placement.
void myphp_ios_make_web_view_transparent(int page_id) {
    dispatch_async(dispatch_get_main_queue(), ^{
        WKWebView *wv = g_webviews[@(page_id)];
        wv.opaque = NO;
        wv.backgroundColor = UIColor.clearColor;
        wv.scrollView.backgroundColor = UIColor.clearColor;
    });
}

void myphp_ios_create_page(int page_id, int isolated) {
    create_web_page(page_id, isolated, NO, 0, nil);
}

void myphp_ios_create_scriptless_page(int page_id) {
    create_web_page(page_id, YES, YES, 0, nil);
}

void myphp_ios_create_session_page(int page_id, int scriptless, int store_id) {
    create_web_page(page_id, YES, scriptless != 0, store_id, nil);
}

// PHP runs on the main thread. Resolve before queuing page creation: never
// continue with the default or a fresh temporary store on failure.
// Named sessions outlive all their views, as Session::newSession does.
// Dropping the last reference on page teardown lost durable cookies on iOS 26.
static NSMutableDictionary<NSUUID *, WKWebsiteDataStore *> *g_named_stores;
static WKWebsiteDataStore *named_web_store(const char *uuid) {
    if (@available(iOS 17.0, *)) {
        NSUUID *identifier = uuid ? [[NSUUID alloc] initWithUUIDString:@(uuid)] : nil;
        if (!identifier || [identifier.UUIDString isEqual:@"00000000-0000-0000-0000-000000000000"]) return nil;
        WKWebsiteDataStore *store = g_named_stores[identifier];
        if (store) return store;
        store = [WKWebsiteDataStore dataStoreForIdentifier:identifier];
        if (store.isPersistent && [store.identifier isEqual:identifier]) {
            if (!g_named_stores) g_named_stores = [NSMutableDictionary dictionary];
            g_named_stores[identifier] = store;
            return store;
        }
    }
    return nil;
}

int myphp_ios_create_named_page(int page_id, int scriptless, const char *uuid) {
    WKWebsiteDataStore *store = named_web_store(uuid);
    if (!store) return 0;
    create_web_page(page_id, YES, scriptless != 0, 0, store);
    return 1;
}

static NSMutableIndexSet *g_cleared_stores;
static NSMutableIndexSet *g_failed_clears;

int myphp_ios_clear_named_store(int ticket, const char *uuid) {
    WKWebsiteDataStore *store = named_web_store(uuid);
    if (!store) return 0;
    NSUUID *identifier = [[NSUUID alloc] initWithUUIDString:@(uuid)];
    // Enqueue behind the last view's detach. Never export cookie values.
    dispatch_async(dispatch_get_main_queue(), ^{
        if (!web_checkpoint_clear(identifier)) {
            if (!g_failed_clears) g_failed_clears = [NSMutableIndexSet indexSet];
            [g_failed_clears addIndex:ticket];
            phone_wake();
            return;
        }
        [store removeDataOfTypes:WKWebsiteDataStore.allWebsiteDataTypes modifiedSince:NSDate.distantPast
            completionHandler:^{
                [g_named_stores removeObjectForKey:identifier];
                if (!g_cleared_stores) g_cleared_stores = [NSMutableIndexSet indexSet];
                [g_cleared_stores addIndex:ticket];
                phone_wake();
            }];
    });
    return 1;
}

int myphp_ios_store_cleared(int ticket) {
    if ([g_failed_clears containsIndex:ticket]) {
        [g_failed_clears removeIndex:ticket];
        return -1;
    }
    if (![g_cleared_stores containsIndex:ticket]) return 0;
    [g_cleared_stores removeIndex:ticket];
    return 1;
}

int myphp_ios_isolated_url_mode(void) {
    if (web_isolated_urls_available()) return 2;
    if (web_ios26_system_location()) return 3;
    return web_ios26() ? 1 : 0;
}

void myphp_ios_set_user_scripts(int page_id, const char **scripts, const int *all_frames, int count) {
    NSMutableArray<WKUserScript *> *list = [NSMutableArray array];
    for (int i = 0; i < count; i++) {
        NSString *src = scripts[i] ? [NSString stringWithUTF8String:scripts[i]] : @"";
        BOOL mainOnly = !(all_frames && all_frames[i]);
        [list addObject:[[WKUserScript alloc] initWithSource:src injectionTime:WKUserScriptInjectionTimeAtDocumentStart forMainFrameOnly:mainOnly]];
    }
    dispatch_async(dispatch_get_main_queue(), ^{
        WKWebView *wv = g_webviews[@(page_id)];
        if (wv && !g_navigation[@(page_id)].isolated) {
            WKUserContentController *ucc = wv.configuration.userContentController;
            [ucc removeAllUserScripts];
            for (WKUserScript *s in list) { [ucc addUserScript:s]; }
        }
    });
}

// Main queue only. Do not drain another page or discard a process-loss
// notification while the page itself still has a PHP owner.
static void discard_page_messages(int page_id) {
    MyphpWebMsg **slot = &g_web_msg_first;
    g_web_msg_last = NULL;
    while (*slot) {
        MyphpWebMsg *m = *slot;
        if (m->page_id == page_id) {
            *slot = m->next;
            free(m->msg);
            free(m);
        } else {
            g_web_msg_last = m;
            slot = &m->next;
        }
    }
}

void myphp_ios_destroy_web_view(int page_id) {
    dispatch_async(dispatch_get_main_queue(), ^{
        WKWebView *wv = g_webviews[@(page_id)];
        if (wv) {
            [g_navigation[@(page_id)].historyViewport removeFromSuperview];
            [g_navigation[@(page_id)] detach:wv];
            [g_navigation removeObjectForKey:@(page_id)];
            [wv removeFromSuperview];
            [g_webviews removeObjectForKey:@(page_id)];
            [g_web_input removeObjectForKey:@(page_id)];
            discard_page_messages(page_id);
            discard_page_results(page_id);
        }
    });
}

void myphp_ios_resolve_navigation(int page_id, int ticket, int allow, const char *replacement) {
    NSString *html = replacement ? [NSString stringWithUTF8String:replacement] : nil;
    dispatch_async(dispatch_get_main_queue(), ^{
        MyphpWebNavigation *nav = g_navigation[@(page_id)];
        if (html) {
            [nav reissue:html ticket:ticket inView:g_webviews[@(page_id)]];
        } else {
            [nav decide:ticket allow:allow];
        }
    });
}

// PHP runs on the main thread. Preserve the order of queued create/load/zoom
// commands, but let consecutive zoom steps read the last request immediately.
static NSMutableDictionary<NSNumber *, NSNumber *> *g_pending_zoom;
void myphp_ios_set_page_zoom(int page_id, double factor) {
    if (!isfinite(factor) || factor <= 0) return;
    if (!g_pending_zoom) g_pending_zoom = [NSMutableDictionary dictionary];
    NSNumber *key = @(page_id);
    g_pending_zoom[key] = @(factor);
    dispatch_async(dispatch_get_main_queue(), ^{
        WKWebView *view = g_webviews[key];
        if (view && view.pageZoom != factor) view.pageZoom = factor;
        if (g_pending_zoom[key].doubleValue == factor) [g_pending_zoom removeObjectForKey:key];
    });
}

double myphp_ios_page_zoom(int page_id) {
    NSNumber *pending = g_pending_zoom[@(page_id)];
    if (pending) return pending.doubleValue;
    WKWebView *view = g_webviews[@(page_id)];
    return view ? view.pageZoom : 1.0;
}

// Called on the phone loop's main thread. Results only return through the
// native event queue, including advances through already known ranges.
int myphp_ios_find(int page_id, int ticket, const char *text, int match_case, int backward, int next) {
    MyphpWebNavigation *nav = g_navigation[@(page_id)];
    if (!nav.isolated || nav.terminated || !nav.committed || !text) return 0;
    NSString *query = [NSString stringWithUTF8String:text];
    if (!query.length) return 0;
    MyphpWebFind *find = nav.find;
    if (next && find.ready && find.matchCase == match_case && [query isEqualToString:find.query]) {
        [find advance:backward ticket:ticket];
        return 1;
    }
    [nav stopFind];
    find = [MyphpWebFind new];
    find.send = nav.send;
    find.query = query;
    find.matchCase = match_case;
    find.backward = backward;
    find.ticket = ticket;
    if (![find start:g_webviews[@(page_id)]]) return 0;
    nav.find = find;
    return 1;
}

void myphp_ios_stop_find(int page_id) {
    [g_navigation[@(page_id)] stopFind];
}

void myphp_ios_stop_capture(int page_id, int kind) {
    MyphpWebNavigation *nav = g_navigation[@(page_id)];
    if (!nav.isolated || (kind != 0 && kind != 1)) return;
    nav.mediaPrompts &= ~(1 << kind);
    [nav stopBlockedCapture];
}

// A snapshot of WebKit's current trust, never a new connection or an exception.
char *myphp_ios_certificate_chain(int page_id, const char *address) {
    if (@available(iOS 18.0, *)) {
        WKWebView *view = g_webviews[@(page_id)];
        MyphpWebNavigation *nav = g_navigation[@(page_id)];
        if (!address || !view || !nav.isolated || nav.terminated || nav.pending || nav.provisional ||
            nav.starting || view.loading || !view.hasOnlySecureContent || !nav.secureContent.boolValue ||
            ![nav.committed isEqual:view.URL] || ![view.URL.absoluteString isEqualToString:@(address)] ||
            ![view.URL.scheme.lowercaseString isEqual:@"https"] || !view.serverTrust) return NULL;
        NSArray *chain = CFBridgingRelease(SecTrustCopyCertificateChain(view.serverTrust));
        if (chain.count == 0 || chain.count > 16) return NULL;
        NSMutableArray *result = [NSMutableArray arrayWithCapacity:chain.count];
        for (id item in chain) {
            SecCertificateRef cert = (__bridge SecCertificateRef)item;
            NSData *der = CFBridgingRelease(SecCertificateCopyData(cert));
            NSDate *start = CFBridgingRelease(SecCertificateCopyNotValidBeforeDate(cert));
            NSDate *end = CFBridgingRelease(SecCertificateCopyNotValidAfterDate(cert));
            NSString *subject = CFBridgingRelease(SecCertificateCopySubjectSummary(cert));
            if (!der.length || der.length > 1048576 || !start || !end || subject.length > 2048) return NULL;
            unsigned char digest[CC_SHA256_DIGEST_LENGTH];
            CC_SHA256(der.bytes, (CC_LONG)der.length, digest);
            NSMutableString *hex = [NSMutableString stringWithCapacity:64];
            for (unsigned int i = 0; i < sizeof(digest); i++) [hex appendFormat:@"%02X", digest[i]];
            [result addObject:@{@"subject":subject ?: @"", @"sha256":hex,
                @"notBefore":@((long long)start.timeIntervalSince1970),
                @"notAfter":@((long long)end.timeIntervalSince1970)}];
        }
        NSData *json = [NSJSONSerialization dataWithJSONObject:result options:0 error:nil];
        return json ? strdup([[NSString alloc] initWithData:json encoding:NSUTF8StringEncoding].UTF8String) : NULL;
    }
    return NULL;
}

int myphp_ios_media_context(int page_id, const char *address, int *policy) {
    MyphpWebNavigation *nav = g_navigation[@(page_id)];
    int context = [nav mediaContext:g_webviews[@(page_id)] address:@(address)];
    *policy = context ? nav.mediaPrompts : 0;
    return context;
}

int myphp_ios_popup_context(int page_id, const char *url) {
    return [g_navigation[@(page_id)] popupContextForAddress:@(url)];
}

int myphp_ios_allow_popup(int page_id, int context) {
    return [g_navigation[@(page_id)] allowPopup:context];
}

int myphp_ios_change_media(int page_id, int context, int policy) {
    return [g_navigation[@(page_id)] changeMedia:policy context:context];
}

int myphp_ios_cancel_download(int page_id, int identifier) {
    return [g_navigation[@(page_id)] cancelTransfer:identifier];
}

int myphp_ios_defer_download(int page_id, int identifier) {
    MyphpWebDownload *job = g_navigation[@(page_id)].download;
    return identifier > 0 && job.identifier == identifier && [job defer];
}

int myphp_ios_control_download(int page_id, int identifier, int resume) {
    return [g_navigation[@(page_id)] controlTransfer:identifier resume:resume != 0 inView:g_webviews[@(page_id)]];
}

int myphp_ios_print(int page_id, const char *target) {
    MyphpWebNavigation *nav = g_navigation[@(page_id)];
    WKWebView *view = g_webviews[@(page_id)];
    UIViewController *root = view.window.rootViewController;
    if (!target || !root || root.presentedViewController || ![nav.address isEqual:@(target)] ||
        ![nav secureFileContext:view] || nav.upload || nav.download || nav.printer ||
        !UIPrintInteractionController.isPrintingAvailable) return 0;
    UIPrintInteractionController *print = UIPrintInteractionController.sharedPrintController;
    UIViewPrintFormatter *formatter = view.viewPrintFormatter;
    if (!formatter || print.printFormatter) return 0;
    UIPrintInfo *info = UIPrintInfo.printInfo;
    info.jobName = view.URL.host;
    info.outputType = UIPrintInfoOutputGeneral;
    print.printInfo = info;
    print.printFormatter = formatter;
    nav.printer = print;
    __weak MyphpWebNavigation *owner = nav;
    UIPrintInteractionCompletionHandler done = ^(UIPrintInteractionController *controller, BOOL completed, NSError *error) {
        if (owner.printer == controller && controller.printFormatter == formatter) {
            controller.printFormatter = nil;
            owner.printer = nil;
        }
    };
    CGRect anchor = CGRectMake(CGRectGetMidX(view.bounds), CGRectGetMinY(view.bounds), 1, 1);
    BOOL shown = UIDevice.currentDevice.userInterfaceIdiom == UIUserInterfaceIdiomPad
        ? [print presentFromRect:anchor inView:view animated:YES completionHandler:done]
        : [print presentAnimated:YES completionHandler:done];
    if (!shown) done(print, NO, nil);
    return shown;
}

void myphp_ios_save_pdf(int page_id, const char *target) {
    [g_navigation[@(page_id)] savePDF:@(target) inView:g_webviews[@(page_id)]];
}

void myphp_ios_export_download(int page_id, const char *target) {
    NSString *url = [NSString stringWithUTF8String:target];
    dispatch_async(dispatch_get_main_queue(), ^{
        [g_navigation[@(page_id)] downloadURL:url inView:g_webviews[@(page_id)]];
    });
}

void myphp_ios_content_modes(int page_id, const char *modes) {
    NSData *data = [@(modes) dataUsingEncoding:NSUTF8StringEncoding];
    dispatch_async(dispatch_get_main_queue(), ^{
        MyphpWebNavigation *nav = g_navigation[@(page_id)];
        if (!nav.isolated) return;
        NSDictionary *values = [NSJSONSerialization JSONObjectWithData:data options:0 error:nil];
        if ([values isKindOfClass:NSDictionary.class] && values.count <= 64) nav.contentModes = values;
    });
}

void myphp_ios_link_menu(int page_id, const char *open, const char *new_tab, const char *background, const char *copy) {
    NSArray *labels = @[@(open), @(new_tab), @(background), @(copy)];
    dispatch_async(dispatch_get_main_queue(), ^{
        MyphpWebNavigation *nav = g_navigation[@(page_id)];
        if (!nav.isolated) return;
        ++nav.linkGeneration;
        nav.linkLabels = labels;
        // WebKit only asks its public context-menu delegate with this
        // interaction enabled. That delegate supplies no preview provider.
        nav.mediaView.allowsLinkPreview = YES;
    });
}

void myphp_ios_link_download_label(int page_id, const char *label) {
    NSString *title = @(label);
    dispatch_async(dispatch_get_main_queue(), ^{
        MyphpWebNavigation *nav = g_navigation[@(page_id)];
        if (!nav.isolated || nav.linkLabels.count != 4) return;
        ++nav.linkGeneration;
        nav.linkLabels = [nav.linkLabels arrayByAddingObject:title];
    });
}

void myphp_ios_repost_prompt(int page_id, const char *message, const char *cancel, const char *send) {
    NSString *body = @(message), *negative = @(cancel), *positive = @(send);
    dispatch_async(dispatch_get_main_queue(), ^{
        MyphpWebNavigation *nav = g_navigation[@(page_id)];
        if (nav.isolated && body.length && negative.length && positive.length && ![negative isEqual:positive])
            nav.repostLabels = @[body, negative, positive];
    });
}

void myphp_ios_enable_file_uploads(int page_id) {
    dispatch_async(dispatch_get_main_queue(), ^{
        MyphpWebNavigation *nav = g_navigation[@(page_id)];
        if (nav.isolated) nav.allowsFileUploads = YES;
    });
}

void myphp_ios_favicon_requests(int page_id, int enabled) {
    dispatch_async(dispatch_get_main_queue(), ^{
        MyphpWebNavigation *nav = g_navigation[@(page_id)];
        if (!nav.isolated) return;
        nav.faviconRequests = enabled != 0;
        ++nav.iconGeneration;
    });
}

void myphp_ios_enable_history_swipes(int page_id) {
    dispatch_async(dispatch_get_main_queue(), ^{
        [g_navigation[@(page_id)] enableHistorySwipes];
    });
}

void myphp_ios_allow_download_redirects(int page_id) {
    dispatch_async(dispatch_get_main_queue(), ^{
        g_navigation[@(page_id)].allowsSameOriginDownloadRedirects = YES;
    });
}

void myphp_ios_allow_cross_frames(int page_id) {
    dispatch_async(dispatch_get_main_queue(), ^{
        g_navigation[@(page_id)].allowsCrossOriginFrames = YES;
    });
}

void myphp_ios_form_return_limit(int page_id, int limit) {
    if (limit < 1 || limit > 3) return;
    dispatch_async(dispatch_get_main_queue(), ^{
        g_navigation[@(page_id)].formReturnLimit = limit;
    });
}

void myphp_ios_allow_form_return(int page_id) {
    dispatch_async(dispatch_get_main_queue(), ^{
        g_navigation[@(page_id)].allowsFormReturn = YES;
    });
}

void myphp_ios_allow_cross_redirects(int page_id) {
    dispatch_async(dispatch_get_main_queue(), ^{
        g_navigation[@(page_id)].allowsCrossOriginRedirects = YES;
    });
}

void myphp_ios_show_history_hosts(int page_id) {
    dispatch_async(dispatch_get_main_queue(), ^{
        g_navigation[@(page_id)].showHistoryHosts = YES;
    });
}

void myphp_ios_navigate(int page_id, int action) {
    dispatch_async(dispatch_get_main_queue(), ^{
        WKWebView *wv = g_webviews[@(page_id)];
        MyphpWebNavigation *nav = g_navigation[@(page_id)];
        if (action == 5) {
            [nav stop:wv];
            return;
        }
        if (action == 1 || action == 2) {
            if (nav && ![nav traverse:wv forward:action == 2]) {
                // A stale or unsupported item starts no load and produces no KVO.
                nav.send(@[@"state", @(wv.loading), @(wv.canGoBack), @(wv.canGoForward)]);
            }
            return;
        }
        [nav decide:nav.ticket allow:NO];
        nav.stopped = NO;
        if (action == 3 || action == 4) [nav reload:wv fromOrigin:action == 4];
    });
}

void myphp_ios_load_url(int page_id, const char *url) {
    if (!url) return;
    NSString *u = [NSString stringWithUTF8String:url];
    dispatch_async(dispatch_get_main_queue(), ^{
        WKWebView *wv = g_webviews[@(page_id)];
        if (wv) {
            NSURL *nsUrl = u ? [NSURL URLWithString:u] : nil;
            if (g_navigation[@(page_id)].isolated && web_https(nsUrl) && !nsUrl.path.length) {
                NSURLComponents *parts = [NSURLComponents componentsWithURL:nsUrl resolvingAgainstBaseURL:NO];
                parts.path = @"/";
                nsUrl = parts.URL;
            }
            [g_navigation[@(page_id)] loadURL:nsUrl inView:wv];
        }
    });
}

void myphp_ios_load_html(int page_id, const char *html, const char *base_url) {
    if (!html) return;
    NSString *h = [NSString stringWithUTF8String:html];
    NSString *b = base_url ? [NSString stringWithUTF8String:base_url] : @"";
    dispatch_async(dispatch_get_main_queue(), ^{
        WKWebView *wv = g_webviews[@(page_id)];
        if (wv) {
            NSURL *nsBase = b.length > 0 ? [NSURL URLWithString:b] : nil;
            [g_navigation[@(page_id)] loadHTML:h base:nsBase inView:wv];
        }
    });
}

void myphp_ios_eval_js(int page_id, const char *script) {
    if (!script) return;
    NSString *s = [NSString stringWithUTF8String:script];
    NSUInteger generation = g_navigation[@(page_id)].processGeneration;
    dispatch_async(dispatch_get_main_queue(), ^{
        WKWebView *wv = g_webviews[@(page_id)];
        MyphpWebNavigation *nav = g_navigation[@(page_id)];
        if (wv && !nav.terminated && nav.processGeneration == generation) {
            [wv evaluateJavaScript:s completionHandler:nil];
        }
    });
}

typedef struct MyphpEvalResult {
    int page_id, call_id;
    char *val;
    char *err;
    struct MyphpEvalResult *next;
} MyphpEvalResult;
static MyphpEvalResult *g_eval_first = NULL, *g_eval_last = NULL;

// PHP stops waiting when the page closes or its process ends. Discard its unclaimed results and
// reject completions arriving after teardown, without touching other pages.
static void discard_page_results(int page_id) {
    MyphpEvalResult **slot = &g_eval_first;
    g_eval_last = NULL;
    while (*slot) {
        MyphpEvalResult *r = *slot;
        if (r->page_id == page_id) {
            *slot = r->next;
            free(r->val);
            free(r->err);
            free(r);
        } else {
            g_eval_last = r;
            slot = &r->next;
        }
    }
}

static void push_eval_result(int page_id, int call_id, const char *val, const char *err) {
    if (!g_webviews[@(page_id)]) return;
    MyphpEvalResult *r = malloc(sizeof(MyphpEvalResult));
    r->page_id = page_id;
    r->call_id = call_id;
    r->val = val ? strdup(val) : NULL;
    r->err = err ? strdup(err) : NULL;
    r->next = NULL;
    if (g_eval_last) g_eval_last->next = r; else g_eval_first = r;
    g_eval_last = r;
    request_update();
}

// The top of the visible viewport only; never draw another view or background page.
int myphp_ios_thumbnail(int page_id, const char *target, int call_id) {
    MyphpWebNavigation *nav = g_navigation[@(page_id)];
    WKWebView *view = g_webviews[@(page_id)];
    if (!target || ![nav.address isEqual:@(target)] || ![nav secureFileContext:view] || view.loading) return 0;
    CGRect rect = view.bounds;
    if (CGRectIsEmpty(rect)) return 0;
    rect.size.height = MIN(rect.size.height, rect.size.width * 0.65);
    WKSnapshotConfiguration *config = [WKSnapshotConfiguration new];
    config.rect = rect;
    config.snapshotWidth = @(MIN(rect.size.width, 320.0 / MAX(1, view.traitCollection.displayScale)));
    NSUInteger generation = nav.processGeneration, document = nav.linkGeneration;
    NSString *address = nav.address;
    [view takeSnapshotWithConfiguration:config completionHandler:^(UIImage *image, NSError *error) {
        MyphpWebNavigation *live = g_navigation[@(page_id)];
        if (!live || live.processGeneration != generation) return;
        BOOL valid = !error && image.CGImage && CGImageGetWidth(image.CGImage) <= 322
            && CGImageGetHeight(image.CGImage) <= 212 && live == nav && live.linkGeneration == document
            && [live.address isEqual:address] && !view.loading && [live secureFileContext:view];
        NSData *jpg = valid ? UIImageJPEGRepresentation(image, 0.8) : nil;
        NSString *value = jpg.length && jpg.length <= 98304 ? [jpg base64EncodedStringWithOptions:0] : @"";
        push_eval_result(page_id, call_id, value.UTF8String, NULL);
    }];
    return 1;
}

// One read-only client-world operation, not page script, IPC or HTML replay.
int myphp_ios_article(int page_id, const char *target, int call_id) {
    MyphpWebNavigation *nav = g_navigation[@(page_id)];
    WKWebView *view = g_webviews[@(page_id)];
    if (!target || ![nav.address isEqual:@(target)] || ![nav secureFileContext:view] || nav.showingPDF) return 0;
    NSUInteger generation = nav.processGeneration, document = nav.linkGeneration;
    NSString *address = nav.address;
    NSString *source =
        @"if (location.href !== expected || document.contentType !== 'text/html') return '';"
         "const root = document.querySelector('article') || document.querySelector('main,[role=main]') || document.body;"
         "if (!root) return '';"
         "const rows = []; let size = 0, prose = 0, seen = 0;"
         "for (const el of root.querySelectorAll('h1,h2,h3,p,blockquote,pre,li')) {"
         " if (++seen > 2048 || rows.length >= 512 || size >= 98304) return '';"
         " if (el.closest('nav,footer,aside,form,dialog,[hidden],[inert],[aria-hidden=true],[contenteditable]')"
         " || el.querySelector('p,li,pre,input,textarea,select,[contenteditable]') || !el.checkVisibility({visibilityProperty:true,opacityProperty:true})) continue;"
         " const text = el.innerText.trim();"
         " if (!text || text.includes('\\u0000')) continue;"
         " size += text.length; if (size > 98304 || text.length > 8192) return '';"
         " if (el.tagName === 'P') prose += text.length;"
         " rows.push(text);"
         "}"
         "return prose >= 60 ? JSON.stringify(rows) : '';";
    [view callAsyncJavaScript:source arguments:@{@"expected":address} inFrame:nil
        inContentWorld:WKContentWorld.defaultClientWorld completionHandler:^(id result, NSError *error) {
            MyphpWebNavigation *live = g_navigation[@(page_id)];
            if (!live || live.processGeneration != generation) return;
            BOOL valid = !error && live == nav && live.linkGeneration == document && [live.address isEqual:address]
                && [live secureFileContext:g_webviews[@(page_id)]] && [result isKindOfClass:NSString.class]
                && [result length] <= 196608;
            push_eval_result(page_id, call_id, valid ? [result UTF8String] : "", NULL);
        }];
    return 1;
}

void myphp_ios_call_async(int page_id, const char *body, int call_id) {
    NSString *b = body ? [NSString stringWithUTF8String:body] : @"";
    NSUInteger generation = g_navigation[@(page_id)].processGeneration;
    dispatch_async(dispatch_get_main_queue(), ^{
        WKWebView *wv = g_webviews[@(page_id)];
        MyphpWebNavigation *nav = g_navigation[@(page_id)];
        if (!wv || nav.terminated || nav.processGeneration != generation) return; // close or gone ends the PHP wait.
        [wv callAsyncJavaScript:b arguments:nil inFrame:nil inContentWorld:[WKContentWorld pageWorld] completionHandler:^(id result, NSError *error) {
            if (g_navigation[@(page_id)].processGeneration != generation) return;
            if (error) {
                NSString *msg = error.userInfo[@"WKJavaScriptExceptionMessage"] ?: error.localizedDescription;
                push_eval_result(page_id, call_id, NULL, [msg UTF8String]);
            } else {
                NSString *str = [result isKindOfClass:[NSString class]] ? (NSString *)result : (result ? [result description] : @"");
                push_eval_result(page_id, call_id, [str UTF8String], NULL);
            }
        }];
    });
}

int myphp_ios_poll_eval_result(int call_id, char **out_val, char **out_err) {
    int found = 0;
    MyphpEvalResult *prev = NULL, *cur = g_eval_first;
    while (cur) {
        if (cur->call_id == call_id) {
            if (prev) prev->next = cur->next; else g_eval_first = cur->next;
            if (g_eval_last == cur) g_eval_last = prev;
            if (out_val) *out_val = cur->val; else free(cur->val);
            if (out_err) *out_err = cur->err; else free(cur->err);
            free(cur);
            found = 1;
            break;
        }
        prev = cur;
        cur = cur->next;
    }
    return found;
}

void myphp_ios_web_input(int page_id, const double *rects, int count) {
    NSData *regions = rects && count > 0 ? [NSData dataWithBytes:rects length:sizeof(double) * 4 * count] : nil;
    dispatch_async(dispatch_get_main_queue(), ^{
        if (!g_webviews[@(page_id)]) return;
        if (!regions) { [g_web_input removeObjectForKey:@(page_id)]; return; }
        if (!g_web_input) g_web_input = [NSMutableDictionary dictionary];
        g_web_input[@(page_id)] = regions;
    });
}

static BOOL web_takes_point(NSData *regions, CGPoint point) {
    const double *r = regions.bytes;
    NSUInteger n = regions.length / (4 * sizeof(double));
    if (!n || !CGRectContainsPoint(CGRectMake(r[0], r[1], r[2], r[3]), point)) return NO;
    for (NSUInteger i = 1; i < n; ++i) {
        r += 4;
        if (CGRectContainsPoint(CGRectMake(r[0], r[1], r[2], r[3]), point)) return NO;
    }
    return YES;
}

// Synchronous on the UI thread. Validate both endpoints before modifying either.
// Keep the original WKWebView, website data store, delegates and history viewport.
int myphp_ios_move_page(int page_id, int from, int to) {
    MyphpSceneHost *source = scene_hosts[@(from)], *target = scene_hosts[@(to)];
    if (!source || !target || source == target || !source->window || !target->window ||
        !target->view.superview || target->window.rootViewController.presentedViewController ||
        source->window.rootViewController.presentedViewController) return 0;
    WKWebView *view = g_webviews[@(page_id)];
    MyphpWebNavigation *nav = g_navigation[@(page_id)];
    UIView *surface = nav.historyViewport ?: view;
    if (!view || !nav.isolated || nav.terminated || nav.stopped || nav.pending || nav.provisional ||
        nav.starting || nav.repost || nav.upload || nav.download || nav.printer || nav.popup ||
        nav.mediaPrompts || nav.historyCard || nav.swipeNavigation || nav.waitingScroll ||
        view.hidden || view.loading || view.window != source->window || surface.superview != source->view.superview ||
        !nav.committed || ![nav.committed isEqual:view.URL] ||
        view.cameraCaptureState != WKMediaCaptureStateNone || view.microphoneCaptureState != WKMediaCaptureStateNone)
        return 0;
    [view endEditing:YES];
    [nav resetMedia];
    [nav stopFind];
    [nav cancelHistorySwipe];
    [g_web_input removeObjectForKey:@(page_id)];
    surface.hidden = YES;
    view.hidden = YES;
    target->view.opaque = NO;
    target->view.backgroundColor = UIColor.clearColor;
    [target->view.superview insertSubview:surface belowSubview:target->view];
    update_host(source);
    update_host(target);
    return 1;
}

void myphp_ios_place_web_view(int page_id, float x, float y, float w, float h, int visible) {
    MyphpSceneHost *host = current_host();
    dispatch_async(dispatch_get_main_queue(), ^{
        WKWebView *wv = g_webviews[@(page_id)];
        if (wv) {
            MyphpWebNavigation *nav = g_navigation[@(page_id)];
            UIView *surface = nav.historyViewport ?: wv;
            if (host->token && (!host->window || surface.superview != host->view.superview)) return;
            if (!visible || w <= 0 || h <= 0) {
                [nav cancelHistorySwipe];
                surface.hidden = YES;
                wv.hidden = YES;
                [g_navigation[@(page_id)] resetMedia];
                [g_navigation[@(page_id)] cancelFileActions];
                [g_navigation[@(page_id)] cancelRepost];
            } else {
                CGRect frame = CGRectMake(x, y, w, h);
                if (!CGRectEqualToRect(surface.frame, frame)) {
                    [nav cancelHistorySwipe];
                    surface.frame = frame;
                    if (surface != wv) wv.frame = surface.bounds;
                }
                surface.hidden = NO;
                wv.hidden = NO;
                if (host->view && surface.superview == host->view.superview) [surface.superview insertSubview:surface belowSubview:host->view];
            }
        }
    });
}

// The next message a page sent, whole, or NULL: PHP copies it and frees it with myphp_ios_free_web_message.
char *myphp_ios_poll_page_event(int *out_page_id, int *out_native) {
    char *msg = NULL;
    MyphpWebMsg *m = g_web_msg_first;
    if (m) {
        g_web_msg_first = m->next;
        if (!g_web_msg_first) g_web_msg_last = NULL;
        *out_page_id = m->page_id;
        *out_native = m->native;
        msg = m->msg;
        free(m);
    }
    return msg;
}

void myphp_ios_free_web_message(char *msg) {
    free(msg);
}

// The system services PHP asks for on the main thread as UIKit requires
// (src/Platform/iOS/*.php): the appearance, the clipboard, a URL opened, the idle timer, an SF Symbol's pixels.
static volatile int g_is_dark = 0;

int myphp_ios_is_dark(void) {
    return g_is_dark;
}

// How many times larger than the default the user's text is (Dynamic Type, Settings > Display > Text Size):
// the body style's size over its default 17 points, as UIKit scales every style (Preferences::$textScale).
float myphp_ios_text_scale(void) {
    return (float)([UIFont preferredFontForTextStyle:UIFontTextStyleBody].pointSize / 17.0);
}

// Settings > Accessibility > Motion > Reduce Motion (Preferences::$reduceMotion).
int myphp_ios_reduce_motion(void) {
    return UIAccessibilityIsReduceMotionEnabled() ? 1 : 0;
}

static void update_is_dark(UITraitCollection *tc) {
    g_is_dark = tc.userInterfaceStyle == UIUserInterfaceStyleDark ? 1 : 0;
}

// The pasteboard's text, strdup'ed (myphp_ios_free_string frees it); NULL for none.
char *myphp_ios_clipboard_get_text(void) {
    char *out = NULL;
    NSString *s = [UIPasteboard generalPasteboard].string;
    if (s) out = strdup([s UTF8String]);
    return out;
}

void myphp_ios_clipboard_set_text(const char *text) {
    NSString *s = text ? [NSString stringWithUTF8String:text] : @"";
    [UIPasteboard generalPasteboard].string = s;
}

uint8_t *myphp_ios_clipboard_get_image(int *out_len) {
    uint8_t *out = NULL;
    int len = 0;
    UIImage *img = [UIPasteboard generalPasteboard].image;
    if (img) {
        NSData *png = UIImagePNGRepresentation(img);
        if (png && png.length > 0) {
            len = (int)png.length;
            out = malloc((size_t)len);
            if (out) memcpy(out, png.bytes, (size_t)len);
        }
    }
    if (out_len) *out_len = len;
    return out;
}

void myphp_ios_clipboard_set_image(const uint8_t *png, int len) {
    if (!png || len <= 0) return;
    NSData *data = [NSData dataWithBytes:png length:(NSUInteger)len];
    UIImage *img = [UIImage imageWithData:data];
    if (img) [UIPasteboard generalPasteboard].image = img;
}

void myphp_ios_free_string(char *s) {
    free(s);
}

void myphp_ios_open_url(const char *url) {
    NSURL *u = url ? [NSURL URLWithString:[NSString stringWithUTF8String:url]] : nil;
    if (!u) return;
    dispatch_async(dispatch_get_main_queue(), ^{
        [[UIApplication sharedApplication] openURL:u options:@{} completionHandler:nil];
    });
}

// The app's appearance over the system's (Theme::setSource): the window's interface style, 0 the system's, 1 light,
// 2 dark, so that UIKit's own views (the glass) follow it. On the main queue, after the frame: UIKit asserts when a
// window's traits change from another thread or inside a Core Animation commit.
void myphp_ios_set_interface_style(int style) {
    MyphpSceneHost *host = current_host();
    dispatch_async(dispatch_get_main_queue(), ^{
        host->window.overrideUserInterfaceStyle = (UIUserInterfaceStyle)style;
    });
}

void myphp_ios_set_idle_timer_disabled(int disabled) {
    dispatch_async(dispatch_get_main_queue(), ^{
        [UIApplication sharedApplication].idleTimerDisabled = disabled ? YES : NO;
    });
}

int myphp_ios_symbol_exists(const char *name) {
    NSString *n = name ? [NSString stringWithUTF8String:name] : @"";
    int has = 0;
    has = [UIImage systemImageNamed:n] != nil ? 1 : 0;
    return has;
}

// The SF Symbol name at size points and weight (NSFontWeight, -0.8 ultralight to 0.62 black, as Platform\Symbols
// takes it), in color rgb, rendered at scale: its width and height in pixels into out_w/out_h, its premultiplied
// RGBA pixels into out, the byte count they take, or 0 when the symbol does not exist or out is too small.
int myphp_ios_draw_symbol(const char *name, float size, float weight, int rgb, float scale, int *out_w, int *out_h, uint8_t *out, int max_bytes) {
    NSString *n = name ? [NSString stringWithUTF8String:name] : @"";
    int bytes = 0;
    // NSFontWeight to UIImageSymbolWeight, the nearest of ultralight -0.8, thin -0.6, light -0.4, regular 0, medium 0.23, semibold 0.3, bold 0.4, heavy 0.56, black 0.62
    static const float weights[] = {-0.8f, -0.6f, -0.4f, 0.0f, 0.23f, 0.3f, 0.4f, 0.56f, 0.62f};
    int w_index = 0;
    for (int i = 1; i < 9; i++) { if (fabsf(weights[i] - weight) < fabsf(weights[w_index] - weight)) w_index = i; }
    UIImageSymbolWeight symbolWeight = (UIImageSymbolWeight)(w_index + 1);
    UIImageSymbolConfiguration *conf = [UIImageSymbolConfiguration configurationWithPointSize:size weight:symbolWeight];
    UIImage *img = [UIImage systemImageNamed:n withConfiguration:conf];
    if (!img) return 0;
    UIColor *color = [UIColor colorWithRed:((rgb >> 16) & 255) / 255.0 green:((rgb >> 8) & 255) / 255.0 blue:(rgb & 255) / 255.0 alpha:1.0];
    img = [img imageWithTintColor:color renderingMode:UIImageRenderingModeAlwaysOriginal];
    int w = (int)ceil(img.size.width * scale), h = (int)ceil(img.size.height * scale);
    if (w <= 0 || h <= 0 || w * h * 4 > max_bytes) return 0;
    CGColorSpaceRef cs = CGColorSpaceCreateDeviceRGB();
    CGContextRef ctx = CGBitmapContextCreate(out, w, h, 8, w * 4, cs, kCGImageAlphaPremultipliedLast | kCGBitmapByteOrder32Big);
    CGColorSpaceRelease(cs);
    if (!ctx) return 0;
    memset(out, 0, w * h * 4);
    UIGraphicsPushContext(ctx);
    CGContextTranslateCTM(ctx, 0, h);
    CGContextScaleCTM(ctx, scale, -scale);
    [img drawInRect:CGRectMake(0, 0, img.size.width, img.size.height)];
    UIGraphicsPopContext();
    CGContextRelease(ctx);
    *out_w = w; *out_h = h; bytes = w * h * 4;
    return bytes;
}

// What the field with the keyboard asks of it (TextField's keyboardType(), submitLabel(), textContentType(),
// textInputAutocapitalization(); a SecureField's secure entry), PHP's (iOS\Window::keyboardTraits): the view answers
// UITextInputTraits with it, and the keyboard reloads when it changes while it is up.

// TextContentType's cases, by name, as UIKit's content types
static UITextContentType myphp_content_type(NSString *name) {
    static NSDictionary<NSString *, UITextContentType> *types;
    static dispatch_once_t once;
    dispatch_once(&once, ^{
        types = @{
            @"username": UITextContentTypeUsername, @"password": UITextContentTypePassword, @"newPassword": UITextContentTypeNewPassword,
            @"oneTimeCode": UITextContentTypeOneTimeCode, @"emailAddress": UITextContentTypeEmailAddress,
            @"telephoneNumber": UITextContentTypeTelephoneNumber, @"name": UITextContentTypeName, @"givenName": UITextContentTypeGivenName,
            @"familyName": UITextContentTypeFamilyName, @"URL": UITextContentTypeURL,
            @"streetAddressLine1": UITextContentTypeStreetAddressLine1, @"streetAddressLine2": UITextContentTypeStreetAddressLine2,
            @"addressCity": UITextContentTypeAddressCity, @"addressState": UITextContentTypeAddressState, @"postalCode": UITextContentTypePostalCode
        };
    });
    return name ? types[name] : nil;
}

void myphp_ios_set_text_traits(int keyboard, int return_key, int autocapitalization, int secure, const char *content_type, int autocorrection) {
    NSString *content = content_type ? [NSString stringWithUTF8String:content_type] : nil; // copied before PHP's string goes
    MyphpSceneHost *host = current_host();
    dispatch_async(dispatch_get_main_queue(), ^{
        UITextContentType type = myphp_content_type(content);
        // Secure entry and the content type the keyboard reads only as a responder becomes first: its password AutoFill
        // (the Passwords bar, the secure keyboard) stays after reloadInputViews, on every field after a password's. A
        // UITextField's are other responders; this one view, as the field it types into changes, becomes first again.
        BOOL anew = (secure != 0) != host->secure_entry || !(type == host->content_type || [type isEqualToString:host->content_type]);
        host->keyboard_type = (UIKeyboardType)keyboard;
        host->return_key = (UIReturnKeyType)return_key;
        host->autocapitalization = (UITextAutocapitalizationType)autocapitalization;
        host->secure_entry = secure != 0;
        host->content_type = type;
        host->autocorrection = (UITextAutocorrectionType)autocorrection;
        if (host->view && [host->view isFirstResponder]) {
            if (anew) {
                // Defer becomeFirstResponder to the next run-loop turn after resignFirstResponder so UIKit / InputUI
                // tears down the old keyboard session cleanly instead of dropping the immediate re-activation.
                host->keyboard_presenting = 1;
                host->keyboard_attempt_at = CFAbsoluteTimeGetCurrent();
                [host->view resignFirstResponder];
                dispatch_async(dispatch_get_main_queue(), ^{
                    if (host->view && host->wants_keyboard && ![host->view isFirstResponder]) {
                        [host->view becomeFirstResponder];
                    }
                });
            } else {
                [host->view reloadInputViews];
            }
        }
    });
}

static void myphp_ensure_keyboard_on_main(MyphpSceneHost *host, BOOL allowRecycle) {
    if (!host->view || !host->wants_keyboard || host->viewDialog || host->sheetToken || host->sheetDismissed) return;
    if (!host->active || !host->window.isKeyWindow) return;
    double now = CFAbsoluteTimeGetCurrent();
    if (![host->view isFirstResponder]) {
        host->keyboard_presenting = 1;
        host->keyboard_attempt_at = now;
        BOOL ok = [host->view becomeFirstResponder];
        if (!ok) {
            host->keyboard_presenting = 0;
            myphp_log_line(OS_LOG_TYPE_ERROR, "[myphp-ios]", [[NSString stringWithFormat:
                @"becomeFirstResponder returned NO (hasWindow=%d keyWindow=%d sceneState=%ld)",
                host->view.window != nil, host->window.isKeyWindow, (long)host->window.windowScene.activationState] UTF8String]);
            return;
        }
        double stamp = now;
        dispatch_after(dispatch_time(DISPATCH_TIME_NOW, (int64_t)(0.7 * NSEC_PER_SEC)), dispatch_get_main_queue(), ^{
            if (host->keyboard_attempt_at == stamp && host->wants_keyboard && host->keyboard_height <= 0.0f) {
                host->keyboard_presenting = 0;
                myphp_log_line(OS_LOG_TYPE_DEFAULT, "[myphp-ios]", [[NSString stringWithFormat:
                    @"keyboard height still 0 after becomeFirstResponder (firstResponder=%d keyWindow=%d sceneState=%ld hasWindow=%d)",
                    [host->view isFirstResponder], host->window.isKeyWindow, (long)host->window.windowScene.activationState, host->view.window != nil] UTF8String]);
            }
        });
    } else if (host->keyboard_height <= 0.0f && allowRecycle && (!host->keyboard_presenting || (now - host->keyboard_attempt_at) > 0.6)) {
        // reloadInputViews never raises a dismissed software keyboard on iOS (fromBecomeFirstResponder == 0);
        // recycle first responder across a run-loop turn so UIKeyboardSceneDelegate presents it anew.
        host->keyboard_presenting = 1;
        host->keyboard_attempt_at = now;
        [host->view resignFirstResponder];
        dispatch_async(dispatch_get_main_queue(), ^{
            if (host->view && host->wants_keyboard && ![host->view isFirstResponder]) {
                [host->view becomeFirstResponder];
            }
        });
    }
}

void myphp_ios_show_keyboard(void) {
    MyphpSceneHost *host = current_host();
    host->wants_keyboard = 1;
    dispatch_async(dispatch_get_main_queue(), ^{
        myphp_ensure_keyboard_on_main(host, YES);
    });
}

void myphp_ios_hide_keyboard(void) {
    MyphpSceneHost *host = current_host();
    host->wants_keyboard = 0;
    host->keyboard_presenting = 0;
    host->keyboard_height = 0;
    dispatch_async(dispatch_get_main_queue(), ^{
        if (!host->wants_keyboard) {
            [host_controller(host).view endEditing:YES];
        }
    });
}

/* What the launcher and PHP say goes where `myphp run` reads it on both: the system log (the simulator's log stream) and
 * stderr (a device's: devicectl's --console forwards the app's stdout and stderr, never the system log; unbuffered, so a
 * line printed just before PHP dies still arrives). A line, without its newline, after its tag ("[myphp]"). */
static void myphp_log_line(os_log_type_t type, const char *tag, const char *line) {
    os_log_with_type(OS_LOG_DEFAULT, type, "%{public}s %{public}s", tag, line);
    fprintf(stderr, "%s %s\n", tag, line);
}

// PHP's output into the system log and stderr, as it comes (its own newlines)
static size_t myphp_ub_write(const char *str, size_t len) {
    os_log(OS_LOG_DEFAULT, "[myphp-ios] %{public}.*s", (int)len, str);
    fwrite(str, 1, len, stderr);
    return len;
}

// A line of the app's log (MyPHP\Logger) into the system log at its level, and stderr: verbose and debug as debug, info as info,
// warnings as default (the line says [W]), errors as errors, faults as faults, where `myphp run` reads and colors them.
void myphp_ios_log(int level, const char *message) {
    static const os_log_type_t types[] = {OS_LOG_TYPE_DEBUG, OS_LOG_TYPE_DEBUG, OS_LOG_TYPE_INFO, OS_LOG_TYPE_DEFAULT, OS_LOG_TYPE_ERROR, OS_LOG_TYPE_FAULT};
    myphp_log_line(types[level < 0 ? 0 : (level > 5 ? 5 : level)], "[myphp]", message);
}

// PHP's log (warnings, fatals: "PHP Request Startup: …"), as errors
static void myphp_log_message(const char *message, int syslog_type_int) {
    myphp_log_line(OS_LOG_TYPE_ERROR, "[myphp-ios]", message);
}

/* The INI the app runs with, as php_embed's defaults (ini_defaults, read as its configuration starts): ini_entries set
 * before php_embed_init are lost, as it sets them to its own HARDCODED_INI, and FFI was off ("FFI API is restricted by
 * the ffi.enable configuration directive") on a PHP whose php_embed.c was not patched. OPcache makes its lock file in
 * opcache.lockfile_path as it starts, /tmp by default, which a device's sandbox refuses ("Unable to create opcache lock
 * file in /tmp: Operation not permitted", exit 254; the simulator's is the Mac's): the app's own tmp, the TMPDIR
 * start_php sets before php_embed_init. Embed keeps a single request: a PHP file written just before or during
 * it would otherwise remain too new to cache. Timestamp validation stays on, and ViewFile invalidates a file on reload. */
static void myphp_ini_defaults(HashTable *configuration_hash)
{
    const char *const ini[][2] = {{"ffi.enable", "1"}, {"memory_limit", "512M"}, {"opcache.enable", "1"},
        {"opcache.lockfile_path", getenv("TMPDIR")}, {"opcache.file_update_protection", "0"}};
    for (size_t i = 0; i < sizeof ini / sizeof ini[0]; i++) {
        zval v;
        ZVAL_NEW_STR(&v, zend_string_init(ini[i][1], strlen(ini[i][1]), 1));
        zend_hash_str_update(configuration_hash, ini[i][0], strlen(ini[i][0]), &v);
    }
}

/* Where the app's PHP runs from: its bundle; on a device, for an app `myphp run` made (Info.plist's MyPHPRun), a copy
 * in its own data, Library/Application Support/myphp-run, as a device's bundle cannot be written and there myphp run
 * copies the PHP files saved since (devicectl, phoneSync): a hot reload, a hot restart (R), as Android's files. Made
 * once an install (the executable's time, which every build changes, in .myphp-install): the PHP files copied, the
 * rest linked to the bundle's, so that a file beside the code (__DIR__ . '/assets') is where the code looks. The
 * simulator's bundle myphp run writes itself. */
static NSString *myphp_run_root(NSString *bundlePath) {
#if TARGET_OS_SIMULATOR
    return bundlePath;
#else
    if (![[[NSBundle mainBundle] objectForInfoDictionaryKey:@"MyPHPRun"] boolValue]) return bundlePath;
    NSFileManager *fm = [NSFileManager defaultManager];
    NSString *root = [[NSSearchPathForDirectoriesInDomains(NSApplicationSupportDirectory, NSUserDomainMask, YES) firstObject] stringByAppendingPathComponent:@"myphp-run"];
    NSString *stampFile = [root stringByAppendingPathComponent:@".myphp-install"];
    NSDate *built = [[fm attributesOfItemAtPath:[[NSBundle mainBundle] executablePath] error:nil] fileModificationDate];
    NSString *stamp = [NSString stringWithFormat:@"%@ %.3f", bundlePath, [built timeIntervalSince1970]];
    if ([[NSString stringWithContentsOfFile:stampFile encoding:NSUTF8StringEncoding error:nil] isEqualToString:stamp]) return root;
    [fm removeItemAtPath:root error:nil];
    NSError *err = nil;
    if (![fm createDirectoryAtPath:root withIntermediateDirectories:YES attributes:nil error:&err]) {
        myphp_log_line(OS_LOG_TYPE_ERROR, "[myphp-ios]", [[NSString stringWithFormat:@"cannot make %@, the app runs its bundle's PHP: %@", root, err] UTF8String]);
        return bundlePath;
    }
    NSDirectoryEnumerator *walk = [fm enumeratorAtPath:bundlePath];
    for (NSString *rel in walk) {
        NSString *from = [bundlePath stringByAppendingPathComponent:rel], *to = [root stringByAppendingPathComponent:rel];
        BOOL dir = [walk.fileAttributes[NSFileType] isEqualToString:NSFileTypeDirectory];
        BOOL ok;
        if (dir && ![rel isEqualToString:@"_CodeSignature"] && ![rel isEqualToString:@"Frameworks"]) {
            ok = [fm createDirectoryAtPath:to withIntermediateDirectories:NO attributes:nil error:&err];
        } else if (!dir && [[rel pathExtension] isEqualToString:@"php"]) {
            ok = [fm copyItemAtPath:from toPath:to error:&err];
        } else {
            if (dir) [walk skipDescendants];
            ok = [fm createSymbolicLinkAtPath:to withDestinationPath:from error:&err];
        }
        if (!ok) {
            myphp_log_line(OS_LOG_TYPE_ERROR, "[myphp-ios]", [[NSString stringWithFormat:@"cannot copy %@ to run it, the app runs its bundle's PHP: %@", rel, err] UTF8String]);
            [fm removeItemAtPath:root error:nil];
            return bundlePath;
        }
    }
    [stamp writeToFile:stampFile atomically:YES encoding:NSUTF8StringEncoding error:nil];
    return root;
#endif
}

#include "PhoneMedia.h"

const char *myphp_ios_media_events(void) {
    if (!mediaEvents.count) return NULL;
    const char *json = mediaJSON(mediaEvents);
    [mediaEvents removeAllObjects];
    return json;
}

const char *myphp_ios_media_command(const char *request) {
    @autoreleasepool {
        NSData *data = [NSData dataWithBytes:request length:strlen(request)];
        NSDictionary *req = [NSJSONSerialization JSONObjectWithData:data options:0 error:NULL];
        return mediaJSON(mediaCommand(req));
    }
}

static void phone_shutdown(void) {
    for (NSNumber *token in scheduledJobs.allKeys) myphp_ios_finish_job(token.longLongValue, 0);
    for (NSNumber *token in backgroundTasks.allKeys) myphp_ios_end_background_task(token.longLongValue);
    if (g_timer) { dispatch_source_cancel(g_timer); g_timer = nil; }
    for (dispatch_source_t source in g_sockets.allValues) dispatch_source_cancel(source);
    g_sockets = nil;
    g_display_link.paused = YES;
    for (MyphpPlayer *player in mediaPlayers.allValues) [player close];
    [mediaPlayers removeAllObjects];
    [fileRecorder stop];
    php_embed_shutdown();
}

static void start_php(void) {
    @autoreleasepool {
        NSString *bundlePath = [[NSBundle mainBundle] bundlePath];
        NSString *tmpDir = NSTemporaryDirectory();
        NSString *root = myphp_run_root(bundlePath); // where app.php and the framework's src are

        // HOME is the app's container, not its Documents folder: App::path puts the app's data in Library/Application Support,
        // its caches in Library/Caches (neither backed up to iCloud nor shown in Files, as Documents is), and Documents is the
        // user's own (App::path(PathName::Documents), a Document's default folder).
        setenv("HOME", [NSHomeDirectory() UTF8String], 1);
        setenv("TMPDIR", [tmpDir UTF8String], 1);
        setenv("MYPHP_BUNDLE", [bundlePath UTF8String], 1);
        setenv("MYPHP_PLATFORM", "ios", 1);
        setenv("MYPHP_HOT_RELOAD", [[root stringByAppendingPathComponent:@".myphp-reload"] UTF8String], 1); // where myphp run asks for a hot reload (ViewFile::hotReloadFile): beside app.php
        setenv("SSL_CERT_FILE", [[bundlePath stringByAppendingPathComponent:@"cacert.pem"] UTF8String], 1); // what curl's OpenSSL trusts (package-ios-app.sh)

        static char *php_argv[] = {"myphp", NULL};

        myphp_log_line(OS_LOG_TYPE_DEFAULT, "[myphp-ios]", "Initializing PHP Embed SAPI on iOS...");
        php_embed_module.ub_write = myphp_ub_write;
        php_embed_module.log_message = myphp_log_message;
        php_embed_module.ini_defaults = myphp_ini_defaults;
        if (php_embed_init(1, php_argv) != SUCCESS) {
            myphp_log_line(OS_LOG_TYPE_ERROR, "[myphp-ios]", "Embed initialization failed");
            return;
        }
        volatile int started = 0;

        int has_app_image = myphp_app_image_mount([root UTF8String]);
        NSString *appPhp = [root stringByAppendingPathComponent:@"app.php"];
        if (!has_app_image && ![[NSFileManager defaultManager] fileExistsAtPath:appPhp]) {
            myphp_log_line(OS_LOG_TYPE_ERROR, "[myphp-ios]", [[@"app.php not found at " stringByAppendingString:appPhp] UTF8String]);
        } else {
            myphp_log_line(OS_LOG_TYPE_DEFAULT, "[myphp-ios]", "Executing app.php...");
            zend_first_try {
                // the framework the app carries: an app needs no autoloader of its own, as on the desktop with Composer's;
                // and why PHP ended, in the log: a fatal error, an uncaught exception's trace (as the Android launcher's)
                NSString *autoload = [NSString stringWithFormat:@"ini_set('memory_limit', '512M'); require '%@/src/autoload.php';"
                    "register_shutdown_function(function () { $e = error_get_last(); if ($e !== null && ($e['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR))) { error_log('[myphp] ' . $e['message'] . ' in ' . $e['file'] . ':' . $e['line']); } });"
                    "set_exception_handler(function (\\Throwable $e) { error_log('[myphp] uncaught ' . get_class($e) . ': ' . $e->getMessage() . \"\\n\" . $e->getTraceAsString()); });"
                    "require '%@';", root, appPhp]; // PHP ends after the handler, as with no handler
                started = zend_eval_string((char *)[autoload UTF8String], NULL, "myphp_bootstrap") == SUCCESS;
                if (EG(exception)) zend_exception_error(EG(exception), E_ERROR);
            } zend_catch {
                started = 0;
                myphp_log_line(OS_LOG_TYPE_ERROR, "[myphp-ios]", "Uncaught PHP exception/bailout in app.php");
            } zend_end_try();
        }

        if (started) phone_started();
        else phone_shutdown();
    }
}

// UITextInput: the view's document is the text of the field with the keyboard, as PHP tells it
// (myphp_ios_set_text_document: UI\TextState's text and selection), so that the keyboard corrects, predicts,
// capitalizes and composes by what is typed, as in a UITextField; the text it marks while an input method composes
// (Chinese, Japanese) is in it too, which PHP's text has not until it commits. What the keyboard does to it is done here
// at once, as the keyboard reads it back at once, and goes to PHP as input events (0 insert, 1 backspace, 2 the marked
// text, 3 a range replaced, 4 a range selected), which PHP applies to the field; PHP tells the document again once it
// has taken them, and that is the document then. With no document (g_doc_on NO: a secure field, a view taking its own
// input, none) the document is the marked text alone, and corrections are off.

/* The edit menu (UIEditMenuInteraction), as a UITextField's: PHP shows it on a tap at the caret of the field with the
 * keyboard, and over a selection made by touch (myphp_ios_edit_menu); its items are UIKit's for the commands this view
 * can perform: those PHP's field would take now (Runtime::commandEnabled, as bits: myphp_ios_set_edit_commands, each
 * frame they change), Select where the document has text and no selection, and what UIKit adds itself (Writing Tools,
 * AutoFill, Look Up). A touch on the view takes it away; a tap at the caret where it showed leaves it gone. */
enum { EDIT_CUT = 1, EDIT_COPY = 2, EDIT_PASTE = 4, EDIT_SELECT_ALL = 8 };

@interface MyphpTextPosition : UITextPosition
@property (nonatomic, assign) NSInteger index;
+ (instancetype)at:(NSInteger)i;
@end
@implementation MyphpTextPosition
+ (instancetype)at:(NSInteger)i { MyphpTextPosition *p = [MyphpTextPosition new]; p.index = i; return p; }
// equal by their index, as UIKit's own positions are: the input method compares the ones it was given with those it asks for again
- (BOOL)isEqual:(id)other { return [other isKindOfClass:[MyphpTextPosition class]] && ((MyphpTextPosition *)other).index == self.index; }
- (NSUInteger)hash { return (NSUInteger)self.index; }
@end

@interface MyphpTextRange : UITextRange
@property (nonatomic, assign) NSInteger from, to;
+ (instancetype)from:(NSInteger)a to:(NSInteger)b;
@end
@implementation MyphpTextRange
+ (instancetype)from:(NSInteger)a to:(NSInteger)b { MyphpTextRange *r = [MyphpTextRange new]; r.from = MIN(a, b); r.to = MAX(a, b); return r; }
- (BOOL)isEmpty { return self.from == self.to; }
- (UITextPosition *)start { return [MyphpTextPosition at:self.from]; }
- (UITextPosition *)end { return [MyphpTextPosition at:self.to]; }
- (BOOL)isEqual:(id)other { return [other isKindOfClass:[MyphpTextRange class]] && ((MyphpTextRange *)other).from == self.from && ((MyphpTextRange *)other).to == self.to; }
- (NSUInteger)hash { return (NSUInteger)(self.from * 31 + self.to); }
@end


void myphp_ios_toolbar_buttons(const double *rects, int count) {
    NSData *buttons = count > 0 ? [NSData dataWithBytes:rects length:sizeof(double) * 4 * count] : nil;
    MyphpSceneHost *host = current_host();
    dispatch_async(dispatch_get_main_queue(), ^{ host->toolbar_buttons = buttons; });
}

void myphp_ios_drop_regions(const char *regions, int revision) {
    current_host()->drop_revision = revision;
    current_host()->drop_sequence++;
    current_host()->drop_regions = [NSJSONSerialization JSONObjectWithData:[NSData dataWithBytes:regions length:strlen(regions)]
                                                     options:0 error:nil];
}

// Private in-process marker, never decoded from a provider or a pasteboard.
@interface MyphpLocalDrag : NSObject
@property(nonatomic, copy) NSArray *source;
@property(nonatomic) CGRect region;
@end
@implementation MyphpLocalDrag
@end

@interface MyphpMetalView : MTKView <UITextInput, UIEditMenuInteractionDelegate, UIDropInteractionDelegate, UIDragInteractionDelegate>
@property (nonatomic, strong) MyphpSceneHost *host;
@property (nonatomic) BOOL lastTapEnded;
@property (nonatomic) CGPoint lastTapPoint;
@property (nonatomic) CGRect repeatButton;
@property (nonatomic, strong) NSMutableString *doc;     // the document: the field's text, with the marked text in it
@property (nonatomic, assign) NSRange sel;              // the selection in it
@property (nonatomic, assign) NSRange marked;           // the marked text in it (length 0: none)
@property (nonatomic, strong) UITextInputStringTokenizer *tokenizerObject;
@property (nonatomic, strong) UIEditMenuInteraction *editMenuInteraction;
- (void)myphpShowEditMenu:(int)how;
- (void)myphpDismissEditMenu;
- (void)takeDocument:(NSString *)text on:(BOOL)on from:(NSInteger)from to:(NSInteger)to acked:(int)acked;
@end

@implementation MyphpMetalView
- (MyphpSceneHost *)host { return _host ?: idle_host(); }
@synthesize inputDelegate = _inputDelegate;
@synthesize markedTextStyle = _markedTextStyle;

- (BOOL)canBecomeFirstResponder {
    return YES;
}

- (BOOL)isEditable {
    return YES;
}

- (UIView *)textInputView {
    return self;
}

- (BOOL)resignFirstResponder {
    [self myphpDismissEditMenu];
    [self clearMarked];
    return [super resignFirstResponder];
}

- (NSMutableString *)docText {
    if (!_doc) _doc = [NSMutableString string];
    return _doc;
}

- (BOOL)hasMarked {
    return _marked.length > 0;
}

// A range of the document's, kept within it
- (NSRange)clamp:(MyphpTextRange *)r {
    NSInteger n = (NSInteger)[self docText].length;
    NSInteger a = MAX(0, MIN(r.from, n)), b = MAX(a, MIN(r.to, n));
    return NSMakeRange((NSUInteger)a, (NSUInteger)(b - a));
}

// The marked text goes, uncommitted (the keyboard went)
- (void)clearMarked {
    if ([self hasMarked]) {
        [[self docText] deleteCharactersInRange:_marked];
        _sel = NSMakeRange(_marked.location, 0);
    }
    _marked = NSMakeRange(0, 0);
    [self settle];
}

// With no document, what was committed leaves it: it holds the marked text alone
- (void)settle {
    if (!self.host->doc_on && ![self hasMarked]) {
        [[self docText] setString:@""];
        _sel = NSMakeRange(0, 0);
    }
}

- (void)composeChanged {
    push_input_event(self.host, 2, [[[self docText] substringWithRange:_marked] UTF8String]);
    update_host(self.host);
}

// PHP's document (myphp_ios_set_text_document): taken only once PHP has taken every input event pushed, and not while
// text is marked, which PHP's text has not; the keyboard is told what changed.
- (void)takeDocument:(NSString *)text on:(BOOL)on from:(NSInteger)from to:(NSInteger)to acked:(int)acked {
    if (acked != input_pushed(self.host) || [self hasMarked]) {
        return;
    }
    BOOL was = self.host->doc_on;
    self.host->doc_on = on;
    NSString *t = on ? text : @"";
    NSInteger n = (NSInteger)t.length;
    NSInteger a = MAX(0, MIN(from, n)), b = MAX(a, MIN(to, n));
    NSRange sel = NSMakeRange((NSUInteger)a, (NSUInteger)(b - a));
    BOOL textChanged = ![[self docText] isEqualToString:t], selChanged = !NSEqualRanges(sel, _sel);
    if (textChanged || selChanged) {
        if (textChanged) [_inputDelegate textWillChange:self];
        if (selChanged) [_inputDelegate selectionWillChange:self];
        [[self docText] setString:t];
        _sel = sel;
        if (selChanged) [_inputDelegate selectionDidChange:self];
        if (textChanged) [_inputDelegate textDidChange:self];
    }
    if (was != on && [self isFirstResponder]) {
        [self reloadInputViews]; // corrections on or off
    }
}

// UIKeyInput
- (BOOL)hasText {
    return YES;
}

- (void)insertText:(NSString *)text {
    [self myphpDismissEditMenu]; // typing takes it away, as in a UITextField
    NSString *t = text ?: @"";
    NSRange at = [self hasMarked] ? _marked : _sel; // the composition commits as this text
    [[self docText] replaceCharactersInRange:at withString:t];
    _sel = NSMakeRange(at.location + t.length, 0);
    _marked = NSMakeRange(0, 0);
    if (text) {
        push_input_event(self.host, 0, [text UTF8String]);
    }
    [self settle];
    update_host(self.host);
}

- (void)deleteBackward {
    [self myphpDismissEditMenu];
    NSMutableString *d = [self docText];
    NSRange r = _sel;
    if ([self hasMarked]) { // a backspace inside the composition edits it, not the field
        if (r.length == 0 && r.location > _marked.location) { r = [d rangeOfComposedCharacterSequenceAtIndex:r.location - 1]; }
        if (r.length > 0 && r.location >= _marked.location && NSMaxRange(r) <= NSMaxRange(_marked)) {
            [d deleteCharactersInRange:r];
            _marked.length -= r.length;
            _sel = NSMakeRange(r.location, 0);
        }
        [self composeChanged];
        [self settle];
        return;
    }
    if (r.length == 0 && r.location > 0) { r = [d rangeOfComposedCharacterSequenceAtIndex:r.location - 1]; }
    if (r.length > 0 && NSMaxRange(r) <= d.length) {
        [d deleteCharactersInRange:r];
        _sel = NSMakeRange(r.location, 0);
    }
    push_input_event(self.host, 1, NULL);
    update_host(self.host);
}

// UITextInput: the marked text, in the document where it is typed
- (UITextRange *)markedTextRange {
    return [self hasMarked] ? [MyphpTextRange from:_marked.location to:NSMaxRange(_marked)] : nil;
}

- (void)setMarkedText:(NSString *)markedText selectedRange:(NSRange)selectedRange {
    [self myphpDismissEditMenu];
    NSString *m = markedText ?: @"";
    [_inputDelegate textWillChange:self];
    NSRange at = [self hasMarked] ? _marked : _sel; // a selection is replaced by what is composed, as PHP's setMarked does
    [[self docText] replaceCharactersInRange:at withString:m];
    _marked = NSMakeRange(at.location, m.length);
    NSUInteger loc = MIN(selectedRange.location, m.length);
    _sel = NSMakeRange(at.location + loc, MIN(selectedRange.length, m.length - loc));
    [_inputDelegate textDidChange:self];
    [self composeChanged];
    [self settle];
}

- (void)unmarkText {
    if ([self hasMarked]) { // what was composed stays as typed
        [_inputDelegate textWillChange:self];
        NSString *text = [[self docText] substringWithRange:_marked];
        _sel = NSMakeRange(NSMaxRange(_marked), 0);
        _marked = NSMakeRange(0, 0);
        [_inputDelegate textDidChange:self];
        push_input_event(self.host, 2, "");
        push_input_event(self.host, 0, [text UTF8String]);
        [self settle];
        update_host(self.host);
    }
}

- (UITextRange *)selectedTextRange {
    return [MyphpTextRange from:_sel.location to:NSMaxRange(_sel)];
}

- (void)setSelectedTextRange:(UITextRange *)range {
    MyphpTextRange *r = (MyphpTextRange *)range;
    if (!r) return;
    NSRange sel = [self clamp:r];
    if ([self hasMarked] && sel.location >= _marked.location && NSMaxRange(sel) <= NSMaxRange(_marked)) {
        [_inputDelegate selectionWillChange:self];
        _sel = sel; // within the composition: the input method's own, PHP shows the composition whole
        [_inputDelegate selectionDidChange:self];
        return;
    }
    [self unmarkText];
    [_inputDelegate selectionWillChange:self];
    _sel = [self clamp:r];
    [_inputDelegate selectionDidChange:self];
    if (self.host->doc_on) {
        push_input_event_at(self.host, 4, (int)_sel.location, (int)NSMaxRange(_sel), NULL);
        update_host(self.host);
    }
}

- (NSString *)textInRange:(UITextRange *)range {
    MyphpTextRange *r = (MyphpTextRange *)range;
    if (!r) return @"";
    return [[self docText] substringWithRange:[self clamp:r]];
}

- (void)replaceRange:(UITextRange *)range withText:(NSString *)text {
    [self myphpDismissEditMenu];
    MyphpTextRange *r = (MyphpTextRange *)range;
    if (!r) return;
    NSString *t = text ?: @"";
    NSRange at = [self clamp:r];
    if ([self hasMarked] && at.location >= _marked.location && NSMaxRange(at) <= NSMaxRange(_marked)) { // within the composition
        [[self docText] replaceCharactersInRange:at withString:t];
        _marked.length = _marked.length - at.length + t.length;
        _sel = NSMakeRange(at.location + t.length, 0);
        [self composeChanged];
        [self settle];
        return;
    }
    [self unmarkText]; // a correction elsewhere commits what is composed first; offsets in the document stay
    at = [self clamp:r];
    [[self docText] replaceCharactersInRange:at withString:t];
    _sel = NSMakeRange(at.location + t.length, 0);
    if (self.host->doc_on) {
        push_input_event_at(self.host, 3, (int)at.location, (int)NSMaxRange(at), [t UTF8String]); // a correction, a prediction, a smart quote
    } else {
        push_input_event(self.host, 0, [t UTF8String]);
    }
    [self settle];
    update_host(self.host);
}

// Positions and ranges, over the document
- (UITextPosition *)beginningOfDocument { return [MyphpTextPosition at:0]; }
- (UITextPosition *)endOfDocument { return [MyphpTextPosition at:(NSInteger)[self docText].length]; }

- (UITextRange *)textRangeFromPosition:(UITextPosition *)fromPosition toPosition:(UITextPosition *)toPosition {
    return [MyphpTextRange from:((MyphpTextPosition *)fromPosition).index to:((MyphpTextPosition *)toPosition).index];
}

- (UITextPosition *)positionFromPosition:(UITextPosition *)position offset:(NSInteger)offset {
    NSInteger i = ((MyphpTextPosition *)position).index + offset;
    if (i < 0 || i > (NSInteger)[self docText].length) return nil;
    return [MyphpTextPosition at:i];
}

- (UITextPosition *)positionFromPosition:(UITextPosition *)position inDirection:(UITextLayoutDirection)direction offset:(NSInteger)offset {
    return [self positionFromPosition:position offset:(direction == UITextLayoutDirectionLeft || direction == UITextLayoutDirectionUp) ? -offset : offset];
}

- (NSComparisonResult)comparePosition:(UITextPosition *)position toPosition:(UITextPosition *)other {
    NSInteger a = ((MyphpTextPosition *)position).index, b = ((MyphpTextPosition *)other).index;
    return a < b ? NSOrderedAscending : a > b ? NSOrderedDescending : NSOrderedSame;
}

- (NSInteger)offsetFromPosition:(UITextPosition *)from toPosition:(UITextPosition *)toPosition {
    return ((MyphpTextPosition *)toPosition).index - ((MyphpTextPosition *)from).index;
}

- (id<UITextInputTokenizer>)tokenizer {
    if (!_tokenizerObject) _tokenizerObject = [[UITextInputStringTokenizer alloc] initWithTextInput:self];
    return _tokenizerObject;
}

- (UITextPosition *)positionWithinRange:(UITextRange *)range farthestInDirection:(UITextLayoutDirection)direction {
    return (direction == UITextLayoutDirectionLeft || direction == UITextLayoutDirectionUp) ? range.start : range.end;
}

- (UITextRange *)characterRangeByExtendingPosition:(UITextPosition *)position inDirection:(UITextLayoutDirection)direction {
    NSInteger i = ((MyphpTextPosition *)position).index;
    return (direction == UITextLayoutDirectionLeft || direction == UITextLayoutDirectionUp) ? [MyphpTextRange from:0 to:i] : [MyphpTextRange from:i to:(NSInteger)[self docText].length];
}

- (NSWritingDirection)baseWritingDirectionForPosition:(UITextPosition *)position inDirection:(UITextStorageDirection)direction {
    return NSWritingDirectionNatural;
}

- (void)setBaseWritingDirection:(NSWritingDirection)writingDirection forRange:(UITextRange *)range {}

// Geometry: the field is PHP's, which tells its caret each frame; a hardware keyboard's candidates show by it (the
// software keyboard's sit over the keyboard whatever these say)
- (CGRect)firstRectForRange:(UITextRange *)range { return self.host->caret_rect; }
- (CGRect)caretRectForPosition:(UITextPosition *)position { return self.host->caret_rect; }
- (NSArray<UITextSelectionRect *> *)selectionRectsForRange:(UITextRange *)range { return @[]; }
- (UITextPosition *)closestPositionToPoint:(CGPoint)point { return [self endOfDocument]; }
- (UITextPosition *)closestPositionToPoint:(CGPoint)point withinRange:(UITextRange *)range { return range.end; }
- (UITextRange *)characterRangeAtPoint:(CGPoint)point { return nil; }

// The edit menu: how 1 shows it at g_edit_menu_rect, 2 too unless it showed as this touch began (the caret tapped again)
- (void)myphpShowEditMenu:(int)how {
    if (how == 2 && self.host->edit_menu_at_touch) return;
    if (!_editMenuInteraction) {
        _editMenuInteraction = [[UIEditMenuInteraction alloc] initWithDelegate:self];
        [self addInteraction:_editMenuInteraction];
    }
    CGPoint at = CGPointMake(CGRectGetMidX(self.host->edit_menu_rect), CGRectGetMinY(self.host->edit_menu_rect));
    [_editMenuInteraction presentEditMenuWithConfiguration:[UIEditMenuConfiguration configurationWithIdentifier:nil sourcePoint:at]];
}

- (void)myphpDismissEditMenu {
    if (self.host->edit_menu_shown) [_editMenuInteraction dismissMenu];
}

- (CGRect)editMenuInteraction:(UIEditMenuInteraction *)interaction targetRectForConfiguration:(UIEditMenuConfiguration *)configuration {
    return self.host->edit_menu_rect;
}

- (void)editMenuInteraction:(UIEditMenuInteraction *)interaction willPresentMenuForConfiguration:(UIEditMenuConfiguration *)configuration animator:(id<UIEditMenuInteractionAnimating>)animator {
    self.host->edit_menu_shown = YES;
}

- (void)editMenuInteraction:(UIEditMenuInteraction *)interaction willDismissMenuForConfiguration:(UIEditMenuConfiguration *)configuration animator:(id<UIEditMenuInteractionAnimating>)animator {
    self.host->edit_menu_shown = NO;
}

// What the edit menu, and a hardware keyboard's Cmd+X, C, V, A, offer: what PHP's field would take; the rest UIKit's
- (BOOL)canPerformAction:(SEL)action withSender:(id)sender {
    if (action == @selector(cut:)) return (self.host->edit_commands & EDIT_CUT) != 0;
    if (action == @selector(copy:)) return (self.host->edit_commands & EDIT_COPY) != 0;
    if (action == @selector(paste:)) return (self.host->edit_commands & EDIT_PASTE) != 0 && [UIPasteboard generalPasteboard].hasStrings; // asks the user nothing
    if (action == @selector(selectAll:)) return (self.host->edit_commands & EDIT_SELECT_ALL) != 0;
    if (action == @selector(select:)) return self.host->doc_on && _sel.length == 0 && [self docText].length > 0;
    return [super canPerformAction:action withSender:sender];
}

- (void)cut:(id)sender { push_input_event(self.host, 5, "cut"); update_host(self.host); }
- (void)copy:(id)sender { push_input_event(self.host, 5, "copy"); update_host(self.host); }
- (void)selectAll:(id)sender { push_input_event(self.host, 5, "selectAll"); update_host(self.host); }

// The pasteboard read here, as the user pastes: read later, during a later turn, the system asks the user whether to allow
// it. Its text ("" for none, an image) goes to the field's paste, which the app may take (TextState::onPaste).
- (void)paste:(id)sender {
    NSString *text = [UIPasteboard generalPasteboard].string;
    push_input_event(self.host, 6, [(text ?: @"") UTF8String]);
    update_host(self.host);
}

// Select: the word at the caret, or the one before it (the caret after a word), as a UITextField's
- (void)select:(id)sender {
    UITextPosition *caret = [MyphpTextPosition at:(NSInteger)_sel.location];
    UITextRange *word = [[self tokenizer] rangeEnclosingPosition:caret withGranularity:UITextGranularityWord inDirection:UITextStorageDirectionForward]
        ?: [[self tokenizer] rangeEnclosingPosition:caret withGranularity:UITextGranularityWord inDirection:UITextStorageDirectionBackward];
    if (!word) return;
    [self setSelectedTextRange:word];
    push_input_event(self.host, 5, "select"); // the menu shows again over the word, once PHP selected it
    update_host(self.host);
}

// UITextInputTraits: what the field with the keyboard asks (myphp_ios_set_text_traits). Corrections, spelling and smart
// punctuation are UIKit's defaults, as a UITextField's, where the keyboard reads the field's text (g_doc_on), and
// autocorrectionDisabled() turns corrections and spelling off; off where it reads the marked text alone, as its
// corrections would replace the wrong text.
- (UIKeyboardType)keyboardType { return self.host->keyboard_type; }
- (UIReturnKeyType)returnKeyType { return self.host->return_key; }
- (UITextAutocapitalizationType)autocapitalizationType { return self.host->autocapitalization; }
- (BOOL)isSecureTextEntry { return self.host->secure_entry; }
- (UITextContentType)textContentType { return self.host->content_type; }
- (UITextAutocorrectionType)autocorrectionType { return self.host->doc_on ? self.host->autocorrection : UITextAutocorrectionTypeNo; }
- (UITextSpellCheckingType)spellCheckingType { return self.host->doc_on && self.host->autocorrection != UITextAutocorrectionTypeNo ? UITextSpellCheckingTypeDefault : UITextSpellCheckingTypeNo; }
- (UITextSmartQuotesType)smartQuotesType { return self.host->doc_on ? UITextSmartQuotesTypeDefault : UITextSmartQuotesTypeNo; }
- (UITextSmartDashesType)smartDashesType { return self.host->doc_on ? UITextSmartDashesTypeDefault : UITextSmartDashesTypeNo; }
- (UITextSmartInsertDeleteType)smartInsertDeleteType { return self.host->doc_on ? UITextSmartInsertDeleteTypeDefault : UITextSmartInsertDeleteTypeNo; }
// Writing Tools rewrite the document: UIKit's default where it is the field's text, none where it is the marked text alone
- (UIWritingToolsBehavior)writingToolsBehavior API_AVAILABLE(ios(18.0)) { return self.host->doc_on ? UIWritingToolsBehaviorDefault : UIWritingToolsBehaviorNone; }

- (void)pressesBegan:(NSSet<UIPress *> *)presses withEvent:(UIPressesEvent *)event {
    NSMutableSet<UIPress *> *pass = nil;
    for (UIPress *p in presses) {
        UIKey *k = p.key;
        if (!k) {
            if (!pass) pass = [NSMutableSet set];
            [pass addObject:p];
            continue;
        }
        // System/command shortcuts (Cmd+*) go to super; plain typing and Shift+typing while not composing are handled
        // directly so the iOS Simulator does not misroute single keys (such as 's' or Space) to Simulator/UIKit actions.
        UIKeyModifierFlags mods = k.modifierFlags & (UIKeyModifierCommand | UIKeyModifierControl | UIKeyModifierAlternate);
        if (mods != 0) {
            if (!pass) pass = [NSMutableSet set];
            [pass addObject:p];
            continue;
        }
        if (k.keyCode == UIKeyboardHIDUsageKeyboardDeleteOrBackspace) {
            [self deleteBackward];
            continue;
        }
        if (k.keyCode == UIKeyboardHIDUsageKeyboardReturnOrEnter || k.keyCode == UIKeyboardHIDUsageKeypadEnter) {
            [self insertText:@"\n"];
            continue;
        }
        if (![self hasMarked] && k.characters.length > 0) {
            unichar c = [k.characters characterAtIndex:0];
            if (c >= 0x20 && c != 0x7F && !(c >= 0xF700 && c <= 0xF8FF)) {
                [self insertText:k.characters];
                continue;
            }
        }
        if (!pass) pass = [NSMutableSet set];
        [pass addObject:p];
    }
    if (pass.count > 0) {
        [super pressesBegan:pass withEvent:event];
    }
}

- (void)pressesEnded:(NSSet<UIPress *> *)presses withEvent:(UIPressesEvent *)event {
    // Consume key-up for plain keys handled in pressesBegan so UIResponder does not trigger fallback actions.
}

- (void)updateContentInsets {
    UIEdgeInsets insets = self.safeAreaInsets;
#if __IPHONE_OS_VERSION_MAX_ALLOWED >= 260000
    // UIKit's window controls can obscure the leading item of a custom
    // navigation bar without changing the rectangular safe area.
    if (@available(iOS 26.0, *)) {
        if (!self.host->sheetOwner && self.traitCollection.userInterfaceIdiom == UIUserInterfaceIdiomPad) {
            UIViewLayoutRegion *region = [UIViewLayoutRegion
                safeAreaLayoutRegionWithCornerAdaptation:UIViewLayoutRegionAdaptivityAxisVertical];
            insets.top = MAX(insets.top, [self edgeInsetsForLayoutRegion:region].top);
        }
    }
#endif
    if (self.host->safe_top == (float)insets.top && self.host->safe_bottom == (float)insets.bottom &&
        self.host->safe_left == (float)insets.left && self.host->safe_right == (float)insets.right) return;
    self.host->safe_top = (float)insets.top;
    self.host->safe_bottom = (float)insets.bottom;
    self.host->safe_left = (float)insets.left;
    self.host->safe_right = (float)insets.right;
    update_host(self.host);
}

- (void)safeAreaInsetsDidChange {
    [super safeAreaInsetsDidChange];
    [self updateContentInsets];
}

- (void)layoutSubviews {
    [super layoutSubviews];
    [self updateContentInsets];
}

// Touches are the Metal view's, which PHP hit-tests against the nodes, wherever they land: the materials over it
// (UIKit's glass) and the view over them take none, whatever UIKit's glass does with userInteractionEnabled; only a
// web view's page takes its own.
- (UIView *)hitTest:(CGPoint)point withEvent:(UIEvent *)event {
    if (![self pointInside:point withEvent:event]) return nil;
    // A nil hit lets UIKit descend into the sibling page below the Metal
    // hole. A modal or a control above the hole keeps the touch here.
    for (NSNumber *key in g_web_input) {
        WKWebView *web = g_webviews[key];
        UIView *surface = g_navigation[key].historyViewport ?: web;
        if (web.window == self.window && !web.hidden && CGRectContainsPoint(surface.frame, point) && web_takes_point(g_web_input[key], point)) return nil;
    }
    return self;
}

- (NSArray<UIDragItem *> *)dragInteraction:(UIDragInteraction *)interaction
                itemsForBeginningSession:(id<UIDragSession>)session {
    if (!self.window.isKeyWindow || host_controller(self.host).presentedViewController) return @[];
    CGPoint pt = [session locationInView:self];
    for (NSArray *row in self.host->drop_regions.reverseObjectEnumerator) {
        if ([row[1] intValue] != 4) continue;
        CGRect area = CGRectMake([row[2] doubleValue], [row[3] doubleValue], [row[4] doubleValue], [row[5] doubleValue]);
        if (!CGRectContainsPoint(area, pt)) continue;
        MyphpLocalDrag *marker = [MyphpLocalDrag new];
        marker.source = @[@(self.host->token), @(self.host->drop_revision), row[0], row[6]];
        marker.region = area;
        UIDragItem *item = [[UIDragItem alloc] initWithItemProvider:[NSItemProvider new]];
        item.localObject = marker;
        return @[item];
    }
    return @[];
}

- (BOOL)dragInteraction:(UIDragInteraction *)interaction sessionIsRestrictedToDraggingApplication:(id<UIDragSession>)session {
    return YES;
}

- (UITargetedDragPreview *)dragInteraction:(UIDragInteraction *)interaction previewForLiftingItem:(UIDragItem *)item
                                session:(id<UIDragSession>)session {
    MyphpLocalDrag *marker = item.localObject;
    UIDragPreviewParameters *parameters = [UIDragPreviewParameters new];
    parameters.visiblePath = [UIBezierPath bezierPathWithRoundedRect:marker.region cornerRadius:8];
    return [[UITargetedDragPreview alloc] initWithView:self parameters:parameters];
}

- (MyphpLocalDrag *)localDrag:(id<UIDropSession>)session {
    id value = session.items.firstObject.localObject;
    if (!session.localDragSession || session.items.count != 1 || ![value isKindOfClass:MyphpLocalDrag.class]) return nil;
    MyphpSceneHost *origin = scene_hosts[((MyphpLocalDrag *)value).source[0]];
    return origin && origin != self.host && origin->drop_revision == [((MyphpLocalDrag *)value).source[1] intValue] ? value : nil;
}

// The runtime publishes eligible copy regions. Only load one item after an actual drop.
- (int)myphpDropKind:(id<UIDropSession>)session {
    MyphpLocalDrag *local = [self localDrag:session];
    if (session.items.count != 1 || (!local && !self.window.isKeyWindow) ||
        self.window.windowScene.activationState != UISceneActivationStateForegroundActive ||
        host_controller(self.host).presentedViewController) return 0;
    CGPoint point = [session locationInView:self];
    NSItemProvider *provider = session.items.firstObject.itemProvider;
    for (NSArray *row in self.host->drop_regions.reverseObjectEnumerator) {
        CGRect rect = CGRectMake([row[2] doubleValue], [row[3] doubleValue], [row[4] doubleValue], [row[5] doubleValue]);
        if (!CGRectContainsPoint(rect, point)) continue;
        int mask = [row[1] intValue];
        if (mask == 8 && local) return 8;
        if ((mask & 2) && [provider hasItemConformingToTypeIdentifier:@"public.url"] &&
            ![provider hasItemConformingToTypeIdentifier:@"public.file-url"]) return 2;
        if ((mask & 1) && [provider hasItemConformingToTypeIdentifier:@"public.plain-text"]) return 1;
    }
    return 0;
}

- (BOOL)dropInteraction:(UIDropInteraction *)interaction canHandleSession:(id<UIDropSession>)session {
    return self.host->drop_regions.count && session.items.count == 1 &&
        ([self localDrag:session] || [session hasItemsConformingToTypeIdentifiers:@[@"public.url", @"public.plain-text"]]);
}

- (UIDropProposal *)dropInteraction:(UIDropInteraction *)interaction sessionDidUpdate:(id<UIDropSession>)session {
    return [[UIDropProposal alloc] initWithDropOperation:[self myphpDropKind:session] ? UIDropOperationCopy : UIDropOperationCancel];
}

- (void)dropInteraction:(UIDropInteraction *)interaction performDrop:(id<UIDropSession>)session {
    int kind = [self myphpDropKind:session];
    if (!kind) return;
    NSItemProvider *provider = session.items.firstObject.itemProvider;
    CGPoint pt = [session locationInView:self];
    int revision = self.host->drop_revision;
    NSUInteger sequence = ++self.host->drop_sequence;
    if (kind == 8) {
        MyphpLocalDrag *local = [self localDrag:session];
        if (!local) return;
        NSData *json = [NSJSONSerialization dataWithJSONObject:@[@(revision), @(pt.x), @(pt.y), @8, local.source]
                                                       options:0 error:nil];
        if (json) push_input_event(self.host, 9, [[NSString alloc] initWithData:json encoding:NSUTF8StringEncoding].UTF8String);
        return;
    }
    void (^deliver)(NSString *) = ^(NSString *value) {
        if (!value.length || [value lengthOfBytesUsingEncoding:NSUTF8StringEncoding] > 16384) return;
        dispatch_async(dispatch_get_main_queue(), ^{
            if (sequence != self.host->drop_sequence || revision != self.host->drop_revision || !self.window.isKeyWindow ||
                self.window.windowScene.activationState != UISceneActivationStateForegroundActive ||
                host_controller(self.host).presentedViewController) return;
            NSData *json = [NSJSONSerialization dataWithJSONObject:@[@(revision), @(pt.x), @(pt.y), @(kind), value]
                                                           options:0 error:nil];
            if (json) push_input_event(self.host, 9, [[NSString alloc] initWithData:json encoding:NSUTF8StringEncoding].UTF8String);
        });
    };
    if (kind == 2) {
        [provider loadObjectOfClass:NSURL.class completionHandler:^(id<NSItemProviderReading> obj, NSError *error) {
            if (!error && [obj isKindOfClass:NSURL.class] && ![(NSURL *)obj isFileURL]) deliver([(NSURL *)obj absoluteString]);
        }];
    } else {
        [provider loadFileRepresentationForTypeIdentifier:@"public.plain-text" completionHandler:^(NSURL *url, NSError *error) {
            NSNumber *regular = nil, *size = nil;
            if (error || !url.isFileURL || ![url getResourceValue:&regular forKey:NSURLIsRegularFileKey error:nil]
                || !regular.boolValue || ![url getResourceValue:&size forKey:NSURLFileSizeKey error:nil]
                || !size.unsignedLongLongValue || size.unsignedLongLongValue > 16384) return;
            NSFileHandle *file = [NSFileHandle fileHandleForReadingFromURL:url error:nil];
            NSData *data = [file readDataUpToLength:16385 error:nil];
            [file closeAndReturnError:nil];
            if (data.length == size.unsignedLongLongValue) deliver([[NSString alloc] initWithData:data encoding:NSUTF8StringEncoding]);
        }];
    }
}

// Only the Metal surface receives these. Native WebKit holes keep their own pointer handling.
- (void)myphpHover:(UIHoverGestureRecognizer *)hover {
    UIGestureRecognizerState state = hover.state;
    BOOL inside = state == UIGestureRecognizerStateBegan || state == UIGestureRecognizerStateChanged;
    CGPoint p = [hover locationInView:self];
    int last = (self.host->touch_head + TOUCH_QUEUE_SIZE - 1) % TOUCH_QUEUE_SIZE;
    if (inside && self.host->touch_head != self.host->touch_tail && self.host->touch_queue[last].type == 4) {
        self.host->touch_queue[last].x = p.x;
        self.host->touch_queue[last].y = p.y;
    } else {
        push_touch_event(self.host, inside ? 4 : 5, p.x, p.y, CACurrentMediaTime(), 1);
    }
}

- (void)myphpWheel:(UIPanGestureRecognizer *)pan {
    CGPoint p = [pan locationInView:self];
    if (pan.state == UIGestureRecognizerStateBegan) {
        push_touch_event(self.host, 6, p.x, p.y, CACurrentMediaTime(), 1);
    }
    CGPoint delta = [pan translationInView:self];
    [pan setTranslation:CGPointZero inView:self];
    if (delta.x || delta.y) push_touch_event(self.host, 7, delta.x, delta.y, CACurrentMediaTime(), 1);
    if (pan.state == UIGestureRecognizerStateEnded || pan.state == UIGestureRecognizerStateCancelled) {
        push_touch_event(self.host, 8, p.x, p.y, CACurrentMediaTime(), 1);
    }
}

// Metal buttons have no UIControl for UIKit's window gestures to recognize.
// Keep repeated taps inside one toolbar button; the surrounding title bar,
// pans and multi-finger gestures still belong to UIKit.
- (BOOL)gestureRecognizerShouldBegin:(UIGestureRecognizer *)gesture {
    if (!CGRectIsNull(self.repeatButton) && gesture.cancelsTouchesInView &&
        [gesture isKindOfClass:UITapGestureRecognizer.class]) {
        UITapGestureRecognizer *tap = (UITapGestureRecognizer *)gesture;
        if (tap.numberOfTouchesRequired == 1 && tap.numberOfTapsRequired == 1 &&
            CGRectContainsPoint(self.repeatButton, [tap locationInView:self])) return NO;
    }
    return [super gestureRecognizerShouldBegin:gesture];
}

- (void)myphpPinch:(UIPinchGestureRecognizer *)pinch {
    int type;
    switch (pinch.state) {
        case UIGestureRecognizerStateBegan: type = 9; break;
        case UIGestureRecognizerStateChanged: type = 10; break;
        case UIGestureRecognizerStateEnded: type = 11; break;
        case UIGestureRecognizerStateCancelled: type = 12; break;
        default: return;
    }
    CGPoint p = [pinch locationInView:self];
    push_touch_event(self.host, type, p.x, p.y, NSProcessInfo.processInfo.systemUptime, pinch.scale);
    pinch.scale = 1; // the window consumes a factor since the previous sample
}

- (void)touchesBegan:(NSSet<UITouch *> *)touches withEvent:(UIEvent *)event {
    self.host->edit_menu_at_touch = self.host->edit_menu_shown;
    [self myphpDismissEditMenu];
    UITouch *t = [touches anyObject];
    if (t) {
        CGPoint pt = [t locationInView:self];
        self.repeatButton = CGRectNull;
        if (t.tapCount > 1 && self.lastTapEnded) {
            const double *r = self.host->toolbar_buttons.bytes;
            for (NSUInteger i = 0; i < self.host->toolbar_buttons.length / sizeof(double); i += 4) {
                CGRect button = CGRectMake(r[i], r[i+1], r[i+2], r[i+3]);
                if (CGRectContainsPoint(button, pt) && CGRectContainsPoint(button, self.lastTapPoint)) {
                    self.repeatButton = button;
                    break;
                }
            }
        }
        self.lastTapEnded = NO;
        push_touch_event(self.host, 0, (float)pt.x, (float)pt.y, [event timestamp], 1);
    }
}

- (void)touchesMoved:(NSSet<UITouch *> *)touches withEvent:(UIEvent *)event {
    UITouch *t = [touches anyObject];
    if (t) {
        CGPoint pt = [t locationInView:self];
        push_touch_event(self.host, 1, (float)pt.x, (float)pt.y, [event timestamp], 1);
    }
}

- (void)touchesEnded:(NSSet<UITouch *> *)touches withEvent:(UIEvent *)event {
    UITouch *t = [touches anyObject];
    if (t) {
        CGPoint pt = [t locationInView:self];
        self.lastTapPoint = pt;
        self.lastTapEnded = YES;
        self.repeatButton = CGRectNull;
        push_touch_event(self.host, 2, (float)pt.x, (float)pt.y, [event timestamp], 1);
    }
}

- (void)touchesCancelled:(NSSet<UITouch *> *)touches withEvent:(UIEvent *)event {
    UITouch *t = [touches anyObject];
    if (t) {
        CGPoint pt = [t locationInView:self];
        self.lastTapEnded = NO;
        self.repeatButton = CGRectNull;
        push_touch_event(self.host, 3, (float)pt.x, (float)pt.y, [event timestamp], 1);
    }
}
@end

// The text of the field with the keyboard, which the keyboard reads (the view's UITextInput document): on 0 for none
// (a secure field, a view taking its own input, none has the keyboard); from and to its selection in UTF-16 units;
// acked the input events PHP has taken (input_pushed), so that a document told before the keyboard's last edits
// reached the field is not taken. PHP's iOS\Window::document, each frame it changed.
void myphp_ios_set_text_document(int on, const char *text, int from, int to, int acked) {
    NSString *t = on && text ? ([NSString stringWithUTF8String:text] ?: @"") : @""; // copied before PHP's string goes
    MyphpSceneHost *host = current_host();
    dispatch_async(dispatch_get_main_queue(), ^{
        if (host->view) {
            [(MyphpMetalView *)host->view takeDocument:t on:on != 0 from:from to:to acked:acked];
        }
    });
}

// Which of the edit menu's commands PHP's field would take now (EDIT_CUT, EDIT_COPY, EDIT_PASTE, EDIT_SELECT_ALL bits):
// the menu, and a hardware keyboard's shortcuts, offer those. PHP's iOS\Window::editCommands, each frame they change.
void myphp_ios_set_edit_commands(int mask) {
    MyphpSceneHost *host = current_host();
    dispatch_async(dispatch_get_main_queue(), ^{ host->edit_commands = mask; });
}

// The edit menu over x, y, w, h in the view (the caret, or the selection): how 0 takes it away, 1 shows it, 2 shows it
// unless it showed as the touch began (a tap at the caret shows it, and the next one takes it away). iOS\Window::editMenu.
void myphp_ios_edit_menu(int how, float x, float y, float w, float h) {
    MyphpSceneHost *host = current_host();
    dispatch_async(dispatch_get_main_queue(), ^{
        MyphpMetalView *v = (MyphpMetalView *)host->view;
        if (!v || ![v isFirstResponder]) return;
        if (how == 0) { [v myphpDismissEditMenu]; return; }
        host->edit_menu_rect = CGRectMake(x, y, MAX(1.0f, w), MAX(1.0f, h));
        [v myphpShowEditMenu:how];
    });
}

// ---- Accessibility: VoiceOver reads PHP's frames ---------------------------
// PHP gives the elements a screen reader moves through as JSON whenever they change (UI\AccessElements, through
// myphp_ios_access_update): one UIAccessibilityElement per element, kept by its node's id from frame to frame so that
// VoiceOver's cursor stays on it, in the Metal view's accessibilityElements. What VoiceOver does to them (activate,
// adjust, a custom action, escape) goes back as AccessNode actions, which PHP polls (myphp_ios_poll_access_action).
// PHP describes its frames only once something asked for the elements (myphp_ios_poll_access_on). Not the reference implementation's.


// The AccessNode bits the elements carry.
enum { ACC_DISABLED = 1 << 1, ACC_CHECKED = 1 << 2, ACC_MIXED = 1 << 3, ACC_PASSWORD = 1 << 7, ACC_OFFSCREEN = 1 << 10 };
enum { ACC_PRESS = 1 << 0, ACC_FOCUS = 1 << 1, ACC_INCREMENT = 1 << 2, ACC_DECREMENT = 1 << 3, ACC_SHOW_MENU = 1 << 7 };

static void push_access_action(MyphpSceneHost *host, int64_t node, int action, int index) {
    if (!host || !host->window) return;
    int next = (host->access_head + 1) % ACCESS_QUEUE_SIZE;
    if (next != host->access_tail) {
        host->access_queue[host->access_head] = (MyphpAccessAction){node, action, index};
        host->access_head = next;
    }
    update_host(host);
}

@interface MyphpAccessElement : UIAccessibilityElement
@property (nonatomic, weak) MyphpSceneHost *host;
@property (nonatomic, assign) int64_t nodeId;
@property (nonatomic, assign) int nodeActions;
@property (nonatomic, assign) int nodeStates;
@property (nonatomic, assign) BOOL tapped; // a field: VoiceOver taps it, as a finger would, which brings its keyboard
@end

@implementation MyphpAccessElement
- (BOOL)accessibilityActivate {
    if (self.tapped) { return NO; } // VoiceOver taps its middle (accessibilityActivationPoint)
    if (self.nodeActions & ACC_PRESS) { push_access_action(self.host, self.nodeId, 0, 0); return YES; }
    if (self.nodeActions & ACC_FOCUS) { push_access_action(self.host, self.nodeId, 1, 0); return YES; }
    return NO;
}
// Reached out of view, as the next row of a list: it scrolls into view (SCROLL_INTO_VIEW), as UIKit's cells.
- (void)accessibilityElementDidBecomeFocused { if (self.nodeStates & ACC_OFFSCREEN) { push_access_action(self.host, self.nodeId, 5, 0); } }
- (void)accessibilityIncrement { push_access_action(self.host, self.nodeId, 2, 0); }
- (void)accessibilityDecrement { push_access_action(self.host, self.nodeId, 3, 0); }
@end

@interface MyphpMetalView (Access)
@end

@implementation MyphpMetalView (Access)
- (BOOL)isAccessibilityElement { return NO; }
- (NSArray *)accessibilityElements {
    if (!self.host->access_asked) { self.host->access_asked = 1; update_host(self.host); } // PHP starts describing its frames
    // A dialog or menu makes the underlying page inert just like the PHP controls.
    if (self.host->access_top) return self.host->access_list ?: @[];
    NSMutableArray *all = [NSMutableArray arrayWithArray:self.host->access_list ?: @[]];
    for (WKWebView *web in g_webviews.allValues) { if (!web.hidden && web.window && web.window == self.window) { [all addObject:web]; } } // a page's own elements, after the view's
    return all;
}
// The two-finger scrub: what is on top closes (DISMISS), as Escape.
- (BOOL)accessibilityPerformEscape {
    if (self.host->access_top == 0) { return NO; }
    push_access_action(self.host, self.host->access_top, 12, 0);
    return YES;
}
@end

static UIAccessibilityTraits access_traits(NSString *kind, int states, int actions) {
    UIAccessibilityTraits t = UIAccessibilityTraitNone;
    if ([kind isEqualToString:@"button"] || [kind isEqualToString:@"tab"] || [kind isEqualToString:@"popup"]) { t |= UIAccessibilityTraitButton; }
    else if ([kind isEqualToString:@"link"]) { t |= UIAccessibilityTraitLink; }
    else if ([kind isEqualToString:@"heading"]) { t |= UIAccessibilityTraitHeader; }
    else if ([kind isEqualToString:@"text"]) { t |= UIAccessibilityTraitStaticText; }
    else if ([kind isEqualToString:@"image"]) { t |= UIAccessibilityTraitImage; }
    else if ([kind isEqualToString:@"search"]) { t |= UIAccessibilityTraitSearchField; }
    else if ([kind isEqualToString:@"slider"]) { t |= UIAccessibilityTraitAdjustable; }
    else if ([kind isEqualToString:@"progress"]) { t |= UIAccessibilityTraitUpdatesFrequently; }
    else if ([kind isEqualToString:@"switch"] || [kind isEqualToString:@"checkbox"] || [kind isEqualToString:@"radio"]) {
        t |= UIAccessibilityTraitButton;
        if (@available(iOS 17.0, *)) { if (![kind isEqualToString:@"radio"]) { t |= UIAccessibilityTraitToggleButton; } }
    } else if ([kind isEqualToString:@"row"] && (actions & (ACC_PRESS | ACC_FOCUS))) { t |= UIAccessibilityTraitButton; }
    if (states & ACC_CHECKED) { t |= UIAccessibilityTraitSelected; }
    if (states & ACC_DISABLED) { t |= UIAccessibilityTraitNotEnabled; }
    return t;
}

// Applies PHP's elements, on the main thread.
static void apply_access(MyphpSceneHost *host, NSData *data) {
    __weak MyphpSceneHost *owner = host;
    NSDictionary *d = [NSJSONSerialization JSONObjectWithData:data options:0 error:nil];
    if (![d isKindOfClass:[NSDictionary class]] || host->view == nil) { return; }
    if (!host->access_elements) { host->access_elements = [NSMutableDictionary dictionary]; }
    NSMutableDictionary *kept = [NSMutableDictionary dictionary];
    NSMutableArray *list = [NSMutableArray array];
    NSString *showMenu = d[@"showMenu"] ?: @"Show Menu";
    for (NSDictionary *e in d[@"elements"]) {
        int64_t node = [e[@"id"] longLongValue];
        MyphpAccessElement *el = host->access_elements[@(node)] ?: [[MyphpAccessElement alloc] initWithAccessibilityContainer:host->view];
        el.host = host;
        NSString *kind = e[@"kind"];
        int states = [e[@"states"] intValue], actions = [e[@"actions"] intValue];
        el.nodeId = node;
        el.nodeActions = actions;
        el.nodeStates = states;
        el.tapped = [kind isEqualToString:@"field"] || [kind isEqualToString:@"search"];
        el.accessibilityLabel = [e[@"label"] length] ? e[@"label"] : nil;
        NSString *value = e[@"value"];
        if ([kind isEqualToString:@"switch"] || [kind isEqualToString:@"checkbox"]) { value = (states & ACC_MIXED) ? @"2" : (states & ACC_CHECKED) ? @"1" : @"0"; } // as UISwitch's
        el.accessibilityValue = (states & ACC_PASSWORD) ? nil : ([value length] ? value : nil);
        el.accessibilityHint = [e[@"hint"] length] ? e[@"hint"] : nil;
        el.accessibilityTraits = access_traits(kind, states, actions);
        el.accessibilityFrameInContainerSpace = CGRectMake([e[@"x"] doubleValue], [e[@"y"] doubleValue], [e[@"w"] doubleValue], [e[@"h"] doubleValue]);
        NSMutableArray *custom = [NSMutableArray array];
        NSArray *names = e[@"custom"];
        for (NSUInteger i = 0; i < names.count; i++) {
            int index = (int)i;
            [custom addObject:[[UIAccessibilityCustomAction alloc] initWithName:names[i] actionHandler:^BOOL(UIAccessibilityCustomAction *a) { push_access_action(owner, node, 11, index); return YES; }]];
        }
        if (actions & ACC_SHOW_MENU) {
            [custom addObject:[[UIAccessibilityCustomAction alloc] initWithName:showMenu actionHandler:^BOOL(UIAccessibilityCustomAction *a) { push_access_action(owner, node, 10, 0); return YES; }]];
        }
        el.accessibilityCustomActions = custom.count ? custom : nil;
        kept[@(node)] = el;
        [list addObject:el];
    }
    BOOL changed = list.count != host->access_list.count;
    for (NSUInteger i = 0; !changed && i < list.count; i++) { changed = list[i] != host->access_list[i]; }
    host->access_elements = kept;
    host->access_list = list;
    int64_t top = [d[@"top"] longLongValue], focus = [d[@"focus"] longLongValue];
    if (top != host->access_top) { // a dialog or a menu came or went: another screen, VoiceOver on its first element
        host->access_top = top;
        UIAccessibilityPostNotification(UIAccessibilityScreenChangedNotification, nil);
    } else if (focus != host->access_focus && focus != 0 && kept[@(focus)]) {
        UIAccessibilityPostNotification(UIAccessibilityLayoutChangedNotification, kept[@(focus)]);
    } else if (changed) {
        UIAccessibilityPostNotification(UIAccessibilityLayoutChangedNotification, nil);
    }
    host->access_focus = focus;
    for (NSString *say in d[@"say"]) { UIAccessibilityPostNotification(UIAccessibilityAnnouncementNotification, say); }
}

// C exports for PHP ext-ffi

// The elements of the frame, as JSON (UI\AccessElements::encode): applied on the main thread.
void myphp_ios_access_update(const char *json) {
    if (!json) return;
    NSData *data = [NSData dataWithBytes:json length:strlen(json)];
    MyphpSceneHost *host = current_host();
    dispatch_async(dispatch_get_main_queue(), ^{ apply_access(host, data); });
}

// 1 once, when something first asked for the elements (VoiceOver, Voice Control, Switch Control): PHP then describes its frames.
int myphp_ios_poll_access_on(void) {
    if (current_host()->access_asked == 1) { current_host()->access_asked = 2; return 1; }
    return 0;
}

// The next action VoiceOver took on an element, 0 when there is none.
int myphp_ios_poll_access_action(MyphpAccessAction *out) {
    int has = current_host()->access_tail != current_host()->access_head;
    if (has) {
        *out = current_host()->access_queue[current_host()->access_tail];
        current_host()->access_tail = (current_host()->access_tail + 1) % ACCESS_QUEUE_SIZE;
    }
    return has;
}

// Only the command letters requested by the active declarative surface.
void myphp_ios_command_letters(const char *letters) {
    NSMutableArray *commands = [NSMutableArray array];
    for (const char *p = letters; *p; p++) {
        BOOL shifted = *p >= 'A' && *p <= 'Z';
        char input = shifted ? *p - 'A' + 'a' : *p;
        if (!strchr("bdefghijklmnopqrstuwy0123456789[]=-+", input)) continue;
        NSString *key = [NSString stringWithFormat:@"%c", input];
        UIKeyModifierFlags flags = UIKeyModifierCommand | (shifted ? UIKeyModifierShift : 0);
        [commands addObject:[UIKeyCommand keyCommandWithInput:key modifierFlags:flags
            action:@selector(myphpCommand:)]];
    }
    UIViewController *controller = host_controller(current_host());
    for (UIKeyCommand *command in current_host()->commands) [controller removeKeyCommand:command];
    for (UIKeyCommand *command in commands) [controller addKeyCommand:command];
    current_host()->commands = commands;
}

@interface MyphpViewController : UIViewController <UIAdaptivePresentationControllerDelegate>
@property (nonatomic, strong) MyphpSceneHost *host;
@end

@implementation MyphpViewController {
    CGSize _laidOutSize;
}


- (void)presentationControllerDidDismiss:(UIPresentationController *)presentationController {
    if (presentationController.presentedViewController != self || self.host->sheetController != self) return;
    self.host->sheetDismissed = YES;
    update_host(self.host);
}

- (void)myphpCommand:(UIKeyCommand *)command {
    if (self.presentedViewController || !self.view.window.isKeyWindow ||
        self.view.window.windowScene.activationState != UISceneActivationStateForegroundActive) return;
    for (UIKeyCommand *registered in self.host->commands) {
        if ([registered.input isEqual:command.input] && registered.modifierFlags == command.modifierFlags) {
            push_input_event(self.host, (registered.modifierFlags & UIKeyModifierShift) ? 8 : 7, registered.input.UTF8String);
            update_host(self.host);
            return;
        }
    }
}

- (void)loadView {
    id<MTLDevice> device = MTLCreateSystemDefaultDevice();
    MyphpMetalView *v = [[MyphpMetalView alloc] initWithFrame:[[UIScreen mainScreen] bounds] device:device];
    v.host = self.host;
    if (@available(iOS 13.4, *)) {
        UIHoverGestureRecognizer *hover = [[UIHoverGestureRecognizer alloc] initWithTarget:v action:@selector(myphpHover:)];
        hover.allowedTouchTypes = @[@(UITouchTypeIndirectPointer)];
        [v addGestureRecognizer:hover];
        UIPanGestureRecognizer *wheel = [[UIPanGestureRecognizer alloc] initWithTarget:v action:@selector(myphpWheel:)];
        wheel.allowedTouchTypes = @[];
        wheel.allowedScrollTypesMask = UIScrollTypeMaskAll;
        wheel.cancelsTouchesInView = NO;
        [v addGestureRecognizer:wheel];
    }
    // Web views belong beneath the renderer's native holes, not above
    // controls painted later in that same Metal layer.
    UIView *root = [[UIView alloc] initWithFrame:v.frame];
    v.autoresizingMask = UIViewAutoresizingFlexibleWidth | UIViewAutoresizingFlexibleHeight;
    if (self.host->sheetOwner) {
        v.opaque = NO;
        v.backgroundColor = UIColor.clearColor;
        (void)root.keyboardLayoutGuide;
    } else {
        v.backgroundColor = [UIColor colorWithRed:0.09 green:0.09 blue:0.11 alpha:1.0];
    }
    [root addSubview:v];
    root.accessibilityElements = @[v]; // v enumerates its controls and the visible pages
    v.colorPixelFormat = MTLPixelFormatBGRA8Unorm;
    v.clearColor = MTLClearColorMake(0.09, 0.09, 0.11, 1.0);
    v.paused = YES;
    v.enableSetNeedsDisplay = NO;
    // UIKit recognizers receive all fingers even when the raw touch path
    // takes only one. Recognition cancels that press, never the sibling WebView.
    v.multipleTouchEnabled = NO;
    [v addGestureRecognizer:[[UIPinchGestureRecognizer alloc] initWithTarget:v action:@selector(myphpPinch:)]];
    [v addInteraction:[[UIDropInteraction alloc] initWithDelegate:v]];
    [v addInteraction:[[UIDragInteraction alloc] initWithDelegate:v]];
    self.host->view = v;
    self.view = root;

    // The view over the materials, as large as the Metal view, clear, taking no touches (myphp_ios_get_over_view).
    MTKView *over = [[MTKView alloc] initWithFrame:v.bounds device:device];
    over.colorPixelFormat = MTLPixelFormatBGRA8Unorm;
    over.clearColor = MTLClearColorMake(0, 0, 0, 0);
    over.opaque = NO;
    over.backgroundColor = [UIColor clearColor];
    over.paused = YES;
    over.enableSetNeedsDisplay = NO;
    over.userInteractionEnabled = NO;
    over.autoresizingMask = UIViewAutoresizingFlexibleWidth | UIViewAutoresizingFlexibleHeight;
    [v addSubview:over];
    self.host->over_view = over;
}

- (UIInterfaceOrientationMask)supportedInterfaceOrientations {
    return fullscreenPlayer ? UIInterfaceOrientationMaskLandscape : [super supportedInterfaceOrientations];
}

- (void)viewDidLayoutSubviews {
    [super viewDidLayoutSubviews];
    if (!self.host->view || !self.host->over_view) return; // A closing controller can receive a final layout.
    // PHP presents the layer's nextDrawable directly, bypassing the MTKView
    // draw cycle that normally propagates drawableSize to its CAMetalLayer.
    BOOL resized = NO;
    for (MTKView *view in @[self.host->view, self.host->over_view]) {
        CAMetalLayer *layer = (CAMetalLayer *)view.layer;
        CGSize pixels = view.drawableSize;
        if (pixels.width > 0 && pixels.height > 0 && !CGSizeEqualToSize(layer.drawableSize, pixels)) {
            layer.drawableSize = pixels;
            resized = YES;
        }
    }
    CGSize size = self.view.bounds.size;
    if (resized || !CGSizeEqualToSize(_laidOutSize, size)) {
        _laidOutSize = size;
        // A paused MTKView does not draw its new bounds itself. Wake the PHP
        // frame scheduler so it lays out both the Metal view and its web views.
        update_host(self.host);
    }
}

- (void)viewSafeAreaInsetsDidChange {
    [super viewSafeAreaInsetsDidChange];
    update_host(self.host);
}

+ (void)onDisplayLink:(CADisplayLink *)link {
    link.paused = YES;
    g_frame_pending = NO;
    phone_turn((int64_t)(link.timestamp * 1000.0), -1);
}

- (void)viewDidAppear:(BOOL)animated {
    [super viewDidAppear:animated];
    update_host(self.host);
    update_is_dark(self.traitCollection);
    if (!g_display_link) {
        g_display_link = [CADisplayLink displayLinkWithTarget:MyphpViewController.class selector:@selector(onDisplayLink:)];
        if (@available(iOS 15.0, *)) {
            g_display_link.preferredFrameRateRange = CAFrameRateRangeMake(60, 120, 120);
        }
        g_display_link.paused = !g_frame_pending || g_app_paused;
        [g_display_link addToRunLoop:[NSRunLoop mainRunLoop] forMode:NSRunLoopCommonModes];
    }
}

- (void)traitCollectionDidChange:(UITraitCollection *)previousTraitCollection {
    [super traitCollectionDidChange:previousTraitCollection];
    update_is_dark(self.traitCollection);
    g_theme_changed = 1;
    update_host(self.host);
}

- (BOOL)prefersStatusBarHidden {
    return fullscreenPlayer != nil;
}
@end

// The controller lives in the owner's UIWindowScene. Negative tokens select its
// input queues and Metal views without publishing another connected scene.
static void finish_sheet(MyphpSceneHost *host) {
    MyphpSceneHost *owner = scene_hosts[@(host->sheetOwner)];
    if (owner && owner->sheetToken == host->token) {
        owner->sheetToken = 0;
        if (owner->wants_keyboard) myphp_ensure_keyboard_on_main(owner, NO);
        update_host(owner);
    }
    host->sheetController = nil;
    host->window = nil;
    host->view = nil;
    host->over_view = nil;
    host->access_elements = nil;
    host->access_list = nil;
    host->materials = nil;
}

static void dismiss_sheet(MyphpSceneHost *host) {
    UIViewController *vc = host->sheetController;
    if ((vc.isBeingPresented || vc.isBeingDismissed) && [vc.transitionCoordinator
        animateAlongsideTransition:nil completion:^(id<UIViewControllerTransitionCoordinatorContext> context) {
            dispatch_async(dispatch_get_main_queue(), ^{ dismiss_sheet(host); });
        }]) return;
    if (vc.presentingViewController && !host->sheetDismissed) {
        [vc dismissViewControllerAnimated:host->active completion:^{ finish_sheet(host); }];
    } else {
        finish_sheet(host);
    }
}

void myphp_ios_end_sheet(int token) {
    MyphpSceneHost *host = scene_hosts[@(token)];
    if (!host || !host->sheetOwner) return;
    myphp_ios_end_dialog(token);
    [scene_hosts removeObjectForKey:@(token)];
    if (selected_host == host) selected_host = nil;
    host->wants_keyboard = NO;
    host->drop_sequence++;
    dismiss_sheet(host);
}

int myphp_ios_sheet_dismissed(void) { return current_host()->sheetDismissed; }

int myphp_ios_sheet_compact(int horizontal) {
    UITraitCollection *traits = current_host()->view.traitCollection;
    return (horizontal ? traits.horizontalSizeClass : traits.verticalSizeClass) == UIUserInterfaceSizeClassCompact;
}

// Zero waits for the current presentation/scene transition to wake the owner.
int myphp_ios_create_sheet(const char *kind) {
    MyphpSceneHost *owner = current_host();
    UIViewController *root = owner->window.rootViewController;
    if (owner->token <= 0 || !owner->active || owner->sheetToken || !root.viewIfLoaded.window) return 0;
    UIViewController *other = root.presentedViewController;
    if (other) {
        if (other.isBeingDismissed) [other.transitionCoordinator animateAlongsideTransition:nil
            completion:^(id<UIViewControllerTransitionCoordinatorContext> context) { update_host(owner); }];
        return 0;
    }
    static int serial;
    MyphpSceneHost *host = [MyphpSceneHost new];
    host->token = --serial;
    host->sheetOwner = owner->token;
    host->active = owner->active;
    host->window = owner->window;
    host->autocapitalization = UITextAutocapitalizationTypeSentences;
    owner->sheetToken = host->token;
    scene_hosts[@(host->token)] = host;
    MyphpViewController *vc = [MyphpViewController new];
    vc.host = host;
    host->sheetController = vc;
    if (!strcmp(kind, "fullScreen")) vc.modalPresentationStyle = UIModalPresentationFullScreen;
    if (!strcmp(kind, "popover")) vc.modalPresentationStyle = UIModalPresentationPopover;
    [vc loadViewIfNeeded];
    vc.view.frame = root.view.bounds;
    vc.presentationController.delegate = vc;
    return host->token;
}

static UISheetPresentationControllerDetent *sheet_detent(NSArray *item) {
    NSString *kind = item[0];
    if ([kind isEqual:@"medium"]) return UISheetPresentationControllerDetent.mediumDetent;
    if ([kind isEqual:@"large"]) return UISheetPresentationControllerDetent.largeDetent;
    CGFloat value = [item[1] doubleValue];
    BOOL fraction = [kind isEqual:@"fraction"];
    NSString *key = [NSString stringWithFormat:@"%@:%@", kind, item[1]];
    return [UISheetPresentationControllerDetent customDetentWithIdentifier:key
        resolver:^CGFloat(id<UISheetPresentationControllerDetentResolutionContext> context) {
            CGFloat max = context.maximumDetentValue;
            return fraction ? max * value : MIN(max, value);
        }];
}

void myphp_ios_configure_sheet(const char *json) {
    MyphpSceneHost *host = current_host();
    UIViewController *vc = host->sheetController;
    if (!vc || host->sheetDismissed) return;
    NSDictionary *spec = [NSJSONSerialization JSONObjectWithData:[NSData dataWithBytes:json length:strlen(json)]
        options:0 error:nil];
    if (![spec isKindOfClass:NSDictionary.class]) {
        host->sheetDismissed = YES;
        update_host(host);
        return;
    }
    vc.modalInPresentation = [spec[@"locked"] boolValue];
    if (vc.modalPresentationStyle == UIModalPresentationPopover) {
        NSArray *a = spec[@"anchor"], *size = spec[@"size"];
        UIPopoverPresentationController *pop = vc.popoverPresentationController;
        MyphpSceneHost *parent = scene_hosts[@(host->sheetOwner)];
        if (!parent || a.count != 4 || size.count != 2) return;
        pop.sourceView = parent->view;
        pop.sourceRect = CGRectMake([a[0] doubleValue], [a[1] doubleValue], [a[2] doubleValue], [a[3] doubleValue]);
        NSString *edge = spec[@"edge"];
        BOOL rtl = parent->view.effectiveUserInterfaceLayoutDirection == UIUserInterfaceLayoutDirectionRightToLeft;
        UIPopoverArrowDirection direction = UIPopoverArrowDirectionAny;
        if ([edge isEqual:@"top"]) direction = UIPopoverArrowDirectionUp;
        if ([edge isEqual:@"bottom"]) direction = UIPopoverArrowDirectionDown;
        if ([edge isEqual:@"leading"]) direction = rtl ? UIPopoverArrowDirectionRight : UIPopoverArrowDirectionLeft;
        if ([edge isEqual:@"trailing"]) direction = rtl ? UIPopoverArrowDirectionLeft : UIPopoverArrowDirectionRight;
        pop.permittedArrowDirections = direction;
        vc.preferredContentSize = CGSizeMake([size[0] doubleValue], [size[1] doubleValue]);
    } else if (vc.modalPresentationStyle != UIModalPresentationFullScreen) {
        UISheetPresentationController *sheet = vc.sheetPresentationController;
        NSArray *levels = spec[@"detents"];
        NSMutableArray *detents = [NSMutableArray array];
        for (NSArray *level in levels) [detents addObject:sheet_detent(level)];
        sheet.detents = detents.count ? detents : @[UISheetPresentationControllerDetent.largeDetent];
        NSNumber *grabber = spec[@"grabber"];
        sheet.prefersGrabberVisible = grabber ? grabber.boolValue : detents.count > 1;
        NSNumber *radius = spec[@"radius"];
        sheet.preferredCornerRadius = radius ? radius.doubleValue : UISheetPresentationControllerAutomaticDimension;
    }
    if (vc.presentingViewController || vc.isBeingDismissed) return;
    UIViewController *owner = host->window.rootViewController;
    if (owner.presentedViewController || !owner.viewIfLoaded.window) {
        host->sheetDismissed = YES;
        update_host(host);
        return;
    }
    [owner.view endEditing:YES];
    MyphpSceneHost *parent = scene_hosts[@(host->sheetOwner)];
    if (parent) parent->keyboard_height = 0;
    [owner presentViewController:vc animated:YES completion:^{ update_host(host); }];
}

// The scene delegate owns the primary controller, not the presented sheet.
@interface MyphpSceneDelegate : UIResponder <UIWindowSceneDelegate>
@property (nonatomic, strong) UIWindow *window;
@property (nonatomic, strong) MyphpSceneHost *host;
@end

@implementation MyphpSceneDelegate
- (void)scene:(UIScene *)scene willConnectToSession:(UISceneSession *)session options:(UISceneConnectionOptions *)connectionOptions {
    UIWindowScene *ws = (UIWindowScene *)scene;
    self.window = [[UIWindow alloc] initWithWindowScene:ws];
    static int serial;
    if (!scene_hosts) scene_hosts = [NSMutableDictionary dictionary];
    MyphpSceneHost *host = [MyphpSceneHost new];
    self.host = host;
    host->token = ++serial;
    if (connectionOptions.userActivities.count == 1 && !connectionOptions.URLContexts.count) {
        NSUserActivity *activity = connectionOptions.userActivities.anyObject;
        id request = activity.userInfo[@"request"];
        if ([activity.activityType isEqual:scene_activity()] && !activity.webpageURL &&
            [request isKindOfClass:NSString.class] && [request length] == 32)
            host->request = [request copy];
    }
    host->autocapitalization = UITextAutocapitalizationTypeSentences;
    scene_hosts[@(serial)] = host;
    if (scene_hosts.count == 1) selected_host = host;
    host->window = self.window;
    MyphpViewController *controller = [MyphpViewController new];
    controller.host = host;
    self.window.rootViewController = controller;
    [self.window makeKeyAndVisible];
    for (NSUserActivity *a in connectionOptions.userActivities) { if (a.webpageURL) { push_open_url_event(self.host, [a.webpageURL.absoluteString UTF8String]); } }
    for (UIOpenURLContext *u in connectionOptions.URLContexts) { push_open_url_event(self.host, [u.URL.absoluteString UTF8String]); }
    if (!g_php_started) {
        g_php_started = YES;
        dispatch_async(dispatch_get_main_queue(), ^{ start_php(); });
    } else {
        phone_wake(); // the existing headless host can now deliver whenReady
    }
}

- (void)scene:(UIScene *)scene openURLContexts:(NSSet<UIOpenURLContext *> *)URLContexts {
    for (UIOpenURLContext *u in URLContexts) { push_open_url_event(self.host, [u.URL.absoluteString UTF8String]); }
}

- (void)sceneDidEnterBackground:(UIScene *)scene {
    for (MyphpWebNavigation *nav in g_navigation.allValues)
        if (nav.mediaView.window.windowScene == scene) [nav resetMedia];
    self.host->foreground = NO;
    for (MyphpSceneHost *other in scene_hosts.allValues) if (other->foreground) return;
    g_app_paused = 1;
    if (g_display_link) { g_display_link.paused = YES; }
}

- (void)sceneWillResignActive:(UIScene *)scene {
    self.host->drop_sequence++;
    if (g_prompt.viewIfLoaded.window.windowScene == scene) finish_prompt(g_prompt, 3);
    for (MyphpWebNavigation *nav in g_navigation.allValues)
        if (nav.download.owner.window.windowScene == scene) [nav.download leaveScene];
    for (MyphpWebNavigation *nav in g_navigation.allValues)
        if (nav.mediaView.window.windowScene == scene) {
            [nav cancelHistorySwipe];
            [nav cancelRepost];
        }
    MyphpSceneHost *sheet = scene_hosts[@(self.host->sheetToken)];
    if (sheet) {
        sheet->active = NO;
        sheet->keyboard_height = 0;
        sheet->drop_sequence++;
    }
    self.host->active = NO;
    self.host->resigned = YES;
    self.host->keyboard_height = 0;
    update_host(self.host);
    for (MyphpSceneHost *other in scene_hosts.allValues) if (other->active) return;
    int generation = atomic_load(&g_activity_generation);
    if (!(generation & 1)) return;
    finish_resign_task(g_resign_generation);
    g_resign_generation = generation + 1;
    // Keep the app running until its resign-active listeners have saved, even if iOS suspends the scene.
    g_resign_task = [[UIApplication sharedApplication] beginBackgroundTaskWithName:@"MyPHP resign active" expirationHandler:^{
        finish_resign_task(generation + 1);
    }];
    atomic_store(&g_activity_generation, generation + 1);
    phone_wake();
}

- (void)sceneDidBecomeActive:(UIScene *)scene {
    for (MyphpWebNavigation *nav in g_navigation.allValues)
        if (nav.download.owner.window.windowScene == scene) [nav.download returnToScene];
    MyphpSceneHost *sheet = scene_hosts[@(self.host->sheetToken)];
    if (sheet) {
        sheet->active = YES;
        update_host(sheet);
        if (sheet->wants_keyboard) myphp_ensure_keyboard_on_main(sheet, YES);
    }
    self.host->active = YES;
    update_host(self.host);
    int generation = atomic_load(&g_activity_generation);
    if (!(generation & 1)) atomic_store(&g_activity_generation, generation + 1);
    phone_wake();
    if (self.host->wants_keyboard && self.host->view) {
        myphp_ensure_keyboard_on_main(self.host, YES);
    }
}

- (void)sceneWillEnterForeground:(UIScene *)scene {
    self.host->foreground = YES;
    g_app_paused = 0;
    g_display_link.paused = !g_frame_pending;
    update_host(self.host);
}

- (void)sceneDidDisconnect:(UIScene *)scene {
    MyphpSceneHost *host = self.host;
    if (!host) return;
    if (host->active) [self sceneWillResignActive:scene];
    for (MyphpWebNavigation *nav in g_navigation.allValues) {
        if (nav.mediaView.window.windowScene != scene) continue;
        [nav resetMedia];
        [nav cancelFileActions];
    }
    if (host->sheetToken) myphp_ios_end_sheet(host->sheetToken);
    myphp_ios_end_dialog(host->token);
    [scene_hosts removeObjectForKey:@(host->token)];
    if (selected_host == host) selected_host = nil;
    host->drop_sequence++;
    host->window = nil;
    host->over_view = nil;
    host->view = nil;
    host->access_list = nil;
    host->access_elements = nil;
    host->materials = nil;
    self.window = nil;
    phone_wake();
}
@end

@interface MyphpAppDelegate : UIResponder <UIApplicationDelegate, UNUserNotificationCenterDelegate>
@end

@implementation MyphpAppDelegate
- (BOOL)application:(UIApplication *)application didFinishLaunchingWithOptions:(NSDictionary *)launchOptions {
    g_resign_task = UIBackgroundTaskInvalid;
#if __IPHONE_OS_VERSION_MAX_ALLOWED >= 260000
    if (@available(iOS 26.0, *)) web_continue_download = web_request_continuation;
#endif
    myphp_log_line(OS_LOG_TYPE_DEFAULT, "[myphp-ios]", "Application did finish launching");

    // Start network path monitor
    g_path_monitor = nw_path_monitor_create();
    nw_path_monitor_set_queue(g_path_monitor, dispatch_get_main_queue());
    nw_path_monitor_set_update_handler(g_path_monitor, ^(nw_path_t path) {
        nw_path_status_t status = nw_path_get_status(path);
        g_network_connected = (status == nw_path_status_satisfied);
        g_network_is_cellular = nw_path_uses_interface_type(path, nw_interface_type_cellular);
        g_network_is_expensive = nw_path_is_expensive(path) || nw_path_is_constrained(path);
        g_network_changed = 1;
        request_update();
    });
    nw_path_monitor_start(g_path_monitor);

    [UNUserNotificationCenter currentNotificationCenter].delegate = self;

    // The text size or Reduce Motion changed in Settings: the theme and the windows follow (Window polls myphp_ios_poll_theme_changed).
    for (NSNotificationName name in @[UIContentSizeCategoryDidChangeNotification, UIAccessibilityReduceMotionStatusDidChangeNotification]) {
        [[NSNotificationCenter defaultCenter] addObserverForName:name object:nil queue:[NSOperationQueue mainQueue] usingBlock:^(NSNotification *n) {
            g_theme_changed = 1;
            request_update();
        }];
    }
    [[NSNotificationCenter defaultCenter] addObserverForName:NSCurrentLocaleDidChangeNotification object:nil queue:[NSOperationQueue mainQueue] usingBlock:^(NSNotification *n) {
        g_locale_changed = 1;
        request_update();
    }];

    [[NSNotificationCenter defaultCenter] addObserverForName:UIKeyboardWillShowNotification object:nil queue:[NSOperationQueue mainQueue] usingBlock:^(NSNotification *n) {
        MyphpSceneHost *host = keyboard_host();
        host->keyboard_presenting = 1;
    }];
    [[NSNotificationCenter defaultCenter] addObserverForName:UIKeyboardDidShowNotification object:nil queue:[NSOperationQueue mainQueue] usingBlock:^(NSNotification *n) {
        MyphpSceneHost *host = keyboard_host();
        host->keyboard_presenting = 0;
        if (host->sheetOwner) update_host(host);
    }];
    [[NSNotificationCenter defaultCenter] addObserverForName:UIKeyboardDidHideNotification object:nil queue:[NSOperationQueue mainQueue] usingBlock:^(NSNotification *n) {
        MyphpSceneHost *host = keyboard_host();
        host->keyboard_presenting = 0;
        host->keyboard_height = 0.0f;
        update_host(host);
    }];
    [[NSNotificationCenter defaultCenter] addObserverForName:UIKeyboardWillChangeFrameNotification object:nil queue:[NSOperationQueue mainQueue] usingBlock:^(NSNotification *n) {
        MyphpSceneHost *host = keyboard_host();
        CGRect end = [n.userInfo[UIKeyboardFrameEndUserInfoKey] CGRectValue];
        CGRect bounds = host->window ? host->window.bounds : [UIScreen mainScreen].bounds;
        CGRect localEnd = host->window ? [host->window convertRect:end fromView:nil] : end;
        float h = (float)(CGRectGetMaxY(bounds) - CGRectGetMinY(localEnd));
        host->keyboard_height = h > 0 && h <= CGRectGetHeight(bounds) ? h : 0.0f; // off the bottom edge: hidden
        if (host->keyboard_height > 0.0f) { host->keyboard_presenting = 0; }
        update_host(host);
    }];

    id identifiers = [NSBundle.mainBundle objectForInfoDictionaryKey:@"BGTaskSchedulerPermittedIdentifiers"];
    if ([identifiers isKindOfClass:NSArray.class] && [identifiers count] > 0) {
        g_php_started = YES;
        jobRegistrationOpen = YES;
        start_php();
        jobRegistrationOpen = NO;
    }
    return YES;
}

- (UISceneConfiguration *)application:(UIApplication *)application configurationForConnectingSceneSession:(UISceneSession *)session options:(UISceneConnectionOptions *)options {
    UISceneConfiguration *c = [[UISceneConfiguration alloc] initWithName:@"Default" sessionRole:session.role];
    c.delegateClass = [MyphpSceneDelegate class];
    return c;
}

- (void)applicationDidReceiveMemoryWarning:(UIApplication *)application {
    g_memory_warning = 1;
    phone_wake();
}

- (void)userNotificationCenter:(UNUserNotificationCenter *)center willPresentNotification:(UNNotification *)notification withCompletionHandler:(void (^)(UNNotificationPresentationOptions options))completionHandler {
    completionHandler(UNNotificationPresentationOptionBanner | UNNotificationPresentationOptionSound);
}

- (void)userNotificationCenter:(UNUserNotificationCenter *)center didReceiveNotificationResponse:(UNNotificationResponse *)response withCompletionHandler:(void (^)(void))completionHandler {
    NSString *ident = response.notification.request.identifier;
    dispatch_async(dispatch_get_main_queue(), ^{ push_notif_click(ident.UTF8String); });
    completionHandler();
}
@end

int main(int argc, char * argv[]) {
    @autoreleasepool {
        return UIApplicationMain(argc, argv, nil, NSStringFromClass([MyphpAppDelegate class]));
    }
}
