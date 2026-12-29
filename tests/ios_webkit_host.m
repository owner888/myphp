// Simulator-only CLI fixture. Use the launcher's Embed initialization, FFI
// exports and main loop, without UIApplication, a Metal window or an app bundle.
#define main application_main
#include "../src/Platform/iOS/launcher/main.m"
#undef main

// Count the refresh requests sent to a responder, without opening a system keyboard.
@interface FixtureResponder : MyphpMetalView
@property (nonatomic) int refreshes;
@end
@implementation FixtureResponder
- (BOOL)isFirstResponder { return YES; }
- (void)reloadInputViews { ++_refreshes; }
@end

static BOOL fixture_keyboard_refresh(void) {
    MyphpSceneHost *previous = selected_host;
    MyphpSceneHost *host = selected_host = [MyphpSceneHost new];
    FixtureResponder *view = [[FixtureResponder alloc] initWithFrame:CGRectZero device:MTLCreateSystemDefaultDevice()];
    view.paused = YES;
    view.host = host;
    host->view = view;
    BOOL passed = YES;
    for (int on = 1; on >= 0; --on) {
        host->wants_keyboard = 1;
        view.refreshes = 0;
        myphp_ios_set_text_traits(on ? UIKeyboardTypeURL : UIKeyboardTypeDefault, 0, 0, 0, NULL, 0);
        myphp_ios_set_text_document(on, on ? "abc" : "", 0, 0, 0);
        if (!on) myphp_ios_hide_keyboard();
        __block BOOL done = NO;
        dispatch_async(dispatch_get_main_queue(), ^{ done = YES; });
        double deadline = CFAbsoluteTimeGetCurrent() + 2;
        while (!done && CFAbsoluteTimeGetCurrent() < deadline) CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true);
        passed &= done && host->doc_on == on && view.doc.length == (on ? 3 : 0)
            && host->keyboard_type == (on ? UIKeyboardTypeURL : UIKeyboardTypeDefault)
            && (on ? view.refreshes > 0 : view.refreshes == 0);
        NSLog(@"Keyboard fixture: requested=%d refreshes=%d", on, view.refreshes);
    }
    host->view = nil;
    selected_host = previous;
    return passed;
}

// Simulate delegate delivery only, never force system-wide memory pressure.
void fixture_memory_warning(void) {
    MyphpAppDelegate *delegate = [MyphpAppDelegate new];
    UIApplication *unused = nil;
    [delegate applicationDidReceiveMemoryWarning:unused];
}

// Report the actual OS and compiled launcher capability independently.
int fixture_ios_major(void) {
    return (int)NSProcessInfo.processInfo.operatingSystemVersion.majorVersion;
}
int fixture_isolated_urls(void) {
    return web_isolated_urls_available();
}

// Audit ownership independently of the content controllers and on-disk cache.
int fixture_rule_handles(void) {
    return (int)g_rule_lists.count;
}

// A failed replacement must not evict the last successful revision.
static int fixture_cache_status;
void fixture_check_cache(const char *identifier) {
    NSString *expected = @(identifier);
    fixture_cache_status = 0;
    [g_rule_store getAvailableContentRuleListIdentifiers:^(NSArray<NSString *> *names) {
        fixture_cache_status = [names isEqual:@[expected]] ? 1 : -1;
        phone_wake();
    }];
}
int fixture_cache_result(void) {
    return fixture_cache_status;
}

// Call UIKit's delegate filter, not a physical touch. It must never claim
// the gesture. Only the production queue may deliver the resulting event.
int fixture_page_press(int page_id) {
    MyphpWebNavigation *nav = g_navigation[@(page_id)];
    WKWebView *view = g_webviews[@(page_id)];
    UITapGestureRecognizer *observer = nav.pressObserver;
    if (!nav.isolated || !view || observer.view != view || observer.delegate != nav
        || observer.delaysTouchesBegan || observer.delaysTouchesEnded || observer.cancelsTouchesInView) return 0;
    UITouch *unused = nil;
    return ![nav gestureRecognizer:observer shouldReceiveTouch:unused];
}

// Re-scan a synthetic link inserted by the test host after document finish.
int fixture_read_icon(int page_id) {
    MyphpWebNavigation *nav = g_navigation[@(page_id)];
    if (!nav.isolated || !nav.faviconRequests || nav.terminated) return 0;
    [nav readFavicon:g_webviews[@(page_id)]];
    return 1;
}

// Exercise the real delegate and event queue without killing any process.
// The still-running document can deliver a late JavaScript completion.
int fixture_process_loss(int page_id) {
    MyphpWebNavigation *nav = g_navigation[@(page_id)];
    WKWebView *view = g_webviews[@(page_id)];
    if (!nav.isolated || view.navigationDelegate != nav || nav.terminated) return 0;
    [nav webViewWebContentProcessDidTerminate:view];
    [view evaluateJavaScript:@"window.finishOldCall?.('late')" completionHandler:nil];
    return nav.terminated && !nav.find && !nav.pending && !nav.provisional;
}

