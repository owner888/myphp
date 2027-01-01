// Simulator-only. Exercise web APIs and audit the production delegate's
// replies. A missing API or an early WebKit refusal is not a delegate denial.
#import <UIKit/UIKit.h>
#import "LoopbackNavigation.h"

static void check(BOOL ok, NSString *message) {
    if (!ok) { NSLog(@"FAIL: %@", message); exit(1); }
}

static void until(BOOL (^ready)(void), NSString *name) {
    NSDate *deadline = [NSDate dateWithTimeIntervalSinceNow:5];
    while (!ready()) {
        check(deadline.timeIntervalSinceNow > 0, [@"timeout: " stringByAppendingString:name]);
        @autoreleasepool { CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true); }
    }
}

@interface PermissionAudit : MyphpWebNavigation
@property(nonatomic) NSUInteger media, location, motion, panels, popups;
@property(nonatomic) BOOL simulateScene, missingUsage;
@end

@implementation PermissionAudit
- (BOOL)secureFileContext:(WKWebView *)view {
    return self.simulateScene || [super secureFileContext:view];
}
- (BOOL)mediaDeclared:(int)mask {
    return !self.missingUsage && [super mediaDeclared:mask];
}
- (void)auditPrompt:(WKWebView *)view origin:(WKSecurityOrigin *)origin frame:(WKFrameInfo *)frame
 type:(WKMediaCaptureType)type expected:(WKPermissionDecision)expected {
    __block int replies = 0;
    [super webView:view requestMediaCapturePermissionForOrigin:origin initiatedByFrame:frame type:type
        decisionHandler:^(WKPermissionDecision decision) {
            check(decision == expected && ++replies == 1, @"prompt policy");
        }];
    check(replies == 1, @"one policy decision");
}
- (void)webView:(WKWebView *)view decidePolicyForNavigationAction:(WKNavigationAction *)action
 decisionHandler:(void (^)(WKNavigationActionPolicy))reply {
    [super webView:view decidePolicyForNavigationAction:action decisionHandler:^(WKNavigationActionPolicy policy) {
        if (!action.targetFrame) {
            check(policy == WKNavigationActionPolicyCancel && [action.request.URL.path isEqual:@"/new-tab"],
                  @"target=_blank denied before network");
            self.popups++;
        }
        reply(policy);
    }];
}
- (void)verify:(WKFrameInfo *)frame origin:(WKSecurityOrigin *)origin {
    check(frame.mainFrame && [origin.protocol isEqual:self.committed.scheme]
          && [origin.host isEqual:self.committed.host] && origin.port == self.committed.port.integerValue,
          @"permission request from expected origin and frame");
}
- (void)webView:(WKWebView *)view requestMediaCapturePermissionForOrigin:(WKSecurityOrigin *)origin
 initiatedByFrame:(WKFrameInfo *)frame type:(WKMediaCaptureType)type decisionHandler:(void (^)(WKPermissionDecision))reply {
    [self verify:frame origin:origin];
    check(![self mediaContext:view address:self.address], @"no scene, no policy");
    self.simulateScene = YES;
    self.missingUsage = YES;
    check(![self mediaContext:view address:self.address], @"no purpose strings, no policy");
    self.missingUsage = NO;
    int token = [self mediaContext:view address:self.address];
    if (web_ios26()) {
        check(!token && ![self changeMedia:3 context:token], @"system location mode cannot enable media prompts");
    } else {
        check(token && ![self mediaContext:view address:@"https://different.invalid/"], @"address checked");
        for (int mask = 0; mask < 4; mask++) {
            check([self changeMedia:mask context:token], @"set policy");
            int bits = type == WKMediaCaptureTypeCamera ? 1 : type == WKMediaCaptureTypeMicrophone ? 2 : 3;
            [self auditPrompt:view origin:origin frame:frame type:type
                expected:(mask & bits) == bits ? WKPermissionDecisionPrompt : WKPermissionDecisionDeny];
        }
        [self auditPrompt:view origin:origin frame:nil type:type expected:WKPermissionDecisionDeny];
        [self auditPrompt:view origin:nil frame:frame type:type expected:WKPermissionDecisionDeny];
        [self auditPrompt:view origin:origin frame:frame type:(WKMediaCaptureType)99 expected:WKPermissionDecisionDeny];
        self.simulateScene = NO;
        [self auditPrompt:view origin:origin frame:frame type:type expected:WKPermissionDecisionDeny];
        [self resetMedia];
        check(!self.mediaPrompts && ![self changeMedia:3 context:token], @"stale context refused");
    }
    self.simulateScene = NO;
    // Always return the real default denial, never the simulated prompt, to WebKit.
    [super webView:view requestMediaCapturePermissionForOrigin:origin initiatedByFrame:frame type:type
        decisionHandler:^(WKPermissionDecision decision) {
            check(decision == WKPermissionDecisionDeny && !(self.media & (1u << type)), @"one denial per media type");
            self.media |= 1u << type;
            reply(decision);
        }];
}
- (void)webView:(WKWebView *)view requestDeviceOrientationAndMotionPermissionForOrigin:(WKSecurityOrigin *)origin
 initiatedByFrame:(WKFrameInfo *)frame decisionHandler:(void (^)(WKPermissionDecision))reply {
    [self verify:frame origin:origin];
    [super webView:view requestDeviceOrientationAndMotionPermissionForOrigin:origin initiatedByFrame:frame
        decisionHandler:^(WKPermissionDecision decision) {
            check(decision == WKPermissionDecisionDeny, @"motion denial");
            self.motion++;
            reply(decision);
        }];
}
- (void)webView:(WKWebView *)view requestGeolocationPermissionForOrigin:(WKSecurityOrigin *)origin
 initiatedByFrame:(WKFrameInfo *)frame decisionHandler:(void (^)(WKPermissionDecision))reply API_AVAILABLE(ios(27.0)) {
    [self verify:frame origin:origin];
    [super webView:view requestGeolocationPermissionForOrigin:origin initiatedByFrame:frame
        decisionHandler:^(WKPermissionDecision decision) {
            check(decision == WKPermissionDecisionDeny, @"location denial");
            self.location++;
            reply(decision);
        }];
}
- (void)webView:(WKWebView *)view runOpenPanelWithParameters:(WKOpenPanelParameters *)parameters
 initiatedByFrame:(WKFrameInfo *)frame completionHandler:(void (^)(NSArray<NSURL *> *))reply API_AVAILABLE(ios(18.4)) {
    [self verify:frame origin:frame.securityOrigin];
    [super webView:view runOpenPanelWithParameters:parameters initiatedByFrame:frame completionHandler:^(NSArray *urls) {
        check(!urls, @"file panel cancelled");
        self.panels++;
        reply(urls);
    }];
}
@end

