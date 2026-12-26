// The temporary header adapts only HTTPS to the two loopback test origins.
// Subresource requests are counted independently by the HTTP servers.
#import <UIKit/UIKit.h>
#import "LoopbackNavigation.h"
#import "../src/Platform/iOS/launcher/WebRules.h"

static void check(BOOL ok, NSString *message) {
    if (!ok) { NSLog(@"FAIL: %@", message); exit(1); }
}

static void until(BOOL (^ready)(void), NSString *name) {
    NSDate *deadline = [NSDate dateWithTimeIntervalSinceNow:6];
    while (!ready()) {
        check(deadline.timeIntervalSinceNow > 0, [@"timeout: " stringByAppendingString:name]);
        @autoreleasepool { CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true); }
    }
}

@interface FrameAudit : MyphpWebNavigation
@property(nonatomic) int allowed, denied;
@end
@implementation FrameAudit
- (void)webView:(WKWebView *)view decidePolicyForNavigationAction:(WKNavigationAction *)action
 decisionHandler:(void (^)(WKNavigationActionPolicy))reply {
    [super webView:view decidePolicyForNavigationAction:action decisionHandler:^(WKNavigationActionPolicy policy) {
        if (!action.targetFrame.mainFrame) {
            NSURL *url = action.request.URL;
            check(action.targetFrame && [url.path isEqual:@"/frame"], @"only the test frames navigate");
            if ([url.port isEqual:self.committed.port]) {
                check(policy == WKNavigationActionPolicyAllow, @"allow same origin frame");
                self.allowed++;
            } else {
                check(policy == WKNavigationActionPolicyCancel, @"deny cross origin frame");
                self.denied++;
            }
        }
        reply(policy);
    }];
}
@end

static WKContentRuleList *compile(NSString *identifier, NSString *source) {
    __block WKContentRuleList *compiled = nil;
    web_compile_rules(@"probe", identifier, source, ^(WKContentRuleList *list, NSString *error) {
        check(list != nil, error);
        compiled = list;
    });
    until(^BOOL{ return compiled != nil; }, @"rule compilation");
    return compiled;
}

static NSDictionary *run(WKWebView *view, NSString *script, NSDictionary *args) {
    __block NSDictionary *answer = nil;
    [view callAsyncJavaScript:script arguments:args inFrame:nil inContentWorld:WKContentWorld.pageWorld
            completionHandler:^(id result, NSError *error) {
        check(!error, error.description);
        answer = result;
    }];
    until(^BOOL{ return answer && !view.loading; }, @"resource checks");
    return answer;
}