// Queue behind creation and loadHTML, before the first policy or commit.
// Stop the still-live test renderer after delivering the loss notification.
void fixture_before_commit(int page_id) {
    dispatch_async(dispatch_get_main_queue(), ^{
        MyphpWebNavigation *nav = g_navigation[@(page_id)];
        WKWebView *view = g_webviews[@(page_id)];
        WKNavigation *started = nav.starting;
        if (!nav.isolated || !started || nav.committed) {
            NSLog(@"FAIL: expected a pending initial HTML navigation");
            exit(1);
        }
        [nav webViewWebContentProcessDidTerminate:view];
        [view stopLoading];
        [nav webView:view didCommitNavigation:started];
        [nav webView:view didFinishNavigation:started];
        if (nav.committed || nav.starting || nav.requested || !nav.terminated) {
            NSLog(@"FAIL: retired navigation changed the lost document");
            exit(1);
        }
    });
}

// Synthetic path-only cookie: don't request its path or expose any values to the host.
static int storage_probe;
int fixture_storage(int page_id) {
    if (!page_id) return storage_probe;
    WKWebView *view = g_webviews[@(page_id)];
    if (!g_navigation[@(page_id)].isolated || ![view.URL.absoluteString isEqual:@"https://example.com/"]) return -1;
    WKWebsiteDataStore *store = view.configuration.websiteDataStore;
    storage_probe = 0;
    [store.httpCookieStore getAllCookies:^(NSArray<NSHTTPCookie *> *cookies) {
        storage_probe = store.persistent ? 2 : 1;
        for (NSHTTPCookie *cookie in cookies) {
            if ([cookie.name isEqual:@"agc_storage"] && [cookie.path isEqual:@"/agc-storage-fixture/"]
                && [cookie.domain isEqual:@"example.com"] && [cookie.value isEqual:@"1"]) storage_probe += 4;
        }
        phone_wake();
    }];
    return 0;
}

// Reserved example.org control. No navigation, no shared system or persistent cookie jar.
static int fixture_seeded;
int fixture_other_record(int page_id) {
    if (!page_id) return fixture_seeded;
    WKWebsiteDataStore *store = g_webviews[@(page_id)].configuration.websiteDataStore;
    if (!g_navigation[@(page_id)].isolated || !store || store.persistent) return -1;
    NSHTTPCookie *cookie = [NSHTTPCookie cookiesWithResponseHeaderFields:@{
        @"Set-Cookie":@"wk_fixture=other; Path=/; HttpOnly; Secure; SameSite=Strict"
    } forURL:[NSURL URLWithString:@"https://example.org/"]].firstObject;
    if (!cookie.HTTPOnly || !cookie.secure) return -1;
    fixture_seeded = 0;
    [store.httpCookieStore setCookie:cookie completionHandler:^{ fixture_seeded = 1; phone_wake(); }];
    return 0;
}

int fixture_content_scripts(int page_id) {
    WKWebView *view = g_webviews[@(page_id)];
    MyphpWebNavigation *nav = g_navigation[@(page_id)];
    if (!view || !nav.isolated || nav.terminated || view.configuration.userContentController.userScripts.count) return -1;
    BOOL enabled = view.configuration.defaultWebpagePreferences.allowsContentJavaScript;
    return enabled == nav.scriptless ? -1 : (enabled ? 1 : 0);
}

int fixture_repost(int page_id) {
    MyphpWebNavigation *nav = g_navigation[@(page_id)];
    return nav.isolated && nav.repostLabels.count == 3 && !nav.repost && !nav.repostAlert;
}

int fixture_opaque(int page_id) {
    WKWebView *view = g_webviews[@(page_id)];
    return view ? (view.opaque ? 1 : 0) : -1;
}

int fixture_uploads(int page_id) {
    MyphpWebNavigation *nav = g_navigation[@(page_id)];
    return nav && nav.isolated ? (nav.allowsFileUploads ? 1 : 0) : -1;
}

