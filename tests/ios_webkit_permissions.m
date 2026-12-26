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
    if (self.scriptless) {
        check(!token && ![self changeMedia:3 context:token], @"no prompts in scriptless mode");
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
    check(argc == 3 && atoi(argv[1]) > 0, @"loopback port and host exercise script");
    NSURL *url = [NSURL URLWithString:[NSString stringWithFormat:@"http://127.0.0.1:%d/permissions", atoi(argv[1])]];
    PermissionAudit *nav = [PermissionAudit new];
    nav.isolated = YES;
    nav.scriptless = web_ios26();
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
    if (!nav.scriptless) exercise(view, @"location", @"error:1");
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
    check(nav.media == media && nav.motion && nav.location == (nav.scriptless ? 0 : 1) && nav.panels == 1 && nav.popups == 1 && offers == 1,
          @"expected native decisions");
    check(view.cameraCaptureState == WKMediaCaptureStateNone && view.microphoneCaptureState == WKMediaCaptureStateNone,
          @"no capture");
    check(commits == 1 && finishes == 1 && [nav.committed isEqual:url] && [view.URL isEqual:url]
          && !view.loading && !view.canGoBack && !view.canGoForward && !nav.pending, @"document unchanged");
    [nav detach:view];
    [view removeFromSuperview];
    window.hidden = YES;
    puts("PASS: media policy checks, no real permission prompt or capture");
    if (nav.scriptless) puts("PASS: no site scripts; host verified media, motion, file, popup and dialogs; no location callback tested");
    else puts("PASS: WebKit media (3 types), location and motion denied, file cancelled, popup blocked, dialogs dismissed; Notification unavailable");
    return 0;
} }