static void exercise(WKWebView *view, NSString *kind, NSString *expected) {
    __block NSString *answer = nil;
    [view callAsyncJavaScript:@"return await exercise(kind)" arguments:@{@"kind":kind}
        inFrame:nil inContentWorld:WKContentWorld.pageWorld completionHandler:^(id result, NSError *error) {
            check(!error, error.description);
            answer = result;
        }];
    until(^BOOL{ return answer != nil; }, kind);
    check([answer isEqual:expected], [NSString stringWithFormat:@"%@ returned %@", kind, answer]);
}

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 5 && atoi(argv[1]) > 0 && atoi(argv[3]) > 0, @"loopback ports and host exercise script");
    NSURL *url = [NSURL URLWithString:[NSString stringWithFormat:@"http://127.0.0.1:%d/permissions", atoi(argv[1])]];
    PermissionAudit *nav = [PermissionAudit new];
    nav.isolated = YES;
    nav.scriptless = !strcmp(argv[4], "static");
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:[nav configurationWithBridge:nil]];
    [nav attach:view];
    // A hidden document defers geolocation indefinitely. This is a UIKit
    // window inside the CLI probe, not an app bundle or a user consent test.
    UIWindow *window = [[UIWindow alloc] initWithFrame:view.bounds];
    window.rootViewController = [UIViewController new];
    [window.rootViewController.view addSubview:view];
    window.hidden = NO;

    __block int commits = 0, finishes = 0, offers = 0;
    nav.send = ^(NSArray *event) {
        NSString *kind = event.firstObject;
        if ([kind isEqual:@"commit"]) commits++;
        else if ([kind isEqual:@"finish"]) finishes++;
        else if ([kind isEqual:@"blockedLink"]) {
            check([event[1] isEqual:url.absoluteString] && [event[3] boolValue]
                  && [[NSURL URLWithString:event[2]].path isEqual:@"/new-tab"], @"only the cancelled link, not window.open");
            offers++;
        }
        else check([kind isEqual:@"state"] || [kind isEqual:@"title"], kind);
    };
    check([nav loadURL:url inView:view] != nil, @"start permission document");
    until(^BOOL{ return finishes && !view.loading; }, @"load");
    if (nav.scriptless) {
        // The document's own exercise function must not exist. Only the
        // trusted test host can invoke APIs; never invoke location on 26.
        NSString *js = [NSString stringWithContentsOfFile:@(argv[2]) encoding:NSUTF8StringEncoding error:nil];
        check(js.length > 0, @"host test script");
        __block BOOL ready = NO;
        [view evaluateJavaScript:@"typeof exercise === 'undefined'" completionHandler:^(id missing, NSError *error) {
            check(!error && [missing isEqual:@YES], @"site script cannot request location");
            [view evaluateJavaScript:js completionHandler:^(id value, NSError *failure) {
                check(!failure, failure.description);
                ready = YES;
            }];
        }];
        until(^BOOL{ return ready; }, @"host-only exercise installed");
    }
    exercise(view, @"combined", @"NotAllowedError");
    exercise(view, @"camera", @"NotAllowedError");
    exercise(view, @"microphone", @"NotAllowedError");
    if (!web_ios26()) exercise(view, @"location", @"error:1");
    exercise(view, @"motion", @"denied");
    exercise(view, @"orientation", @"denied");
    exercise(view, @"file", @"cancel:0");
    exercise(view, @"popup", @"blocked");
    exercise(view, @"link", @"clicked");
    until(^BOOL{ return nav.popups == 1; }, @"target=_blank policy");
    exercise(view, @"dialogs", @"dismissed");
    exercise(view, @"notifications", @"unavailable");
    NSUInteger media = (1u << WKMediaCaptureTypeCameraAndMicrophone) | (1u << WKMediaCaptureTypeCamera)
                      | (1u << WKMediaCaptureTypeMicrophone);
    check(nav.media == media && nav.motion && nav.location == (web_ios26() ? 0 : 1) && nav.panels == 1 && nav.popups == 1 && offers == 1,
          @"expected native decisions");
    check(view.cameraCaptureState == WKMediaCaptureStateNone && view.microphoneCaptureState == WKMediaCaptureStateNone,
          @"no capture");
    check(commits == 1 && finishes == 1 && [nav.committed isEqual:url] && [view.URL isEqual:url]
          && !view.loading && !view.canGoBack && !view.canGoForward && !nav.pending, @"document unchanged");
    check(![nav popupContextForAddress:nav.address], @"popup requires foreground scene");
    nav.simulateScene = YES;
    int context = [nav popupContextForAddress:nav.address];
    if (web_ios26()) check(!context && ![nav allowPopup:context], @"no popup on 26");
    else {
        check(context > 0 && ![nav popupContextForAddress:@"https://other.invalid/"], @"exact document");
        [nav resetMedia];
        check(![nav allowPopup:context], @"stale popup decision");
        context = [nav popupContextForAddress:nav.address];
        check([nav allowPopup:context] && ![nav allowPopup:context], @"one decision");
        nav.popupDeadline = NSProcessInfo.processInfo.systemUptime - 1;
        exercise(view, @"popup", @"blocked");
        check([nav allowPopup:[nav popupContextForAddress:nav.address]], @"fresh popup grant");
        __block BOOL refused = NO;
        NSString *foreign = [NSString stringWithFormat:@"window.open('http://127.0.0.1:%d/foreign', '_blank') === null",
                             atoi(argv[3])];
        [view evaluateJavaScript:foreign completionHandler:^(id value, NSError *error) {
            check(!error && [value boolValue], @"same-origin grant cannot create a foreign window");
            refused = YES;
        }];
        until(^BOOL{ return refused; }, @"foreign popup denied");
        exercise(view, @"popup", @"opened");
        until(^BOOL{ return [nav.popup.address hasSuffix:@"/popup"] && !nav.popup.mediaView.loading; }, @"popup load");
        WKWebView *child = nav.popup.mediaView;
        __block BOOL checked = NO;
        [child evaluateJavaScript:@"!!window.opener && !window.myphp && !window.webkit?.messageHandlers?.myphp && (window.opener.name='returned') === 'returned'"
                completionHandler:^(id value, NSError *error) {
            check(!error && [value boolValue], @"native opener and no app bridge");
            checked = YES;
        }];
        until(^BOOL{ return checked; }, @"child");
        checked = NO;
        [view evaluateJavaScript:@"window.name" completionHandler:^(id value, NSError *error) {
            check(!error && [value isEqual:@"returned"], @"message returned to the correct opener");
            checked = YES;
        }];
        until(^BOOL{ return checked; }, @"parent");
        check(![nav popupContextForAddress:nav.address] && ![nav.popup popupContextForAddress:nav.popup.address],
              @"no concurrent or nested grant");
        [nav resetMedia];
        check(!nav.popup && !nav.popupDeadline && !child.navigationDelegate, @"revoke on hide");
        exercise(view, @"popup", @"blocked");
        puts("PASS: explicit related popup, live opener, no PHP handler, expiry, stale decision and revocation");
    }
    [nav detach:view];
    [view removeFromSuperview];
    window.hidden = YES;
    puts("PASS: media policy checks, no real permission prompt or capture");
    if (nav.scriptless) puts("PASS: static mode retained; host-only permission checks");
    else if (web_ios26()) puts("PASS: site scripts, media and motion denied, popup blocked, no bridge or capture; no location delegate");
    else puts("PASS: WebKit media (3 types), location and motion denied, file cancelled, popup blocked, dialogs dismissed; Notification unavailable");
    return 0;
} }