// Test-only observation after WebKit finishes. Never change its trust object,
// handle a challenge, install anchors or expose certificate bytes to PHP.
int fixture_example_https(int page_id) {
    WKWebView *view = g_webviews[@(page_id)];
    if (!g_navigation[@(page_id)].isolated || view.configuration.websiteDataStore.isPersistent
        || view.configuration.userContentController.userScripts.count || view.loading
        || ![view.URL.absoluteString isEqualToString:@"https://example.com/"]
        || ![view.backForwardList.currentItem.URL isEqual:view.URL]
        || !view.hasOnlySecureContent || !view.serverTrust) return 0;

    // Independently check the committed chain for this exact host, offline.
    CFArrayRef chain = SecTrustCopyCertificateChain(view.serverTrust);
    if (!chain) return 0;
    SecPolicyRef policy = SecPolicyCreateSSL(true, CFSTR("example.com"));
    SecTrustRef check = NULL;
    BOOL valid = policy && SecTrustCreateWithCertificates(chain, policy, &check) == errSecSuccess
        && SecTrustSetNetworkFetchAllowed(check, false) == errSecSuccess
        && SecTrustEvaluateWithError(check, NULL);
    if (check) CFRelease(check);
    if (policy) CFRelease(policy);
    CFRelease(chain);
    return valid;
}

// A busy turn can create, load and retire a batch before kCFRunLoopBeforeWaiting.
// Let an Embed test sample at its own load barrier as well. Retain only numeric
// identities; a strong reference here would invalidate the teardown assertion.
static NSHashTable *objects;
static NSMutableIndexSet *seen;
int fixture_observe_isolated(void) {
    for (NSNumber *key in g_webviews) {
        if (!g_navigation[key].isolated || [seen containsIndex:key.unsignedIntegerValue]) continue;
        [seen addIndex:key.unsignedIntegerValue];
        [objects addObject:g_webviews[key]];
        [objects addObject:g_navigation[key]];
        [objects addObject:g_navigation[key].send];
        [objects addObject:g_webviews[key].configuration.userContentController];
        WKWebsiteDataStore *store = g_webviews[key].configuration.websiteDataStore;
        if (!store.persistent) [objects addObject:store];
        else if (![g_named_stores.allValues containsObject:store]) {
            NSLog(@"FAIL: isolated view using an unregistered persistent store");
            exit(1);
        }
    }
    return (int)seen.count;
}

