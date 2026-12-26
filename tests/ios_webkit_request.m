// Standalone simulator experiment. No launcher URL grants. The fixture
// permits only the second native request and its two exact local hops.
#import <UIKit/UIKit.h>
#import <WebKit/WebKit.h>

static NSString *const key = @"myphp.fixture.navigation";
static void check(BOOL ok, NSString *message) {
    if (!ok) { NSLog(@"FAIL: %@", message); exit(1); }
}
static void until(BOOL (^ready)(void), NSString *label) {
    NSDate *deadline = [NSDate dateWithTimeIntervalSinceNow:6];
    while (!ready() && deadline.timeIntervalSinceNow > 0) {
        @autoreleasepool { CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true); }
    }
    check(ready(), label);
}

@interface RequestAudit : NSObject <WKNavigationDelegate>
@property(nonatomic, copy) NSArray<NSURL *> *chain;
@property(nonatomic, copy) NSString *first, *second;
@property(nonatomic, strong) WKNavigation *winner;
@property(nonatomic) int index, starts, commits, finishes, stale, scripts, reloads;
@end

@implementation RequestAudit
- (void)webView:(WKWebView *)view decidePolicyForNavigationAction:(WKNavigationAction *)action
 decisionHandler:(void (^)(WKNavigationActionPolicy))reply {
    NSURLRequest *request = action.request;
    NSString *marker = [NSURLProtocol propertyForKey:key inRequest:request];
    check(action.targetFrame.mainFrame && [request.HTTPMethod isEqual:@"GET"], @"main GET");
    check(![request valueForHTTPHeaderField:key], @"never use a header");
    if (action.navigationType == WKNavigationTypeReload) {
        // A reload can inherit the original property. Never treat that
        // property, without an outstanding host command, as a new grant.
        check(self.finishes == 1 && [request.URL isEqual:self.chain.lastObject], @"reload of the final document");
        printf("INFO: reload inherited request metadata: %s\n", [marker isEqual:self.second] ? "yes" : "no");
        self.reloads++;
    } else if (!marker) {
        check(self.finishes == 1 && [request.URL isEqual:self.chain.firstObject], @"only a document action lacks the property");
        self.scripts++;
    } else if ([marker isEqual:self.first]) {
        check([request.URL isEqual:self.chain.firstObject], @"retired request");
        self.stale++;
    } else {
        check([marker isEqual:self.second] && self.index < self.chain.count && !self.finishes
              && [request.URL isEqual:self.chain[self.index]] && action.navigationType == WKNavigationTypeOther,
              @"exact current request or server redirect");
        check(!self.index || self.starts == 1, @"no redirect before native start");
        self.index++;
        reply(WKNavigationActionPolicyAllow);
        return;
    }
    reply(WKNavigationActionPolicyCancel);
}
- (void)webView:(WKWebView *)view didStartProvisionalNavigation:(WKNavigation *)navigation {
    check(navigation == self.winner && ++self.starts == 1, @"only the second navigation starts");
}
- (void)webView:(WKWebView *)view didCommitNavigation:(WKNavigation *)navigation {
    check(navigation == self.winner && [view.URL isEqual:self.chain.lastObject] && ++self.commits == 1, @"only the final URL commits");
}
- (void)webView:(WKWebView *)view didFinishNavigation:(WKNavigation *)navigation {
    check(navigation == self.winner && ++self.finishes == 1, @"one finish");
}
@end

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 4 && atoi(argv[1]) > 0, @"expected loopback port and two synthetic labels");
    RequestAudit *audit = [RequestAudit new];
    NSString *base = [NSString stringWithFormat:@"http://127.0.0.1:%d", atoi(argv[1])];
    audit.chain = @[[NSURL URLWithString:[base stringByAppendingString:@"/start"]],
                    [NSURL URLWithString:[base stringByAppendingString:@"/hop"]],
                    [NSURL URLWithString:[base stringByAppendingString:@"/final"]]];
    audit.first = @(argv[2]);
    audit.second = @(argv[3]);
    WKWebViewConfiguration *config = [WKWebViewConfiguration new];
    config.websiteDataStore = WKWebsiteDataStore.nonPersistentDataStore;
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:config];
    view.navigationDelegate = audit;
    NSMutableURLRequest *request = [NSMutableURLRequest requestWithURL:audit.chain.firstObject];
    [NSURLProtocol setProperty:audit.first forKey:key inRequest:request];
    WKNavigation *old = [view loadRequest:request];
    [NSURLProtocol setProperty:audit.second forKey:key inRequest:request];
    audit.winner = [view loadRequest:request];
    check(old && audit.winner && old != audit.winner, @"two identical URLs, distinct native navigations");
    until(^BOOL{ return audit.finishes && !view.loading; }, @"replacement finished");
    check(audit.index == 3 && audit.stale == 1 && audit.commits == 1, @"one stale action and three accepted actions");
    [view evaluateJavaScript:@"location.assign('/start')" completionHandler:nil];
    until(^BOOL{ return audit.scripts && !view.loading; }, @"document replay cancelled");
    [view reload];
    until(^BOOL{ return audit.reloads && !view.loading; }, @"reload cancelled");
    check(audit.reloads == 1 && audit.scripts == 1 && audit.finishes == 1
          && [view.URL isEqual:audit.chain.lastObject] && !view.canGoBack, @"no replayed document");
    view.navigationDelegate = nil;
    return 0;
} }
