// Standalone delegate smoke. See scripts/check-ios-webkit.sh for the simulator.
// xcrun clang -fobjc-arc -framework AppKit -framework WebKit tests/ios_webkit_probe.m -o /tmp/wk-check && /tmp/wk-check
#import <TargetConditionals.h>
#if TARGET_OS_OSX
#import <AppKit/AppKit.h>
#else
#import <UIKit/UIKit.h>
#endif
#import "../src/Platform/iOS/launcher/WebNavigation.h"

static void check(BOOL ok, NSString *what) {
    if (!ok) { NSLog(@"FAIL: %@", what); exit(1); }
}

#ifdef MYPHP_TEST_WEBKIT_SDK
@interface NoRequestView : WKWebView
@end
@implementation NoRequestView
- (WKNavigation *)loadRequest:(NSURLRequest *)request {
    check(NO, @"unavailable isolated policy reached WebKit");
    return nil;
}
@end
#endif

@interface ProbeBridge : NSObject <WKScriptMessageHandler>
@end
@implementation ProbeBridge
- (void)userContentController:(WKUserContentController *)controller didReceiveScriptMessage:(WKScriptMessage *)message {
    check(NO, @"isolated script delivered IPC");
}
@end

int main(void) { @autoreleasepool {
#if TARGET_OS_OSX
    [NSApplication sharedApplication];
#endif
    MyphpWebNavigation *nav = [MyphpWebNavigation new];
    nav.isolated = YES;
    WKWebViewConfiguration *config = [nav configurationWithBridge:[ProbeBridge new]];
    check(!config.websiteDataStore.persistent && config.websiteDataStore != [nav configurationWithBridge:nil].websiteDataStore, @"distinct ephemeral stores");
    check([nav configurationWithBridge:nil session:config.websiteDataStore].websiteDataStore == config.websiteDataStore, @"explicit session");
    check(![nav configurationWithBridge:nil session:WKWebsiteDataStore.defaultDataStore].websiteDataStore.persistent, @"no default store");
    NSURL *origin = [NSURL URLWithString:@"https://example.invalid/"];
    check(web_origin([NSURL URLWithString:@"https://example.invalid:443/path"], origin), @"HTTPS default port");
    for (NSString *bad in @[@"http://example.invalid/", @"https://example.invalid:444/", @"https://other.invalid/", @"file:///", @"data:,x", @"https://user@example.invalid/"]) {
        check(!web_origin([NSURL URLWithString:bad], origin), bad);
    }
    check(web_origin([NSURL URLWithString:@"about:blank"], [NSURL URLWithString:@"about:blank#second"]), @"local fragments");
    check([web_blank_address([NSURL URLWithString:@"about:blank#"]) isEqual:@"about:blank#"], @"empty fragment");
    check([web_blank_address([NSURL URLWithString:@"about:blank#part%23two"]) isEqual:@"about:blank#part%23two"],
          @"preserve escaped fragment contents");
    for (NSString *bad in @[@"about:blank%23second", @"about:blank?query#second", @"about:blank/extra", @"about://blank"]) {
        check(!web_blank([NSURL URLWithString:bad]), bad);
    }
    check(!web_origin(origin, [NSURL URLWithString:@"about:blank"]), @"local fixture cannot navigate to the web");
    __block int denials = 0;
    nav.send = ^(NSArray *event) { if ([event[0] isEqual:@"fail"]) denials++; };
    check(![nav begin:origin html:YES] && ![nav begin:[NSURL URLWithString:@"file:///"] html:NO] && denials == 2, @"HTML base and file refused");
#ifdef MYPHP_TEST_WEBKIT_SDK
    WKWebView *view = [[NoRequestView alloc] initWithFrame:CGRectMake(0, 0, 640, 480) configuration:config];
    check(!web_isolated_urls_available(), @"older SDK cannot authorize a host URL");
    check(![nav respondsToSelector:NSSelectorFromString(
        @"webView:requestGeolocationPermissionForOrigin:initiatedByFrame:decisionHandler:")], @"no location callback");
    check([nav respondsToSelector:NSSelectorFromString(
        @"webView:runOpenPanelWithParameters:initiatedByFrame:completionHandler:")] == (MYPHP_TEST_WEBKIT_SDK >= 180400),
        @"file panel SDK boundary");
    check([nav begin:nil html:YES], @"local preflight");
    NSURL *local = nav.requested;
    nav.send = ^(NSArray *event) {
        check([event[0] isEqual:@"fail"] && [event[1] isEqual:origin.absoluteString]
              && [event[2] integerValue] == NSURLErrorUnsupportedURL && [event[3] containsString:@"iOS 27"],
              @"unsupported URL result");
        denials++;
    };
    check(![nav loadURL:origin inView:view] && denials == 3 && nav.requested == local,
          @"URL refusal must precede superseding a local request");
    check([[MyphpWebNavigation new] begin:origin html:NO], @"trusted app URL preflight unaffected");
    printf("PASS: simulated SDK %d refused isolated HTTPS before loadRequest\n", MYPHP_TEST_WEBKIT_SDK);
#else
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0, 0, 640, 480) configuration:config];
#endif
    [nav attach:view];
    __weak MyphpWebNavigation *weak = nav;
    __weak WKWebView *page = view;
    // WebKit does not create a back-forward item for loadHTMLString. Exercise
    // history with a second, trusted view and two offline data documents.
    MyphpWebNavigation *history = [MyphpWebNavigation new];
    WKWebView *other = [[WKWebView alloc] initWithFrame:view.frame configuration:[history configurationWithBridge:[ProbeBridge new]]];
    [history attach:other];
