// M1 native page runtime prototype, used by explicit test hosts only.
// The public WebView adapter is not implemented yet.
// CEF owns its threads; no CEF callback enters PHP. PHP drives this on the UI thread.
#import <AppKit/AppKit.h>
#import <AVFoundation/AVFoundation.h>
#import <CoreServices/CoreServices.h>
#import <LocalAuthentication/LocalAuthentication.h>
#include <dlfcn.h>
#include <sys/xattr.h>
#include <algorithm>
#include <atomic>
#include <cstdio>
#include <cstring>
#include <deque>
#include <memory>
#include <mutex>
#include <random>
#include <string>
#include <string_view>
#include <type_traits>
#include <unordered_map>
#include <unordered_set>
#include <vector>
#include "include/cef_application_mac.h"
#include "include/cef_command_ids.h"
#include "include/capi/cef_app_capi.h"
#include "include/capi/cef_browser_capi.h"
#include "include/capi/cef_client_capi.h"
#include "include/capi/cef_context_menu_handler_capi.h"
#include "include/capi/cef_auth_callback_capi.h"
#include "include/capi/cef_devtools_message_observer_capi.h"
#include "include/capi/cef_parser_capi.h"
#include "include/capi/cef_image_capi.h"
#include "include/capi/cef_values_capi.h"
#include "include/capi/cef_request_context_capi.h"
#include "include/capi/cef_request_context_handler_capi.h"
#include <sys/stat.h>
#include "include/capi/cef_find_handler_capi.h"
#include "include/capi/cef_download_handler_capi.h"
#include "include/wrapper/cef_library_loader.h"

@interface MyPHPCEFApplication : NSApplication <CefAppProtocol> {
    BOOL handlingSendEvent;
}
@end
@implementation MyPHPCEFApplication
- (BOOL)isHandlingSendEvent { return handlingSendEvent; }
- (void)setHandlingSendEvent:(BOOL)value { handlingSendEvent = value; }
- (void)sendEvent:(NSEvent*)event {
    CefScopedSendingEvent scope;
    [super sendEvent:event];
}
@end

