// Ordinary WebKit form navigation and a server-issued session. No app
// credential bridge, real user input, trust changes or external traffic.
#import <UIKit/UIKit.h>
#import "LoopbackNavigation.h"

static void check(BOOL ok, NSString *message) {
    if (!ok) { NSLog(@"FAIL: %@", message); exit(1); }
}
static void until(BOOL (^ready)(void), NSString *label) {
    NSDate *limit = [NSDate dateWithTimeIntervalSinceNow:8];
    while (!ready()) {
        check(limit.timeIntervalSinceNow > 0, label);
        CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true);
    }
}

@interface AccountPage : MyphpWebNavigation
@property(nonatomic, strong) WKWebView *view;
@property(nonatomic) int finishes, denials, posts;
@property(nonatomic) BOOL simulatedScene;
@property(nonatomic) BOOL authorizing, refusesReturn;
@end
@implementation AccountPage
- (instancetype)initWithStore:(WKWebsiteDataStore *)store {
    if (!(self = [super init])) return nil;
    self.isolated = YES;
    self.scriptless = web_ios26();
    WKWebViewConfiguration *config = [self configurationWithBridge:nil session:store];
    self.view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:config];
    [self attach:self.view];
    __weak AccountPage *weak = self;
    self.send = ^(NSArray *event) {
        NSString *kind = event[0];
        NSString *text = event.description;
        check(![text containsString:@"test%2Bpass"] && ![text containsString:@"test+pass"]
            && ![text containsString:@"fixture_session"] && ![text containsString:@"pw="], @"no form values in events");
        if ([kind isEqual:@"policy"]) {
            check(event.count == 7 && (![NSURL URLWithString:event[2]].query
                || (weak.authorizing && [event[5] boolValue])), @"query only on authorization redirects");
            dispatch_async(dispatch_get_main_queue(), ^{ [weak decide:[event[1] intValue] allow:YES]; });
        }
        if ([kind isEqual:@"finish"]) weak.finishes++;
        check((weak.refusesReturn || ![kind isEqual:@"fail"]) && ![kind isEqual:@"gone"] && ![kind isEqual:@"blockedLink"], @"ordinary form transition");
    };
    return self;
}
- (void)webView:(WKWebView *)view decidePolicyForNavigationAction:(WKNavigationAction *)action
 decisionHandler:(void (^)(WKNavigationActionPolicy))reply {
    [super webView:view decidePolicyForNavigationAction:action decisionHandler:^(WKNavigationActionPolicy policy) {
        if (policy == WKNavigationActionPolicyCancel) self.denials++;
        else if ([action.request.HTTPMethod isEqual:@"POST"]) self.posts++;
        reply(policy);
    }];
}
- (BOOL)canRepost {
    check(![super canRepost], @"loopback has no foreground HTTPS scene");
    return self.simulatedScene && !self.view.hidden && web_origin(self.candidate, self.committed);
}
- (BOOL)presentRepost:(UIAlertController *)alert {
    check([alert.title isEqual:@"127.0.0.1"] && [alert.message isEqual:@"Repeat?"] && alert.actions.count == 2
        && alert.actions.firstObject.style == UIAlertActionStyleCancel && [alert.actions.lastObject.title isEqual:@"Send"],
        @"UIKit confirmation exposes host but not path, query or form fields");
    return YES;
}
- (void)checkRepost {
    int posts = self.posts, previous = self.finishes, denied = self.denials;
    [self reload:self.view fromOrigin:NO];
    until(^BOOL{ return self.denials == denied+1 && !self.view.loading; }, @"default refusal");
    self.repostLabels = @[@"Repeat?", @"Cancel", @"Send"];
    [self reload:self.view fromOrigin:YES];
    until(^BOOL{ return self.denials == denied+2 && !self.view.loading; }, @"no key scene");
    self.simulatedScene = YES;
    int stale = 0;
    for (int i = 0; i < 4; i++) {
        [self reload:self.view fromOrigin:NO];
        until(^BOOL{ return self.repostAlert != nil; }, @"prompt");
        int ticket = self.ticket;
        [self answerRepost:stale send:YES];
        check(self.pending && self.repost && self.posts == posts, @"no approval from stale ticket");
        stale = ticket;
        if (i == 0) [self answerRepost:ticket send:NO];
        if (i == 1) {
            self.view.hidden = YES;
            [self answerRepost:ticket send:YES];
            self.view.hidden = NO;
        }
        if (i == 2) [self cancelRepost];
        if (i == 3) [self answerRepost:ticket send:YES];
        [self answerRepost:ticket send:YES];
        if (i != 3) until(^BOOL{ return self.denials == denied+3+i && !self.view.loading; }, @"repost canceled");
    }
    [self expect:@"Retry" after:previous];
    check(self.posts == posts+1 && !self.pending && !self.repostAlert, @"explicit replay only once");
    puts("PASS: POST reload refused by default; simulated scene, UIKit alert shape, cancel, hidden, stale and explicit send");
}
- (void)expect:(NSString *)title after:(int)previous {
    // WKWebView title KVO can arrive after didFinishNavigation.
    until(^BOOL{ return self.finishes > previous && !self.view.loading && [self.view.title isEqual:title]; }, title);
    check(self.finishes == previous+1 && [self.view.title isEqual:title] && !self.pending
        && [self.committed isEqual:self.view.URL] && !self.view.URL.query, title);
}
- (void)visit:(NSURL *)url title:(NSString *)title {
    int previous = self.finishes;
    check([self loadURL:url inView:self.view] != nil, @"load account");
    [self expect:title after:previous];
}
- (void)submit:(NSString *)script title:(NSString *)title {
    NSString *original = self.view.title;
    int previous = self.finishes, denied = self.denials;
    [self.view evaluateJavaScript:script completionHandler:^(id result, NSError *error) {
        check(!error, @"fixture form activation");
    }];
    if (title) [self expect:title after:previous];
    else {
        until(^BOOL{ return self.denials > denied && !self.view.loading; }, @"cross-origin form decision");
        check(self.finishes == previous && [self.view.title isEqual:original], @"denied form preserves document");
    }
}
@end

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 3, @"two loopback ports");
    NSURL *url = [NSURL URLWithString:[NSString stringWithFormat:@"http://127.0.0.1:%d/account", atoi(argv[1])]];
    WKWebsiteDataStore *store = WKWebsiteDataStore.nonPersistentDataStore;
    AccountPage *first = [[AccountPage alloc] initWithStore:store];
    [first visit:url title:@"Login"];
    [first submit:[NSString stringWithFormat:@"document.forms[0].action='http://127.0.0.1:%d/other';document.forms[0].requestSubmit()", atoi(argv[2])] title:nil];
    [first submit:@"document.forms[0].action='/sign-in';document.forms[0].requestSubmit()" title:@"Retry"];
    [first checkRepost];
    [first submit:@"document.forms[0].elements.pw.value='test+pass';document.forms[0].requestSubmit()" title:@"Member"];
    check(first.posts == 3 && [first.committed isEqual:url], @"two allowed submissions, 303 returned to account");
    __block BOOL inspected = NO;
    [first.view evaluateJavaScript:@"!document.cookie.includes('fixture_session') && !window.webkit?.messageHandlers?.myphp && !window.myphp"
        completionHandler:^(id result, NSError *error) {
            check(!error && [result boolValue], @"session cookie is HttpOnly, no PHP handler");
            inspected = YES;
        }];
    until(^BOOL{ return inspected; }, @"inspect member");
    AccountPage *second = [[AccountPage alloc] initWithStore:store];
    [second visit:url title:@"Member"];
    AccountPage *separate = [[AccountPage alloc] initWithStore:WKWebsiteDataStore.nonPersistentDataStore];
    [separate visit:url title:@"Login"];
    [second submit:@"document.forms[0].requestSubmit()" title:@"Login"];
    check(second.posts == 1, @"one logout");
    [first visit:url title:@"Login"];
    // A provider with an existing session returns a code via browser redirects.
    // Only the relying site interprets it; no browser tokens or script bridge.
    first.authorizing = YES;
    first.allowsCrossOriginRedirects = YES;
    for (NSString *flow in @[@"wrong", @"denied", @"approved"]) {
        NSURL *start = [NSURL URLWithString:[@"/begin/" stringByAppendingString:flow] relativeToURL:url].absoluteURL;
        BOOL approved = [flow isEqual:@"approved"];
        [first visit:start title:approved ? @"Member" : @"Login"];
        check([first.committed isEqual:url], @"clean destination after callback");
        [second visit:url title:approved ? @"Member" : @"Login"];
    }
    [separate visit:url title:@"Login"];
    [second submit:@"document.forms[0].requestSubmit()" title:@"Login"];
    [first visit:url title:@"Login"];
    puts("PASS: two-host authorization redirect, mismatched state and denial, code return, isolated session and logout");
    for (NSString *flow in @[@"off", @"replay", @"third", @"consent"]) {
        first.allowsFormReturn = ![flow isEqual:@"off"];
        NSURL *start = [NSURL URLWithString:[@"/form/" stringByAppendingString:flow] relativeToURL:url].absoluteURL;
        [first visit:start title:@"Login"];
        BOOL allowed = [flow isEqual:@"consent"] && !web_ios26();
        first.refusesReturn = !allowed;
        [first submit:@"document.forms[0].requestSubmit()" title:allowed ? @"Member" : nil];
        [second visit:url title:allowed ? @"Member" : @"Login"];
        first.refusesReturn = NO;
    }
    puts("PASS: provider-local POST, default refusal, foreign target and 307 refusal, identity-gated 303 return");
    if (!web_ios26()) [second submit:@"document.forms[0].requestSubmit()" title:@"Login"];
    for (int limit = 1; limit <= 3; ++limit) {
        first.formReturnLimit = limit;
        [first visit:[NSURL URLWithString:@"/form/identify" relativeToURL:url].absoluteURL title:@"Login"];
        [first submit:@"document.forms[0].requestSubmit()" title:@"Challenge"];
        [first submit:@"document.forms[0].requestSubmit()" title:@"Confirm"];
        BOOL allowed = limit == 3 && !web_ios26();
        first.refusesReturn = !allowed;
        [first submit:@"document.forms[0].requestSubmit()" title:allowed ? @"Member" : nil];
        first.refusesReturn = NO;
        [second visit:url title:allowed ? @"Member" : @"Login"];
        [separate visit:url title:@"Login"];
    }
    puts("PASS: three local form steps, lower budgets refused, isolated session and identity-gated return");
    NSURL *frames = [NSURL URLWithString:@"/frames" relativeToURL:url].absoluteURL;
    [first visit:frames title:@"Parent"];
    first.allowsCrossOriginFrames = YES;
    [first visit:frames title:@"Parent"];
    __block BOOL framed = NO;
    [first.view evaluateJavaScript:@"[frames.length,document.querySelector('iframe').contentDocument===null,document.body.dataset.child || 'none']"
        completionHandler:^(id result, NSError *error) {
            check(!error && [result isEqual:@[@1, @YES, web_ios26() ? @"none" : @"isolated"]], @"child origin, script and bridge isolation");
            framed = YES;
        }];
    until(^BOOL{ return framed; }, @"child frame");
    int before = first.denials;
    [first.view evaluateJavaScript:@"const f=document.querySelector('iframe'); f.name='receiver';"
        "const form=document.createElement('form'); form.target='receiver'; form.method='POST';"
        "form.action=f.src; document.body.append(form); form.submit()" completionHandler:^(id result, NSError *error) {
            check(!error, @"frame form submission");
        }];
    until(^BOOL{ return first.denials > before; }, @"foreign child POST denied");
    check([first.view.URL isEqual:frames] && [first.committed isEqual:frames], @"no child main commit");
    puts("PASS: opt-in foreign GET frame, parent identity, script policy and isolation");
    for (AccountPage *page in @[first, second, separate]) [page detach:page.view];
    puts("PASS: loopback sign-in, failed attempt, form POST/303, HttpOnly across tabs, isolated store, logout and foreign form refusal");
    return 0;
} }