#if TARGET_OS_IOS
    check(!history.pressObserver && nav.pressObserver.view == view, @"only isolated pages observe touch beginnings");
    UITapGestureRecognizer *observer = nav.pressObserver;
#endif
    __weak WKWebView *second = other;
    __block int commits = 0, finishes = 0, step = 0;
    history.send = ^(NSArray *event) {
        if (![event[0] isEqual:@"state"] || [event[1] boolValue]) return;
        if (step == 1) {
            step++;
            dispatch_async(dispatch_get_main_queue(), ^{
                [second loadRequest:[NSURLRequest requestWithURL:[NSURL URLWithString:@"data:text/html,Two"]]];
            });
        } else if (step == 2 && [event[2] boolValue]) {
            step++;
            dispatch_async(dispatch_get_main_queue(), ^{ [second goBack]; });
        } else if (step == 3 && [event[3] boolValue]) {
            step++;
            dispatch_async(dispatch_get_main_queue(), ^{ [second goForward]; });
        } else if (step == 4 && [event[2] boolValue]) {
            step++;
            [second evaluateJavaScript:@"typeof window.webkit?.messageHandlers?.myphp?.postMessage === 'function'" completionHandler:^(id value, NSError *error) {
                check(!error && [value boolValue], @"trusted bridge remains registered");
                [page reloadFromOrigin];
            }];
        }
    };
    NSString *html = @"<!doctype html><meta http-equiv='Content-Security-Policy' content=\"default-src 'none'; base-uri 'none'\"><title>Fixture</title><a href='#second'>Next</a>";
    __block BOOL loading = NO, reload = NO, title = NO, expectLoss = NO;
    nav.send = ^(NSArray *event) {
        NSString *kind = event[0];
        NSLog(@"%@", [event componentsJoinedByString:@" "]);
        if ([kind isEqual:@"gone"] && expectLoss) {
            expectLoss = NO;
            return;
        }
        check(![kind isEqual:@"fail"] && ![kind isEqual:@"gone"], kind);
        if ([kind isEqual:@"policy"]) {
            reload |= [event[4] boolValue];
            dispatch_async(dispatch_get_main_queue(), ^{
                check([event[4] boolValue], @"only a reload asks to replace the local document");
                check([event[2] isEqual:@"about:blank#second"], @"reload reports the same fragment as the address");
                int ticket = [event[1] intValue];
                [weak reissue:@"<title>Stale</title>" ticket:ticket - 1 inView:page];
                check(weak.pending != nil, @"stale HTML must not consume the current decision");
                [weak reissue:html ticket:ticket inView:page];
                [weak reissue:@"<title>Duplicate</title>" ticket:ticket inView:page];
                check(!weak.pending, @"a reload decision is consumed exactly once");
            });
        } else if ([kind isEqual:@"state"]) {
            loading |= [event[1] boolValue];
        } else if ([kind isEqual:@"address"] && step == 0) {
            check([event[1] isEqual:@"about:blank#second"], @"fragment address");
            step++;
            dispatch_async(dispatch_get_main_queue(), ^{
                [second loadRequest:[NSURLRequest requestWithURL:[NSURL URLWithString:@"data:text/html,One"]]];
            });
        } else if ([kind isEqual:@"commit"]) {
            commits++;
            check([event[1] hasPrefix:@"about:blank"], @"only bundled document commits");
        } else if ([kind isEqual:@"title"]) {
            title |= [event[1] isEqual:@"Fixture"];
        } else if ([kind isEqual:@"finish"]) {
            if (++finishes == 1) {
                [page evaluateJavaScript:@"typeof window.myphp === 'undefined' && typeof window.webkit?.messageHandlers?.myphp === 'undefined'" completionHandler:^(id value, NSError *error) {
                    check(!error && [value boolValue], @"no script or native bridge");
                    [page evaluateJavaScript:@"document.querySelector('a').click()" completionHandler:^(id unused, NSError *failure) {
                        check(!failure, failure.description);
                        [page evaluateJavaScript:@"location.href" completionHandler:^(id location, NSError *e) {
                            check(!e && [location isEqual:@"about:blank"], @"local link synchronously refused");
                            // Updating history is a same-document address notification, not a link.
                            [page evaluateJavaScript:@"history.replaceState(null,'','#second')" completionHandler:^(id ignored, NSError *err) {
                                check(!err, err.description);
                            }];
                        }];
                    }];
                }];
            } else {
                check(commits == 2 && step == 5 && loading && title && reload, @"history is not a new document; native reload is");
                dispatch_async(dispatch_get_main_queue(), ^{
                    // A stale answer must not release the next decision. Destruction cancels it once.
                    __block int cancellations = 0;
                    weak.pending = ^(WKNavigationActionPolicy policy) {
                        if (policy == WKNavigationActionPolicyCancel) cancellations++;
                    };
                    [weak decide:weak.ticket - 1 allow:YES];
                    check(weak.pending != nil, @"stale ticket ignored");
                    expectLoss = YES;
                    [weak webViewWebContentProcessDidTerminate:page];
                    check(!expectLoss, @"one process loss event");
                    [weak reissue:html ticket:weak.ticket inView:page];
                    check(weak.terminated && !weak.pending && !weak.requested && cancellations == 1,
                          @"process loss cancels pending policy; late HTML cannot restart it");
                    weak.pending = ^(WKNavigationActionPolicy policy) {
                        if (policy == WKNavigationActionPolicyCancel) cancellations++;
                    };
                    [history detach:other];
                    [weak detach:page];
#if TARGET_OS_IOS
                    check(!weak.pressObserver && !observer.view && !observer.delegate, @"press observer detached");
#endif
                    [weak decide:weak.ticket allow:YES];
                    check(cancellations == 2 && !page.navigationDelegate && !page.UIDelegate, @"detached");
                    puts("PASS: offline WKWebView delegate, history, reload, isolation and teardown");
                    exit(0);
                });
            }
        }
    };
    check([nav begin:nil html:YES], @"local HTML");
    [view loadHTMLString:html baseURL:nil];
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 10*NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        NSLog(@"step %d url %@ history %@", step, view.URL, other.URL);
        [nav detach:view];
        check(NO, @"timeout");
    });
    CFRunLoopRun();
} }