namespace {
enum EventKind { Address = 1, Title, Commit, Finish, Fail, Loading, Closed, NewTab, FindResult, DownloadRequest, DownloadUpdate, Favicon, SiteDataCleared, PermissionAsked, PermissionCanceled, AuthAsked, AuthCanceled, FileSelectionAsked, FileSelectionCanceled, StatusMessage, PermissionRefused, Focus, MouseDown, TopColor, Gone, Audible, WindowOpen, PictureInPicture, PasswordPrompt, PasswordPromptCanceled, ManagePasswords, WebStoreInstallFinished };
// Why a permission prompt was answered here, the app not asked (PermissionRefused's code).
enum PermissionRefusal { RefusedOff = 1, RefusedBusy = 2, RefusedOrigin = 4, RefusedNotMain = 8, RefusedKinds = 16 };
enum DownloadPhase { AwaitingDestination, Downloading, Paused, Completed, Canceled, Interrupted };
enum PermissionBits { Camera = 1, Microphone = 2, Geolocation = 4, Notifications = 8, LocalNetwork = 16, LoopbackNetwork = 32 };
enum PermissionDecision { DenyPermission = 0, AllowPermission = 1, DismissPermission = 2 };
bool eventsPending = false; // CEF page callbacks and the pump are on the UI thread
void (*eventWakeup)() = nullptr;
int nativeCallDepth = 0;
struct NativeCall {
    NativeCall() { ++nativeCallDepth; }
    ~NativeCall() { --nativeCallDepth; }
};
struct Event {
    int kind = 0, code = 0, flags = 0;
    std::string url, text;
    uint64_t request = 0; // app find token or CEF download id
    int64_t received = 0, total = -1;
    std::string bytes; // bounded decoded favicon PNG, not NUL-terminated text
};
struct NativeDownload {
    cef_before_download_callback_t* destination = nullptr;
    cef_download_item_callback_t* control = nullptr;
    std::string url, path;
    int64_t total = -1, received = 0;
    bool accepted = false;
    int deferredAction = -1;
};
struct NativePermission {
    uint64_t request = 0, promptId = 0;
    unsigned kinds = 0, mediaMask = 0, osAsked = 0;
    std::string origin;
    cef_media_access_callback_t* media = nullptr;
    cef_permission_prompt_callback_t* prompt = nullptr;
    bool deciding = false;
};
struct NativeAuth {
    uint64_t request = 0, navigation = 0;
    std::string url, host, realm, scheme;
    int port = 0;
    bool published = false;
    cef_auth_callback_t* callback = nullptr;
};
struct NativeFileSelection {
    uint64_t request = 0;
    std::string origin;
    bool multiple = false;
    cef_file_dialog_callback_t* callback = nullptr;
};
struct PageState {
    cef_browser_t* browser = nullptr; // owned until on_before_close
    std::string contextId;
    bool privateContext = false;
    NSView* parent = nil;
    std::string title, url;
    int loadStatus = 0;
    bool webStoreInstallPending = false;
    uint64_t loadCount = 0;
    uint64_t findRequest = 0;
    int lastFindIdentifier = -1, findFloor = -1;
    cef_registration_t* devToolsObserver = nullptr; // for the fixed DevTools methods below only
    int siteDataMessage = 0;
    int pipMessage = 0; // picture in picture's script awaited, its failure logged
    // Whether the page plays sound (Page::isAudible, audibleChanged), as WebKit's _isPlayingAudio, while the app listens: a
    // script of the page's tells, through a DevTools binding, whether a video or a sound of it plays audibly.
    bool audibleRequests = false, audible = false, audibleStarted = false;
    // A video of the page going into or out of picture in picture (Page's pictureInPictureChanged), told by the same script,
    // while the app listens: whether it is in it and whether the video plays, which tells "Back to tab" (it plays on) from
    // the window's close (Chromium pauses it).
    bool pipRequests = false;
    // The color along the page's top edge as drawn (Page::topColor), as Arc's split panes take it: the top row of the page's
    // frames as Chromium's screencast sends them, scaled down, the color most of it has. A frame is acknowledged a second on,
    // so that at most one a second comes, and only as the page draws; a capture of a part of the page would change its
    // viewport for the time of it, which shows as a flash.
    bool topRequests = false;
    std::string topTold, topError; // #rrggbb told last; the failure logged last, logged once
    int topMessage = 0; // Page.startScreencast awaited
    uint64_t siteDataRequest = 0;
    bool closing = false, closed = false, tabRequests = false;
    // A site's popup (window.open with its features: a sign-in window) made as a real page while the app decides
    // (Page::setWindowOpenHandler), so that window.opener carries its result back. windowOpenRequests: the app decides.
    // A popup's own: the page that opened it, its address and size, told to the opener once Chromium made its browser.
    bool windowOpenRequests = false;
    std::weak_ptr<PageState> opener;
    std::string openURL;
    int openWidth = 0, openHeight = 0;
    uint64_t popupId = 0;
    // The page in fullscreen (the Fullscreen API: a video's fullscreen button or double click), as Chrome and Arc show it:
    // the window goes full screen if it was not, and the page covers it, over the app's own content. Where the page was, and
    // where the app lays it out meanwhile, apply when it leaves; the window leaves full screen if the page put it there.
    bool fullscreen = false, fullscreenWindow = false, fullscreenHidden = false, fullscreenPlace = false;
    NSView* fullscreenAbove = nil; // the sibling the page was under
    NSRect fullscreenParent{}, fullscreenView{};
    NSAutoresizingMaskOptions fullscreenParentMask = 0, fullscreenViewMask = 0;
    double fullscreenPlaceArgs[8]{};
    id fullscreenObserver = nil;
    bool permissionRequests = false;
    std::unique_ptr<NativePermission> permission;
    // Auth arrives on CEF's IO thread. Only this short locked slot is
    // shared with it; native view state and the event deque remain UI-only.
    std::mutex authMutex;
    bool authEnabled = false;
    uint64_t authNavigation = 0;
    std::string authOrigin;
    std::unique_ptr<NativeAuth> auth;
    bool fileSelectionRequests = false;
    std::unique_ptr<NativeFileSelection> fileSelection;
    std::atomic<bool> downloadRequests{false}; // also read by the IO-thread policy
    std::string approvedDownloadURL; // one explicit user request, consumed once
    uint64_t pendingMenuImageCopy = 0;
    NSInteger menuImagePasteboardChange = 0;
    std::unordered_map<uint32_t, NativeDownload> downloads;
    bool faviconRequests = false, faviconBusy = false;
    uint64_t faviconRevision = 0;
    std::string faviconDocument;
    std::vector<std::string> faviconCandidates;
    size_t faviconIndex = 0;
    bool passwordRequests = false, managePasswordRequests = false;
    uint64_t passwordPromptRequest = 0;
    std::mutex cookieMutex;
    std::string cookieJson = "[]";
    std::string cookieScratch;
    std::string historyJson; // myphp_cef_navigation_history's answer, built as the visitor goes
    int historyIndex = -1;
    // Bound page-originated title/address churn. Overflow is an explicit
    // error when the consumer next drains, not an unnoticed loss of events.
    static constexpr size_t maxPending = 256;
    std::deque<Event> events;
    Event delivered;
    bool overflow = false;
    void post(Event event) {
        eventsPending = true; // close acknowledgement still wakes even if the event queue overflowed
        if (overflow) return;
        if (events.size() >= maxPending) { overflow = true; return; }
        events.push_back(std::move(event));
    }
    void postStatus(std::string text) {
        for (auto& queued : events) {
            if (queued.kind == StatusMessage) {
                queued.text = std::move(text); eventsPending = true; return;
            }
        }
        post({StatusMessage, 0, 0, {}, std::move(text)});
    }
    void postDownload(Event event) {
        // One queued progress snapshot per download, including its terminal
        // state; hundreds of chunks cannot starve ordinary page events.
        for (auto& queued : events) {
            if (queued.kind == DownloadUpdate && queued.request == event.request) {
                queued = std::move(event); eventsPending = true; return;
            }
        }
        post(std::move(event));
    }
};

// CEF C API callback objects are ref counted, including calls from foreign threads.
template<class T> struct Ref {
    T api{};
    std::atomic<int> refs{1};
    std::shared_ptr<PageState> page;
    uint64_t generation = 0; // per-request callbacks (favicon)
    static inline std::atomic<int> live{0};
    explicit Ref(std::shared_ptr<PageState> owner) : page(std::move(owner)) {
        ++live;
        api.base.size = sizeof(T);
        api.base.add_ref = [](cef_base_ref_counted_t* b) { ++from(b)->refs; };
        api.base.release = [](cef_base_ref_counted_t* b) -> int {
            auto* p = from(b);
            if (--p->refs == 0) { delete p; return 1; }
            return 0;
        };
        api.base.has_one_ref = [](cef_base_ref_counted_t* b) -> int { return from(b)->refs == 1; };
        api.base.has_at_least_one_ref = [](cef_base_ref_counted_t* b) -> int { return from(b)->refs > 0; };
    }
    ~Ref() { --live; }
    static Ref* from(cef_base_ref_counted_t* b) { return reinterpret_cast<Ref*>(b); }
    static Ref* fromApi(T* api) { return reinterpret_cast<Ref*>(api); }
    static T* make(std::shared_ptr<PageState> page = {}) {
        static_assert(std::is_standard_layout_v<Ref>);
        return &(new Ref(std::move(page)))->api;
    }
};
struct String {
    cef_string_t value{};
    explicit String(const char* s) { cef_string_utf8_to_utf16(s, std::strlen(s), &value); }
    ~String() { cef_string_utf16_clear(&value); }
};
std::string utf8(const cef_string_t* s) {
    if (!s || !s->str) return {};
    cef_string_utf8_t text{};
    cef_string_utf16_to_utf8(s->str, s->length, &text);
    std::string result(text.str ? text.str : "", text.length);
    cef_string_utf8_clear(&text);
    return result;
}
// Runtime explicitly selects local fixtures or restricted HTTP(S). File,
// custom protocols and credential URLs are not enabled. Downloads require
// a separate app opt-in and explicit destination decision.
bool remoteEnabled = false; // set once before CEF starts; read-only to IO callbacks
bool httpURL(const std::string& url) {
    const size_t start = url.rfind("https://", 0) == 0 ? 8 : (url.rfind("http://", 0) == 0 ? 7 : 0);
    if (!start) return false;
    const auto end = url.find_first_of("/?#", start);
    const std::string_view authority = std::string_view(url).substr(start, end == std::string::npos ? end : end - start);
    return !authority.empty() && authority.find('@') == std::string::npos;
}
// Chromium's URL parser supplies the canonical origin, including default
// port handling and IDN normalization, not a path or a cookie domain.
std::string httpOrigin(const std::string& url) {
    if (!httpURL(url)) return {};
    String value(url.c_str());
    cef_urlparts_t parts{};
    parts.size = sizeof(parts);
    const bool ok = cef_parse_url(&value.value, &parts) && !parts.username.length && !parts.password.length;
    const std::string origin = ok ? utf8(&parts.origin) : std::string{};
    for (auto* field : {&parts.spec, &parts.scheme, &parts.username, &parts.password, &parts.host, &parts.port, &parts.origin, &parts.path, &parts.query, &parts.fragment}) {
        cef_string_utf16_clear(field);
    }
    return origin;
}
bool allowedDocument(const std::string& url) {
    return url == "about:blank" || url.rfind("data:text/html;charset=utf-8,", 0) == 0 || (remoteEnabled && httpURL(url));
}
bool allowedResource(const std::string& url) {
    return url == "about:blank" || url.rfind("data:", 0) == 0 || (remoteEnabled && (httpURL(url) || url.rfind("blob:", 0) == 0));
}
// Chromium's own PDF viewer (extensions::kPdfExtensionId): the page that a frame under a PDF's document shows the PDF
// with, and what that page loads, its own files and Chromium's shared ones. Never the main frame's document, and no
// other extension's or chrome: page.
bool pdfViewerURL(const std::string& url) {
    return remoteEnabled && url.rfind("chrome-extension://mhjfbmdgcfjbbpaeojofohoefgiehjai/", 0) == 0;
}
bool pdfViewerResource(const std::string& url) {
    return pdfViewerURL(url) || (remoteEnabled && url.rfind("chrome://resources/", 0) == 0);
}
// An app that brings PDF controls of its own asks for the viewer without its toolbar (MYPHP_CEF_HIDE_PDF_TOOLBAR,
// read as the first page navigates, after the app has set it). The viewer hides its toolbar for the open parameter
// "toolbar=0" in the address's fragment, which it reads once, as the document loads: so a PDF's address is loaded
// again with it. A PDF is known here by its address alone, a path ending in ".pdf".
bool hidesPdfToolbar() {
    static const bool hides = [] { const char* v = std::getenv("MYPHP_CEF_HIDE_PDF_TOOLBAR"); return v && *v && std::string(v) != "0"; }();
    return hides;
}
bool pdfAddress(const std::string& url) {
    const auto path = std::string_view(url).substr(0, url.find_first_of("?#"));
    if (path.size() < 4) return false;
    const auto end = path.substr(path.size() - 4);
    return end[0] == '.' && (end[1] | 0x20) == 'p' && (end[2] | 0x20) == 'd' && (end[3] | 0x20) == 'f';
}
std::string withoutPdfToolbar(const std::string& url) {
    const auto hash = url.find('#');
    if (hash == std::string::npos) return url + "#toolbar=0";
    const std::string fragment = url.substr(hash + 1);
    if (fragment.empty()) return url + "toolbar=0";
    // A bare name is a named destination, which the viewer takes as one only while it stands alone.
    if (fragment.find('=') == std::string::npos) return url.substr(0, hash + 1) + "nameddest=" + fragment + "&toolbar=0";
    return url + "&toolbar=0";
}
std::mutex blockerMutex;
bool blockerEnabled = false;
std::unordered_set<std::string> blockedDomains;
std::unordered_set<std::string> allowedDomains;
std::unordered_set<std::string> subscribedBlockedDomains;
std::unordered_set<std::string> subscribedExceptions;
std::string urlHostLower(const std::string& url) {
    auto pos = url.find("://");
    if (pos == std::string::npos) return {};
    size_t start = pos + 3;
    size_t end = url.find_first_of(":/?#", start);
    std::string h = end == std::string::npos ? url.substr(start) : url.substr(start, end - start);
    for (char& c : h) { if (c >= 'A' && c <= 'Z') c = static_cast<char>(c - 'A' + 'a'); }
    return h;
}
bool hostMatchesSet(const std::string& host, const std::unordered_set<std::string>& set) {
    if (host.empty() || set.empty()) return false;
    if (set.count(host)) return true;
    size_t dot = host.find('.');
    while (dot != std::string::npos) {
        if (set.count(host.substr(dot + 1))) return true;
        dot = host.find('.', dot + 1);
    }
    return false;
}
bool blockedByContentBlocker(const std::string& reqUrl, const std::string& pageUrl, bool privateContext) {
    const std::string reqHost = urlHostLower(reqUrl);
    if (reqHost.empty()) return false;
    const std::string pageHost = urlHostLower(pageUrl);
    std::lock_guard lock(blockerMutex);
    // A regular site exception is a first-party decision. It does not grant
    // that host permission as a third party or leak to a private context.
    if (!privateContext && (!blockerEnabled || hostMatchesSet(pageHost, allowedDomains))) return false;
    if (hostMatchesSet(reqHost, subscribedExceptions)) return false;
    return hostMatchesSet(reqHost, blockedDomains) || hostMatchesSet(reqHost, subscribedBlockedDomains);
}
std::string requestURL(cef_request_t* request) {
    if (!request) return {};
    cef_string_userfree_t value = request->get_url(request);
    std::string result = utf8(value);
    if (value) cef_string_userfree_utf16_free(value);
    return result;
}
std::string frameURL(cef_frame_t* frame) {
    if (!frame) return {};
    cef_string_userfree_t value = frame->get_url(frame);
    std::string result = utf8(value);
    if (value) cef_string_userfree_utf16_free(value);
    return result;
}
// CEF transfers one reference with each refptr argument/result crossing
// the C API boundary (see the SDK's CefCToCppRefCounted::Wrap). Callback
// self and string arguments are not transferred; release refptr arguments.
template<class T> void release(T* value) {
    if (value) value->base.release(&value->base);
}
std::string mainOrigin(const std::shared_ptr<PageState>& page) {
    if (!page->browser) return {};
    auto* frame = page->browser->get_main_frame(page->browser);
    auto result = httpOrigin(frameURL(frame)); release(frame);
    return result;
}
bool permissionOrigin(const std::string& origin) {
    if (origin.rfind("https://", 0) == 0) return true;
    if (origin.rfind("http://", 0) != 0) return false;
    // Only the exact loopback host forms are eligible over plain HTTP.
    const auto end = origin.find('/', 7);
    const auto authority = origin.substr(7, end == std::string::npos ? end : end - 7);
    for (const auto* host : {"localhost", "127.0.0.1", "[::1]"}) {
        if (authority == host || authority.rfind(std::string(host) + ":", 0) == 0) return true;
    }
    return false;
}
uint64_t nextPermission = 1;
void finishPermission(const std::shared_ptr<PageState>& page, PermissionDecision decision, bool canceled = false) {
    auto pending = std::move(page->permission); // remove before native callbacks can reenter
    if (!pending) return;
    if (canceled) page->post({PermissionCanceled, 0, 0, {}, {}, pending->request});
    if (pending->media) {
        if (decision == AllowPermission) pending->media->cont(pending->media, pending->mediaMask);
        else pending->media->cancel(pending->media);
        release(pending->media);
    }
    if (pending->prompt) {
        auto result = decision == AllowPermission ? CEF_PERMISSION_RESULT_ACCEPT : (decision == DenyPermission ? CEF_PERMISSION_RESULT_DENY : CEF_PERMISSION_RESULT_DISMISS);
        pending->prompt->cont(pending->prompt, result); release(pending->prompt);
    }
}
void cancelPermission(const std::shared_ptr<PageState>& page) { finishPermission(page, DismissPermission, true); }
// AVFoundation's completion may run on a foreign thread. Copy page ownership
// by value and continue only on the main queue, with the same request token.
void authorizeMediaPermission(std::shared_ptr<PageState> page, uint64_t request) {
    NativeCall call;
    if (!page->permission || page->permission->request != request || page->closing || page->closed) return;
    if (mainOrigin(page) != page->permission->origin || !page->parent || page->parent.hidden) { cancelPermission(page); return; }
    const auto kinds = page->permission->kinds;
    for (unsigned kind : {unsigned(Camera), unsigned(Microphone)}) {
        if (!(kinds & kind)) continue;
        AVMediaType type = kind == Camera ? AVMediaTypeVideo : AVMediaTypeAudio;
        NSString* usageKey = kind == Camera ? @"NSCameraUsageDescription" : @"NSMicrophoneUsageDescription";
        id description = [NSBundle.mainBundle objectForInfoDictionaryKey:usageKey];
        if (![description isKindOfClass:NSString.class] || [description length] == 0) { finishPermission(page, DenyPermission); return; }
        const auto status = [AVCaptureDevice authorizationStatusForMediaType:type];
        if (status == AVAuthorizationStatusNotDetermined) {
            if (page->permission->osAsked & kind) { finishPermission(page, DenyPermission); return; }
            page->permission->osAsked |= kind;
            [AVCaptureDevice requestAccessForMediaType:type completionHandler:^(BOOL granted) {
                dispatch_async(dispatch_get_main_queue(), ^{
                    if (!page->permission || page->permission->request != request || page->closing || page->closed) return;
                    if (granted) authorizeMediaPermission(page, request);
                    else { NativeCall scope; finishPermission(page, DenyPermission); }
                });
            }];
            return;
        }
        if (status != AVAuthorizationStatusAuthorized) { finishPermission(page, DenyPermission); return; }
    }
    finishPermission(page, AllowPermission);
}
std::atomic<uint64_t> nextAuthRequest{1};
void finishAuth(std::unique_ptr<NativeAuth> pending, const char* username = nullptr, const char* password = nullptr) {
    if (!pending || !pending->callback) return;
    if (username && password && (*username || *password)) {
        String user(username), pass(password);
        pending->callback->cont(pending->callback, &user.value, &pass.value);
    } else { pending->callback->cancel(pending->callback); }
    release(pending->callback);
}
// UI thread. Cancel the old challenge before assigning the next navigation
// origin. The IO callback cannot publish a late answer under the new epoch.
void changeAuthNavigation(const std::shared_ptr<PageState>& page, const std::string& origin, bool disable = false) {
    std::unique_ptr<NativeAuth> pending;
    {
        std::lock_guard lock(page->authMutex);
        ++page->authNavigation; page->authOrigin = origin;
        if (disable) page->authEnabled = false;
        pending = std::move(page->auth);
    }
    if (pending && pending->published) page->post({AuthCanceled, 0, 0, {}, {}, pending->request});
    finishAuth(std::move(pending));
}
std::string lowerASCII(std::string value) {
    for (char& c : value) if (c >= 'A' && c <= 'Z') c += 'a' - 'A';
    return value;
}
bool authHostMatches(const std::string& origin, const std::string& host, int port) {
    const size_t start = origin.rfind("https://", 0) == 0 ? 8 : 7;
    const auto end = origin.find('/', start);
    auto authority = origin.substr(start, end - start);
    std::string expectedHost = authority;
    int expectedPort = start == 8 ? 443 : 80;
    size_t colon = std::string::npos;
    if (!authority.empty() && authority.front() == '[') {
        const auto bracket = authority.find(']');
        if (bracket == std::string::npos) return false;
        expectedHost = authority.substr(1, bracket - 1);
        if (bracket + 1 < authority.size()) colon = bracket + 1;
    } else { colon = authority.find(':'); if (colon != std::string::npos) expectedHost = authority.substr(0, colon); }
    if (colon != std::string::npos) {
        if (authority[colon] != ':') return false;
        try { expectedPort = std::stoi(authority.substr(colon + 1)); } catch (...) { return false; }
    }
    auto actualHost = lowerASCII(host);
    if (actualHost.size() >= 2 && actualHost.front() == '[' && actualHost.back() == ']') actualHost = actualHost.substr(1, actualHost.size() - 2);
    return lowerASCII(expectedHost) == actualHost && expectedPort == port;
}
// Called on the main queue, never directly from the IO callback. The block
// owns a page value, not a reference to a transient request handler.
void publishAuth(std::shared_ptr<PageState> page, uint64_t request) {
    std::unique_ptr<NativeAuth> rejected;
    Event event;
    {
        std::lock_guard lock(page->authMutex);
        if (!page->auth || page->auth->request != request) return;
        auto& pending = *page->auth;
        const auto origin = httpOrigin(pending.url);
        const auto scheme = lowerASCII(pending.scheme);
        if (!page->authEnabled || pending.navigation != page->authNavigation || page->closing || page->closed || page->overflow
            || !permissionOrigin(origin) || origin != page->authOrigin || !authHostMatches(origin, pending.host, pending.port)
            || (scheme != "basic" && scheme != "digest")) {
            rejected = std::move(page->auth);
        } else {
            auto realm = pending.realm;
            if (realm.size() > 512 || std::any_of(realm.begin(), realm.end(), [](unsigned char c) { return c < 0x20 || c == 0x7f; })) realm.clear();
            pending.published = true;
            event = {AuthAsked, pending.port, scheme == "basic" ? 1 : 2, origin, realm, pending.request};
        }
    }
    if (rejected) { finishAuth(std::move(rejected)); return; }
    page->post(std::move(event));
    if (page->overflow) changeAuthNavigation(page, {});
}
uint64_t nextFileSelection = 1;
void cancelFileSelection(const std::shared_ptr<PageState>& page) {
    auto pending = std::move(page->fileSelection);
    if (!pending) return;
    page->post({FileSelectionCanceled, 0, 0, {}, {}, pending->request});
    pending->callback->cancel(pending->callback); release(pending->callback);
}
std::string fileExtensions(cef_string_list_t filters, cef_string_list_t expanded) {
    // Only bounded literal extension hints. MIME-only/unknown hints do not
    // widen filesystem permissions; the system picker still selects files.
    std::vector<std::string> extensions;
    for (auto list : {filters, expanded}) {
        if (!list) continue;
        const size_t count = std::min<size_t>(cef_string_list_size(list), 128);
        for (size_t i = 0; i < count && extensions.size() < 128; ++i) {
            cef_string_t value{};
            if (!cef_string_list_value(list, i, &value)) continue;
            const auto text = value.length <= 4096 ? utf8(&value) : std::string{};
            cef_string_utf16_clear(&value);
            size_t start = 0;
            while (start < text.size() && extensions.size() < 128) {
                const auto end = text.find(';', start);
                auto ext = lowerASCII(text.substr(start, end - start));
                if (!ext.empty() && ext.front() == '.') ext.erase(0, 1);
                if (!ext.empty() && ext.size() <= 24 && std::all_of(ext.begin(), ext.end(), [](unsigned char c) {
                    return (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') || c == '-' || c == '_';
                }) && std::find(extensions.begin(), extensions.end(), ext) == extensions.end()) extensions.push_back(ext);
                if (end == std::string::npos) break;
                start = end + 1;
            }
        }
    }
    std::string result;
    for (const auto& ext : extensions) { if (!result.empty()) result += ';'; result += ext; }
    return result;
}
// Browser callbacks below are all on the UI thread except explicitly
// documented IO resource and authentication callbacks.
bool initialized = false, ready = false, pumping = false;
int initExitCode = -1; // preflight failure until cef_initialize has a result
std::unordered_map<uint64_t, std::shared_ptr<PageState>> pages;
std::string profileRoot;
struct ProfileContext { cef_request_context_t* context = nullptr; uint64_t token = 0; int status = 0; bool ephemeral = false; };
std::unordered_map<std::string, ProfileContext> profileContexts;
uint64_t nextProfileContext = 1;
uint64_t nextPage = 1; // never reuse a handle during this runtime

// A named persistent context is selected only by an opaque ID. Never let
// a website or an app-supplied path choose the native storage directory.
void blockIdentityApi(cef_request_context_t* context);
void releaseContext(cef_request_context_t* context) {
    if (context) context->base.base.release(&context->base.base);
}
void retainContext(cef_request_context_t* context) {
    context->base.base.add_ref(&context->base.base);
}
int prepareProfileContext(const std::string& id, bool ephemeral) {
    if (!remoteEnabled || id.size() != 32 || !std::all_of(id.begin(), id.end(), [](char c) { return (c >= '0' && c <= '9') || (c >= 'a' && c <= 'f'); })) return -1;
    if (auto it = profileContexts.find(id); it != profileContexts.end()) { return it->second.ephemeral == ephemeral ? it->second.status : -1; }
    const std::string path = ephemeral ? std::string{} : profileRoot + "/profile-" + id;
    if (!ephemeral) {
        struct stat dir{}, root{};
        if (lstat(path.c_str(), &dir) || lstat(profileRoot.c_str(), &root) || !S_ISDIR(dir.st_mode) || !S_ISDIR(root.st_mode) || dir.st_dev != root.st_dev) return -1;
    }
    auto [it, inserted] = profileContexts.emplace(id, ProfileContext{nullptr, nextProfileContext++, 0, ephemeral});
    auto* handler = Ref<cef_request_context_handler_t>::make();
    Ref<cef_request_context_handler_t>::fromApi(handler)->generation = it->second.token;
    handler->on_request_context_initialized = [](cef_request_context_handler_t* self, cef_request_context_t* context) {
        const auto token = Ref<cef_request_context_handler_t>::fromApi(self)->generation;
        for (auto& [key, state] : profileContexts) {
            if (state.token != token) continue;
            auto* actual = context->get_cache_path(context);
            const bool correctPath = state.ephemeral ? utf8(actual).empty() : utf8(actual) == profileRoot + "/profile-" + key;
            if (actual) cef_string_userfree_utf16_free(actual);
            // is_sharing_with consumes its other context reference.
            auto* global = cef_request_context_get_global_context();
            bool separate = global && !context->is_sharing_with(context, global);
            for (const auto& [otherKey, other] : profileContexts) {
                if (key == otherKey || !other.context || other.status != 1) continue;
                retainContext(other.context);
                if (context->is_sharing_with(context, other.context)) separate = false;
            }
            state.status = correctPath && separate && !context->is_global(context) ? 1 : -3;
            if (state.status == 1) blockIdentityApi(context);
            break;
        }
        releaseContext(context);
    };
    cef_request_context_settings_t settings{};
    settings.size = sizeof(settings);
    String cache(path.c_str());
    if (!ephemeral) {
        settings.cache_path = cache.value;
        settings.persist_session_cookies = 1;
    } // empty cache path and no persisted session cookies for private contexts
    it->second.context = cef_request_context_create_context(&settings, handler);
    if (!it->second.context) it->second.status = -2;
    return it->second.status;
}
// The browser's identity API (FedCM, navigator.credentials.get({identity})) off in context $context, as a default: Google's
// one tap sign-in asks it on medium.com and chatgpt.com, and Chromium then shows its account chooser in Chrome's window, which a
// CEF page lacks: the browser process crashed on a null pointer a few seconds after the page loaded (SIGSEGV at 0x8, every
// time, and at each launch while the tab was restored). Blocked, the request is refused before any UI, and Google's script
// shows its own prompt in the page instead. On the UI thread, as the context is initialized.
void blockIdentityApi(cef_request_context_t* context) {
    if (context) context->set_content_setting(context, nullptr, nullptr, CEF_CONTENT_SETTING_TYPE_FEDERATED_IDENTITY_API, CEF_CONTENT_SETTING_VALUE_BLOCK);
}
cef_request_context_t* profileContext(const std::string& id, bool ephemeral) {
    auto it = profileContexts.find(id);
    return it != profileContexts.end() && it->second.status == 1 && it->second.ephemeral == ephemeral ? it->second.context : nullptr;
}

std::shared_ptr<PageState> findPage(uint64_t id) {
    if (![NSThread isMainThread]) return {};
    auto it = pages.find(id);
    return it == pages.end() ? nullptr : it->second;
}

// Optional Chromium password manager bridge symbols exported by patched CEF (cef-158.0.7-codecs-3+).
// Resolved via dlsym so older CEF binaries continue to run and report myphp_cef_passwords_supported() == 0.
using BridgePasswordVersionFn = int (*)();
using BridgePasswordPromptCb = void (*)(int, uint64_t, int, const char*, const char*, const char*, const char*);
using BridgePasswordManageCb = void (*)(int);
using BridgePasswordSetCallbacksFn = void (*)(BridgePasswordPromptCb, BridgePasswordManageCb);
using BridgePasswordDecideFn = int (*)(uint64_t, int, const char*, const char*);
using BridgePasswordCancelBrowserFn = void (*)(int);
using BridgePasswordListCb = void (*)(uint64_t, const char*, int);
using BridgePasswordDoneCb = void (*)(uint64_t, int);
using BridgePasswordListFn = int (*)(const char*, uint64_t, BridgePasswordListCb);
using BridgePasswordAddFn = int (*)(const char*, const char*, const char*, const char*, const char*, const char*, uint64_t, BridgePasswordDoneCb);
using BridgePasswordUpdateFn = int (*)(const char*, const char*, const char*, const char*, const char*, const char*, const char*, const char*, const char*, uint64_t, BridgePasswordDoneCb);
using BridgePasswordRemoveFn = int (*)(const char*, const char*, const char*, const char*, const char*, const char*, int, uint64_t, BridgePasswordDoneCb);

BridgePasswordVersionFn bridgePasswordVersion = nullptr;
BridgePasswordSetCallbacksFn bridgePasswordSetCallbacks = nullptr;
BridgePasswordDecideFn bridgePasswordDecide = nullptr;
BridgePasswordCancelBrowserFn bridgePasswordCancelBrowser = nullptr;
BridgePasswordListFn bridgePasswordList = nullptr;
BridgePasswordAddFn bridgePasswordAdd = nullptr;
BridgePasswordUpdateFn bridgePasswordUpdate = nullptr;
BridgePasswordRemoveFn bridgePasswordRemove = nullptr;
void* cefLibraryHandle = nullptr;
using BridgeWebStoreFn = int (*)(int, const char*, void (*)(int, int));
using BridgeBundledBlockerFn = int (*)(const char*);
BridgeWebStoreFn bridgeWebStore = nullptr;
using BridgeStoreItemsFn = int (*)(const char*, char*, size_t);
using BridgeStoreManageFn = int (*)(const char*, const char*, int);
BridgeStoreItemsFn bridgeStoreItems = nullptr;
BridgeStoreManageFn bridgeStoreManage = nullptr;
BridgeBundledBlockerFn bridgeBundledBlocker = nullptr;
using BridgeBlockerPolicyFn = int (*)(const char*, const char*, const char*);
BridgeBlockerPolicyFn bridgeBlockerPolicy = nullptr;
bool bridgePasswordsReady = false;

struct RuntimeResult {
    uint64_t request = 0;
    int kind = 0; // 1 = passwordList, 2 = passwordMutate, 3 = biometricAuth
    int ok = 0;
    std::string payload;
};
std::deque<RuntimeResult> runtimeResults;
RuntimeResult runtimeDelivered;

void postRuntimeResult(RuntimeResult result) {
    runtimeResults.push_back(std::move(result));
    eventsPending = true;
    dispatch_async(dispatch_get_main_queue(), ^{
        if (eventsPending && !pumping && !nativeCallDepth && eventWakeup) {
            eventsPending = false;
            eventWakeup();
        }
    });
}

std::shared_ptr<PageState> findPageByBrowserId(int browserId) {
    if (![NSThread isMainThread] || browserId <= 0) return {};
    for (const auto& [id, page] : pages) {
        if (page->browser && page->browser->get_identifier(page->browser) == browserId) {
            return page;
        }
    }
    return {};
}

void cancelPasswordPrompt(const std::shared_ptr<PageState>& page) {
    if (!page || !page->passwordPromptRequest) return;
    const uint64_t req = page->passwordPromptRequest;
    page->passwordPromptRequest = 0;
    if (bridgePasswordDecide) bridgePasswordDecide(req, 0, nullptr, nullptr);
    page->post({PasswordPromptCanceled, 0, 0, {}, {}, req});
}

std::string jsonEncodePasswordPrompt(const char* url, const char* username, const char* password) {
    @autoreleasepool {
        NSDictionary* dict = @{
            @"url": url ? [NSString stringWithUTF8String:url] ?: @"" : @"",
            @"username": username ? [NSString stringWithUTF8String:username] ?: @"" : @"",
            @"password": password ? [NSString stringWithUTF8String:password] ?: @"" : @"",
        };
        NSData* data = [NSJSONSerialization dataWithJSONObject:dict options:0 error:nil];
        if (!data) return "{}";
        return std::string(static_cast<const char*>(data.bytes), data.length);
    }
}

void onBridgePasswordPrompt(int browserId, uint64_t requestId, int isUpdate, const char* origin, const char* url, const char* username, const char* password) {
    auto page = findPageByBrowserId(browserId);
    if (!page || page->closing || page->closed || page->privateContext || !page->passwordRequests) {
        if (bridgePasswordDecide) bridgePasswordDecide(requestId, 0, nullptr, nullptr);
        return;
    }
    if (page->passwordPromptRequest) {
        cancelPasswordPrompt(page);
    }
    page->passwordPromptRequest = requestId;
    Event event{PasswordPrompt, 0, isUpdate ? 1 : 0, origin ? std::string(origin) : std::string{}, jsonEncodePasswordPrompt(url, username, password), requestId};
    page->post(std::move(event));
}

void onBridgeManagePasswords(int browserId) {
    auto page = findPageByBrowserId(browserId);
    if (!page || page->closing || page->closed || !page->managePasswordRequests) return;
    page->post({ManagePasswords, 0, 0, page->url, {}});
}

void onBridgePasswordListDone(uint64_t requestId, const char* json, int ok) {
    postRuntimeResult({requestId, 1, ok ? 1 : 0, json ? std::string(json) : std::string{}});
}

void onBridgePasswordMutateDone(uint64_t requestId, int ok) {
    postRuntimeResult({requestId, 2, ok ? 1 : 0, {}});
}

void installPasswordBridge() {
    if (!cefLibraryHandle) return;
    bridgePasswordVersion = reinterpret_cast<BridgePasswordVersionFn>(dlsym(cefLibraryHandle, "myphp_cef_bridge_password_version"));
    bridgePasswordSetCallbacks = reinterpret_cast<BridgePasswordSetCallbacksFn>(dlsym(cefLibraryHandle, "myphp_cef_bridge_password_set_callbacks"));
    bridgePasswordDecide = reinterpret_cast<BridgePasswordDecideFn>(dlsym(cefLibraryHandle, "myphp_cef_bridge_password_decide"));
    bridgePasswordCancelBrowser = reinterpret_cast<BridgePasswordCancelBrowserFn>(dlsym(cefLibraryHandle, "myphp_cef_bridge_password_cancel_browser"));
    bridgePasswordList = reinterpret_cast<BridgePasswordListFn>(dlsym(cefLibraryHandle, "myphp_cef_bridge_password_list"));
    bridgePasswordAdd = reinterpret_cast<BridgePasswordAddFn>(dlsym(cefLibraryHandle, "myphp_cef_bridge_password_add"));
    bridgePasswordUpdate = reinterpret_cast<BridgePasswordUpdateFn>(dlsym(cefLibraryHandle, "myphp_cef_bridge_password_update"));
    bridgePasswordRemove = reinterpret_cast<BridgePasswordRemoveFn>(dlsym(cefLibraryHandle, "myphp_cef_bridge_password_remove"));
    bridgePasswordsReady = bridgePasswordVersion && bridgePasswordSetCallbacks && bridgePasswordDecide
        && bridgePasswordCancelBrowser && bridgePasswordList && bridgePasswordAdd
        && bridgePasswordUpdate && bridgePasswordRemove && bridgePasswordVersion() >= 1;
    if (bridgePasswordsReady) {
        bridgePasswordSetCallbacks(&onBridgePasswordPrompt, &onBridgeManagePasswords);
    }
}

bool resolvePersistentCachePath(const char* profileId, std::string& out) {
    if (!remoteEnabled || !ready) return false;
    if (!profileId || !*profileId) { out.clear(); return true; }
    if (!profileContext(profileId, false)) return false;
    out = profileRoot + "/profile-" + profileId;
    return true;
}

cef_request_context_t* resolvePersistentContext(const char* profileId) {
    if (!remoteEnabled || !ready) return nullptr;
    if (!profileId || !*profileId) return cef_request_context_get_global_context();
    auto* ctx = profileContext(profileId, false);
    if (!ctx) return nullptr;
    retainContext(ctx);
    return ctx;
}

// CEF 158 documents a maximum interval of approximately 33 ms even with
// external_message_pump. The same native timer also serves AppKit's live
// resize/event-tracking and modal modes; no CEF callback enters PHP.
constexpr CFTimeInterval maxPumpInterval = 0.033;
std::atomic<bool> acceptingPump{false};
CFRunLoopTimerRef pumpTimer = nullptr; // main-thread owned
CFAbsoluteTime lastPump = 0;
uint64_t pumpCount = 0;

void pump() {
    if (!initialized || pumping || nativeCallDepth || !acceptingPump || ![NSThread isMainThread]) return;
    pumping = true;
    lastPump = CFAbsoluteTimeGetCurrent();
    ++pumpCount;
    cef_do_message_loop_work();
    pumping = false;
    // Native wakeup only after CEF returned, never inside a CEF callback.
    // PHP's wakeup schedules its own later turn to drain the actual events.
    if (eventsPending && eventWakeup) { eventsPending = false; eventWakeup(); }
}

void schedulePump(int64_t delayMs) {
    if (!acceptingPump.load()) return;
    CFRunLoopRef loop = CFRunLoopGetMain();
    CFRunLoopPerformBlock(loop, kCFRunLoopCommonModes, ^{
        if (!acceptingPump || !pumpTimer) return;
        const CFAbsoluteTime now = CFAbsoluteTimeGetCurrent();
        const CFTimeInterval delay = delayMs <= 0 ? 0 : std::min(static_cast<double>(delayMs) / 1000.0, maxPumpInterval);
        const CFAbsoluteTime limit = lastPump > 0 ? lastPump + maxPumpInterval : now;
        CFRunLoopTimerSetNextFireDate(pumpTimer, std::max(now, std::min(now + delay, limit)));
    });
    CFRunLoopWakeUp(loop);
}

void startPump() {
    lastPump = 0;
    pumpCount = 0;
    pumpTimer = CFRunLoopTimerCreateWithHandler(kCFAllocatorDefault, CFAbsoluteTimeGetCurrent(), maxPumpInterval, 0, 0,
        ^(CFRunLoopTimerRef) { pump(); });
    CFRunLoopRef loop = CFRunLoopGetMain();
    CFRunLoopAddTimer(loop, pumpTimer, kCFRunLoopCommonModes);
    CFRunLoopAddTimer(loop, pumpTimer, (__bridge CFStringRef)NSEventTrackingRunLoopMode);
    CFRunLoopAddTimer(loop, pumpTimer, (__bridge CFStringRef)NSModalPanelRunLoopMode);
    acceptingPump.store(true);
}

void stopPump() {
    acceptingPump.store(false);
    if (pumpTimer) { CFRunLoopTimerInvalidate(pumpTimer); CFRelease(pumpTimer); pumpTimer = nullptr; }
}

cef_browser_process_handler_t* processHandler(cef_app_t*) {
    auto* handler = Ref<cef_browser_process_handler_t>::make();
    handler->on_context_initialized = [](cef_browser_process_handler_t*) {
        auto* global = cef_request_context_get_global_context();
        blockIdentityApi(global);
        releaseContext(global);
        installPasswordBridge();
        ready = true;
    };
    handler->on_schedule_message_pump_work = [](cef_browser_process_handler_t*, int64_t delayMs) { schedulePump(delayMs); };
    handler->on_already_running_app_relaunch = [](cef_browser_process_handler_t*, cef_command_line_t* commandLine, const cef_string_t*) -> int {
        // The existing MyPHP app owns its windows, not a default Chrome UI.
        // Ignore forwarded arguments until its explicit URL-open policy exists.
        if (@available(macOS 14.0, *)) { [NSApp activate]; }
        else { [NSApp activateIgnoringOtherApps:YES]; }
        NSWindow* window = NSApp.keyWindow ?: NSApp.mainWindow;
        if (window) [window makeKeyAndOrderFront:nil];
        release(commandLine);
        return 1;
    };
    return handler;
}
bool allowedFavicon(const std::string& url) {
    // CEF's is_favicon fetch sends/accepts no cookies. No file/custom scheme;
    // a bounded data image may be decoded entirely by the renderer.
    return url.size() <= 131072 && ((remoteEnabled && httpURL(url)) || url.rfind("data:image/", 0) == 0);
}
void startFavicon(const std::shared_ptr<PageState>& page);
void startTopColor(const std::shared_ptr<PageState>& page);
void startAudible(const std::shared_ptr<PageState>& page);
void runAudibleScript(const std::shared_ptr<PageState>& page);
void tellAudible(const std::shared_ptr<PageState>& page, bool audible);
void queueFavicon(std::shared_ptr<PageState> page) {
    // Objective-C blocks capture a C++ reference as a reference, not as a
    // shared_ptr copy. The temporary CEF handler may die before this turn.
    // Pass by value so the copied block owns the page until it runs.
    dispatch_async(dispatch_get_main_queue(), ^{ startFavicon(page); });
}
void startFavicon(const std::shared_ptr<PageState>& page) {
    if (!page->faviconRequests || page->faviconBusy || page->closing || page->closed || !page->browser
        || page->faviconIndex >= page->faviconCandidates.size()) return;
    NativeCall call;
    const auto target = page->faviconCandidates[page->faviconIndex++];
    page->faviconBusy = true;
    auto* callback = Ref<cef_download_image_callback_t>::make(page);
    Ref<cef_download_image_callback_t>::fromApi(callback)->generation = page->faviconRevision;
    callback->on_download_image_finished = [](cef_download_image_callback_t* self, const cef_string_t*, int, cef_image_t* image) {
        auto* ref = Ref<cef_download_image_callback_t>::fromApi(self);
        auto page = ref->page;
        page->faviconBusy = false;
        const bool current = page->faviconRequests && !page->closing && !page->closed && ref->generation == page->faviconRevision;
        bool delivered = false;
        if (current && image) {
            float scale = 0; int width = 0, height = 0;
            if (image->get_representation_info(image, 2.0f, &scale, &width, &height) && width > 0 && height > 0 && width <= 128 && height <= 128) {
                auto* png = image->get_as_png(image, 2.0f, 1, &width, &height);
                if (png) {
                    const auto size = png->get_size(png);
                    if (size > 0 && size <= 131072) {
                        Event event{Favicon, 0, 0, page->faviconDocument, {}};
                        event.bytes.resize(size);
                        if (png->get_data(png, event.bytes.data(), size, 0) == size) {
                            page->post(std::move(event)); delivered = true;
                            page->faviconIndex = page->faviconCandidates.size();
                        }
                    }
                    release(png);
                }
            }
        }
        release(image);
        if (!delivered) queueFavicon(page); // try next candidate or the latest document request
    };
    auto* host = page->browser->get_host(page->browser);
    String address(target.c_str());
    host->download_image(host, &address.value, 1, 32, 0, callback);
    release(host);
}
int placeNow(const std::shared_ptr<PageState>& page, double x, double y, double width, double height, double cx, double cy, double cw, double ch) {
    if (!page->parent || !page->browser || page->closing) return 0;
    NativeCall call;
    page->parent.hidden = width <= 0 || height <= 0 || cw <= 0 || ch <= 0;
    if (page->parent.hidden) return 1;
    page->parent.frame = NSMakeRect(cx, page->parent.superview.bounds.size.height - cy - ch, cw, ch);
    auto* host = page->browser->get_host(page->browser);
    NSView* view = (__bridge NSView*)host->get_window_handle(host);
    // Parent clips the visible intersection; the browser keeps its full
    // viewport size and does not reflow when the clip changes.
    NSRect frame = NSMakeRect(x - cx, cy + ch - y - height, width, height);
    if (view) view.frame = frame;
    const bool matches = view && NSEqualRects(view.frame, frame);
    release(host);
    return matches;
}
NSView* browserView(const std::shared_ptr<PageState>& page) {
    if (!page->browser) return nil;
    auto* host = page->browser->get_host(page->browser);
    NSView* view = (__bridge NSView*)host->get_window_handle(host);
    release(host);
    return view;
}
void exitPageFullscreen(const std::shared_ptr<PageState>& page) {
    if (!page->browser) return;
    auto* host = page->browser->get_host(page->browser);
    host->exit_fullscreen(host, 1);
    release(host);
}
void enterPageFullscreen(const std::shared_ptr<PageState>& page) {
    if (page->fullscreen || !page->parent || !page->browser || page->closing) return;
    NSView* container = page->parent.superview;
    NSWindow* window = container.window;
    if (!window) { NSLog(@"MyPHP CEF: a page asked for fullscreen outside a window"); return; }
    NSView* view = browserView(page);
    NSArray<NSView*>* siblings = container.subviews;
    const NSUInteger index = [siblings indexOfObjectIdenticalTo:page->parent];
    page->fullscreenAbove = index + 1 < siblings.count ? siblings[index + 1] : nil;
    page->fullscreenParent = page->parent.frame; page->fullscreenView = view ? view.frame : NSZeroRect;
    page->fullscreenParentMask = page->parent.autoresizingMask; page->fullscreenViewMask = view ? view.autoresizingMask : 0;
    page->fullscreenHidden = page->parent.hidden;
    page->fullscreen = true; page->fullscreenPlace = false;
    [container addSubview:page->parent positioned:NSWindowAbove relativeTo:nil];
    page->parent.hidden = NO;
    page->parent.frame = container.bounds;
    page->parent.autoresizingMask = NSViewWidthSizable | NSViewHeightSizable;
    if (view) { view.frame = page->parent.bounds; view.autoresizingMask = NSViewWidthSizable | NSViewHeightSizable; }
    page->fullscreenWindow = !(window.styleMask & NSWindowStyleMaskFullScreen);
    // The window leaving full screen by itself (the green button, Control-Command-F) takes the page out of fullscreen too.
    std::weak_ptr<PageState> weak = page;
    page->fullscreenObserver = [NSNotificationCenter.defaultCenter addObserverForName:NSWindowWillExitFullScreenNotification
        object:window queue:nil usingBlock:^(NSNotification*) {
            auto held = weak.lock();
            if (!held || !held->fullscreen) return;
            held->fullscreenWindow = false;
            exitPageFullscreen(held);
        }];
    if (page->fullscreenWindow) [window toggleFullScreen:nil];
}
void leavePageFullscreen(const std::shared_ptr<PageState>& page) {
    if (!page->fullscreen) return;
    page->fullscreen = false;
    if (page->fullscreenObserver) { [NSNotificationCenter.defaultCenter removeObserver:page->fullscreenObserver]; page->fullscreenObserver = nil; }
    NSView* container = page->parent.superview;
    NSWindow* window = container.window;
    if (container) {
        NSView* view = browserView(page);
        if (page->fullscreenAbove.superview == container) [container addSubview:page->parent positioned:NSWindowBelow relativeTo:page->fullscreenAbove];
        page->parent.autoresizingMask = page->fullscreenParentMask;
        page->parent.frame = page->fullscreenParent;
        page->parent.hidden = page->fullscreenHidden;
        if (view) { view.autoresizingMask = page->fullscreenViewMask; view.frame = page->fullscreenView; }
    }
    page->fullscreenAbove = nil;
    if (page->fullscreenWindow && (window.styleMask & NSWindowStyleMaskFullScreen)) [window toggleFullScreen:nil];
    page->fullscreenWindow = false;
    if (page->fullscreenPlace) {
        page->fullscreenPlace = false;
        const double* a = page->fullscreenPlaceArgs;
        placeNow(page, a[0], a[1], a[2], a[3], a[4], a[5], a[6], a[7]);
    }
}
cef_display_handler_t* displayHandler(cef_client_t* client) {
    auto* handler = Ref<cef_display_handler_t>::make(Ref<cef_client_t>::fromApi(client)->page);
    handler->on_address_change = [](cef_display_handler_t* self, cef_browser_t* source, cef_frame_t* frame, const cef_string_t* url) {
        if (frame->is_main(frame)) Ref<cef_display_handler_t>::fromApi(self)->page->post({Address, 0, 0, utf8(url), {}});
        release(frame);
        release(source);
    };
    handler->on_status_message = [](cef_display_handler_t* self, cef_browser_t* source, const cef_string_t* value) {
        auto s = utf8(value);
        if (s.size() > 1024) s.resize(1024);
        Ref<cef_display_handler_t>::fromApi(self)->page->postStatus(std::move(s));
        release(source);
    };
    handler->on_favicon_urlchange = [](cef_display_handler_t* self, cef_browser_t* source, cef_string_list_t list) {
        auto& page = Ref<cef_display_handler_t>::fromApi(self)->page;
        auto* frame = source->get_main_frame(source);
        const auto document = frameURL(frame); release(frame);
        std::vector<std::string> candidates;
        if (httpURL(document) || document.rfind("data:text/html;charset=utf-8,", 0) == 0) {
            // Bounded candidate list and only one active download per page.
            for (size_t i = 0, n = std::min<size_t>(cef_string_list_size(list), 32); i < n && candidates.size() < 4; ++i) {
                cef_string_t value{};
                if (cef_string_list_value(list, i, &value)) {
                    auto url = utf8(&value);
                    if (allowedFavicon(url) && std::find(candidates.begin(), candidates.end(), url) == candidates.end()) candidates.push_back(std::move(url));
                }
                cef_string_utf16_clear(&value);
            }
        }
        if (page->faviconDocument != document || page->faviconCandidates != candidates) {
            ++page->faviconRevision;
            page->faviconDocument = document;
            page->faviconCandidates = std::move(candidates);
            page->faviconIndex = 0;
            if (page->faviconRequests) queueFavicon(page);
        }
        release(source);
    };
    handler->on_title_change = [](cef_display_handler_t* self, cef_browser_t* source, const cef_string_t* value) {
        auto& page = Ref<cef_display_handler_t>::fromApi(self)->page;
        page->title = utf8(value);
        page->post({Title, 0, 0, {}, page->title});
        release(source);
    };
    handler->on_fullscreen_mode_change = [](cef_display_handler_t* self, cef_browser_t* source, int fullscreen) {
        auto& page = Ref<cef_display_handler_t>::fromApi(self)->page;
        if (fullscreen) enterPageFullscreen(page); else leavePageFullscreen(page);
        release(source);
    };
    return handler;
}
cef_load_handler_t* loadHandler(cef_client_t* client) {
    auto* handler = Ref<cef_load_handler_t>::make(Ref<cef_client_t>::fromApi(client)->page);
    handler->on_loading_state_change = [](cef_load_handler_t* self, cef_browser_t* source, int loading, int back, int forward) {
        Ref<cef_load_handler_t>::fromApi(self)->page->post({Loading, loading, (back ? 1 : 0) | (forward ? 2 : 0), {}, {}});
        release(source);
    };
    handler->on_load_start = [](cef_load_handler_t* self, cef_browser_t* source, cef_frame_t* frame, cef_transition_type_t transition) {
        auto& page = Ref<cef_load_handler_t>::fromApi(self)->page;
        page->pendingMenuImageCopy = 0;
        if (frame->is_main(frame)) {
            cancelPermission(page);
            cancelFileSelection(page);
            page->findRequest = 0; // old document's pending search is no longer current
            // An unused approval belongs to the prior document, and goes with it. Not to the empty document a new page starts
            // with: it can come after the download its first navigation turned into was approved, and starts no download itself.
            if (frameURL(frame) != "about:blank") {
                if (!page->approvedDownloadURL.empty()) NSLog(@"MyPHP CEF: download approval dropped by a main-frame load start");
                page->approvedDownloadURL.clear();
            }
            ++page->faviconRevision;
            page->faviconCandidates.clear(); page->faviconDocument.clear(); page->faviconIndex = 0;
            page->post({Commit, static_cast<int>(transition), 0, frameURL(frame), {}});
            tellAudible(page, false); // the new document has played nothing yet
        }
        release(frame);
        release(source);
    };
    handler->on_load_end = [](cef_load_handler_t* self, cef_browser_t* source, cef_frame_t* frame, int status) {
        auto& page = Ref<cef_load_handler_t>::fromApi(self)->page;
        if (frame->is_main(frame)) {
            page->loadStatus = status; ++page->loadCount;
            page->post({Finish, status, 0, frameURL(frame), {}});
            startTopColor(page);
            startAudible(page);
            runAudibleScript(page);
        }
        release(frame);
        release(source);
    };
    handler->on_load_error = [](cef_load_handler_t* self, cef_browser_t* source, cef_frame_t* frame, cef_errorcode_t error, const cef_string_t* text, const cef_string_t* url) {
        if (frame->is_main(frame)) {
            auto& page = Ref<cef_load_handler_t>::fromApi(self)->page;
            page->loadStatus = error;
            page->post({Fail, static_cast<int>(error), 0, utf8(url), utf8(text)});
        }
        release(frame);
        release(source);
    };
    return handler;
}
cef_find_handler_t* findHandler(cef_client_t* client) {
    auto* handler = Ref<cef_find_handler_t>::make(Ref<cef_client_t>::fromApi(client)->page);
    handler->on_find_result = [](cef_find_handler_t* self, cef_browser_t* source, int identifier, int count,
        const cef_rect_t*, int ordinal, int finalUpdate) {
        auto& page = Ref<cef_find_handler_t>::fromApi(self)->page;
        page->lastFindIdentifier = std::max(page->lastFindIdentifier, identifier);
        // CEF/Chromium filters aborted and prior search sessions. Our floor
        // also ignores earlier requests in the same session, and the token
        // travels with the queued event (not read later by PHP).
        if (!page->closing && page->findRequest && identifier > page->findFloor && finalUpdate) {
            const int matches = std::max(0, count);
            const int active = std::clamp(ordinal, 0, matches);
            page->post({FindResult, matches, active, {}, {}, page->findRequest});
            page->findRequest = 0;
        }
        release(source);
    };
    return handler;
}
// Never create a native popup from a renderer request. A user-initiated
// HTTP(S) tab disposition can instead be offered as a URL-only request to
// the owning PHP application (no opener, POST replay or JS access).
// CEF reports the same foreground disposition for an unmodified click and
// an explicit modifier chord. Correlate once with AppKit input on this page.
std::weak_ptr<PageState> plainLeftDown, plainLeftClick;
NSTimeInterval plainLeftClickTime = 0;
bool takePlainLeftClick(const std::shared_ptr<PageState>& page) {
    const auto clicked = plainLeftClick.lock();
    if (clicked != page) return false;
    plainLeftClick.reset();
    // The renderer delivers the navigation asynchronously after mouse-up.
    // Older input is ambiguous and only gets the ordinary CEF disposition.
    return NSProcessInfo.processInfo.systemUptime - plainLeftClickTime <= 1;
}
void requestNewTab(const std::shared_ptr<PageState>& page, cef_frame_t* frame, const cef_string_t* target,
                   cef_window_open_disposition_t disposition, int userGesture) {
    // Every popup Chromium would make is refused (on_before_popup returns 1); one that becomes no tab request is said so,
    // not dropped unseen: a site's sign-in window (window.open with a size, CEF_WOD_NEW_POPUP) ends here.
    const bool main = frame && frame->is_main(frame);
    if (!remoteEnabled || !userGesture || !main || !page || !page->tabRequests || page->closing || page->closed
        || (disposition != CEF_WOD_NEW_FOREGROUND_TAB && disposition != CEF_WOD_NEW_BACKGROUND_TAB && disposition != CEF_WOD_NEW_WINDOW)) {
        NSLog(@"MyPHP CEF: popup refused: disposition=%d gesture=%d main=%d listened=%d", int(disposition), userGesture, main ? 1 : 0, page && page->tabRequests ? 1 : 0);
        return;
    }
    const auto url = utf8(target);
    if (httpURL(url)) {
        const bool plainClick = takePlainLeftClick(page);
        const int flags = disposition == CEF_WOD_NEW_BACKGROUND_TAB ? 1
            : (disposition == CEF_WOD_NEW_FOREGROUND_TAB && plainClick ? 2 : 0);
        page->post({NewTab, 0, flags, url, {}});
    }
}
// Why a page's process ended, in Electron's words for its render-process-gone.
std::string terminationReason(cef_termination_status_t status) {
    switch (status) {
        case TS_PROCESS_WAS_KILLED: return "killed";
        case TS_PROCESS_CRASHED: return "crashed";
        case TS_PROCESS_OOM: return "oom";
        case TS_LAUNCH_FAILED: return "launch-failed";
        case TS_INTEGRITY_FAILURE: return "integrity-failure";
        default: return "abnormal-exit";
    }
}
cef_request_handler_t* requestHandler(cef_client_t* client) {
    auto* handler = Ref<cef_request_handler_t>::make(Ref<cef_client_t>::fromApi(client)->page);
    handler->on_before_browse = [](cef_request_handler_t* self, cef_browser_t* source, cef_frame_t* frame, cef_request_t* request, int, int) -> int {
        const auto url = requestURL(request);
        const bool allowed = allowedDocument(url) || (frame && !frame->is_main(frame) && pdfViewerURL(url));
        if (allowed && frame && frame->is_main(frame) && hidesPdfToolbar() && httpURL(url) && pdfAddress(url) && url.find("toolbar=") == std::string::npos) {
            cef_string_userfree_t m = request->get_method(request);
            const std::string method = utf8(m);
            if (m) cef_string_userfree_utf16_free(m);
            if (method == "GET") { // this navigation is canceled and the address loads again, with the parameter
                String address(withoutPdfToolbar(url).c_str());
                frame->load_url(frame, &address.value);
                release(request); release(frame); release(source);
                return 1;
            }
        }
        if (allowed && frame && frame->is_main(frame)) {
            auto page = Ref<cef_request_handler_t>::fromApi(self)->page;
            cancelPermission(page); cancelFileSelection(page); changeAuthNavigation(page, httpOrigin(url));
        }
        release(request); release(frame); release(source);
        return !allowed;
    };
    handler->on_open_urlfrom_tab = [](cef_request_handler_t* self, cef_browser_t* source, cef_frame_t* frame, const cef_string_t* target, cef_window_open_disposition_t disposition, int gesture) -> int {
        requestNewTab(Ref<cef_request_handler_t>::fromApi(self)->page, frame, target, disposition, gesture);
        release(frame); release(source);
        return 1; // app owns tab creation; source browser never follows it
    };
    handler->get_resource_request_handler = [](cef_request_handler_t* self, cef_browser_t* source, cef_frame_t* frame, cef_request_t* request,
        int isNavigation, int isDownload, const cef_string_t* initiator, int* disableDefault) -> cef_resource_request_handler_t* {
        const std::string url = requestURL(request);
        const auto& page = Ref<cef_request_handler_t>::fromApi(self)->page;
        if ((!allowedResource(url) && !pdfViewerResource(url)) || (isDownload && (!remoteEnabled || !page->downloadRequests.load() || !httpURL(url)))) {
            *disableDefault = 1;
        } else if (!isNavigation && httpURL(url)) {
            // Chromium supplies the main document's origin on its own resource
            // requests, including during reload when the frame URL can be empty.
            std::string pageUrl;
            if (frame && frame->is_main(frame) && initiator) pageUrl = utf8(initiator);
            if (!httpURL(pageUrl)) {
                auto* mainFrame = source ? source->get_main_frame(source) : nullptr;
                pageUrl = frameURL(mainFrame);
                release(mainFrame);
            }
            if (blockedByContentBlocker(url, pageUrl, page->privateContext)) { *disableDefault = 1; }
        }
        release(request); release(frame); release(source);
        return nullptr;
    };
    handler->get_auth_credentials = [](cef_request_handler_t* self, cef_browser_t* source, const cef_string_t* origin, int proxy,
        const cef_string_t* host, int port, const cef_string_t* realm, const cef_string_t* scheme, cef_auth_callback_t* callback) -> int {
        // IO thread: copy bounded challenge data; never touch AppKit, the
        // native page event deque or PHP. CEF's AuthCallbackImpl continues
        // on its own bound UI sequence in the pinned SDK implementation.
        auto page = Ref<cef_request_handler_t>::fromApi(self)->page;
        uint64_t accepted = 0;
        if (remoteEnabled && !proxy && callback && origin && origin->length <= 8192 && host && host->length <= 512
            && scheme && scheme->length <= 32 && (!realm || realm->length <= 1024) && port > 0 && port <= 65535) {
            auto pending = std::make_unique<NativeAuth>();
            pending->url = utf8(origin); pending->host = utf8(host); pending->port = port; pending->realm = utf8(realm); pending->scheme = utf8(scheme);
            std::lock_guard lock(page->authMutex);
            if (page->authEnabled && !page->authOrigin.empty() && !page->auth) {
                pending->navigation = page->authNavigation; pending->request = nextAuthRequest++;
                pending->callback = callback; callback = nullptr;
                accepted = pending->request; page->auth = std::move(pending);
            }
        }
        if (accepted) dispatch_async(dispatch_get_main_queue(), ^{ publishAuth(page, accepted); });
        release(callback); release(source);
        return accepted ? 1 : 0;
    };
    handler->on_certificate_error = [](cef_request_handler_t*, cef_browser_t* source, cef_errorcode_t, const cef_string_t*, cef_sslinfo_t* ssl, cef_callback_t* callback) -> int {
        // Strict Chromium validation. Never continue an invalid connection.
        release(ssl); release(callback); release(source); return 0;
    };
    handler->on_render_process_terminated = [](cef_request_handler_t* self, cef_browser_t* source, cef_termination_status_t status, int code, const cef_string_t*) {
        // The page's process ended while it showed: it shows nothing until it loads again. What it asked goes with it.
        auto page = Ref<cef_request_handler_t>::fromApi(self)->page;
        page->pendingMenuImageCopy = 0;
        cancelPermission(page); cancelFileSelection(page);
        page->post({Gone, code, 0, {}, terminationReason(status)});
        release(source);
    };
    handler->on_select_client_certificate = [](cef_request_handler_t*, cef_browser_t* source, int, const cef_string_t*, int,
        size_t count, cef_x509_certificate_t* const* certificates, cef_select_client_certificate_callback_t* callback) -> int {
        // No client identity selection in this preview, including native
        // fallback prompts. Continue without disclosing a client certificate.
        callback->select(callback, nullptr);
        for (size_t i = 0; i < count; ++i) release(certificates[i]);
        release(callback); release(source); return 1;
    };
    return handler;
}
// The system renders this menu. Build only supported actions from CEF's
// validated hit-test snapshot; never pass renderer menu objects to PHP.
enum ContextCommand { OpenLink = MENU_ID_USER_FIRST, CopyLink, OpenImage, CopyImageAddress, CopyPageAddress, SaveLink, InspectElement,
    SaveImage, OpenMedia, SaveMedia, CopyMediaAddress, CopyImage };
// The menu's words, in this order, as the app's language says them (myphp_cef_set_menu_labels, MyPHP's L10n); English until then.
enum MenuLabel { LOpenLink, LCopyLink, LSaveLink, LOpenImage, LSaveImage, LCopyImage, LCopyImageAddress, LOpenVideo, LSaveVideo, LCopyVideo,
    LOpenAudio, LSaveAudio, LCopyAudio, LUndo, LRedo, LCut, LCopy, LPaste, LDelete, LSelectAll, LBack, LForward, LReload, LStop,
    LCopyPage, LInspect, MenuLabelCount };
std::vector<std::string> menuLabels = {"Open Link in New Tab", "Copy Link Address", "Save Link As…", "Open Image in New Tab",
    "Save Image As…", "Copy Image", "Copy Image Address", "Open Video in New Tab", "Save Video As…", "Copy Video Address", "Open Audio in New Tab",
    "Save Audio As…", "Copy Audio Address", "Undo", "Redo", "Cut", "Copy", "Paste", "Delete", "Select All", "Back", "Forward",
    "Reload Page", "Stop Loading", "Copy Page Address", "Inspect Element"};
std::string contextString(cef_string_userfree_t value) {
    const auto text = utf8(value);
    if (value) cef_string_userfree_utf16_free(value);
    return text;
}
bool menuURL(const std::string& url) { return remoteEnabled && httpURL(url); }
void menuItem(cef_menu_model_t* model, int command, MenuLabel title, bool enabled = true) {
    String label(menuLabels[title].c_str());
    model->add_item(model, command, &label.value);
    model->set_enabled(model, command, enabled);
}
void copyMenuAddress(const std::string& url) {
    if (!menuURL(url)) return;
    NSString* value = [[NSString alloc] initWithBytes:url.data() length:url.size() encoding:NSUTF8StringEncoding];
    if (!value) return;
    NSPasteboard* board = NSPasteboard.generalPasteboard;
    [board clearContents];
    [board setString:value forType:NSPasteboardTypeString];
}
bool canCopyMenuImage(cef_context_menu_params_t* params) {
    return params->get_media_type(params) == CM_MEDIATYPE_IMAGE && params->has_image_contents(params);
}
bool canLoadMenuImage(const std::string& url, bool main) {
    return menuURL(url) || (url.size() <= 4 * 1024 * 1024 && url.rfind("data:image/", 0) == 0)
        || (main && remoteEnabled && url.rfind("blob:", 0) == 0);
}
uint64_t newestMenuImageCopy = 0; // CEF UI thread, shared by all pages writing to the same pasteboard
// The macOS native child uses Alloy, which has no Copy Image command. Fetch through this browser's
// renderer and cache, not PHP or a global downloader. Unlike Chromium's hit-test copy, this may reload the resource.
void copyMenuImage(const std::shared_ptr<PageState>& page, cef_browser_t* browser, const std::string& url) {
    auto* host = browser->get_host(browser);
    if (!host) return;
    page->pendingMenuImageCopy = ++newestMenuImageCopy;
    page->menuImagePasteboardChange = NSPasteboard.generalPasteboard.changeCount;
    auto* callback = Ref<cef_download_image_callback_t>::make(page);
    Ref<cef_download_image_callback_t>::fromApi(callback)->generation = page->pendingMenuImageCopy;
    callback->on_download_image_finished = [](cef_download_image_callback_t* self, const cef_string_t*, int status, cef_image_t* image) {
        auto* ref = Ref<cef_download_image_callback_t>::fromApi(self);
        auto& page = ref->page;
        if (ref->generation == page->pendingMenuImageCopy) {
            page->pendingMenuImageCopy = 0;
            NSPasteboard* board = NSPasteboard.generalPasteboard;
            if (image && (status == 0 || (status >= 200 && status < 300)) && !page->closing && !page->closed
                && page->parent.window && !page->parent.hiddenOrHasHiddenAncestor
                && ref->generation == newestMenuImageCopy && page->menuImagePasteboardChange == board.changeCount) {
                float scale = 0; int width = 0, height = 0;
                if (image->get_representation_info(image, 1.0f, &scale, &width, &height) && width > 0 && height > 0
                    && width <= 8192 && height <= 8192 && static_cast<int64_t>(width) * height <= 32 * 1024 * 1024) {
                    auto* png = image->get_as_png(image, scale, 1, &width, &height);
                    if (png) {
                        const auto size = png->get_size(png);
                        if (size > 0 && size <= 64 * 1024 * 1024) {
                            NSMutableData* data = [NSMutableData dataWithLength:size];
                            if (data && png->get_data(png, data.mutableBytes, size, 0) == size
                                && page->menuImagePasteboardChange == board.changeCount) {
                                [board clearContents];
                                [board setData:data forType:NSPasteboardTypePNG];
                            }
                        }
                        release(png);
                    }
                }
            }
        }
        release(image);
    };
    String address(url.c_str());
    host->download_image(host, &address.value, 0, 0, 0, callback); // no favicon rules, resizing or cache bypass
    release(host);
}
cef_context_menu_handler_t* contextMenuHandler(cef_client_t* client) {
    auto* handler = Ref<cef_context_menu_handler_t>::make(Ref<cef_client_t>::fromApi(client)->page);
    handler->on_before_context_menu = [](cef_context_menu_handler_t* self, cef_browser_t* source, cef_frame_t* frame,
        cef_context_menu_params_t* params, cef_menu_model_t* model) {
        auto& page = Ref<cef_context_menu_handler_t>::fromApi(self)->page;
        const bool nativeImageCopy = model->get_index_of(model, IDC_CONTENT_CONTEXT_COPYIMAGE) >= 0;
        model->clear(model); // deny unsupported built-ins and renderer custom commands
        if (!page->closing && !page->closed) {
            const auto types = params->get_type_flags(params);
            const auto edit = params->get_edit_state_flags(params);
            const bool editable = params->is_editable(params) != 0;
            const bool main = frame && frame->is_main(frame);
            const auto link = contextString(params->get_link_url(params));
            const auto mediaType = params->get_media_type(params);
            const auto image = mediaType == CM_MEDIATYPE_IMAGE ? contextString(params->get_source_url(params)) : std::string{};
            // A video's or a sound's own address, as Chrome's menu has them: not one a page builds (blob:, a stream's pieces).
            const bool video = mediaType == CM_MEDIATYPE_VIDEO, audio = mediaType == CM_MEDIATYPE_AUDIO;
            const auto media = video || audio ? contextString(params->get_source_url(params)) : std::string{};
            const bool saves = main && page->downloadRequests.load();
            bool section = false;
            const auto separate = [&] { if (section) model->add_separator(model); section = true; };
            if ((types & CM_TYPEFLAG_LINK) && menuURL(link)) {
                separate();
                if (main && page->tabRequests) menuItem(model, OpenLink, LOpenLink);
                menuItem(model, CopyLink, LCopyLink);
                if (saves) menuItem(model, SaveLink, LSaveLink);
            }
            const bool imageURL = menuURL(image), loadableImage = canLoadMenuImage(image, main);
            if (imageURL || nativeImageCopy || loadableImage) {
                separate();
                if (imageURL && main && page->tabRequests) menuItem(model, OpenImage, LOpenImage);
                if (imageURL && saves) menuItem(model, SaveImage, LSaveImage);
                if (nativeImageCopy || loadableImage) {
                    menuItem(model, nativeImageCopy ? IDC_CONTENT_CONTEXT_COPYIMAGE : CopyImage, LCopyImage, canCopyMenuImage(params));
                }
                if (imageURL) menuItem(model, CopyImageAddress, LCopyImageAddress);
            }
            if (menuURL(media)) {
                separate();
                if (main && page->tabRequests) menuItem(model, OpenMedia, video ? LOpenVideo : LOpenAudio);
                if (saves) menuItem(model, SaveMedia, video ? LSaveVideo : LSaveAudio);
                menuItem(model, CopyMediaAddress, video ? LCopyVideo : LCopyAudio);
            }
            if (editable) {
                separate();
                menuItem(model, MENU_ID_UNDO, LUndo, (edit & CM_EDITFLAG_CAN_UNDO) != 0);
                menuItem(model, MENU_ID_REDO, LRedo, (edit & CM_EDITFLAG_CAN_REDO) != 0);
                model->add_separator(model);
                menuItem(model, MENU_ID_CUT, LCut, (edit & CM_EDITFLAG_CAN_CUT) != 0);
                menuItem(model, MENU_ID_COPY, LCopy, (edit & CM_EDITFLAG_CAN_COPY) != 0);
                menuItem(model, MENU_ID_PASTE, LPaste, (edit & CM_EDITFLAG_CAN_PASTE) != 0);
                menuItem(model, MENU_ID_DELETE, LDelete, (edit & CM_EDITFLAG_CAN_DELETE) != 0);
                model->add_separator(model);
                menuItem(model, MENU_ID_SELECT_ALL, LSelectAll, (edit & CM_EDITFLAG_CAN_SELECT_ALL) != 0);
            } else if (types & CM_TYPEFLAG_SELECTION) {
                separate();
                menuItem(model, MENU_ID_COPY, LCopy, (edit & CM_EDITFLAG_CAN_COPY) != 0);
            }
            if (!section) {
                menuItem(model, MENU_ID_BACK, LBack, source->can_go_back(source) != 0);
                menuItem(model, MENU_ID_FORWARD, LForward, source->can_go_forward(source) != 0);
                menuItem(model, source->is_loading(source) ? MENU_ID_STOPLOAD : MENU_ID_RELOAD, source->is_loading(source) ? LStop : LReload);
                if (menuURL(contextString(params->get_page_url(params)))) {
                    model->add_separator(model);
                    menuItem(model, CopyPageAddress, LCopyPage);
                }
            }
            if (model->get_count(model) > 0) { model->add_separator(model); }
            menuItem(model, InspectElement, LInspect);
        }
        release(model); release(params); release(frame); release(source);
    };
    handler->on_context_menu_command = [](cef_context_menu_handler_t* self, cef_browser_t* source, cef_frame_t* frame,
        cef_context_menu_params_t* params, int command, cef_event_flags_t) -> int {
        auto& page = Ref<cef_context_menu_handler_t>::fromApi(self)->page;
        if (!page->closing && !page->closed) {
            const auto edit = params->get_edit_state_flags(params);
            const bool editable = params->is_editable(params) != 0;
            const auto open = [&](const std::string& url) {
                if (page->tabRequests && frame && frame->is_main(frame) && menuURL(url)) page->post({NewTab, 0, 1, url, {}}); // explicit menu click, background tab
            };
            // Save … As: a deliberate user action, which start_download does not ask can_download about, so approved here, as
            // the page's own download is; then the app's save panel, as any download's.
            const auto save = [&](const std::string& url) {
                if (frame && frame->is_main(frame) && page->downloadRequests.load() && menuURL(url)) {
                    page->approvedDownloadURL = url;
                    auto* host = source->get_host(source);
                    String address(url.c_str()); host->start_download(host, &address.value); release(host);
                }
            };
            const auto media = [](cef_context_menu_params_t* p) { const auto t = p->get_media_type(p); return t == CM_MEDIATYPE_VIDEO || t == CM_MEDIATYPE_AUDIO; };
            switch (command) {
                case OpenLink: open(contextString(params->get_link_url(params))); break;
                case OpenImage: if (params->get_media_type(params) == CM_MEDIATYPE_IMAGE) open(contextString(params->get_source_url(params))); break;
                case CopyLink: copyMenuAddress(contextString(params->get_link_url(params))); break;
                case SaveLink: save(contextString(params->get_link_url(params))); break;
                case SaveImage: if (params->get_media_type(params) == CM_MEDIATYPE_IMAGE) save(contextString(params->get_source_url(params))); break;
                case OpenMedia: if (media(params)) open(contextString(params->get_source_url(params))); break;
                case SaveMedia: if (media(params)) save(contextString(params->get_source_url(params))); break;
                case CopyMediaAddress: if (media(params)) copyMenuAddress(contextString(params->get_source_url(params))); break;
                case CopyImage: {
                    if (frame && frame->is_valid(frame) && canCopyMenuImage(params)) {
                        auto url = contextString(params->get_source_url(params));
                        if (canLoadMenuImage(url, frame->is_main(frame))) copyMenuImage(page, source, url);
                    }
                    break;
                }
                case CopyImageAddress: if (params->get_media_type(params) == CM_MEDIATYPE_IMAGE) copyMenuAddress(contextString(params->get_source_url(params))); break;
                case CopyPageAddress: copyMenuAddress(contextString(params->get_page_url(params))); break;
                case MENU_ID_BACK: if (source->can_go_back(source)) source->go_back(source); break;
                case MENU_ID_FORWARD: if (source->can_go_forward(source)) source->go_forward(source); break;
                case MENU_ID_RELOAD: source->reload(source); break;
                case MENU_ID_STOPLOAD: source->stop_load(source); break;
                case MENU_ID_UNDO: if (frame && editable && (edit & CM_EDITFLAG_CAN_UNDO)) frame->undo(frame); break;
                case MENU_ID_REDO: if (frame && editable && (edit & CM_EDITFLAG_CAN_REDO)) frame->redo(frame); break;
                case MENU_ID_CUT: if (frame && editable && (edit & CM_EDITFLAG_CAN_CUT)) frame->cut(frame); break;
                case MENU_ID_COPY: if (frame && (edit & CM_EDITFLAG_CAN_COPY)) frame->copy(frame); break;
                case MENU_ID_PASTE: if (frame && editable && (edit & CM_EDITFLAG_CAN_PASTE)) frame->paste(frame); break;
                case MENU_ID_DELETE: if (frame && editable && (edit & CM_EDITFLAG_CAN_DELETE)) frame->del(frame); break;
                case MENU_ID_SELECT_ALL: if (frame && editable && (edit & CM_EDITFLAG_CAN_SELECT_ALL)) frame->select_all(frame); break;
                case InspectElement: {
                    auto* host = source->get_host(source);
                    cef_window_info_t wi{}; wi.size = sizeof(wi);
                    cef_browser_settings_t bs{}; bs.size = sizeof(bs);
                    cef_point_t pt{params->get_xcoord(params), params->get_ycoord(params)};
                    host->show_dev_tools(host, &wi, nullptr, &bs, &pt);
                    release(host);
                    break;
                }
            }
        }
        // Chromium copies the hit-tested image from its owning render frame, not from a new URL request.
        const bool nativeImageCopy = command == IDC_CONTENT_CONTEXT_COPYIMAGE && !page->closing && !page->closed
            && frame && frame->is_valid(frame) && canCopyMenuImage(params);
        if (nativeImageCopy) ++newestMenuImageCopy;
        release(params); release(frame); release(source);
        return nativeImageCopy ? 0 : 1; // never fall through to unsupported Chromium actions
    };
    return handler;
}
bool quarantineDownload(const std::string& path, const std::string& source) {
    if (path.empty()) return false;
    NSString* file = [[NSString alloc] initWithBytes:path.data() length:path.size() encoding:NSUTF8StringEncoding];
    if (!file) return false;
    NSURL* url = [NSURL fileURLWithPath:file];
    NSString* agent = NSBundle.mainBundle.infoDictionary[@"CFBundleName"] ?: @"MyPHP";
    if (getxattr(path.c_str(), "com.apple.quarantine", nullptr, 0, 0, 0) > 0) {
        // Chromium's mark is kept, with the app named as what downloaded it, as Safari's and Chrome's name themselves: the
        // system says so when the file is first opened. Chromium's own leaves the name, its third field, empty
        // ("0081;6b212acb;;CB2A…": flags, time, agent, event); the quarantine properties API kept it so.
        char raw[1024];
        const ssize_t n = getxattr(path.c_str(), "com.apple.quarantine", raw, sizeof(raw) - 1, 0, 0);
        if (n > 0) {
            std::string mark(raw, static_cast<size_t>(n));
            const size_t first = mark.find(';'), second = first == std::string::npos ? first : mark.find(';', first + 1);
            if (second != std::string::npos && second + 1 < mark.size() && mark[second + 1] == ';') {
                mark.insert(second + 1, agent.UTF8String);
                if (setxattr(path.c_str(), "com.apple.quarantine", mark.data(), mark.size(), 0, 0) != 0)
                    NSLog(@"MyPHP CEF: the download's quarantine mark keeps no app name: %s", strerror(errno));
            }
        }
        return getxattr(path.c_str(), "com.apple.quarantine", nullptr, 0, 0, 0) > 0;
    }
    NSString* origin = [[NSString alloc] initWithBytes:source.data() length:source.size() encoding:NSUTF8StringEncoding];
    if (!origin) return false;
    NSURL* sourceURL = [NSURL URLWithString:origin];
    if (!sourceURL) return false;
    NSDictionary* properties = @{
        (__bridge NSString*)kLSQuarantineTypeKey: (__bridge NSString*)kLSQuarantineTypeWebDownload,
        (__bridge NSString*)kLSQuarantineAgentNameKey: agent,
        (__bridge NSString*)kLSQuarantineTimeStampKey: [NSDate date],
        (__bridge NSString*)kLSQuarantineDataURLKey: sourceURL,
    };
    NSError* error = nil;
    if (![url setResourceValue:properties forKey:NSURLQuarantinePropertiesKey error:&error]) return false;
    return getxattr(path.c_str(), "com.apple.quarantine", nullptr, 0, 0, 0) > 0;
}
void performDownloadControl(cef_download_item_callback_t* callback, int action) {
    callback->base.add_ref(&callback->base); // a synchronous update may replace stored control
    if (action == 0) callback->cancel(callback);
    else if (action == 1) callback->pause(callback);
    else callback->resume(callback);
    release(callback);
}
void releaseDownload(NativeDownload& item) {
    auto* destination = item.destination; item.destination = nullptr;
    auto* control = item.control; item.control = nullptr;
    release(destination); release(control);
}
void cancelDownloads(const std::shared_ptr<PageState>& page) {
    page->approvedDownloadURL.clear();
    auto items = std::move(page->downloads);
    page->downloads.clear();
    for (auto& [id, item] : items) {
        if (item.control) item.control->cancel(item.control);
        releaseDownload(item); // dropping an unused destination cancels it
    }
}
cef_download_handler_t* downloadHandler(cef_client_t* client) {
    auto* handler = Ref<cef_download_handler_t>::make(Ref<cef_client_t>::fromApi(client)->page);
    handler->can_download = [](cef_download_handler_t* self, cef_browser_t* source, const cef_string_t* target, const cef_string_t* method) -> int {
        auto& page = Ref<cef_download_handler_t>::fromApi(self)->page;
        const auto url = utf8(target);
        const bool allowed = !page->closing && !page->closed && page->downloadRequests.load() && menuURL(url) && utf8(method) == "GET";
        if (allowed) page->approvedDownloadURL = url;
        else NSLog(@"MyPHP CEF: download refused: requests=%d closing=%d http=%d get=%d", page->downloadRequests.load() ? 1 : 0,
            (page->closing || page->closed) ? 1 : 0, menuURL(url) ? 1 : 0, utf8(method) == "GET" ? 1 : 0);
        release(source);
        return allowed;
    };
    handler->on_before_download = [](cef_download_handler_t* self, cef_browser_t* source, cef_download_item_t* item,
        const cef_string_t* suggested, cef_before_download_callback_t* callback) -> int {
        auto& page = Ref<cef_download_handler_t>::fromApi(self)->page;
        const auto id = item->get_id(item);
        const auto url = contextString(item->get_url(item));
        const auto original = contextString(item->get_original_url(item));
        const bool approved = !page->approvedDownloadURL.empty() && (page->approvedDownloadURL == original || page->approvedDownloadURL == url);
        if (approved) page->approvedDownloadURL.clear();
        if (!page->closing && !page->closed && page->downloadRequests.load() && approved && item->is_valid(item)
            && menuURL(url) && menuURL(original) && !page->downloads.contains(id) && !page->overflow && page->events.size() < PageState::maxPending) {
            auto& download = page->downloads[id];
            download.destination = callback; // transfer retained until the app's later save decision
            callback = nullptr;
            download.url = url;
            download.total = item->get_total_bytes(item);
            page->post({DownloadRequest, AwaitingDestination, 0, url, utf8(suggested), id, 0, download.total});
        } else {
            // Not silently: the download ends here, unasked, and the page shows nothing of it.
            NSLog(@"MyPHP CEF: download not started: approved=%d requests=%d closing=%d valid=%d http=%d known=%d overflow=%d",
                approved ? 1 : 0, page->downloadRequests.load() ? 1 : 0, (page->closing || page->closed) ? 1 : 0, item->is_valid(item) ? 1 : 0,
                (menuURL(url) && menuURL(original)) ? 1 : 0, page->downloads.contains(id) ? 1 : 0, page->overflow ? 1 : 0);
        }
        release(callback); release(item); release(source);
        return 1; // never delegate to an unattended default download
    };
    handler->on_download_updated = [](cef_download_handler_t* self, cef_browser_t* source, cef_download_item_t* item,
        cef_download_item_callback_t* callback) {
        auto& page = Ref<cef_download_handler_t>::fromApi(self)->page;
        const auto id = item->get_id(item);
        auto it = page->downloads.find(id);
        if (it != page->downloads.end()) {
            auto& d = it->second;
            const auto phase = item->is_complete(item) ? (d.accepted ? Completed : Canceled) : item->is_canceled(item) ? Canceled : item->is_interrupted(item) ? Interrupted : item->is_paused(item) ? Paused : Downloading;
            d.received = item->get_received_bytes(item);
            d.total = item->get_total_bytes(item);
            if (phase >= Completed) {
                auto ended = std::move(d);
                page->downloads.erase(it); // terminal before releasing callbacks that may reenter
                const auto actual = contextString(item->get_full_path(item));
                const auto path = ended.accepted ? (actual.empty() ? ended.path : actual) : std::string{};
                const int detail = phase == Completed ? (quarantineDownload(path, ended.url) ? 1 : 0) : static_cast<int>(item->get_interrupt_reason(item));
                page->postDownload({DownloadUpdate, phase, detail, ended.url, path, id, ended.received, ended.total});
                releaseDownload(ended);
            } else {
                release(d.control); d.control = callback; callback = nullptr;
                if (d.accepted) {
                    page->postDownload({DownloadUpdate, phase, 0, d.url, d.path, id, d.received, d.total});
                    const int action = d.deferredAction; d.deferredAction = -1;
                    if (action >= 0 && d.control) performDownloadControl(d.control, action);
                }
            }
        }
        release(callback); release(item); release(source);
    };
    return handler;
}
cef_permission_handler_t* permissionHandler(cef_client_t* client) {
    auto* handler = Ref<cef_permission_handler_t>::make(Ref<cef_client_t>::fromApi(client)->page);
    handler->on_request_media_access_permission = [](cef_permission_handler_t* self, cef_browser_t* source, cef_frame_t* frame, const cef_string_t* requesting, uint32_t mask, cef_media_access_callback_t* callback) -> int {
        auto page = Ref<cef_permission_handler_t>::fromApi(self)->page;
        const auto origin = httpOrigin(utf8(requesting));
        constexpr unsigned supported = CEF_MEDIA_PERMISSION_DEVICE_AUDIO_CAPTURE | CEF_MEDIA_PERMISSION_DEVICE_VIDEO_CAPTURE;
        if (remoteEnabled && page->permissionRequests && !page->closing && !page->permission && !page->overflow && frame && frame->is_main(frame)
            && permissionOrigin(origin) && origin == mainOrigin(page) && mask && !(mask & ~supported)) {
            const unsigned kinds = ((mask & CEF_MEDIA_PERMISSION_DEVICE_AUDIO_CAPTURE) ? Microphone : 0) | ((mask & CEF_MEDIA_PERMISSION_DEVICE_VIDEO_CAPTURE) ? Camera : 0);
            auto pending = std::make_unique<NativePermission>();
            pending->request = nextPermission++; pending->kinds = kinds; pending->mediaMask = mask; pending->origin = origin; pending->media = callback;
            page->post({PermissionAsked, static_cast<int>(kinds), 0, origin, {}, pending->request});
            page->permission = std::move(pending); callback = nullptr;
            if (page->overflow) cancelPermission(page);
        }
        if (callback) { callback->cancel(callback); release(callback); }
        release(frame); release(source); return 1;
    };
    handler->on_show_permission_prompt = [](cef_permission_handler_t* self, cef_browser_t* source, uint64_t prompt, const cef_string_t* requesting, uint32_t mask, cef_permission_prompt_callback_t* callback) -> int {
        auto page = Ref<cef_permission_handler_t>::fromApi(self)->page;
        const auto origin = httpOrigin(utf8(requesting));
        // A public page reaching for the local network, or any page for this device's own services (Local Network Access): two permissions since Chromium 145.
        constexpr unsigned supported = CEF_PERMISSION_TYPE_CAMERA_STREAM | CEF_PERMISSION_TYPE_MIC_STREAM | CEF_PERMISSION_TYPE_GEOLOCATION | CEF_PERMISSION_TYPE_NOTIFICATIONS
            | CEF_PERMISSION_TYPE_LOCAL_NETWORK | CEF_PERMISSION_TYPE_LOOPBACK_NETWORK;
        // CEF's generic prompt does not say which frame asks. Chromium names the main page's origin for a frame the page
        // itself handed the permission to (allow="…"; no other cross-origin frame may ask), and asks in that site's name;
        // so does this. Refusing every page that has a frame left most sites never asked, and Chromium counts each
        // unseen dismissal as the user's: three, and it stops asking for that site for a week.
        const bool eligible = remoteEnabled && page->permissionRequests && !page->closing && !page->permission && !page->overflow
            && permissionOrigin(origin) && origin == mainOrigin(page) && mask && !(mask & ~supported);
        if (eligible) {
            const unsigned kinds = ((mask & CEF_PERMISSION_TYPE_CAMERA_STREAM) ? Camera : 0) | ((mask & CEF_PERMISSION_TYPE_MIC_STREAM) ? Microphone : 0)
                | ((mask & CEF_PERMISSION_TYPE_GEOLOCATION) ? Geolocation : 0) | ((mask & CEF_PERMISSION_TYPE_NOTIFICATIONS) ? Notifications : 0)
                | ((mask & CEF_PERMISSION_TYPE_LOCAL_NETWORK) ? LocalNetwork : 0) | ((mask & CEF_PERMISSION_TYPE_LOOPBACK_NETWORK) ? LoopbackNetwork : 0);
            auto pending = std::make_unique<NativePermission>();
            pending->request = nextPermission++; pending->promptId = prompt; pending->kinds = kinds; pending->origin = origin; pending->prompt = callback;
            page->post({PermissionAsked, static_cast<int>(kinds), 0, origin, {}, pending->request});
            page->permission = std::move(pending); callback = nullptr;
            if (page->overflow) cancelPermission(page);
        } else {
            // Answered here, the app not asked: it is told why, for its log, since nothing else says.
            const int why = ((!remoteEnabled || !page->permissionRequests || page->closing) ? RefusedOff : 0) | ((page->permission || page->overflow) ? RefusedBusy : 0)
                | (!permissionOrigin(origin) ? RefusedOrigin : 0) | (origin != mainOrigin(page) ? RefusedNotMain : 0) | ((!mask || (mask & ~supported)) ? RefusedKinds : 0);
            page->post({PermissionRefused, why, static_cast<int>(mask), origin});
        }
        if (callback) { callback->cont(callback, CEF_PERMISSION_RESULT_DENY); release(callback); }
        release(source); return 1;
    };
    handler->on_dismiss_permission_prompt = [](cef_permission_handler_t* self, cef_browser_t* source, uint64_t prompt, cef_permission_request_result_t) {
        auto page = Ref<cef_permission_handler_t>::fromApi(self)->page;
        if (page->permission && page->permission->prompt && page->permission->promptId == prompt) {
            auto pending = std::move(page->permission);
            page->post({PermissionCanceled, 0, 0, {}, {}, pending->request});
            release(pending->prompt); // CEF already dismissed this prompt
        }
        release(source);
    };
    return handler;
}
cef_dialog_handler_t* dialogHandler(cef_client_t* client) {
    auto* handler = Ref<cef_dialog_handler_t>::make(Ref<cef_client_t>::fromApi(client)->page);
    handler->on_file_dialog = [](cef_dialog_handler_t* self, cef_browser_t* source, cef_file_dialog_mode_t mode, const cef_string_t*, const cef_string_t*,
        cef_string_list_t filters, cef_string_list_t extensions, cef_string_list_t, cef_file_dialog_callback_t* callback) -> int {
        auto page = Ref<cef_dialog_handler_t>::fromApi(self)->page;
        const auto origin = mainOrigin(page);
        // CEF enforces web file-input user activation. This API has no
        // initiating frame: a frame of the page may be the one asking, as in
        // any browser, and the app is told the main page's origin, which is
        // the page the user is on and not always whom the files go to.
        // Ignore renderer-supplied title/default path and refuse folder/save.
        if (remoteEnabled && page->fileSelectionRequests && !page->closing && !page->fileSelection && !page->overflow && permissionOrigin(origin)
            && (mode == FILE_DIALOG_OPEN || mode == FILE_DIALOG_OPEN_MULTIPLE)) {
            auto pending = std::make_unique<NativeFileSelection>();
            pending->request = nextFileSelection++; pending->origin = origin; pending->multiple = mode == FILE_DIALOG_OPEN_MULTIPLE; pending->callback = callback;
            page->post({FileSelectionAsked, 0, pending->multiple ? 1 : 0, origin, fileExtensions(filters, extensions), pending->request});
            page->fileSelection = std::move(pending); callback = nullptr;
            if (page->overflow) cancelFileSelection(page);
        }
        if (callback) { callback->cancel(callback); release(callback); }
        release(source); return 1;
    };
    return handler;
}
// Esc takes a page out of fullscreen, as in Chrome and Arc; a windowed CEF page has no Chrome window to catch it for it.
cef_keyboard_handler_t* keyboardHandler(cef_client_t* client) {
    auto* handler = Ref<cef_keyboard_handler_t>::make(Ref<cef_client_t>::fromApi(client)->page);
    handler->on_pre_key_event = [](cef_keyboard_handler_t* self, cef_browser_t* source, const cef_key_event_t* event, cef_event_handle_t, int*) -> int {
        auto& page = Ref<cef_keyboard_handler_t>::fromApi(self)->page;
        const bool escape = page->fullscreen && event->type == KEYEVENT_RAWKEYDOWN && event->windows_key_code == 0x1B && !event->modifiers;
        if (escape) exitPageFullscreen(page);
        release(source);
        return escape ? 1 : 0;
    };
    return handler;
}
// The browser got the focus: a click in the page, the keyboard moved into it, or the app's own focus(). Page's 'focus' event,
// as Electron's webContents 'focus'.
cef_focus_handler_t* focusHandler(cef_client_t* client) {
    auto* handler = Ref<cef_focus_handler_t>::make(Ref<cef_client_t>::fromApi(client)->page);
    handler->on_got_focus = [](cef_focus_handler_t* self, cef_browser_t* source) {
        auto& page = Ref<cef_focus_handler_t>::fromApi(self)->page;
        if (!page->closing) page->post({Focus, 0, 0, {}, {}});
        release(source);
    };
    return handler;
}
// A mouse button pressed in a page (Nook's web view's mouseDown, which makes its pane the active one): one watcher for the
// app's windows, which tells the page the press went to and lets the press go on to it. Page's 'mouseDown' event.
id mouseDownWatcher = nil; // main-thread owned
void watchMouseDowns() {
    if (mouseDownWatcher) return;
    // AppKit delivers dragged samples even for tiny moves during a click.
    // Preserve the press until release; Chromium decides if a drag cancels
    // its click and whether there is a user-gesture URL request at all.
    mouseDownWatcher = [NSEvent addLocalMonitorForEventsMatchingMask:(NSEventMaskLeftMouseDown | NSEventMaskRightMouseDown
        | NSEventMaskOtherMouseDown | NSEventMaskLeftMouseUp | NSEventMaskKeyDown)
        handler:^NSEvent*(NSEvent* event) {
            const auto press = plainLeftDown.lock();
            plainLeftDown.reset();
            plainLeftClick.reset();
            if (event.type == NSEventTypeKeyDown) return event;
            const bool release = event.type == NSEventTypeLeftMouseUp;
            const auto modifiers = NSEventModifierFlagCommand | NSEventModifierFlagShift
                | NSEventModifierFlagControl | NSEventModifierFlagOption;
            NSView* content = event.window.contentView;
            NSView* hit = content ? [content hitTest:[content convertPoint:event.locationInWindow fromView:nil]] : nil;
            if (hit) {
                for (const auto& entry : pages) {
                    const auto& page = entry.second;
                    if (page->closing || !page->parent || page->parent.hidden || ![hit isDescendantOf:page->parent]) continue;
                    if (!(event.modifierFlags & modifiers)) {
                        if (!release && event.type == NSEventTypeLeftMouseDown) plainLeftDown = page;
                        if (release && press == page) {
                            plainLeftClick = page;
                            plainLeftClickTime = NSProcessInfo.processInfo.systemUptime;
                        }
                    }
                    if (!release) page->post({MouseDown, 0, 0, {}, {}});
                    break;
                }
            }
            return event;
        }];
}
cef_life_span_handler_t* lifeHandler(cef_client_t* client);
// Each page's client and handlers, each holding the page's state: a page myphp_cef_open makes and a popup Chromium makes.
cef_client_t* makeClient(const std::shared_ptr<PageState>& page) {
    auto* client = Ref<cef_client_t>::make(page);
    client->get_display_handler = displayHandler;
    client->get_load_handler = loadHandler;
    client->get_find_handler = findHandler;
    client->get_context_menu_handler = contextMenuHandler;
    client->get_download_handler = downloadHandler;
    client->get_life_span_handler = lifeHandler;
    client->get_focus_handler = focusHandler;
    client->get_keyboard_handler = keyboardHandler;
    client->get_request_handler = requestHandler;
    client->get_permission_handler = permissionHandler;
    client->get_dialog_handler = dialogHandler;
    return client;
}
// A site's popup as a real page, outside any window until the app adopts it (myphp_cef_adopt) or closes it: CEF makes
// its browser in popup->parent, and on_after_created tells the opener. false: no app decides, refused as before.
bool makePopup(const std::shared_ptr<PageState>& opener, const std::string& url, const cef_popup_features_t* features,
               cef_window_info_t* info, cef_client_t** client) {
    if (!remoteEnabled || !opener || !opener->windowOpenRequests || opener->closing || opener->closed || !httpURL(url) || !info || !client) return false;
    auto popup = std::make_shared<PageState>();
    popup->contextId = opener->contextId; popup->privateContext = opener->privateContext; // Chromium gives it the opener's context
    popup->opener = opener; popup->openURL = url;
    popup->openWidth = features && features->widthSet ? std::max(0, features->width) : 0;
    popup->openHeight = features && features->heightSet ? std::max(0, features->height) : 0;
    const NSRect frame = NSMakeRect(0, 0, popup->openWidth > 0 ? popup->openWidth : 500, popup->openHeight > 0 ? popup->openHeight : 600);
    popup->parent = [[NSView alloc] initWithFrame:frame];
    popup->parent.autoresizingMask = NSViewNotSizable;
    popup->parent.wantsLayer = YES; popup->parent.layer.masksToBounds = YES; popup->parent.hidden = YES;
    info->parent_view = (__bridge void*)popup->parent;
    info->bounds = {0, 0, static_cast<int>(frame.size.width), static_cast<int>(frame.size.height)};
    release(*client); // the opener's, with the reference CEF gave us (CefCToCppRefCounted::Unwrap)
    *client = makeClient(popup); // CEF takes its one reference
    popup->popupId = nextPage++;
    pages.emplace(popup->popupId, popup);
    return true;
}
cef_life_span_handler_t* lifeHandler(cef_client_t* client) {
    auto* handler = Ref<cef_life_span_handler_t>::make(Ref<cef_client_t>::fromApi(client)->page);
    handler->on_before_popup = [](cef_life_span_handler_t* self, cef_browser_t* source, cef_frame_t* frame, int,
        const cef_string_t* target, const cef_string_t*, cef_window_open_disposition_t disposition, int gesture, const cef_popup_features_t* features,
        cef_window_info_t* info, cef_client_t** client, cef_browser_settings_t*, cef_dictionary_value_t**, int*) -> int {
        auto page = Ref<cef_life_span_handler_t>::fromApi(self)->page;
        if (disposition == CEF_WOD_NEW_POPUP && gesture && frame && makePopup(page, utf8(target), features, info, client)) {
            release(frame); release(source);
            return 0; // Chromium makes it, with its opener
        }
        requestNewTab(page, frame, target, disposition, gesture);
        release(*client); // unchanged: CEF releases nothing of it, the reference it gave us is ours to drop
        release(frame); release(source);
        return 1; // other Chromium popup creation remains denied
    };
    handler->on_after_created = [](cef_life_span_handler_t* self, cef_browser_t* browser) {
        auto page = Ref<cef_life_span_handler_t>::fromApi(self)->page;
        if (page->browser || !page->popupId) { release(browser); return; } // myphp_cef_open's page holds create_browser_sync's
        page->browser = browser; // a popup's: ours until on_before_close, as an opened page's
        auto* host = browser->get_host(browser);
        NSView* view = (__bridge NSView*)host->get_window_handle(host);
        view.autoresizingMask = NSViewNotSizable;
        release(host);
        auto opener = page->opener.lock();
        if (!opener || opener->closing || opener->closed) {
            NSLog(@"MyPHP CEF: popup closed: its opener went first");
            page->closing = true;
            auto* closer = browser->get_host(browser);
            closer->close_browser(closer, 1);
            release(closer);
            return;
        }
        Event event{WindowOpen, 0, 0, page->openURL, {}};
        event.request = page->popupId; event.received = page->openWidth; event.total = page->openHeight;
        opener->post(std::move(event));
    };
    // Close only this page's native child, never another page or the window.
    handler->do_close = [](cef_life_span_handler_t* self, cef_browser_t* source) -> int {
        auto page = Ref<cef_life_span_handler_t>::fromApi(self)->page;
        // Retain the state through the queued teardown, even if PHP releases
        // its handle as soon as on_before_close has been delivered.
        dispatch_async(dispatch_get_main_queue(), ^{
            leavePageFullscreen(page);
            NSView* removing = page->parent;
            page->parent = nil;
            [removing removeFromSuperview];
        });
        release(source);
        return 1;
    };
    handler->on_before_close = [](cef_life_span_handler_t* self, cef_browser_t* source) {
        auto page = Ref<cef_life_span_handler_t>::fromApi(self)->page;
        cancelDownloads(page);
        cancelPermission(page);
        cancelFileSelection(page);
        cancelPasswordPrompt(page);
        if (page->browser && bridgePasswordCancelBrowser) {
            bridgePasswordCancelBrowser(page->browser->get_identifier(page->browser));
        }
        changeAuthNavigation(page, {}, true);
        page->siteDataRequest = 0;
        page->topRequests = false; page->topMessage = 0;
        release(page->devToolsObserver);
        page->devToolsObserver = nullptr;
        release(page->browser); // our reference from create_browser_sync
        page->browser = nullptr;
        leavePageFullscreen(page);
        // A parent destroyed externally may skip do_close.
        NSView* removing = page->parent;
        page->parent = nil;
        [removing removeFromSuperview];
        release(source); // the callback's separate transferred reference
        page->closed = true;
        page->post({Closed, 0, 0, {}, {}});
    };
    return handler;
}
// The fixed DevTools methods' results: site data cleanup's, the top color's.
void topColorFrame(const std::shared_ptr<PageState>& page, const void* params, size_t size);
void topColorFailed(const std::shared_ptr<PageState>& page, const std::string& error);
bool attachDevTools(const std::shared_ptr<PageState>& page, cef_browser_host_t* host) {
    if (page->devToolsObserver) return true;
    auto* observer = Ref<cef_dev_tools_message_observer_t>::make(page);
    observer->on_dev_tools_method_result = [](cef_dev_tools_message_observer_t* self, cef_browser_t* source, int message, int success, const void* result, size_t size) {
        auto state = Ref<cef_dev_tools_message_observer_t>::fromApi(self)->page;
        if (state->siteDataRequest && state->siteDataMessage == message) {
            state->post({SiteDataCleared, success ? 1 : 0, 0, {}, {}, state->siteDataRequest});
            state->siteDataRequest = 0;
        } else if (state->pipMessage && state->pipMessage == message) {
            state->pipMessage = 0;
            std::string answer(result ? static_cast<const char*>(result) : "", result ? std::min<size_t>(size, 600) : 0);
            if (!success || answer.find("\"exceptionDetails\"") != std::string::npos) NSLog(@"MyPHP CEF: picture in picture refused: %s", answer.c_str());
        } else if (state->topMessage && state->topMessage == message) {
            state->topMessage = 0;
            if (!success) topColorFailed(state, "Page.startScreencast: " + std::string(result ? static_cast<const char*>(result) : "", result ? size : 0));
        }
        release(source);
    };
    observer->on_dev_tools_event = [](cef_dev_tools_message_observer_t* self, cef_browser_t* source, const cef_string_t* method, const void* params, size_t size) {
        auto state = Ref<cef_dev_tools_message_observer_t>::fromApi(self)->page;
        const auto name = utf8(method);
        if (name == "Page.screencastFrame") topColorFrame(state, params, size);
        else if (name == "Runtime.bindingCalled" && params) {
            const std::string body(static_cast<const char*>(params), size);
            if (body.find("\"name\":\"__myphpAudible\"") == std::string::npos) {}
            else if (const auto at = body.find("\"payload\":\"pip:"); at != std::string::npos) {
                const size_t v = at + 15; // past "payload":"pip:
                if (state->pipRequests && body.size() > v + 2) state->post({PictureInPicture, body[v] == '1' ? 1 : 0, body[v + 2] == '1' ? 1 : 0, {}, {}});
            } else if (state->audibleRequests) tellAudible(state, body.find("\"payload\":\"1\"") != std::string::npos);
        }
        release(source);
    };
    observer->on_dev_tools_agent_detached = [](cef_dev_tools_message_observer_t* self, cef_browser_t* source) {
        auto state = Ref<cef_dev_tools_message_observer_t>::fromApi(self)->page;
        if (state->siteDataRequest) {
            state->post({SiteDataCleared, 0, 0, {}, {}, state->siteDataRequest});
            state->siteDataRequest = 0;
        }
        state->topMessage = 0; // the next load starts again
        state->audibleStarted = false; // and asks for the page's sound again
        release(source);
    };
    page->devToolsObserver = host->add_dev_tools_message_observer(host, observer);
    return page->devToolsObserver != nullptr;
}
// One of the top color's fixed methods, its params transferred; its message, 0 when it could not be sent.
int devToolsCall(const std::shared_ptr<PageState>& page, const char* method, cef_dictionary_value_t* params);
int topColorCall(const std::shared_ptr<PageState>& page, const char* method, cef_dictionary_value_t* params) {
    return devToolsCall(page, method, params);
}
// A fixed DevTools method of the page's, its params transferred; its message, 0 when it could not be sent.
int devToolsCall(const std::shared_ptr<PageState>& page, const char* method, cef_dictionary_value_t* params) {
    auto* host = page->browser && !page->closing && !page->closed ? page->browser->get_host(page->browser) : nullptr;
    if (!host || !attachDevTools(page, host)) { release(params); release(host); return 0; }
    String name(method);
    const int message = host->execute_dev_tools_method(host, 0, &name.value, params);
    release(host);
    return message;
}
// The page's script telling whether it plays sound: a video or a sound of it playing, not muted, its volume above 0, told
// through the binding when that changes, as media plays, pauses, ends or its volume changes.
const char* audibleScript = R"JS((() => {
  if (window.__myphpAudibleOn) return; window.__myphpAudibleOn = true;
  let told = null;
  const tell = () => {
    const on = [...document.querySelectorAll('video,audio')].some(m => !m.paused && !m.ended && !m.muted && m.volume > 0 && m.readyState >= 2);
    if (on !== told) { told = on; __myphpAudible(on ? '1' : '0'); }
  };
  for (const type of ['play', 'playing', 'pause', 'ended', 'volumechange', 'emptied']) document.addEventListener(type, tell, true);
  // Picture in picture, as "pip:<in>:<plays>": its video's state read a moment after leaving, the window's close pausing it.
  document.addEventListener('enterpictureinpicture', e => __myphpAudible('pip:1:' + (e.target.paused ? 0 : 1)), true);
  document.addEventListener('leavepictureinpicture', e => setTimeout(() => __myphpAudible('pip:0:' + (e.target.paused ? 0 : 1)), 100), true);
  tell();
})())JS";
void startAudible(const std::shared_ptr<PageState>& page) {
    if (!(page->audibleRequests || page->pipRequests) || page->audibleStarted || page->closing || page->closed) return;
    String nameKey("name"), name("__myphpAudible"), sourceKey("source"), expressionKey("expression"), script(audibleScript);
    auto* binding = cef_dictionary_value_create();
    auto* onNew = cef_dictionary_value_create();
    auto* now = cef_dictionary_value_create();
    if (!binding || !onNew || !now || !binding->set_string(binding, &nameKey.value, &name.value) || !onNew->set_string(onNew, &sourceKey.value, &script.value)
        || !now->set_string(now, &expressionKey.value, &script.value)) { release(binding); release(onNew); release(now); NSLog(@"MyPHP CEF: audible state could not be asked for"); return; }
    // Each call takes its params, sent or not; all four are made.
    const bool enabled = devToolsCall(page, "Runtime.enable", nullptr) != 0;
    const bool bound = devToolsCall(page, "Runtime.addBinding", binding) != 0;
    const bool added = devToolsCall(page, "Page.addScriptToEvaluateOnNewDocument", onNew) != 0;
    const bool ran = devToolsCall(page, "Runtime.evaluate", now) != 0;
    page->audibleStarted = enabled && bound && added && ran;
    if (!page->audibleStarted) NSLog(@"MyPHP CEF: audible state could not be asked for: enable %d, binding %d, script %d, now %d", enabled, bound, added, ran);
}
// The script in the document the main frame finished: Page.addScriptToEvaluateOnNewDocument did not reach YouTube's
// (its window.__myphpAudibleOn was undefined, the binding there), so each document gets it as it loads; it runs once.
void runAudibleScript(const std::shared_ptr<PageState>& page) {
    if (!(page->audibleRequests || page->pipRequests) || !page->audibleStarted || page->closing || page->closed) return;
    String expressionKey("expression"), script(audibleScript);
    auto* params = cef_dictionary_value_create();
    if (!params || !params->set_string(params, &expressionKey.value, &script.value)) { release(params); NSLog(@"MyPHP CEF: audible script could not be run"); return; }
    if (!devToolsCall(page, "Runtime.evaluate", params)) NSLog(@"MyPHP CEF: audible script could not be run");
}
void tellAudible(const std::shared_ptr<PageState>& page, bool audible) {
    if (page->audible == audible) return;
    page->audible = audible;
    page->post({Audible, audible ? 1 : 0, 0, {}, {}});
}
void topColorFailed(const std::shared_ptr<PageState>& page, const std::string& error) {
    if (error != page->topError) { page->topError = error; NSLog(@"MyPHP CEF: top color, %s", error.c_str()); }
}
// The screencast started, or started again for a page that loaded: frames of at most 400 by 400, as PNG, so that no
// compression changes the colors.
void startTopColor(const std::shared_ptr<PageState>& page) {
    if (!page->topRequests || page->topMessage || page->closing || page->closed) return;
    auto* params = cef_dictionary_value_create();
    String formatKey("format"), formatValue("png"), widthKey("maxWidth"), heightKey("maxHeight");
    if (!params || !params->set_string(params, &formatKey.value, &formatValue.value) || !params->set_int(params, &widthKey.value, 400)
        || !params->set_int(params, &heightKey.value, 400)) { release(params); return; }
    page->topMessage = topColorCall(page, "Page.startScreencast", params);
}
// The color most of a PNG's top row of pixels has, as #rrggbb; empty when it is no image.
std::string topRowColor(const std::string& png) {
    auto* image = cef_image_create();
    if (!image) return {};
    std::string color;
    int width = 0, height = 0;
    auto* bitmap = image->add_png(image, 1.0f, png.data(), png.size()) ? image->get_as_bitmap(image, 1.0f, CEF_COLOR_TYPE_RGBA_8888, CEF_ALPHA_TYPE_OPAQUE, &width, &height) : nullptr;
    const size_t size = bitmap ? bitmap->get_size(bitmap) : 0;
    if (width > 0 && height > 0 && size >= static_cast<size_t>(width) * 4) {
        std::vector<uint8_t> row(static_cast<size_t>(width) * 4);
        bitmap->get_data(bitmap, row.data(), row.size(), 0);
        std::unordered_map<uint32_t, int> counts;
        uint32_t best = 0; int bestCount = 0;
        for (size_t i = 0; i + 3 < row.size(); i += 4) {
            const uint32_t rgb = row[i] << 16 | row[i + 1] << 8 | row[i + 2];
            if (++counts[rgb] > bestCount) { bestCount = counts[rgb]; best = rgb; }
        }
        char hex[8];
        std::snprintf(hex, sizeof hex, "#%06x", best);
        color = hex;
    }
    release(bitmap);
    release(image);
    return color;
}
void topColorFrame(const std::shared_ptr<PageState>& page, const void* params, size_t size) {
    const std::string json(params ? static_cast<const char*>(params) : "", params ? size : 0);
    String text(json.c_str());
    auto* value = cef_parse_json(&text.value, JSON_PARSER_RFC);
    auto* frame = value ? value->get_dictionary(value) : nullptr;
    release(value);
    String dataKey("data"), sessionKey("sessionId");
    const int session = frame && frame->get_type(frame, &sessionKey.value) == VTYPE_INT ? frame->get_int(frame, &sessionKey.value) : -1;
    const auto data = frame && frame->get_type(frame, &dataKey.value) == VTYPE_STRING ? contextString(frame->get_string(frame, &dataKey.value)) : std::string();
    release(frame);
    String base64(data.c_str());
    auto* png = data.empty() ? nullptr : cef_base64_decode(&base64.value);
    std::string bytes(png ? png->get_size(png) : 0, '\0');
    if (png && !bytes.empty()) png->get_data(png, bytes.data(), bytes.size(), 0);
    release(png);
    const auto color = bytes.empty() ? std::string() : topRowColor(bytes);
    if (color.empty()) topColorFailed(page, "Page.screencastFrame: no image");
    else if (page->topRequests && color != page->topTold) { page->topTold = color; page->post({TopColor, 0, 0, {}, color}); }
    if (session < 0) return topColorFailed(page, "Page.screencastFrame: no session");
    // The next frame comes once this one is acknowledged: a second on.
    auto held = page;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        if (held->closing || held->closed) return;
        auto* ack = cef_dictionary_value_create();
        String sessionKey("sessionId");
        if (!ack || !ack->set_int(ack, &sessionKey.value, session)) { release(ack); return; }
        topColorCall(held, "Page.screencastFrameAck", ack);
    });
}
} // namespace