// The three authorities can refer to the same computer. WebKit matches
// the URL, not the address that the resolver chooses for localhost.
static void hosts(WKWebView *view, NSString *script, NSNumber *port) {
    NSArray *names = @[@"127.0.0.1", @"[::1]", @"localhost"];
    NSDictionary *patterns = @{@"v4":@"127[.]0[.]0[.]1", @"v6":@"\\[::1\\]", @"name":@"localhost"};
    NSArray *labels = @[@"v4", @"v6", @"name"];
    for (NSString *phase in @[@"all", @"v4", @"v6", @"name", @"none"]) {
        if (![phase isEqual:@"all"]) {
            NSMutableArray *rules = [NSMutableArray arrayWithObject:
                @{@"trigger":@{@"url-filter":@"^http://"}, @"action":@{@"type":@"block"}}];
            if (patterns[phase]) {
                NSString *filter = [NSString stringWithFormat:@"^http://%@:%@/", patterns[phase], port];
                [rules addObject:@{@"trigger":@{@"url-filter":filter}, @"action":@{@"type":@"ignore-previous-rules"}}];
            }
            NSData *json = [NSJSONSerialization dataWithJSONObject:rules options:0 error:nil];
            NSString *source = [[NSString alloc] initWithData:json encoding:NSUTF8StringEncoding];
            web_set_rules(view, @[compile([@"hosts-" stringByAppendingString:phase], source)]);
        }
        NSDictionary *result = run(view, script, @{@"names":names, @"port":port, @"phase":phase});
        NSMutableArray *expected = [NSMutableArray array];
        for (NSUInteger i = 0; i < names.count; i++) {
            BOOL allowed = [phase isEqual:@"all"] || [phase isEqual:labels[i]];
            NSString *host = [NSString stringWithFormat:@"%@:%@", names[i], port];
            check([result[host] isEqual:(allowed ? @"loaded" : @"error")],
                  [NSString stringWithFormat:@"%@: %@", phase, result]);
            if (allowed) [expected addObject:host];
        }
        check([result[@"markers"] isEqual:expected], @"only permitted host scripts execute");
    }
}

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 6, @"expected two loopback ports, scenario, script and synthetic file");
    BOOL restricted = !strcmp(argv[3], "restricted");
    BOOL filtered = !strcmp(argv[3], "filtered");
    BOOL selective = !strcmp(argv[3], "selective");
    BOOL baseline = !strcmp(argv[3], "baseline");
    BOOL hostTest = !strcmp(argv[3], "hosts");
    check(restricted || filtered || selective || baseline || hostTest || !strcmp(argv[3], "control"), @"known scenario");
    NSURL *url = [NSURL URLWithString:[NSString stringWithFormat:@"http://127.0.0.1:%d/%s", atoi(argv[1]), argv[3]]];
    NSURL *other = [NSURL URLWithString:[NSString stringWithFormat:@"http://127.0.0.1:%d", atoi(argv[2])]];
    NSString *script = [NSString stringWithContentsOfFile:[NSString stringWithUTF8String:argv[4]]
                                                encoding:NSUTF8StringEncoding error:nil];
    NSURL *file = [NSURL fileURLWithPath:[NSString stringWithUTF8String:argv[5]]];
    check(script.length && [NSFileManager.defaultManager fileExistsAtPath:file.path], @"test inputs exist");

    FrameAudit *nav = [FrameAudit new];
    nav.isolated = YES;
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:[nav configurationWithBridge:nil]];
    [nav attach:view];
    WKContentRuleList *policy = nil;
    if (filtered || selective || hostTest) {
        g_rule_store = [WKContentRuleListStore storeWithURL:file.URLByDeletingLastPathComponent];
        check(g_rule_store != nil, @"temporary WebKit rule cache");
    }
    if (filtered || selective) {
        // No CSP. Pin the exception to the top URL or its exact test origin.
        NSString *source = [NSString stringWithFormat:
            @"[{\"trigger\":{\"url-filter\":\"^https?://\"},\"action\":{\"type\":\"block\"}},"
            "{\"trigger\":{\"url-filter\":\"^wss?://\"},\"action\":{\"type\":\"block\"}},"
            "{\"trigger\":{\"url-filter\":\"^http://127[.]0[.]0[.]1:%@/%@\"},\"action\":{\"type\":\"ignore-previous-rules\"}}]",
            url.port, filtered ? @"filtered$" : @""];
        policy = compile(filtered ? @"probe-document" : @"probe-origin", source);
        web_set_rules(view, @[policy]);
    }
    __block int commits = 0, finishes = 0;
    nav.send = ^(NSArray *event) {
        NSString *kind = event.firstObject;
        if ([kind isEqual:@"commit"]) commits++;
        else if ([kind isEqual:@"finish"]) finishes++;
        else check([kind isEqual:@"state"] || [kind isEqual:@"title"], kind);
    };
    if (hostTest) {
        [nav loadHTML:@"<!doctype html><title>Loopback</title><body>" base:nil inView:view];
        until(^BOOL{ return finishes && !view.loading; }, @"local document");
        hosts(view, script, url.port);
        check(commits == 1 && finishes == 1 && !nav.pending, @"unchanged local document");
        [nav detach:view];
        return 0;
    }
    check([nav loadURL:url inView:view] != nil, @"load main document");
    until(^BOOL{ return finishes && !view.loading; }, @"main frame");
    NSDictionary *answer = run(view, script, @{@"other":other.absoluteString, @"file":file.absoluteString,
        @"restricted":@(restricted), @"filtered":@(filtered), @"extra":@(selective || baseline), @"retry":@NO});
    until(^BOOL{ return restricted || nav.denied; }, @"frame decision");
    check([answer[@"local"] isEqual:@"error"], @"file read refused");
    if (filtered) {
        NSArray *blocked = @[@"error", @"error", @"error", @"error", @"error"];
        check([answer[@"same"] isEqual:blocked] && [answer[@"cross"] isEqual:blocked]
              && [answer[@"markers"] isEqual:@[]] && [answer[@"violations"] isEqual:@[]],
              @"native filtering without CSP");
        check(nav.allowed == 1 && nav.denied == 1, @"rules also blocked the frame allowed by navigation policy");
    } else if (selective) {
        check([answer[@"same"] isEqual:@[@7, @"loaded", @"fixture", @"fixture", @"error"]]
              && [answer[@"cross"] isEqual:@[@"error", @"error", @"error", @"error", @"error"]]
              && [answer[@"violations"] isEqual:@[]], @"origin exception excludes sockets and the other port");
        check(nav.allowed == 1 && nav.denied == 1, @"frame decisions unchanged");
    } else if (restricted) {
        NSArray *blocked = @[@"error", @"error", @"error", @"error", @"SecurityError"];
        check([answer[@"same"] isEqual:blocked] && [answer[@"cross"] isEqual:blocked]
              && [answer[@"markers"] isEqual:@[]], @"CSP blocked resources and script execution");
        NSCountedSet *reports = [NSCountedSet setWithArray:answer[@"violations"]];
        check([reports countForObject:@"frame-src"] == 2 && [reports countForObject:@"img-src"] == 2
              && [reports countForObject:@"script-src-elem"] == 2 && [reports countForObject:@"connect-src"] == 7,
              @"frame, image, script and connection violations");
        check(!nav.allowed && !nav.denied, @"CSP stopped frames before navigation policy");
    } else {
        check([answer[@"same"] isEqual:@[@7, @"loaded", @"fixture", @"fixture", @"error"]]
              && [answer[@"cross"] isEqual:@[@7, @"loaded", @"error", @"error", @"error"]],
              @"control resources and CORS");
        check([answer[@"violations"] isEqual:@[]], @"no control CSP");
        if (!baseline)
            check([answer[@"markers"] isEqual:@[url.port.stringValue, other.port.stringValue]], @"both control scripts executed");
        check(nav.allowed == 1 && nav.denied == 1, @"only same origin frame allowed");
    }
    if (baseline || selective) {
        NSString *a = url.port.stringValue, *b = other.port.stringValue;
        NSArray *markers = baseline ? @[a, b, a, b, a, a] : @[a, a, a, a];
        check([answer[@"redirects"] isEqual:@[@"loaded", baseline ? @"loaded" : @"error"]]
              && [answer[@"warm"] isEqual:@[@"loaded", @"loaded"]]
              && [answer[@"markers"] isEqual:markers], @"redirect and warm script execution");
    }
    if (selective) {
        // Do not navigate or purge caches. A second list must still apply
        // even though the first list excepts this exact origin.
        WKContentRuleList *deny = compile(@"probe-cache",
            @"[{\"trigger\":{\"url-filter\":\"/warm[.]js$\"},\"action\":{\"type\":\"block\"}}]");
        web_set_rules(view, @[policy, deny]);
        NSDictionary *blocked = run(view, script, @{@"retry":@YES});
        check([blocked[@"warm"] isEqual:@"error"] && [blocked[@"markers"] isEqual:@[]],
              @"no execution of newly denied warm script");
        web_set_rules(view, @[policy]);
        NSDictionary *allowed = run(view, script, @{@"retry":@YES});
        check([allowed[@"warm"] isEqual:@"loaded"] && [allowed[@"markers"] isEqual:@[url.port.stringValue]],
              @"script executes again when the additional block is removed");
    }
    check(commits == 1 && finishes == 1 && [nav.committed isEqual:url] && [view.URL isEqual:url]
          && !nav.pending, @"unchanged top document");
    [nav detach:view];
    return 0;
} }