int main(void) { @autoreleasepool {
    // Window coordinates: a clipped page under overlapping controls.
    const double boxes[] = {50,60,300,600, 100,200,70,40, 160,230,60,90};
    NSData *regions = [NSData dataWithBytes:boxes length:sizeof(boxes)];
    if (!web_takes_point(regions, CGPointMake(50,60)) || web_takes_point(regions, CGPointMake(350,60))
        || web_takes_point(regions, CGPointMake(49,70)) || web_takes_point(regions, CGPointMake(165,235))
        || web_takes_point(regions, CGPointMake(190,310)) || web_takes_point(nil, CGPointMake(80,100))) {
        NSLog(@"FAIL: WebKit window input regions");
        return 1;
    }
    // Keep compiled probe lists inside check-ios-webkit.sh's disposable directory.
    NSURL *exe = [NSURL fileURLWithPath:NSProcessInfo.processInfo.arguments.firstObject];
    NSURL *cache = [exe.URLByDeletingLastPathComponent URLByAppendingPathComponent:@"rule-store"];
    if (![NSFileManager.defaultManager createDirectoryAtURL:cache withIntermediateDirectories:NO attributes:nil error:nil]) return 1;
    g_rule_store = [WKContentRuleListStore storeWithURL:cache];
    if (!g_rule_store) return 1;
    // Exercise the actual UIKit bridge queues, not a PHP dictionary proxy.
    @autoreleasepool {
        MyphpSceneHost *a = [MyphpSceneHost new], *b = [MyphpSceneHost new];
        a->token = 1;
        b->token = 2;
        scene_hosts = [@{@1:a, @2:b} mutableCopy];
        push_input_event(a, 0, "first");
        push_touch_event(b, 4, 14, 39, 0, 1);
        push_open_url_event(b, "myphp://second");
        MyphpInputEvent input;
        MyphpTouchEvent touch;
        char url[512];
        if (myphp_ios_next_scene(0) != 1 || myphp_ios_next_scene(1) != 2 || myphp_ios_next_scene(2) != 0 ||
            !myphp_ios_select_scene(2) || myphp_ios_poll_input_event(&input) ||
            !myphp_ios_poll_touch_event(&touch) || touch.x != 14 || touch.y != 39 || touch.factor != 1 ||
            !myphp_ios_poll_open_url(url, sizeof(url)) || strcmp(url, "myphp://second") ||
            !myphp_ios_select_scene(1) || myphp_ios_poll_touch_event(&touch) ||
            myphp_ios_poll_open_url(url, sizeof(url)) || !myphp_ios_poll_input_event(&input) ||
            strcmp(input.text, "first")) return 1;
        free(input.text);
        [scene_hosts removeObjectForKey:@1];
        if (myphp_ios_select_scene(1) || myphp_ios_current_scene() || myphp_ios_next_scene(0) != 2) return 1;
        scene_hosts = nil;
        NSLog(@"PASS: independent input, touch and URL queues and stale scene rejection");
    }
    // Real FIFO, synthetic page identities only. No message is delivered to PHP.
    @autoreleasepool {
        g_webviews = [@{@1:NSNull.null, @2:NSNull.null} mutableCopy];
        push_web_msg(1, 1, "closed head");
        push_web_msg(2, 0, "first");
        push_web_msg(1, 0, "closed middle");
        push_web_msg(2, 1, "second");
        push_web_msg(1, 1, "closed tail");
        [g_webviews removeObjectForKey:@1];
        discard_page_messages(1);
        push_web_msg(1, 1, "too late");
        push_web_msg(2, 0, "third");
        int page, native;
        int i = 0;
        for (NSString *expected in @[@"first", @"second", @"third"]) {
            char *value = myphp_ios_poll_page_event(&page, &native);
            if (!value || page != 2 || native != (i++ == 1) || strcmp(value, expected.UTF8String)) return 1;
            myphp_ios_free_web_message(value);
        }
        push_web_msg(2, 0, "last page");
        discard_page_messages(2);
        if (g_web_msg_first || g_web_msg_last) return 1;
        g_webviews = nil;
        NSLog(@"PASS: retired page messages, survivor order and late rejection");
    }
    if (!fixture_keyboard_refresh()) { NSLog(@"FAIL: keyboard refresh after dismissal or stale input state"); return 1; }
    // App::whenReady waits for a view: a viewless Embed is a background
    // launch. Supply an offscreen view without changing production readiness.
    current_host()->view = [[MTKView alloc] initWithFrame:CGRectMake(0, 0, 640, 480) device:MTLCreateSystemDefaultDevice()];
    current_host()->view.paused = YES;
    start_php();
    if (!phone_callback) return 1;
    // Empty launcher dictionaries alone do not prove WebKit let go of the
    // underlying objects. Observe only isolated views (no shared default store).
    objects = NSHashTable.weakObjectsHashTable;
    seen = [NSMutableIndexSet indexSet];
    CFRunLoopObserverRef end = CFRunLoopObserverCreateWithHandler(NULL, kCFRunLoopBeforeWaiting, true, 0,
        ^(CFRunLoopObserverRef o, CFRunLoopActivity phase) {
            fixture_observe_isolated();
            if (!phone_callback) CFRunLoopStop(CFRunLoopGetMain());
        });
    CFRunLoopAddObserver(CFRunLoopGetMain(), end, kCFRunLoopDefaultMode);
    // Opt in only for fixtures that outlast the default (e.g. one real minute timer).
    BOOL extended = [NSProcessInfo.processInfo.environment[@"MYPHP_TEST_LONG_WEBKIT"] isEqual:@"1"];
    int64_t seconds = extended ? 110 : 15;
    NSLog(@"Embed fixture watchdog: %lld seconds", seconds);
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, seconds * NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        NSLog(@"FAIL: PHP fixture timed out"); exit(1);
    });
    @autoreleasepool { CFRunLoopRun(); }
    CFRunLoopRemoveObserver(CFRunLoopGetMain(), end, kCFRunLoopDefaultMode);
    CFRelease(end);
    double deadline = CFAbsoluteTimeGetCurrent() + 4;
    for (;;) {
        @autoreleasepool {
            if (!objects.allObjects.count) break;
            if (CFAbsoluteTimeGetCurrent() >= deadline) {
                NSLog(@"FAIL: WebKit objects retained after close: %@", [objects.allObjects valueForKey:@"class"]);
                return 1;
            }
        }
        @autoreleasepool { CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true); }
    }
    if (g_eval_first || g_eval_last) {
        NSLog(@"FAIL: evaluation still queued after close");
        return 1;
    }
    NSString *phase = NSProcessInfo.processInfo.environment[@"MYPHP_TEST_STORE_PHASE"];
    BOOL keepNamed = [phase isEqual:@"seed"] || [phase isEqual:@"empty"];
    if (g_record_results.count || g_cleared_stores.count || g_named_stores.count != (keepNamed ? 1 : 0)) {
        NSLog(@"FAIL: unexpected named store lifetime");
        return 1;
    }
    if (g_web_stores.count || g_webviews.count || g_navigation.count || g_pending_zoom.count || g_web_input.count
        || g_web_msg_first || g_web_msg_last) {
        NSLog(@"FAIL: native WebKit resources still present at shutdown");
        return 1;
    }
    if (![NSFileManager.defaultManager removeItemAtURL:cache error:nil]) return 1;
    if (seen.count) printf("PASS: released native views, delegates and nonpersistent stores (%lu isolated views)\n",
                           (unsigned long)seen.count);
    return 0;
} }