extern "C" {
#if defined(MYPHP_CEF_SMOKE)
// No CEF initialization or GUI required. Exercise the actual queue function
// with only a weak observer left after the caller's page reference is gone.
int myphp_cef_test_favicon_queue_ownership() {
    if (![NSThread isMainThread] || initialized) return 0;
    auto page = std::make_shared<PageState>();
    std::weak_ptr<PageState> weak = page;
    queueFavicon(page);
    page.reset();
    return !weak.expired();
}
// Fixed click on the local synthetic file-input fixture. No production
// symbol or arbitrary coordinates/website automation API.
int myphp_cef_test_file_input_click(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    auto* frame = page->browser->get_main_frame(page->browser);
    const auto url = frameURL(frame); release(frame);
    const auto origin = httpOrigin(url);
    if (origin.rfind("http://127.0.0.1:", 0) != 0 || (url != origin + "upload" && url != origin + "upload-multiple" && url != origin + "upload-folder")) return 0;
    auto* host = page->browser->get_host(page->browser);
    if (!host) return 0;
    NativeCall call;
    cef_mouse_event_t event{}; event.x = 40; event.y = 40;
    host->send_mouse_click_event(host, &event, MBT_LEFT, 0, 1);
    host->send_mouse_click_event(host, &event, MBT_LEFT, 1, 1);
    release(host); return 1;
}
#endif
int myphp_cef_init(const char* libraryPath, const char* bundlePath, const char* cachePath, const char* executable, const char* service, const char* account, int fixtureKeychain, int remote) {
    if (!service || !*service || !account || !*account) return 0;
    if (fixtureKeychain && remote) return 0; // never use synthetic credentials for real browsing
#if !defined(MYPHP_CEF_SMOKE)
    if (fixtureKeychain) return 0; // production native runtime must never use the fixture keychain
#endif
    if (![NSThread isMainThread] || initialized || NSApp) return 0;
    remoteEnabled = remote != 0;
    profileRoot = remoteEnabled ? cachePath : "";
    if (!cef_load_library(libraryPath)) return 0;
    cefLibraryHandle = dlopen(libraryPath, RTLD_LAZY | RTLD_NOLOAD);
    if (cefLibraryHandle) {
        bridgeWebStore = reinterpret_cast<BridgeWebStoreFn>(dlsym(cefLibraryHandle, "myphp_cef_bridge_webstore_install"));
        bridgeStoreItems = reinterpret_cast<BridgeStoreItemsFn>(dlsym(cefLibraryHandle, "myphp_cef_bridge_webstore_items"));
        bridgeStoreManage = reinterpret_cast<BridgeStoreManageFn>(dlsym(cefLibraryHandle, "myphp_cef_bridge_webstore_manage"));
        bridgeBundledBlocker = reinterpret_cast<BridgeBundledBlockerFn>(dlsym(cefLibraryHandle, "myphp_cef_bridge_load_bundled_blocker"));
        bridgeBlockerPolicy = reinterpret_cast<BridgeBlockerPolicyFn>(dlsym(cefLibraryHandle, "myphp_cef_bridge_blocker_policy"));
    }
    const char* hash = cef_api_hash(CEF_API_VERSION, 0);
    if (!hash || std::strcmp(hash, CEF_API_HASH_PLATFORM) != 0) return 0;
    [MyPHPCEFApplication sharedApplication];
    cef_settings_t settings{};
    settings.size = sizeof(settings);
    settings.command_line_args_disabled = 1;
    settings.external_message_pump = 1;
    String bundle(bundlePath), cache(cachePath);
    settings.main_bundle_path = bundle.value;
    settings.root_cache_path = cache.value;
    // A root alone stores installation data, not persistent website data.
    // Keep synthetic local-only smoke contexts ephemeral. Real browsing uses
    // the global persistent context and Chromium-native session restoration.
    if (remote) {
        settings.cache_path = cache.value;
        settings.persist_session_cookies = 1;
    }
    // CEF API 15600+ supports an application-specific OSCrypt keychain identity.
    // Never access another Chromium application's existing Safe Storage item.
    String keychainService(service), keychainAccount(account);
    settings.keychain_service_name = keychainService.value;
    settings.keychain_account_name = keychainAccount.value;
    auto* app = Ref<cef_app_t>::make();
    app->get_browser_process_handler = processHandler;
#if defined(MYPHP_CEF_SMOKE)
    Ref<cef_app_t>::fromApi(app)->generation = fixtureKeychain ? 1 : 0;
#endif
    app->on_before_command_line_processing = [](cef_app_t* self, const cef_string_t* processType, cef_command_line_t* commandLine) {
        if (!processType || processType->length == 0) {
            // CEF's documented routing switch delegates login requests to
            // GetAuthCredentials instead of Chrome's uncontrolled prompt.
            String auth("disable-chrome-login-prompt");
            commandLine->append_switch(commandLine, &auth.value);
            if (const char* exts = std::getenv("MYPHP_CEF_LOAD_EXTENSIONS"); exts && *exts) {
                String sw("load-extension"), val(exts);
                commandLine->append_switch_with_value(commandLine, &sw.value, &val.value);
            }
            // Chromium features the app turns on, as --enable-features names them ("ParallelDownloading"), after any
            // the command line has already: the switch's last value is the one Chromium reads.
            if (const char* features = std::getenv("MYPHP_CEF_ENABLE_FEATURES"); features && *features) {
                String sw("enable-features");
                cef_string_userfree_t had = commandLine->get_switch_value(commandLine, &sw.value);
                const std::string before = utf8(had);
                if (had) cef_string_userfree_utf16_free(had);
                String val((before.empty() ? std::string(features) : before + "," + features).c_str());
                commandLine->append_switch_with_value(commandLine, &sw.value, &val.value);
            }
            // No HTTPS-Upgrades and no HTTPS-First Mode (chrome/browser/ssl): an http address loads over http, as a WebKit page's
            // does, which the developer chose. HTTPS-First's warning for a site without https is a dialog of Chrome's window,
            // which a CEF page lacks: the page was left on ERR_BLOCKED_BY_CLIENT. With it off, an upgrade that failed on the
            // certificate and fell back to http crashed the network thread in CEF (a download, M158). HSTS is unchanged.
            {
                String sw("disable-features");
                cef_string_userfree_t had = commandLine->get_switch_value(commandLine, &sw.value);
                const std::string before = utf8(had);
                if (had) cef_string_userfree_utf16_free(had);
                const std::string off = "HttpsUpgrades,HttpsFirstBalancedMode,HttpsFirstModeV2ForEngagedSites,HttpsFirstModeV2ForTypicallySecureUsers";
                String val((before.empty() ? off : before + "," + off).c_str());
                commandLine->append_switch_with_value(commandLine, &sw.value, &val.value);
            }
#if defined(MYPHP_CEF_SMOKE)
            // Only explicit local synthetic smoke runs use the test double.
            if (Ref<cef_app_t>::fromApi(self)->generation) {
                String flag("use-mock-keychain");
                commandLine->append_switch(commandLine, &flag.value);
            }
#endif
        }
        release(commandLine);
    };
    char* args[] = {const_cast<char*>(executable), nullptr};
    cef_main_args_t mainArgs{1, args};
    // cef_initialize consumes the reference created by Ref::make. Releasing
    // it here would free CEF's live application callback object.
    initialized = cef_initialize(&mainArgs, &settings, app, nullptr) != 0;
    if (initialized) { initExitCode = 0; startPump(); return 1; }
    // CEF requires immediate process exit on false; only get_exit_code is
    // legal here. A forwarded singleton is a normal exit, not a crash.
    initExitCode = cef_get_exit_code();
    return initExitCode == CEF_RESULT_CODE_NORMAL_EXIT_PROCESS_NOTIFIED ? 2 : 0;
}
int myphp_cef_init_exit_code() { return initExitCode; }
uint64_t myphp_cef_pump_count() { return pumpCount; }
void myphp_cef_set_event_wakeup(void (*wake)()) {
    if (![NSThread isMainThread]) return;
    eventWakeup = wake;
    if (wake) eventsPending = true;
}
int myphp_cef_ready() { return ready; }
int myphp_cef_prepare_profile(const char* id, int ephemeral) {
    if (!ready || ![NSThread isMainThread] || !id) return -1;
    NativeCall call;
    return prepareProfileContext(id, ephemeral != 0);
}
int myphp_cef_release_private_profile(const char* id) {
    if (!ready || ![NSThread isMainThread] || !id) return -1;
    auto it = profileContexts.find(id);
    if (it == profileContexts.end()) return 1; // failed creation/already released
    if (!it->second.ephemeral) return -1;
    for (const auto& entry : pages) {
        if (entry.second->privateContext && entry.second->contextId == id) return 0; // wait for page handle release
    }
    NativeCall call;
    auto* context = it->second.context;
    profileContexts.erase(it);
    releaseContext(context);
    return 1;
}
int myphp_cef_private_profile_count() {
    if (![NSThread isMainThread]) return -1;
    return static_cast<int>(std::count_if(profileContexts.begin(), profileContexts.end(), [](const auto& entry) { return entry.second.ephemeral; }));
}
// Only this fixed storage-management command is exposed to trusted PHP (the
// top color's fixed methods are the host's own). No generic protocol
// transport, DevTools front-end, or remote debug port.
int myphp_cef_clear_site_data(uint64_t id, const char* expectedURL, uint64_t request) {
    auto page = findPage(id);
    if (!remoteEnabled || !page || !page->browser || page->closing || page->closed || page->siteDataRequest || !expectedURL || !request) return 0;
    const auto origin = httpOrigin(expectedURL);
    auto* frame = page->browser->get_main_frame(page->browser);
    const auto current = httpOrigin(frameURL(frame));
    release(frame);
    if (origin.empty() || current != origin) return 0; // confirmation must still refer to this site
    auto* host = page->browser->get_host(page->browser);
    if (!host) return 0;
    NativeCall call;
    if (!attachDevTools(page, host)) { release(host); return 0; }
    auto* params = cef_dictionary_value_create();
    String originKey("origin"), originValue(origin.c_str()), typesKey("storageTypes"), typesValue("all"), method("Storage.clearDataForOrigin");
    if (!params || !params->set_string(params, &originKey.value, &originValue.value) || !params->set_string(params, &typesKey.value, &typesValue.value)) {
        release(params); release(host); return 0;
    }
    page->siteDataRequest = request;
    page->siteDataMessage = host->execute_dev_tools_method(host, 0, &method.value, params); // transfers params
    release(host);
    if (!page->siteDataMessage) { page->siteDataRequest = 0; return 0; }
    return 1;
}
int myphp_cef_favicon_requests(uint64_t id, int enabled) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed) return 0;
    page->faviconRequests = enabled != 0;
    ++page->faviconRevision; page->faviconIndex = 0;
    if (enabled) queueFavicon(page);
    return 1;
}
// The color along the page's top edge, told as it changes while enabled: from the screencast's frames, at most one a second.
// The context menu's words in the app's language, MenuLabelCount of them, one a line; refused unless all are there.
int myphp_cef_set_menu_labels(const char* labels) {
    if (!labels) return 0;
    std::vector<std::string> words;
    std::string_view all(labels);
    for (size_t pos = 0; pos <= all.size();) {
        const size_t nl = all.find('\n', pos);
        words.emplace_back(all.substr(pos, nl == std::string_view::npos ? std::string_view::npos : nl - pos));
        if (nl == std::string_view::npos) break;
        pos = nl + 1;
    }
    if (words.size() != MenuLabelCount || std::any_of(words.begin(), words.end(), [](const std::string& w) { return w.empty(); })) return 0;
    menuLabels = std::move(words);
    return 1;
}
int myphp_cef_top_color_requests(uint64_t id, int enabled) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed) return 0;
    NativeCall call;
    page->topRequests = enabled != 0;
    page->topMessage = 0;
    if (enabled) startTopColor(page);
    else topColorCall(page, "Page.stopScreencast", nullptr);
    return 1;
}
int myphp_cef_audible_requests(uint64_t id, int enabled) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed) return 0;
    NativeCall call;
    page->audibleRequests = enabled != 0;
    if (enabled) startAudible(page); else tellAudible(page, false);
    return 1;
}
int myphp_cef_picture_in_picture_requests(uint64_t id, int enabled) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed) return 0;
    NativeCall call;
    page->pipRequests = enabled != 0;
    if (enabled) { startAudible(page); runAudibleScript(page); }
    return 1;
}
int myphp_cef_download_requests(uint64_t id, int enabled) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed) return 0;
    page->downloadRequests.store(enabled != 0);
    if (!enabled) page->approvedDownloadURL.clear();
    return 1;
}
// A download the app asks for on the user's behalf, as the context menu's Save Link: of an HTTP(S) address, with
// the page's own session, and only while the app answers download requests. start_download does not invoke
// can_download, so the address is approved here, once.
int myphp_cef_download_url(uint64_t id, const char* url) {
    auto page = findPage(id);
    if (!remoteEnabled || !page || !page->browser || page->closing || page->closed || !url || !page->downloadRequests.load() || !menuURL(url)) return 0;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    if (!host) return 0;
    page->approvedDownloadURL = url;
    String address(url); host->start_download(host, &address.value); release(host);
    return 1;
}
// Narrow current-origin permission settings API; never set an ALLOW
// or a global/wildcard rule here. Chromium's registry defines these scopes.
static cef_content_setting_types_t permissionContentType(int kind) {
    switch (kind) {
        case Camera: return CEF_CONTENT_SETTING_TYPE_MEDIASTREAM_CAMERA;
        case Microphone: return CEF_CONTENT_SETTING_TYPE_MEDIASTREAM_MIC;
        case Geolocation: return CEF_CONTENT_SETTING_TYPE_GEOLOCATION;
        case Notifications: return CEF_CONTENT_SETTING_TYPE_NOTIFICATIONS;
        case LocalNetwork: return CEF_CONTENT_SETTING_TYPE_LOCAL_NETWORK;
        case LoopbackNetwork: return CEF_CONTENT_SETTING_TYPE_LOOPBACK_NETWORK;
        default: return CEF_CONTENT_SETTING_TYPE_NUM_VALUES;
    }
}
int myphp_cef_site_permission_state(uint64_t id, const char* expectedURL, int kind) {
    auto page = findPage(id);
    const auto type = permissionContentType(kind);
    if (!remoteEnabled || !page || !page->browser || page->closing || !expectedURL || type == CEF_CONTENT_SETTING_TYPE_NUM_VALUES) return -1;
    const auto origin = httpOrigin(expectedURL);
    if (!permissionOrigin(origin) || origin != mainOrigin(page)) return -1;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    if (!host) return -1;
    auto* context = host->get_request_context(host); release(host);
    if (!context) return -1;
    String site(origin.c_str());
    const int result = context->get_content_setting(context, &site.value, &site.value, type);
    releaseContext(context);
    return result;
}
int myphp_cef_reset_site_permissions(uint64_t id, const char* expectedURL) {
    auto page = findPage(id);
    if (!remoteEnabled || !page || !page->browser || page->closing || !expectedURL) return 0;
    const auto origin = httpOrigin(expectedURL);
    if (!permissionOrigin(origin) || origin != mainOrigin(page)) return 0;
    NativeCall call;
    // A reset is context-wide for this origin, including pending answers
    // in sibling tabs; another profile's prompts must not be canceled.
    for (const auto& entry : pages) {
        const auto& other = entry.second;
        if (other->contextId == page->contextId && other->privateContext == page->privateContext && other->permission && other->permission->origin == origin) {
            cancelPermission(other);
        }
    }
    auto* host = page->browser->get_host(page->browser);
    if (!host) return 0;
    auto* context = host->get_request_context(host); release(host);
    if (!context) return 0;
    String site(origin.c_str());
    for (int kind : {Camera, Microphone, Geolocation, Notifications, LocalNetwork, LoopbackNetwork}) {
        context->set_content_setting(context, &site.value, &site.value, permissionContentType(kind), CEF_CONTENT_SETTING_VALUE_DEFAULT);
    }
    releaseContext(context);
    return 1;
}
int myphp_cef_permission_requests(uint64_t id, int enabled) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed) return 0;
    NativeCall call;
    page->permissionRequests = enabled != 0;
    if (!enabled) cancelPermission(page);
    return 1;
}
int myphp_cef_permission_pending(uint64_t id, uint64_t request) {
    auto page = findPage(id);
    return page && !page->closing && page->permission && !page->permission->deciding && page->permission->request == request;
}
int myphp_cef_decide_permission(uint64_t id, uint64_t request, int decision) {
    auto page = findPage(id);
    if (!page || !page->permission || page->permission->request != request || page->permission->deciding || page->closing || page->closed
        || decision < DenyPermission || decision > DismissPermission) return 0;
    NativeCall call;
    if (!page->permissionRequests || page->permission->origin != mainOrigin(page)) { cancelPermission(page); return 0; }
    page->permission->deciding = true;
    if (decision == AllowPermission && (page->permission->kinds & (Camera | Microphone))) authorizeMediaPermission(page, request);
    else finishPermission(page, static_cast<PermissionDecision>(decision));
    return 1;
}
int myphp_cef_file_selection_requests(uint64_t id, int enabled) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed) return 0;
    NativeCall call;
    page->fileSelectionRequests = enabled != 0;
    if (!enabled) cancelFileSelection(page);
    return 1;
}
int myphp_cef_file_selection_pending(uint64_t id, uint64_t request) {
    auto page = findPage(id);
    return page && !page->closing && page->fileSelection && page->fileSelection->request == request;
}
int myphp_cef_decide_file_selection(uint64_t handle, uint64_t request, const char* json) {
    auto page = findPage(handle);
    if (!page || page->closing || page->closed || !page->fileSelection || page->fileSelection->request != request || !json) return 0;
    NativeCall call;
    if (!page->fileSelectionRequests || page->fileSelection->origin != mainOrigin(page)) { cancelFileSelection(page); return 0; }
    auto pending = std::move(page->fileSelection);
    const size_t length = std::strlen(json);
    id decoded = length <= 524288 ? [NSJSONSerialization JSONObjectWithData:[NSData dataWithBytes:json length:length] options:0 error:nullptr] : nil;
    bool valid = [decoded isKindOfClass:NSArray.class] && [decoded count] > 0 && [decoded count] <= (pending->multiple ? 128 : 1);
    cef_string_list_t paths = cef_string_list_alloc();
    if (valid && paths) {
        for (id item in (NSArray*)decoded) {
            if (![item isKindOfClass:NSString.class]) { valid = false; break; }
            NSString* name = (NSString*)item;
            const char* path = name.fileSystemRepresentation;
            const char* utf = name.UTF8String;
            // The trusted app supplies user-selected regular files only;
            // reject directories, devices, symlinks, relative/NUL paths.
            struct stat st{};
            if (!path || !utf || path[0] != '/' || [name lengthOfBytesUsingEncoding:NSUTF8StringEncoding] != std::strlen(utf)
                || std::strlen(path) > 4096 || lstat(path, &st) || !S_ISREG(st.st_mode)) { valid = false; break; }
            String value(utf); cef_string_list_append(paths, &value.value);
        }
    } else { valid = false; }
    if (valid) pending->callback->cont(pending->callback, paths);
    else pending->callback->cancel(pending->callback);
    if (paths) cef_string_list_free(paths);
    release(pending->callback);
    return 1;
}
int myphp_cef_auth_requests(uint64_t id, int enabled) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed) return 0;
    NativeCall call;
    if (!enabled) { changeAuthNavigation(page, {}, true); return 1; }
    const auto origin = mainOrigin(page);
    std::lock_guard lock(page->authMutex);
    page->authEnabled = true;
    if (page->authOrigin.empty()) page->authOrigin = origin;
    return 1;
}
int myphp_cef_auth_pending(uint64_t id, uint64_t request) {
    auto page = findPage(id);
    if (!page || page->closing) return 0;
    std::lock_guard lock(page->authMutex);
    return page->auth && page->auth->published && page->auth->request == request && page->auth->navigation == page->authNavigation;
}
int myphp_cef_decide_auth(uint64_t id, uint64_t request, const char* username, const char* password) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed) return 0;
    NativeCall call;
    std::unique_ptr<NativeAuth> pending;
    {
        std::lock_guard lock(page->authMutex);
        if (!page->authEnabled || !page->auth || !page->auth->published || page->auth->request != request || page->auth->navigation != page->authNavigation) return 0;
        pending = std::move(page->auth);
    }
    if ((username && std::strlen(username) > 4096) || (password && std::strlen(password) > 4096)) { finishAuth(std::move(pending)); return 0; }
    finishAuth(std::move(pending), username, password);
    return 1;
}
int myphp_cef_tab_requests(uint64_t id, int enabled) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed) return 0;
    page->tabRequests = enabled != 0;
    return 1;
}
int myphp_cef_window_open_requests(uint64_t id, int enabled) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed) return 0;
    page->windowOpenRequests = enabled != 0;
    return 1;
}
// A popup Chromium made (WindowOpen's request) into the app's window container, hidden under below as myphp_cef_open puts a page.
int myphp_cef_adopt(uint64_t id, void* container, void* below) {
    auto page = findPage(id);
    if (!page || !page->popupId || !page->browser || !page->parent || page->parent.superview || page->closing || page->closed || !container || !below) return 0;
    NativeCall call;
    watchMouseDowns();
    [(__bridge NSView*)container addSubview:page->parent positioned:NSWindowBelow relativeTo:(__bridge NSView*)below];
    return 1;
}
uint64_t myphp_cef_open(void* container, void* below, int sidebarWidth, const char* url, const char* profileId, int ephemeral) {
    if (!ready || ![NSThread isMainThread] || !url || !allowedDocument(url) || (ephemeral && !profileId)) return 0;
    NativeCall call;
    auto* context = profileId ? profileContext(profileId, ephemeral != 0) : nullptr;
    if (profileId && !context) return 0; // never fall back to the global store
    auto page = std::make_shared<PageState>();
    if (profileId) { page->contextId = profileId; page->privateContext = ephemeral != 0; }
    watchMouseDowns();
    NSView* host = (__bridge NSView*)container;
    NSRect bounds = host.bounds;
    page->parent = [[NSView alloc] initWithFrame:NSMakeRect(sidebarWidth, 0, bounds.size.width - sidebarWidth, bounds.size.height)];
    page->parent.autoresizingMask = below ? NSViewNotSizable : (NSViewWidthSizable | NSViewHeightSizable);
    if (below) { page->parent.wantsLayer = YES; page->parent.layer.masksToBounds = YES; page->parent.hidden = YES; }
    [host addSubview:page->parent positioned:below ? NSWindowBelow : NSWindowAbove relativeTo:(__bridge NSView*)below];
    cef_window_info_t info{};
    info.size = sizeof(info);
    info.parent_view = (__bridge void*)page->parent;
    info.bounds = {0, 0, static_cast<int>(page->parent.bounds.size.width), static_cast<int>(page->parent.bounds.size.height)};
    cef_browser_settings_t settings{};
    settings.size = sizeof(settings);
    auto* client = makeClient(page);
    String address(url);
    // CEF receives the client reference; each handler retains its page state.
    if (context) retainContext(context); // create_browser_sync consumes this reference
    page->browser = cef_browser_host_create_browser_sync(&info, client, &address.value, &settings, nullptr, context);
    if (!page->browser) { [page->parent removeFromSuperview]; page->parent = nil; return 0; }
    auto* browserHost = page->browser->get_host(page->browser);
    NSView* view = (__bridge NSView*)browserHost->get_window_handle(browserHost);
    view.autoresizingMask = below ? NSViewNotSizable : (NSViewWidthSizable | NSViewHeightSizable);
    release(browserHost);
    const uint64_t id = nextPage++;
    pages.emplace(id, std::move(page));
    return id;
}
// The test's hole is laid out in MyPHP's flipped window coordinates.
void* myphp_cef_clip_view(uint64_t id) {
    auto page = findPage(id);
    return page ? (__bridge void*)page->parent : nullptr;
}
int myphp_cef_place_clipped(uint64_t id, double x, double y, double width, double height, double cx, double cy, double cw, double ch) {
    auto page = findPage(id);
    if (!page || !page->parent || !page->browser || page->closing) return 0;
    if (page->fullscreen) {
        // The page covers the window; the app's layout applies when it leaves. Hidden by the app (another tab), it leaves now.
        page->fullscreenPlace = true;
        const double args[8] = {x, y, width, height, cx, cy, cw, ch};
        std::copy(args, args + 8, page->fullscreenPlaceArgs);
        if (width <= 0 || height <= 0 || cw <= 0 || ch <= 0) exitPageFullscreen(page);
        return 1;
    }
    return placeNow(page, x, y, width, height, cx, cy, cw, ch);
}
int myphp_cef_place(uint64_t id, double x, double y, double width, double height) {
    return myphp_cef_place_clipped(id, x, y, width, height, x, y, width, height);
}
void myphp_cef_focus(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    host->set_focus(host, 1);
    release(host);
}
const char* myphp_cef_title(uint64_t id) { auto p = findPage(id); return p ? p->title.c_str() : ""; }
int myphp_cef_load_status(uint64_t id) { auto p = findPage(id); return p ? p->loadStatus : 0; }
uint64_t myphp_cef_load_count(uint64_t id) { auto p = findPage(id); return p ? p->loadCount : 0; }
int myphp_cef_is_loading(uint64_t id) { auto p = findPage(id); return p && p->browser && p->browser->is_loading(p->browser); }
int myphp_cef_can_go_back(uint64_t id) { auto p = findPage(id); return p && p->browser && p->browser->can_go_back(p->browser); }
int myphp_cef_can_go_forward(uint64_t id) { auto p = findPage(id); return p && p->browser && p->browser->can_go_forward(p->browser); }
const char* myphp_cef_url(uint64_t id) {
    auto page = findPage(id);
    if (!page) return "";
    page->url.clear();
    if (!page->browser) return page->url.c_str();
    auto* frame = page->browser->get_main_frame(page->browser);
    if (frame) { page->url = frameURL(frame); release(frame); }
    return page->url.c_str();
}
int myphp_cef_load(uint64_t id, const char* url) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing || !url || !allowedDocument(url)) return 0;
    NativeCall call;
    auto* frame = page->browser->get_main_frame(page->browser);
    if (!frame) return 0;
    String address(url);
    cancelFileSelection(page); cancelPermission(page);
    changeAuthNavigation(page, httpOrigin(url));
    page->loadStatus = 0;
    frame->load_url(frame, &address.value);
    release(frame);
    return 1;
}
int myphp_cef_go_back(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing || !page->browser->can_go_back(page->browser)) return 0;
    NativeCall call;
    cancelFileSelection(page); cancelPermission(page);
    changeAuthNavigation(page, {});
    page->loadStatus = 0;
    page->browser->go_back(page->browser);
    return 1;
}
int myphp_cef_go_forward(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing || !page->browser->can_go_forward(page->browser)) return 0;
    NativeCall call;
    cancelFileSelection(page); cancelPermission(page);
    changeAuthNavigation(page, {});
    page->loadStatus = 0;
    page->browser->go_forward(page->browser);
    return 1;
}
int myphp_cef_reload(uint64_t id, int ignoreCache) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    NativeCall call;
    cancelFileSelection(page); cancelPermission(page);
    changeAuthNavigation(page, mainOrigin(page));
    page->loadStatus = 0;
    if (ignoreCache) page->browser->reload_ignore_cache(page->browser);
    else page->browser->reload(page->browser);
    return 1;
}
int myphp_cef_stop(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    NativeCall call;
    cancelFileSelection(page); cancelPermission(page);
    changeAuthNavigation(page, {});
    page->browser->stop_load(page->browser);
    return 1;
}
int myphp_cef_zoom_step(uint64_t id, int direction) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    const cef_zoom_command_t command = direction > 0 ? CEF_ZOOM_COMMAND_IN : (direction < 0 ? CEF_ZOOM_COMMAND_OUT : CEF_ZOOM_COMMAND_RESET);
    if (host->can_zoom(host, command)) { host->zoom(host, command); }
    release(host);
    return 1; // no-op at the native zoom boundary is normal
}
int myphp_cef_set_zoom_level(uint64_t id, double level) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    host->set_zoom_level(host, level);
    release(host);
    return 1;
}
double myphp_cef_get_zoom_level(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    auto* host = page->browser->get_host(page->browser);
    double level = host->get_zoom_level(host);
    release(host);
    return level;
}
int myphp_cef_find(uint64_t id, const char* text, int backward, int matchCase, int next, uint64_t request) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing || !text || !*text || !request) return 0;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    // A new query supersedes the whole previous session. Stop before
    // assigning the next token, including a repeated non-next query.
    page->findRequest = 0;
    if (!next) host->stop_finding(host, 1);
    page->findFloor = page->lastFindIdentifier;
    page->findRequest = request;
    String query(text);
    host->find(host, &query.value, !backward, matchCase, next);
    release(host);
    return 1;
}
int myphp_cef_stop_find(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    NativeCall call;
    page->findRequest = 0;
    auto* host = page->browser->get_host(page->browser);
    host->stop_finding(host, 1);
    release(host);
    return 1;
}
int myphp_cef_open_devtools(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    cef_window_info_t wi{}; wi.size = sizeof(wi);
    cef_browser_settings_t bs{}; bs.size = sizeof(bs);
    cef_point_t pt{0, 0};
    host->show_dev_tools(host, &wi, nullptr, &bs, &pt);
    release(host);
    return 1;
}
int myphp_cef_close_devtools(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    host->close_dev_tools(host);
    release(host);
    return 1;
}
int myphp_cef_is_devtools_opened(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    int opened = host->has_dev_tools(host) != 0 ? 1 : 0;
    release(host);
    return opened;
}
int myphp_cef_set_audio_muted(uint64_t id, int muted) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    host->set_audio_muted(host, muted ? 1 : 0);
    release(host);
    return 1;
}
int myphp_cef_is_audio_muted(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    int muted = host->is_audio_muted(host) != 0 ? 1 : 0;
    release(host);
    return muted;
}
int myphp_cef_print(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    host->print(host);
    release(host);
    return 1;
}
int myphp_cef_set_content_blocker(int enabled, const char* blocked, const char* allowed) {
    auto parseLines = [](const char* raw) {
        std::unordered_set<std::string> out;
        if (!raw) return out;
        const char* p = raw;
        while (*p) {
            const char* nl = std::strchr(p, '\n');
            std::string s = nl ? std::string(p, static_cast<size_t>(nl - p)) : std::string(p);
            for (char& c : s) { if (c >= 'A' && c <= 'Z') c = static_cast<char>(c - 'A' + 'a'); }
            if (!s.empty() && s.size() <= 253) out.insert(std::move(s));
            if (!nl) break;
            p = nl + 1;
        }
        return out;
    };
    auto bSet = parseLines(blocked);
    auto aSet = parseLines(allowed);
    {
        std::lock_guard lock(blockerMutex);
        blockedDomains = std::move(bSet);
        allowedDomains = std::move(aSet);
        blockerEnabled = enabled != 0;
    }
    return 1;
}
int myphp_cef_apply_style(uint64_t id, const char* styleId, const char* css) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing || !styleId || !*styleId) return 0;
    std::string sid(styleId);
    if (sid.size() > 48) return 0;
    for (char c : sid) {
        if (!((c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || c == '-' || c == '_')) return 0;
    }
    std::string rawCss = css ? std::string(css) : std::string();
    if (rawCss.size() > 65536) return 0;
    std::string esc;
    esc.reserve(rawCss.size() + 32);
    for (unsigned char c : rawCss) {
        if (c == '\\') esc += "\\\\";
        else if (c == '"') esc += "\\\"";
        else if (c == '\n') esc += "\\n";
        else if (c == '\r') esc += "\\r";
        else if (c == '<') esc += "\\u003c";
        else if (c >= 0x20) esc.push_back(static_cast<char>(c));
    }
    std::string script = "(function(){var id=\"agc-style-" + sid + "\",css=\"" + esc + "\";"
        "var s=document.getElementById(id);"
        "if(!css){if(s)s.remove();return;}"
        "if(s&&s.textContent===css)return;"
        "if(!s){s=document.createElement('style');s.id=id;}"
        "s.textContent=css;"
        "var p=document.head||document.documentElement;if(p&&!s.parentNode)p.appendChild(s);"
        "})();";
    NativeCall call;
    auto* frame = page->browser->get_main_frame(page->browser);
    if (!frame) return 0;
    String code(script.c_str()), origin("about:blank");
    frame->execute_java_script(frame, &code.value, &origin.value, 0);
    release(frame);
    return 1;
}
int myphp_cef_capture_png(uint64_t id, const char* path) {
    auto page = findPage(id);
    if (!page || !page->parent || page->closing || !path || path[0] != '/') return 0;
    @autoreleasepool {
        NSView* view = page->parent;
        NSRect bounds = view.bounds;
        if (bounds.size.width < 1 || bounds.size.height < 1) return 0;
        NSBitmapImageRep* rep = [view bitmapImageRepForCachingDisplayInRect:bounds];
        if (!rep) return 0;
        [view cacheDisplayInRect:bounds toBitmapImageRep:rep];
        NSData* png = [rep representationUsingType:NSBitmapImageFileTypePNG properties:@{}];
        if (!png || png.length == 0) return 0;
        NSString* dest = [NSString stringWithUTF8String:path];
        if (!dest) return 0;
        return [png writeToFile:dest atomically:YES] ? 1 : 0;
    }
}
int myphp_cef_clear_cookies(uint64_t id, const char* url) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    auto* ctx = host->get_request_context(host);
    int ok = 0;
    if (ctx) {
        auto* cm = ctx->get_cookie_manager(ctx, nullptr);
        if (cm) {
            if (url && *url) {
                String u(url);
                ok = cm->delete_cookies(cm, &u.value, nullptr, nullptr) ? 1 : 0;
            } else {
                ok = cm->delete_cookies(cm, nullptr, nullptr, nullptr) ? 1 : 0;
            }
            release(cm);
        }
        releaseContext(ctx);
    }
    release(host);
    return ok;
}
int myphp_cef_delete_cookie(uint64_t id, const char* url, const char* name) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing || !url || !*url || !name || !*name) return 0;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    auto* ctx = host->get_request_context(host);
    int ok = 0;
    if (ctx) {
        auto* cm = ctx->get_cookie_manager(ctx, nullptr);
        if (cm) {
            String u(url), n(name);
            ok = cm->delete_cookies(cm, &u.value, &n.value, nullptr) ? 1 : 0;
            release(cm);
        }
        releaseContext(ctx);
    }
    release(host);
    return ok;
}
int myphp_cef_fetch_cookies(uint64_t id, const char* url) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing || !url || !*url) return 0;
    {
        std::lock_guard lock(page->cookieMutex);
        page->cookieJson = "[]";
        page->cookieScratch.clear();
    }
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    auto* ctx = host->get_request_context(host);
    int ok = 0;
    if (ctx) {
        auto* cm = ctx->get_cookie_manager(ctx, nullptr);
        if (cm) {
            auto* visitor = Ref<cef_cookie_visitor_t>::make(page);
            visitor->visit = [](cef_cookie_visitor_t* self, const struct _cef_cookie_t* cookie, int count, int total, int*) -> int {
                auto p = Ref<cef_cookie_visitor_t>::fromApi(self)->page;
                if (!p || !cookie || count >= 200) return 0;
                auto esc = [](const std::string& s) {
                    std::string out;
                    for (unsigned char c : s) {
                        if (c == '\\' || c == '"') { out.push_back('\\'); out.push_back(static_cast<char>(c)); }
                        else if (c >= 0x20) out.push_back(static_cast<char>(c));
                    }
                    return out;
                };
                std::string name = utf8(&cookie->name), domain = utf8(&cookie->domain), path = utf8(&cookie->path);
                std::string entry = "{\"name\":\"" + esc(name) + "\",\"domain\":\"" + esc(domain) + "\",\"path\":\"" + esc(path)
                    + "\",\"secure\":" + (cookie->secure ? "true" : "false")
                    + ",\"httponly\":" + (cookie->httponly ? "true" : "false") + "}";
                std::lock_guard lock(p->cookieMutex);
                if (!p->cookieScratch.empty()) p->cookieScratch.push_back(',');
                p->cookieScratch += entry;
                p->cookieJson = "[" + p->cookieScratch + "]";
                return count + 1 < total && count < 199 ? 1 : 0;
            };
            String u(url);
            ok = cm->visit_url_cookies(cm, &u.value, 1, visitor) ? 1 : 0;
            release(cm);
        }
        releaseContext(ctx);
    }
    release(host);
    return ok;
}
// The page's back/forward list as JSON, {"index":current,"entries":[{"url":…,"title":…},…]}: CEF visits the entries
// at once on the UI thread (CefBrowserHost::GetNavigationEntries), oldest first. Empty for a page that has none.
const char* myphp_cef_navigation_history(uint64_t id) {
    static thread_local std::string copy;
    copy = "{\"index\":-1,\"entries\":[]}";
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return copy.c_str();
    page->historyJson.clear(); page->historyIndex = -1;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    auto* visitor = Ref<cef_navigation_entry_visitor_t>::make(page);
    visitor->visit = [](cef_navigation_entry_visitor_t* self, cef_navigation_entry_t* entry, int current, int index, int total) -> int {
        auto p = Ref<cef_navigation_entry_visitor_t>::fromApi(self)->page;
        if (!p || !entry) { release(entry); return 0; }
        auto text = [](cef_string_userfree_t v) { std::string s = utf8(v); if (v) cef_string_userfree_utf16_free(v); return s; };
        auto esc = [](const std::string& s) {
            std::string out;
            for (unsigned char c : s) {
                if (c == '\\' || c == '"') { out.push_back('\\'); out.push_back(static_cast<char>(c)); }
                else if (c >= 0x20) out.push_back(static_cast<char>(c));
            }
            return out;
        };
        std::string url = text(entry->get_url(entry)), title = text(entry->get_title(entry));
        release(entry);
        if (!p->historyJson.empty()) p->historyJson.push_back(',');
        p->historyJson += "{\"url\":\"" + esc(url) + "\",\"title\":\"" + esc(title) + "\"}";
        if (current) p->historyIndex = index;
        return index + 1 < total ? 1 : 0;
    };
    host->get_navigation_entries(host, visitor, 0);
    release(host);
    copy = "{\"index\":" + std::to_string(page->historyIndex) + ",\"entries\":[" + page->historyJson + "]}";
    return copy.c_str();
}
const char* myphp_cef_cookies_json(uint64_t id) {
    auto page = findPage(id);
    if (!page) return "[]";
    std::lock_guard lock(page->cookieMutex);
    static thread_local std::string copy;
    copy = page->cookieJson;
    return copy.c_str();
}
int myphp_cef_set_zap_mode(uint64_t id, int enabled) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    const char* script = enabled
        ? "(function(){if(window.__agcZapOn)return;window.__agcZapOn=true;var ov=document.createElement('div');ov.id='agc-zap-ov';"
          "ov.style.cssText='position:fixed;pointer-events:none;z-index:2147483647;border:2px solid #ff5f56;background:rgba(255,95,86,0.14);border-radius:4px;';"
          "document.documentElement.appendChild(ov);var cur=null;"
          "var selFor=function(el){if(el.id)return '#'+CSS.escape(el.id);var t=el.tagName.toLowerCase();var cls=Array.from(el.classList||[]).slice(0,2).map(c=>'.'+CSS.escape(c)).join('');return t+cls;};"
          "var mv=function(e){var el=document.elementFromPoint(e.clientX,e.clientY);if(!el||el===ov)return;cur=el;var r=el.getBoundingClientRect();ov.style.left=r.left+'px';ov.style.top=r.top+'px';ov.style.width=r.width+'px';ov.style.height=r.height+'px';};"
          "var ck=function(e){e.preventDefault();e.stopPropagation();if(cur){var s=selFor(cur);cur.style.setProperty('display','none','important');if(navigator.clipboard)navigator.clipboard.writeText(s).catch(()=>{});}stop();};"
          "var kd=function(e){if(e.key==='Escape')stop();};"
          "var stop=function(){window.__agcZapOn=false;ov.remove();window.removeEventListener('mousemove',mv,true);window.removeEventListener('click',ck,true);window.removeEventListener('keydown',kd,true);};"
          "window.__agcZapStop=stop;window.addEventListener('mousemove',mv,true);window.addEventListener('click',ck,true);window.addEventListener('keydown',kd,true);})();"
        : "(function(){if(window.__agcZapStop)window.__agcZapStop();})();";
    NativeCall call;
    auto* frame = page->browser->get_main_frame(page->browser);
    if (!frame) return 0;
    String code(script), origin("about:blank");
    frame->execute_java_script(frame, &code.value, &origin.value, 0);
    release(frame);
    return 1;
}
int myphp_cef_set_default_browser(void) {
    @autoreleasepool {
        NSString* bid = NSBundle.mainBundle.bundleIdentifier;
        if (!bid || bid.length == 0) return 0;
        CFStringRef cfBid = (__bridge CFStringRef)bid;
        OSStatus r1 = LSSetDefaultHandlerForURLScheme(CFSTR("http"), cfBid);
        OSStatus r2 = LSSetDefaultHandlerForURLScheme(CFSTR("https"), cfBid);
        return (r1 == noErr && r2 == noErr) ? 1 : 0;
    }
}
// --- M6.5: Native FFI Noise Tile Generator & ABP/uBO Filter List Engine ---
int myphp_cef_generate_noise_tile(int kind, int n, uint8_t* outRgba) {
    if (!outRgba || n <= 0 || n > 512) return 0;
    std::mt19937 rng(static_cast<uint32_t>(73419 + n));
    std::vector<uint8_t> samples(static_cast<size_t>(n) * static_cast<size_t>(n));
    for (auto& b : samples) b = static_cast<uint8_t>(rng() & 0xffu);
    uint8_t* dst = outRgba;
    for (int y = 0; y < n; ++y) {
        for (int x = 0; x < n; ++x) {
            double v = static_cast<double>(samples[y * n + x]) / 255.0 - 0.5;
            if (kind == 1) { // sand
                int sum = 0;
                for (int dy = -1; dy <= 1; ++dy) {
                    int row = ((y + dy + n) % n) * n;
                    for (int dx = -1; dx <= 1; ++dx) sum += samples[row + (x + dx + n) % n];
                }
                v = (static_cast<double>(sum) / (9.0 * 255.0) - 0.5) * 3.0;
            } else if (kind == 2) { // denim
                int sum = 0;
                for (int d = -4; d <= 4; ++d) sum += samples[((y + d + n) % n) * n + (x + d + n) % n];
                v = (static_cast<double>(sum) / (9.0 * 255.0) - 0.5) * 3.5;
            } else if (kind == 3) { // tweed
                int warp = (x / 4) & 1, weft = (y / 4) & 1;
                v = (warp + weft - 1) * 0.22 + v * 0.7;
            } else { // grain
                v *= 1.35;
            }
            double mag = std::abs(v) * 2.0;
            if (mag > 1.0) mag = 1.0;
            uint8_t a = static_cast<uint8_t>(std::lround(255.0 * mag));
            uint8_t p = v > 0.0 ? a : 0;
            *dst++ = p; *dst++ = p; *dst++ = p; *dst++ = a;
        }
    }
    return 1;
}
} // extern "C": the filter engine's own state and helpers are C++, with no C names
namespace {
std::mutex filterEngineMutex;
std::unordered_set<std::string> flNetBlocked;
std::unordered_set<std::string> flNetExcept;
std::vector<std::string> flGenericCosmetic;
std::unordered_map<std::string, std::vector<std::string>> flDomainCosmetic;
std::unordered_map<std::string, std::unordered_set<std::string>> flCosmeticExcept;
int flRuleCount = 0;
std::string normDom(std::string_view sv) {
    while (!sv.empty() && (sv.front() == ' ' || sv.front() == '\t' || sv.front() == '*' || sv.front() == '.')) sv.remove_prefix(1);
    while (!sv.empty() && (sv.back() == ' ' || sv.back() == '\t' || sv.back() == '\r')) sv.remove_suffix(1);
    if (sv.size() > 4 && (sv[0]=='w'||sv[0]=='W') && (sv[1]=='w'||sv[1]=='W') && (sv[2]=='w'||sv[2]=='W') && sv[3]=='.') sv.remove_prefix(4);
    if (sv.empty() || sv.size() > 253 || sv.find('.') == std::string_view::npos) return {};
    std::string out; out.reserve(sv.size());
    for (char c : sv) {
        if (c >= 'A' && c <= 'Z') out.push_back(static_cast<char>(c - 'A' + 'a'));
        else if ((c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') || c == '.' || c == '-') out.push_back(c);
        else return {};
    }
    return out;
}
bool safeCssSel(std::string_view sv) {
    if (sv.empty() || sv.size() > 256) return false;
    return sv.find('{') == std::string_view::npos && sv.find('}') == std::string_view::npos && sv.find("</style") == std::string_view::npos;
}
void clearFilterRules() {
    flNetBlocked.clear(); flNetExcept.clear();
    flGenericCosmetic.clear(); flDomainCosmetic.clear(); flCosmeticExcept.clear();
    flRuleCount = 0;
}
void publishFilterRules() {
    // Prepare the IO-thread snapshot before locking out requests.
    auto blocked = flNetBlocked;
    auto exceptions = flNetExcept;
    std::lock_guard lock(blockerMutex);
    subscribedBlockedDomains.swap(blocked);
    subscribedExceptions.swap(exceptions);
}
void parseFilterRules(std::string_view all) {
    size_t pos = 0;
    while (pos < all.size()) {
        size_t nl = all.find('\n', pos);
        std::string_view line = nl == std::string_view::npos ? all.substr(pos) : all.substr(pos, nl - pos);
        pos = nl == std::string_view::npos ? all.size() : nl + 1;
        while (!line.empty() && (line.front() == ' ' || line.front() == '\t')) line.remove_prefix(1);
        while (!line.empty() && (line.back() == ' ' || line.back() == '\t' || line.back() == '\r')) line.remove_suffix(1);
        if (line.empty() || line[0] == '!' || line[0] == '[') continue;
        if (line[0] == '#' && line.rfind("##", 0) != 0 && line.rfind("#@#", 0) != 0) continue;
        if (auto p = line.find("#@#"); p != std::string_view::npos) {
            std::string_view sel = line.substr(p + 3);
            while (!sel.empty() && sel.front() == ' ') sel.remove_prefix(1);
            if (!safeCssSel(sel)) continue;
            std::string_view doms = line.substr(0, p);
            if (doms.empty()) { flCosmeticExcept["*"].emplace(sel); ++flRuleCount; }
            else {
                size_t dp = 0;
                while (dp <= doms.size()) {
                    size_t cm = doms.find(',', dp);
                    auto d = normDom(cm == std::string_view::npos ? doms.substr(dp) : doms.substr(dp, cm - dp));
                    if (!d.empty()) { flCosmeticExcept[d].emplace(sel); ++flRuleCount; }
                    if (cm == std::string_view::npos) break;
                    dp = cm + 1;
                }
            }
            continue;
        }
        if (auto p = line.find("##"); p != std::string_view::npos) {
            if (line.find("+js(") != std::string_view::npos || line.find(":has-text(") != std::string_view::npos) continue;
            std::string_view sel = line.substr(p + 2);
            while (!sel.empty() && sel.front() == ' ') sel.remove_prefix(1);
            if (!safeCssSel(sel)) continue;
            std::string_view doms = line.substr(0, p);
            if (doms.empty()) {
                if (flGenericCosmetic.size() < 4000) { flGenericCosmetic.emplace_back(sel); ++flRuleCount; }
                continue;
            }
            bool hasPos = false, hasNeg = false;
            size_t dp = 0;
            while (dp <= doms.size()) {
                size_t cm = doms.find(',', dp);
                std::string_view tok = cm == std::string_view::npos ? doms.substr(dp) : doms.substr(dp, cm - dp);
                if (!tok.empty() && tok[0] == '~') {
                    auto d = normDom(tok.substr(1));
                    if (!d.empty()) { flCosmeticExcept[d].emplace(sel); hasNeg = true; }
                } else {
                    auto d = normDom(tok);
                    if (!d.empty()) { flDomainCosmetic[d].emplace_back(sel); ++flRuleCount; hasPos = true; }
                }
                if (cm == std::string_view::npos) break;
                dp = cm + 1;
            }
            if (!hasPos && hasNeg && flGenericCosmetic.size() < 4000) { flGenericCosmetic.emplace_back(sel); ++flRuleCount; }
            continue;
        }
        // Domain suffix sets cannot represent type/party/path/initiator
        // qualifiers. Skip them instead of making the rule apply everywhere.
        const bool exception = line.rfind("@@||", 0) == 0;
        if (exception || line.rfind("||", 0) == 0) {
            const size_t start = exception ? 4 : 2;
            if (line.size() > start + 1 && line.back() == '^') {
                auto d = normDom(line.substr(start, line.size() - start - 1));
                if (!d.empty()) {
                    (exception ? flNetExcept : flNetBlocked).insert(std::move(d));
                    ++flRuleCount;
                }
            }
            continue;
        }
        if (line.rfind("0.0.0.0 ", 0) == 0 || line.rfind("127.0.0.1 ", 0) == 0) {
            auto sp = line.find(' ');
            auto d = normDom(line.substr(sp + 1));
            if (!d.empty() && d != "localhost") { flNetBlocked.insert(std::move(d)); ++flRuleCount; }
        }
    }
}
} // namespace
extern "C" {
void myphp_cef_filter_reset(void) {
    std::lock_guard lock(filterEngineMutex);
    clearFilterRules();
    publishFilterRules();
}
int myphp_cef_filter_parse(const char* text, size_t len) {
    std::lock_guard lock(filterEngineMutex);
    if (text && len) {
        parseFilterRules(std::string_view(text, len));
        publishFilterRules();
    }
    return flRuleCount;
}
int myphp_cef_filter_replace(const char* text, size_t len) {
    std::lock_guard lock(filterEngineMutex);
    clearFilterRules();
    if (text && len) parseFilterRules(std::string_view(text, len));
    publishFilterRules();
    return flRuleCount;
}
int myphp_cef_filter_rule_count(void) {
    std::lock_guard lock(filterEngineMutex);
    return flRuleCount;
}
const char* myphp_cef_filter_cosmetic_css(const char* host) {
    static thread_local std::string cssOut;
    cssOut.clear();
    if (!host || !*host) return "";
    std::string h = normDom(host);
    if (h.empty()) return "";
    std::lock_guard lock(filterEngineMutex);
    std::unordered_set<std::string> exempt;
    if (auto it = flCosmeticExcept.find("*"); it != flCosmeticExcept.end()) exempt = it->second;
    std::unordered_set<std::string> seen;
    std::vector<std::string> active;
    auto walkHost = [&](auto&& fn) {
        size_t pos = 0;
        while (true) {
            std::string cand = h.substr(pos);
            if (cand.find('.') == std::string::npos) break;
            fn(cand);
            size_t dot = h.find('.', pos);
            if (dot == std::string::npos) break;
            pos = dot + 1;
        }
    };
    walkHost([&](const std::string& cand) {
        if (auto it = flCosmeticExcept.find(cand); it != flCosmeticExcept.end()) {
            exempt.insert(it->second.begin(), it->second.end());
        }
    });
    walkHost([&](const std::string& cand) {
        if (auto it = flDomainCosmetic.find(cand); it != flDomainCosmetic.end()) {
            for (const auto& s : it->second) {
                if (!exempt.count(s) && seen.insert(s).second && active.size() < 800) active.push_back(s);
            }
        }
    });
    for (const auto& s : flGenericCosmetic) {
        if (!exempt.count(s) && seen.insert(s).second && active.size() < 800) active.push_back(s);
    }
    if (active.empty()) return "";
    for (size_t i = 0; i < active.size(); ++i) {
        if (i > 0) cssOut += ",\n";
        cssOut += active[i];
    }
    cssOut += " {\n  display: none !important;\n}";
    return cssOut.c_str();
}
int myphp_cef_media_control(uint64_t id, int action) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return 0;
    const char* script = action == 0
        ? "(function(){var m=Array.from(document.querySelectorAll('video,audio')).find(e=>!e.paused)||document.querySelector('video,audio');"
          "if(m){if(m.paused)m.play().catch(()=>{});else m.pause();}})();"
        : (action > 0
            ? "(function(){var b=document.querySelector('.ytp-next-button,[data-testid=\"control-button-skip-forward\"],[aria-label*=\"Next\" i]');if(b)b.click();})();"
            : "(function(){var b=document.querySelector('.ytp-prev-button,[data-testid=\"control-button-skip-back\"],[aria-label*=\"Previous\" i]');if(b)b.click();})();");
    NativeCall call;
    auto* frame = page->browser->get_main_frame(page->browser);
    if (!frame) return 0;
    String code(script), origin("about:blank");
    frame->execute_java_script(frame, &code.value, &origin.value, 0);
    release(frame);
    return 1;
}
// Picture in picture (Page::togglePictureInPicture): Page's script, run through DevTools with a user gesture, which
// requestPictureInPicture needs and a script of the app's would not have; its promise awaited, a refusal logged.
int myphp_cef_picture_in_picture(uint64_t id, const char* script) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing || page->closed || !script) return 0;
    NativeCall call;
    auto* host = page->browser->get_host(page->browser);
    if (!host) return 0;
    if (!attachDevTools(page, host)) { release(host); return 0; }
    auto* params = cef_dictionary_value_create();
    String expressionKey("expression"), expression(script), gestureKey("userGesture"), awaitKey("awaitPromise"), method("Runtime.evaluate");
    if (!params || !params->set_string(params, &expressionKey.value, &expression.value) || !params->set_bool(params, &gestureKey.value, 1)
        || !params->set_bool(params, &awaitKey.value, 1)) { release(params); release(host); return 0; }
    page->pipMessage = host->execute_dev_tools_method(host, 0, &method.value, params); // transfers params
    release(host);
    return page->pipMessage != 0;
}
int myphp_cef_is_quit_key_held(void) {
    // kVK_ANSI_Q = 12; check physical Q key + Command modifier without needing Accessibility permission.
    bool qDown = CGEventSourceKeyState(kCGEventSourceStateCombinedSessionState, 12);
    bool cmdDown = (NSEvent.modifierFlags & NSEventModifierFlagCommand) != 0;
    return (qDown && cmdDown) ? 1 : 0;
}
int myphp_cef_show_quit_hud(const char* text, double durationSec) {
    if (!text || !*text) return 0;
    std::string msg(text);
    double dur = durationSec > 0.2 ? durationSec : 1.5;
    static NSWindow* quitHudWin = nil;
    static uint64_t quitHudGen = 0;
    uint64_t gen = ++quitHudGen;
    dispatch_async(dispatch_get_main_queue(), ^{
        @autoreleasepool {
            if (quitHudWin) { [quitHudWin orderOut:nil]; quitHudWin = nil; }
            NSString* str = [NSString stringWithUTF8String:msg.c_str()];
            if (!str) return;
            NSTextField* label = [NSTextField labelWithString:str];
            label.font = [NSFont boldSystemFontOfSize:28.0];
            label.textColor = [NSColor whiteColor];
            label.alignment = NSTextAlignmentCenter;
            NSShadow* sh = [[NSShadow alloc] init];
            sh.shadowColor = [NSColor colorWithWhite:0.0 alpha:0.45];
            sh.shadowOffset = NSMakeSize(0, -1);
            sh.shadowBlurRadius = 3.0;
            label.shadow = sh;
            [label sizeToFit];
            CGFloat padX = 52.0, padY = 24.0;
            CGFloat w = ceil(label.frame.size.width + padX * 2.0);
            CGFloat h = ceil(label.frame.size.height + padY * 2.0);
            NSScreen* screen = NSScreen.mainScreen ?: NSScreen.screens.firstObject;
            NSRect sf = screen ? screen.frame : NSMakeRect(0, 0, 1440, 900);
            NSRect frame = NSMakeRect(round(NSMidX(sf) - w / 2.0), round(NSMidY(sf) - h / 2.0), w, h);
            NSWindow* win = [[NSWindow alloc] initWithContentRect:frame styleMask:NSWindowStyleMaskBorderless backing:NSBackingStoreBuffered defer:NO];
            win.opaque = NO;
            win.backgroundColor = [NSColor clearColor];
            win.hasShadow = NO;
            win.ignoresMouseEvents = YES;
            win.level = NSStatusWindowLevel;
            win.collectionBehavior = NSWindowCollectionBehaviorCanJoinAllSpaces | NSWindowCollectionBehaviorTransient;
            NSView* pill = [[NSView alloc] initWithFrame:NSMakeRect(0, 0, w, h)];
            pill.wantsLayer = YES;
            pill.layer.backgroundColor = [NSColor colorWithWhite:0.08 alpha:0.52].CGColor;
            pill.layer.cornerRadius = 22.0;
            pill.layer.masksToBounds = YES;
            label.frame = NSMakeRect(padX, padY, ceil(label.frame.size.width), ceil(label.frame.size.height));
            [pill addSubview:label];
            win.contentView = pill;
            win.alphaValue = 0.0;
            [win orderFrontRegardless];
            quitHudWin = win;
            [NSAnimationContext runAnimationGroup:^(NSAnimationContext* ctx) {
                ctx.duration = 0.12;
                win.animator.alphaValue = 1.0;
            } completionHandler:nil];
            dispatch_after(dispatch_time(DISPATCH_TIME_NOW, (int64_t)(dur * NSEC_PER_SEC)), dispatch_get_main_queue(), ^{
                if (quitHudGen != gen || quitHudWin != win) return;
                [NSAnimationContext runAnimationGroup:^(NSAnimationContext* ctx) {
                    ctx.duration = 0.35;
                    win.animator.alphaValue = 0.0;
                } completionHandler:^{
                    if (quitHudWin == win) { [win orderOut:nil]; quitHudWin = nil; }
                }];
            });
        }
    });
    return 1;
}
int myphp_cef_download_decide(uint64_t pageId, uint32_t id, const char* path) {
    auto page = findPage(pageId);
    if (!page || page->closing || page->closed) return 0;
    auto it = page->downloads.find(id);
    if (it == page->downloads.end() || !it->second.destination) return 0;
    auto& d = it->second;
    auto* callback = d.destination; d.destination = nullptr;
    NativeCall call;
    if (!path || path[0] != '/' || !page->downloadRequests.load()) {
        page->postDownload({DownloadUpdate, Canceled, 0, d.url, {}, id, d.received, d.total});
        auto ended = std::move(d); page->downloads.erase(it);
        releaseDownload(ended); release(callback);
        return 1;
    }
    d.path = path; d.accepted = true;
    page->postDownload({DownloadUpdate, Downloading, 0, d.url, d.path, id, d.received, d.total});
    String destination(path);
    callback->cont(callback, &destination.value, 0); release(callback);
    return 1;
}
int myphp_cef_download_control(uint64_t pageId, uint32_t id, int action) {
    auto page = findPage(pageId);
    if (!page || page->closing || page->closed) return 0;
    auto it = page->downloads.find(id);
    if (it == page->downloads.end()) return 0;
    if (action == 0 && it->second.destination) return myphp_cef_download_decide(pageId, id, nullptr);
    if (action < 0 || action > 2 || !it->second.accepted) return 0;
    auto* callback = it->second.control;
    if (!callback) { it->second.deferredAction = action; return 1; }
    NativeCall call;
    performDownloadControl(callback, action);
    return 1;
}
void myphp_cef_close(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->browser || page->closing) return;
    NativeCall call;
    page->closing = true;
    cancelDownloads(page);
    cancelPermission(page);
    cancelFileSelection(page);
    cancelPasswordPrompt(page);
    changeAuthNavigation(page, {}, true);
    auto* host = page->browser->get_host(page->browser);
    host->close_browser(host, 1);
    release(host);
}
int myphp_cef_closed(uint64_t id) { auto p = findPage(id); return p && p->closed; }
int myphp_cef_release_page(uint64_t id) {
    auto page = findPage(id);
    if (!page || !page->closed || page->browser) return 0;
    pages.erase(id);
    return 1;
}
int myphp_cef_passwords_supported() {
    return ([NSThread isMainThread] && bridgePasswordsReady) ? 1 : 0;
}
int myphp_cef_password_requests(uint64_t id, int enabled) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed) return 0;
    page->passwordRequests = enabled != 0;
    if (!page->passwordRequests) cancelPasswordPrompt(page);
    return 1;
}
int myphp_cef_manage_password_requests(uint64_t id, int enabled) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed) return 0;
    page->managePasswordRequests = enabled != 0;
    return 1;
}
int myphp_cef_decide_password(uint64_t id, uint64_t request, int action, const char* username, const char* password) {
    auto page = findPage(id);
    if (!page || page->closing || page->closed || !request || page->passwordPromptRequest != request) return 0;
    page->passwordPromptRequest = 0;
    if (!bridgePasswordDecide) return 0;
    NativeCall call;
    return bridgePasswordDecide(request, action, username, password) ? 1 : 0;
}
int myphp_cef_passwords_get_prefs(const char* profileId, int* offerToSave, int* autoSignIn) {
    if (![NSThread isMainThread] || !offerToSave || !autoSignIn) return 0;
    NativeCall call;
    auto* ctx = resolvePersistentContext(profileId);
    if (!ctx) return 0;
    *offerToSave = 1;
    *autoSignIn = 1;
    String kOffer("credentials_enable_service"), kAuto("credentials_enable_autosignin");
    if (auto* v = ctx->base.get_preference(&ctx->base, &kOffer.value)) {
        *offerToSave = v->get_bool(v) ? 1 : 0;
        release(v);
    }
    if (auto* v = ctx->base.get_preference(&ctx->base, &kAuto.value)) {
        *autoSignIn = v->get_bool(v) ? 1 : 0;
        release(v);
    }
    releaseContext(ctx);
    return 1;
}
int myphp_cef_passwords_set_prefs(const char* profileId, int offerToSave, int autoSignIn) {
    if (![NSThread isMainThread]) return 0;
    NativeCall call;
    auto* ctx = resolvePersistentContext(profileId);
    if (!ctx) return 0;
    auto setBool = [&](const char* name, bool on) -> bool {
        String key(name);
        cef_value_t* val = cef_value_create();
        if (!val) return false;
        val->set_bool(val, on ? 1 : 0);
        cef_string_t err{};
        const int ok = ctx->base.set_preference(&ctx->base, &key.value, val, &err);
        cef_string_utf16_clear(&err);
        return ok != 0;
    };
    const bool ok1 = setBool("credentials_enable_service", offerToSave != 0);
    const bool ok2 = setBool("credentials_enable_autosignin", autoSignIn != 0);
    releaseContext(ctx);
    return (ok1 && ok2) ? 1 : 0;
}
int myphp_cef_webstore_supported() {
    return [NSThread isMainThread] && bridgeWebStore && bridgeStoreItems && bridgeStoreManage ? 1 : 0;
}
int myphp_cef_webstore_items(const char* profileId, char* output, size_t capacity) {
    if (!myphp_cef_webstore_supported()) return 0;
    std::string path;
    if (!resolvePersistentCachePath(profileId, path)) return 0;
    NativeCall call;
    return bridgeStoreItems(path.c_str(), output, capacity);
}
int myphp_cef_webstore_manage(const char* profileId, const char* id, int action) {
    if (!myphp_cef_webstore_supported()) return 0;
    std::string path;
    if (!resolvePersistentCachePath(profileId, path)) return 0;
    NativeCall call;
    return bridgeStoreManage(path.c_str(), id, action);
}
int myphp_cef_webstore_install(uint64_t pageId, const char* extensionId) {
    if (!myphp_cef_webstore_supported() || !extensionId) return 0;
    auto page = findPage(pageId);
    if (!page || !page->browser || page->closing || page->privateContext || page->webStoreInstallPending) return 0;
    NativeCall call;
    page->webStoreInstallPending = true;
    if (!bridgeWebStore(page->browser->get_identifier(page->browser), extensionId, [](int id, int result) {
        auto finished = findPageByBrowserId(id);
        if (!finished || !finished->webStoreInstallPending) return;
        finished->webStoreInstallPending = false;
        if (!finished->closing) finished->post({WebStoreInstallFinished, result, 0, {}, {}});
    })) {
        page->webStoreInstallPending = false;
        return 0;
    }
    return 1;
}
int myphp_cef_load_bundled_blocker(const char* profileId) {
    if (![NSThread isMainThread] || !bridgeBundledBlocker) return 0;
    std::string cachePath;
    if (!resolvePersistentCachePath(profileId, cachePath)) return 0;
    NativeCall call;
    return bridgeBlockerPolicy && bridgeBundledBlocker(cachePath.c_str());
}
int myphp_cef_blocker_policy(const char* profileId, const char* token, const char* policy) {
    if (![NSThread isMainThread] || !bridgeBlockerPolicy) return -1;
    std::string cachePath;
    if (!resolvePersistentCachePath(profileId, cachePath)) return -1;
    NativeCall call;
    return bridgeBlockerPolicy(cachePath.c_str(), token, policy);
}
int myphp_cef_passwords_list(const char* profileId, uint64_t request) {
    if (![NSThread isMainThread] || !bridgePasswordsReady || !request) return 0;
    std::string cachePath;
    if (!resolvePersistentCachePath(profileId, cachePath)) return 0;
    NativeCall call;
    return bridgePasswordList(cachePath.c_str(), request, &onBridgePasswordListDone) ? 1 : 0;
}
int myphp_cef_passwords_add(const char* profileId, const char* url, const char* signonRealm, const char* username, const char* password, const char* note, uint64_t request) {
    if (![NSThread isMainThread] || !bridgePasswordsReady || !request || !url || !password) return 0;
    std::string cachePath;
    if (!resolvePersistentCachePath(profileId, cachePath)) return 0;
    NativeCall call;
    return bridgePasswordAdd(cachePath.c_str(), url, signonRealm ?: "", username ?: "", password, note ?: "", request, &onBridgePasswordMutateDone) ? 1 : 0;
}
int myphp_cef_passwords_update(const char* profileId, const char* oldRealm, const char* oldUrl, const char* oldUser, const char* oldUserEl, const char* oldPassEl, const char* newUser, const char* newPass, const char* newNote, uint64_t request) {
    if (![NSThread isMainThread] || !bridgePasswordsReady || !request || !oldRealm || !oldUrl || !newPass) return 0;
    std::string cachePath;
    if (!resolvePersistentCachePath(profileId, cachePath)) return 0;
    NativeCall call;
    return bridgePasswordUpdate(cachePath.c_str(), oldRealm, oldUrl, oldUser ?: "", oldUserEl ?: "", oldPassEl ?: "", newUser ?: "", newPass, newNote ?: "", request, &onBridgePasswordMutateDone) ? 1 : 0;
}
int myphp_cef_passwords_remove(const char* profileId, const char* realm, const char* url, const char* user, const char* userEl, const char* passEl, int blocked, uint64_t request) {
    if (![NSThread isMainThread] || !bridgePasswordsReady || !request || !realm || !url) return 0;
    std::string cachePath;
    if (!resolvePersistentCachePath(profileId, cachePath)) return 0;
    NativeCall call;
    return bridgePasswordRemove(cachePath.c_str(), realm, url, user ?: "", userEl ?: "", passEl ?: "", blocked ? 1 : 0, request, &onBridgePasswordMutateDone) ? 1 : 0;
}
int myphp_cef_authenticate_user(const char* reason, uint64_t request) {
    if (![NSThread isMainThread] || !request) return 0;
    @autoreleasepool {
        LAContext* ctx = [[LAContext alloc] init];
        NSString* text = (reason && *reason) ? [NSString stringWithUTF8String:reason] : @"View or copy saved passwords";
        if (!text) text = @"View or copy saved passwords";
        NSError* error = nil;
        if (![ctx canEvaluatePolicy:LAPolicyDeviceOwnerAuthentication error:&error]) {
            dispatch_async(dispatch_get_main_queue(), ^{
                postRuntimeResult({request, 3, 0, {}});
            });
            return 1;
        }
        [ctx evaluatePolicy:LAPolicyDeviceOwnerAuthentication localizedReason:text reply:^(BOOL success, NSError*) {
            dispatch_async(dispatch_get_main_queue(), ^{
                postRuntimeResult({request, 3, success ? 1 : 0, {}});
            });
        }];
    }
    return 1;
}
typedef struct { uint64_t request; int kind, ok; const char* payload; } myphp_cef_runtime_result_t;
int myphp_cef_take_runtime_result(myphp_cef_runtime_result_t* out) {
    if (![NSThread isMainThread] || !out) return -1;
    if (runtimeResults.empty()) return 0;
    runtimeDelivered = std::move(runtimeResults.front());
    runtimeResults.pop_front();
    *out = {runtimeDelivered.request, runtimeDelivered.kind, runtimeDelivered.ok, runtimeDelivered.payload.c_str()};
    return 1;
}
int myphp_cef_page_count() { return [NSThread isMainThread] ? static_cast<int>(pages.size()) : -1; }
// Strings remain valid until the next take on this page or page release.
typedef struct { int kind, code, flags; const char* url; const char* text; uint64_t request; int64_t received, total; const void* bytes; uint64_t bytes_size; } myphp_cef_event_t;
int myphp_cef_take_event(uint64_t id, myphp_cef_event_t* out) {
    auto page = findPage(id);
    if (!page || !out) return -1;
    if (page->overflow) return -2;
    if (page->events.empty()) return 0;
    page->delivered = std::move(page->events.front());
    page->events.pop_front();
    const Event& event = page->delivered;
    *out = {event.kind, event.code, event.flags, event.url.c_str(), event.text.c_str(), event.request, event.received, event.total, event.bytes.data(), event.bytes.size()};
    return 1;
}
// Diagnostic only: count our allocated client/handler objects, not CEF's
// internal references, which may remain alive until its own shutdown.
int myphp_cef_live_page_handlers() {
    return Ref<cef_dev_tools_message_observer_t>::live + Ref<cef_client_t>::live + Ref<cef_display_handler_t>::live + Ref<cef_load_handler_t>::live + Ref<cef_find_handler_t>::live + Ref<cef_context_menu_handler_t>::live + Ref<cef_download_handler_t>::live + Ref<cef_download_image_callback_t>::live + Ref<cef_life_span_handler_t>::live + Ref<cef_request_handler_t>::live + Ref<cef_permission_handler_t>::live + Ref<cef_dialog_handler_t>::live;
}
int myphp_cef_live_runtime_handlers() {
    return Ref<cef_app_t>::live + Ref<cef_browser_process_handler_t>::live + Ref<cef_request_context_handler_t>::live;
}
int myphp_cef_shutdown() {
    if (!initialized || !pages.empty() || ![NSThread isMainThread]) return 0;
    stopPump();
    if (mouseDownWatcher) { [NSEvent removeMonitor:mouseDownWatcher]; mouseDownWatcher = nil; }
    plainLeftDown.reset(); plainLeftClick.reset();
    if (bridgePasswordSetCallbacks) bridgePasswordSetCallbacks(nullptr, nullptr);
    bridgePasswordsReady = false;
    bridgeWebStore = nullptr;
    bridgeStoreItems = nullptr;
    bridgeStoreManage = nullptr;
    bridgeBundledBlocker = nullptr;
    bridgeBlockerPolicy = nullptr;
    runtimeResults.clear();
    runtimeDelivered = {};
    for (const auto& entry : profileContexts) releaseContext(entry.second.context);
    profileContexts.clear();
    profileRoot.clear();
    eventWakeup = nullptr;
    eventsPending = false;
    cef_shutdown();
    if (cefLibraryHandle) { dlclose(cefLibraryHandle); cefLibraryHandle = nullptr; }
    initialized = false;
    ready = false;
    return 1;
}
}
