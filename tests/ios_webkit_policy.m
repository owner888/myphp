// Diagnostic only. A parsed content rule is not a website permission
// decision. No location call, device data, app bridge or external server.
#import <UIKit/UIKit.h>
#import <WebKit/WebKit.h>

static void check(BOOL ok, NSString *message) {
    if (!ok) { NSLog(@"FAIL: %@", message); exit(1); }
}
static void until(BOOL (^ready)(void)) {
    NSDate *limit = [NSDate dateWithTimeIntervalSinceNow:8];
    while (!ready()) {
        check(limit.timeIntervalSinceNow > 0, @"policy probe timed out; inconclusive");
        CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true);
    }
}

@interface HeaderAudit : NSObject <WKNavigationDelegate>
@property(nonatomic) BOOL finished, sawPolicy, sawCSP;
@end
@implementation HeaderAudit
- (void)webView:(WKWebView *)view decidePolicyForNavigationResponse:(WKNavigationResponse *)response
 decisionHandler:(void (^)(WKNavigationResponsePolicy))reply {
    NSHTTPURLResponse *http = (NSHTTPURLResponse *)response.response;
    check(response.forMainFrame && http.statusCode == 200, @"expected main document");
    self.sawPolicy = [[http valueForHTTPHeaderField:@"Permissions-Policy"] isEqual:@"geolocation=()"];
    self.sawCSP = [[http valueForHTTPHeaderField:@"Content-Security-Policy"] isEqual:@"script-src 'none'"];
    reply(WKNavigationResponsePolicyAllow);
}
- (void)webView:(WKWebView *)view didFinishNavigation:(WKNavigation *)navigation { self.finished = YES; }
@end

static void probe(NSURL *url, WKContentRuleList *rules, BOOL server) {
    WKWebViewConfiguration *config = [WKWebViewConfiguration new];
    config.websiteDataStore = WKWebsiteDataStore.nonPersistentDataStore;
    if (rules) [config.userContentController addContentRuleList:rules];
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:config];
    HeaderAudit *audit = [HeaderAudit new];
    view.navigationDelegate = audit;
    [view loadRequest:[NSURLRequest requestWithURL:url]];
    until(^BOOL{ return audit.finished && !view.loading; });
    __block NSArray *answer;
    [view evaluateJavaScript:@"[window.isSecureContext, window.marker === 1,"
       "getComputedStyle(document.querySelector('#match')).display === 'none',"
       "typeof document.permissionsPolicy, typeof document.featurePolicy]"
        completionHandler:^(id result, NSError *e) {
            check(!e && [result isKindOfClass:NSArray.class], @"host inspection failed");
            answer = result;
        }];
    until(^BOOL{ return answer != nil; });
    check([answer[0] boolValue], @"secure loopback context required");
    if (!rules) {
        check(audit.sawPolicy == server && audit.sawCSP == server && [answer[1] boolValue] != server
              && ![answer[2] boolValue], @"plain/server header controls");
    } else {
        check([answer[2] boolValue], @"positive control: WebKit applied the matching CSS rule");
    }
    NSLog(@"INFO: response policy %@ header=%d csp=%d inline=%d css=%d policyAPI=%@ featureAPI=%@",
        url.lastPathComponent, audit.sawPolicy, audit.sawCSP, [answer[1] boolValue],
        [answer[2] boolValue], answer[3], answer[4]);
}

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 3 && atoi(argv[1]) > 0, @"port and disposable directory");
    NSURL *base = [NSURL URLWithString:[NSString stringWithFormat:@"http://127.0.0.1:%d/", atoi(argv[1])]];
    probe([base URLByAppendingPathComponent:@"policy-plain"], nil, NO);
    probe([base URLByAppendingPathComponent:@"policy-server"], nil, YES);
    NSURL *directory = [NSURL fileURLWithPath:@(argv[2]) isDirectory:YES];
    WKContentRuleListStore *store = [WKContentRuleListStore storeWithURL:directory];
    NSString *source = @"[{\"trigger\":{\"url-filter\":\".*\"},\"action\":{\"type\":\"css-display-none\",\"selector\":\"#match\"}},"
        "{\"trigger\":{\"url-filter\":\".*\"},\"action\":{\"type\":\"modify-headers\",\"priority\":1,\"response-headers\":["
        "{\"header\":\"Permissions-Policy\",\"operation\":\"set\",\"value\":\"geolocation=()\"},"
        "{\"header\":\"Content-Security-Policy\",\"operation\":\"set\",\"value\":\"script-src 'none'\"}]}}]";
    __block WKContentRuleList *compiled = nil;
    __block BOOL replied = NO;
    [store compileContentRuleListForIdentifier:@"PolicyDiagnostic" encodedContentRuleList:source
        completionHandler:^(WKContentRuleList *list, NSError *error) {
            compiled = list;
            if (!list) NSLog(@"INFO: response policy rule unavailable: %@", error.localizedDescription);
            replied = YES;
        }];
    until(^BOOL{ return replied; });
    if (compiled) probe([base URLByAppendingPathComponent:@"policy-rule"], compiled, NO);
    puts("PASS: response policy controls inspected; no location requested or inferred");
    return 0;
} }