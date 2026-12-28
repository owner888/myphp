// iOS simulator only. HTML is supplied by WebKit's simulated-response API.
// The real network load must fail against the harness's untrusted loopback TLS server.
#import <UIKit/UIKit.h>
#import "../src/Platform/iOS/launcher/WebNavigation.h"

static void check(BOOL ok, NSString *what) {
    if (!ok) { NSLog(@"FAIL: %@", what); exit(1); }
}

// Inspect the production delegate's decisions; never supply a credential.
@interface Decisions : MyphpWebNavigation
@property(nonatomic, copy) void (^denied)(WKNavigationAction *);
@property(nonatomic, copy) void (^started)(MyphpWebNavigation *, WKWebView *);
@end
@implementation Decisions
- (void)webView:(WKWebView *)view didStartProvisionalNavigation:(WKNavigation *)navigation {
    [super webView:view didStartProvisionalNavigation:navigation];
    void (^callback)(MyphpWebNavigation *, WKWebView *) = self.started;
    self.started = nil;
    if (callback) callback(self, view);
}
- (void)webView:(WKWebView *)view decidePolicyForNavigationAction:(WKNavigationAction *)action
 decisionHandler:(void (^)(WKNavigationActionPolicy))reply {
    [super webView:view decidePolicyForNavigationAction:action decisionHandler:^(WKNavigationActionPolicy decision) {
        reply(decision);
        if (decision == WKNavigationActionPolicyCancel && self.denied) {
            dispatch_async(dispatch_get_main_queue(), ^{ self.denied(action); });
        }
    }];
}
@end

static void fixture(WKWebView *view, Decisions *nav, NSURL *url) {
    check([nav begin:url html:NO], @"explicit HTTPS load");
    NSString *html = [NSString stringWithFormat:@"<!doctype html><meta http-equiv='Content-Security-Policy' content=\"default-src 'none'; base-uri 'none'\">"
        "<title>Local</title><a id='popup' target='_blank' href='#popup'>Open</a>"
        "<a id='save' download='fixture' href='/download'>Save</a><a id='cross' href='https://localhost:%@/out'>Other</a>"
        "<a id='stay' href='/local'>Stay</a>", url.port];
    [view loadSimulatedRequest:[NSURLRequest requestWithURL:url] responseHTMLString:html];
}

static void inspect(WKWebView *view, NSString *expr, void (^next)(void)) {
    [view evaluateJavaScript:expr completionHandler:^(id value, NSError *error) {
        check(!error && [value isEqual:@YES], error.description ?: expr);
        next();
    }];
}

// loadSimulatedRequest skips WebKit's response delegate. Exercise the same
// predicate explicitly, not as evidence of a real attachment or redirect.
static void responses(NSURL *url) {
    NSHTTPURLResponse *attachment = [[NSHTTPURLResponse alloc] initWithURL:url statusCode:200 HTTPVersion:@"HTTP/1.1"
        headerFields:@{@"Content-Disposition": @"  Attachment; filename=fixture.html"}];
    NSHTTPURLResponse *inlinePage = [[NSHTTPURLResponse alloc] initWithURL:url statusCode:200 HTTPVersion:@"HTTP/1.1" headerFields:nil];
    check(!web_response(attachment, YES, url) && !web_response(inlinePage, NO, url), @"attachment or unsupported MIME");
    check(web_response(inlinePage, YES, url) && !web_response(inlinePage, YES, [NSURL URLWithString:@"https://other.invalid"]), @"response origin");
}

// Invoke delegate methods with a real frame. Does not exercise OS prompts.
static void permissions(WKWebView *view, Decisions *nav, WKFrameInfo *frame) {
    __block int denied = 0;
    void (^answer)(WKPermissionDecision) = ^(WKPermissionDecision p) { if (p == WKPermissionDecisionDeny) denied++; };
    [nav webView:view requestMediaCapturePermissionForOrigin:frame.securityOrigin initiatedByFrame:frame type:WKMediaCaptureTypeCameraAndMicrophone decisionHandler:answer];
    [nav webView:view requestDeviceOrientationAndMotionPermissionForOrigin:frame.securityOrigin initiatedByFrame:frame decisionHandler:answer];
    check(denied == 2, @"media and motion delegate denials");
#if __IPHONE_OS_VERSION_MAX_ALLOWED >= 270000
    if (@available(iOS 27.0, *)) {
        [nav webView:view requestGeolocationPermissionForOrigin:frame.securityOrigin initiatedByFrame:frame decisionHandler:answer];
        check(denied == 3, @"location delegate denial");
    }
#endif
}

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 2 && atoi(argv[1]) > 0, @"loopback TLS port");
    NSURL *url = [NSURL URLWithString:[NSString stringWithFormat:@"https://127.0.0.1:%d/start", atoi(argv[1])]];
    responses(url);
    Decisions *a = [Decisions new], *b = [Decisions new];
    a.isolated = b.isolated = YES;
    BOOL system = [@(argv[0]) hasSuffix:@"/security-system"];
    check(web_ios26_system_location() == system, @"expected location capability");
    a.scriptless = b.scriptless = web_ios26() && !system;
    NSLog(@"TLS control: %@", system ? @"system-location" : a.scriptless ? @"scriptless" : @"standard");
    WKWebView *first = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:[a configurationWithBridge:nil]];
    WKWebView *second = [[WKWebView alloc] initWithFrame:first.frame configuration:[b configurationWithBridge:nil]];
    [a attach:first];
    [b attach:second];
    __weak Decisions *one = a, *two = b;
    __block int commits = 0, step = 0, links = 0;
    b.send = ^(NSArray *event) {
        NSString *kind = event[0];
        if ([kind isEqual:@"commit"]) commits++;
        if ([kind isEqual:@"finish"]) {
            check(step == 1, @"unexpected second finish");
            inspect(second, @"localStorage.getItem('probe') === null && document.cookie === ''", ^{
                inspect(first, @"localStorage.probe === 'A' && document.cookie === 'test=A'", ^{
                    step = 2;
                    [first evaluateJavaScript:@"document.getElementById('popup').click()" completionHandler:nil];
                });
            });
        }
        if (step == 7 && [kind isEqual:@"state"] && ![event[1] boolValue]) {
            step = 8;
            dispatch_async(dispatch_get_main_queue(), ^{
                check(commits == 2 && [two.committed isEqual:url] && !second.loading, @"stop leaves the committed URL intact");
                inspect(second, @"document.title === 'Local' && location.pathname === '/start'", ^{
                    NSURL *tls = [url URLByAppendingPathComponent:@"certificate"];
                    check([two loadURL:tls inView:second] != nil, @"start TLS negative test after stop");
                });
            });
        }
        if ([kind isEqual:@"fail"]) {
            NSInteger code = [event[2] integerValue];
            check([event[4] isEqual:NSURLErrorDomain], @"TLS failure retains its NSError domain");
            NSLog(@"TLS failure %ld", (long)code);
            check(step == 8 && [event[1] hasSuffix:@"/certificate"] && (code == NSURLErrorServerCertificateUntrusted || code == NSURLErrorSecureConnectionFailed), @"expected untrusted TLS refusal");
            check(commits == 2 && [two.committed isEqual:url], @"failed TLS did not commit");
            step = 9;
            dispatch_async(dispatch_get_main_queue(), ^{
                inspect(second, @"document.title === 'Local'", ^{
                    [two detach:second];
                    check(links == 2 && commits == 2 && !one.pending && !two.pending, @"no late commit or pending decision");
                    puts("PASS: cookie and localStorage isolation, policy denials, pending close, provisional stop, untrusted TLS");
                    exit(0);
                });
            });
        }
    };
    // Wait for each real action before clicking again. WebKit can coalesce
    // several same-frame clicks in one script turn.
    a.denied = ^(WKNavigationAction *action) {
        switch (step++) {
            case 2:
                check(!action.targetFrame, @"popup refused");
                permissions(first, one, action.sourceFrame);
                [first evaluateJavaScript:@"document.getElementById('save').click()" completionHandler:nil];
                break;
            case 3:
                check(action.shouldPerformDownload, @"download refused");
                [first evaluateJavaScript:@"document.getElementById('cross').click()" completionHandler:nil];
                break;
            case 4:
                check([action.request.URL.path isEqual:@"/out"], @"other origin refused");
                [first evaluateJavaScript:@"document.getElementById('stay').click()" completionHandler:nil];
                break;
            case 5: {
                check(!one.pending && !first.navigationDelegate, @"close cancels the pending policy exactly once");
                NSURL *provisional = [url URLByAppendingPathComponent:@"stop"];
                two.started = ^(MyphpWebNavigation *nav, WKWebView *view) {
                    check(step == 6 && view.loading, @"provisional request started");
                    step = 7;
                    [nav stop:view];
                };
                check([two loadURL:provisional inView:second] != nil, @"begin the request to stop");
                break;
            }
            default: check(NO, @"unexpected denial");
        }
    };
    a.send = ^(NSArray *event) {
        NSString *kind = event[0];
        check(![kind isEqual:@"fail"] && ![kind isEqual:@"gone"], kind);
        if ([kind isEqual:@"blockedLink"]) {
            check([event[1] isEqual:url.absoluteString] && [event[3] boolValue] == (links == 0)
                  && [event[2] hasSuffix:links == 0 ? @"#popup" : @"/out"], @"cancelled link metadata");
            links++;
        }
        if ([kind isEqual:@"commit"]) commits++;
        if ([kind isEqual:@"finish"]) {
            check(step == 0, @"unexpected first finish");
            inspect(first, @"localStorage.probe = 'A'; document.cookie = 'test=A; Secure'; true", ^{
                step = 1;
                fixture(second, two, url);
            });
        }
        if ([kind isEqual:@"policy"]) {
            check(step == 5 && [event[2] hasSuffix:@"/local"], @"only same-origin action reaches the host");
            dispatch_async(dispatch_get_main_queue(), ^{
                [one detach:first];
                [one decide:[event[1] intValue] allow:YES];
            });
        }
    };
    fixture(first, a, url);
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, 12*NSEC_PER_SEC), dispatch_get_main_queue(), ^{
        NSLog(@"step %d commits %d", step, commits);
        check(NO, @"timeout");
    });
    CFRunLoopRun();
} }
