// Real WebKit delegate ordering; only this test build accepts the fixture's
// two HTTP ports. The 26 lane checks action metadata plus native start.
#import <UIKit/UIKit.h>
#import "LoopbackNavigation.h"

static void check(BOOL ok, NSString *message) {
    if (!ok) { NSLog(@"FAIL: %@", message); exit(1); }
}

// Observe WebKit's real response and terminal callbacks without supplying policy.
@interface Responses : MyphpWebNavigation
@property(nonatomic) int blocked;
@property(nonatomic) int interruptions;
@property(nonatomic, weak) WKNavigation *lastCommit;
@property(nonatomic, weak) WKNavigation *lastInterruption;
@end
@implementation Responses
- (void)webView:(WKWebView *)view didCommitNavigation:(WKNavigation *)navigation {
    self.lastCommit = navigation;
    [super webView:view didCommitNavigation:navigation];
}
- (void)webView:(WKWebView *)view decidePolicyForNavigationResponse:(WKNavigationResponse *)response
 decisionHandler:(void (^)(WKNavigationResponsePolicy))reply {
    NSString *path = response.response.URL.path;
    BOOL attachment = [path isEqual:@"/attachment"];
    BOOL binary = [path isEqual:@"/binary"];
    check(response.forMainFrame && response.canShowMIMEType == !binary, @"real MIME classification");
    [super webView:view decidePolicyForNavigationResponse:response decisionHandler:^(WKNavigationResponsePolicy policy) {
        if (attachment || binary) {
            check(policy == WKNavigationResponsePolicyCancel, @"no download conversion or document");
            self.blocked++;
        } else {
            check(policy == WKNavigationResponsePolicyAllow, @"ordinary and inline HTML allowed");
        }
        reply(policy);
    }];
}
- (void)webView:(WKWebView *)view didFailProvisionalNavigation:(WKNavigation *)navigation withError:(NSError *)error {
    self.lastInterruption = navigation;
    self.interruptions++;
    [super webView:view didFailProvisionalNavigation:navigation withError:error];
}
@end

// Inspect the existing document only. The fixture installs no policy scripts.
static void marker(WKWebView *view, BOOL set) {
    __block BOOL done = NO;
    NSString *expr = set ? @"document.documentElement.dataset.mark = 'original'" : @"document.documentElement.dataset.mark";
    [view evaluateJavaScript:expr completionHandler:^(id result, NSError *error) {
        check(!error && [result isEqual:@"original"], @"retained DOM");
        done = YES;
    }];
    NSDate *deadline = [NSDate dateWithTimeIntervalSinceNow:3];
    while (!done && deadline.timeIntervalSinceNow > 0) CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true);
    check(done, @"DOM inspection completed");
}

static void load(WKWebView *view, Responses *nav, NSURL *url, NSURL *expected, NSArray *hops) {
    nav.blocked = nav.interruptions = 0;
    BOOL download = [@[@"/download", @"/attachment", @"/binary"] containsObject:url.path];
    __block int commits = 0, finishes = 0, failures = 0;
    __block BOOL loading = NO;
    NSMutableArray *policy = [NSMutableArray array];
    __weak MyphpWebNavigation *weak = nav;
    nav.send = ^(NSArray *event) {
        NSString *kind = event[0];
        if ([kind isEqual:@"policy"]) {
            NSURL *candidate = [NSURL URLWithString:event[2]];
            check([event[5] boolValue], @"server hop belongs to the active provisional navigation");
            [policy addObject:candidate.path];
            dispatch_async(dispatch_get_main_queue(), ^{
                [weak decide:[event[1] intValue] allow:![candidate.path isEqual:@"/vetoed"]];
            });
        }
        if ([kind isEqual:@"state"]) loading |= [event[1] boolValue];
        if ([kind isEqual:@"commit"]) commits++;
        if ([kind isEqual:@"finish"]) finishes++;
        if ([kind isEqual:@"fail"]) {
            failures++;
            if (download) {
                NSString *path = [url.path isEqual:@"/binary"] ? @"/binary" : @"/attachment";
                NSURL *target = [NSURL URLWithString:path relativeToURL:url];
                check([event[2] integerValue] == NSURLErrorBadServerResponse && [event[1] isEqual:target.absoluteString],
                      @"report only the policy failure at the final response URL");
            }
        }
        check(![kind isEqual:@"gone"] && ![kind isEqual:@"address"], @"no process loss or provisional address");
    };
    NSURL *previous = nav.committed;
    WKBackForwardListItem *item = view.backForwardList.currentItem;
    check([nav loadURL:url inView:view] != nil, @"load started");
    NSDate *deadline = [NSDate dateWithTimeIntervalSinceNow:8];
    while ((view.loading || !(finishes || failures) || (download && !nav.interruptions)) && deadline.timeIntervalSinceNow > 0) {
        CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true);
    }
    NSLog(@"%@ hops %@ commit %d finish %d fail %d", url.path, [policy componentsJoinedByString:@","], commits, finishes, failures);
    check(loading && !view.loading && !nav.pending && !nav.provisional, @"navigation settled");
    check([policy isEqual:hops], @"only eligible hops reach the host");
    check(expected ? (commits == 1 && finishes == 1 && !failures) : (!commits && !finishes && failures == 1),
          @"exactly one terminal result");
    if (download) {
        check(nav.blocked == 1 && nav.interruptions == 1, @"one cancellation followed by WebKit interruption");
        check(view.backForwardList.currentItem == item, @"no new history item");
        marker(view, NO);
    }
    NSURL *visible = expected ?: previous;
    check([nav.committed isEqual:visible] && [view.URL isEqual:visible] && [view.backForwardList.currentItem.URL isEqual:visible],
          @"only the accepted final URL changes the page and history");
}

static void until(BOOL (^ready)(void), NSString *label) {
    NSDate *deadline = [NSDate dateWithTimeIntervalSinceNow:8];
    while (!ready() && deadline.timeIntervalSinceNow > 0) CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true);
    check(ready(), label);
}

static void replace(WKWebView *view, Responses *nav, NSURL *old, NSURL *next, NSString *received) {
    NSURL *previous = nav.committed;
    BOOL pending = [old.path isEqual:@"/pending"];
    BOOL rejected = [next.path isEqual:@"/attachment"];
    NSURL *winner = [next.path isEqual:@"/next"] ? [next.URLByDeletingLastPathComponent URLByAppendingPathComponent:@"winner"] : next;
    NSMutableArray *commits = [NSMutableArray array];
    __block int failures = 0, finishes = 0;
    nav.send = ^(NSArray *event) {
        NSString *kind = event[0];
        if ([kind isEqual:@"policy"]) check(pending && [event[5] boolValue], @"only expected redirect actions");
        if ([kind isEqual:@"commit"]) [commits addObject:event[1]];
        if ([kind isEqual:@"fail"]) {
            failures++;
            check(rejected && [event[1] isEqual:next.absoluteString] && [event[2] integerValue] == NSURLErrorBadServerResponse,
                  @"no superseded error; report a genuine replacement failure");
        }
        if ([kind isEqual:@"finish"]) finishes++;
        check(![kind isEqual:@"gone"] && ![kind isEqual:@"address"], @"no transient address or process loss");
    };
    WKNavigation *first = [nav loadURL:old inView:view];
    check(first != nil, @"first navigation");
    if (pending) {
        until(^BOOL{ return nav.pending != nil; }, @"await first policy");
        check([nav.candidate.path isEqual:@"/retired"], @"first redirect held");
    } else if (received) {
        until(^BOOL{ return [NSFileManager.defaultManager fileExistsAtPath:received]; }, @"first GET reached server");
    }
    NSString *oldLabel = nav.requestLabel ?: nav.provisionalLabel;
    check((oldLabel != nil) == web_ios26(), @"label scoped to the iOS 26 command");
    int ticket = nav.ticket;
    WKNavigation *second = [nav loadURL:next inView:view];
    check(second && second != first && ![oldLabel isEqual:nav.requestLabel], @"separate navigations");
    if (pending && !rejected) {
        until(^BOOL{ return nav.pending && nav.ticket != ticket; }, @"replacement policy");
        [nav decide:ticket allow:YES];
        check(nav.pending && [nav.candidate isEqual:winner], @"late reply cannot authorize the next hop");
        [nav decide:nav.ticket allow:YES];
    }
    until(^BOOL{
        return !view.loading && (finishes || failures) && (!rejected || nav.lastInterruption == second);
    }, @"replacement settled");
    check(!nav.pending && !nav.provisional && !nav.starting && !nav.requested
          && !nav.requestLabel && !nav.provisionalLabel, @"no pending navigation or command metadata");
    if (rejected) {
        check(failures == 1 && !finishes && !commits.count && [nav.committed isEqual:previous] && [view.URL isEqual:previous],
              @"failed replacement preserves the previous page");
        marker(view, NO);
        return;
    }
    check(nav.lastCommit == second, @"WebKit committed the second navigation even for identical URLs");
    check([commits isEqual:@[winner.absoluteString]] && finishes == 1 && !failures, @"only winner emits a terminal event");
    check([nav.committed isEqual:winner] && [view.URL isEqual:winner] && [view.backForwardList.backItem.URL isEqual:previous],
          @"only winner enters history");
}

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 4, @"loopback ports and server signal");
    NSURL *a = [NSURL URLWithString:[NSString stringWithFormat:@"http://127.0.0.1:%d/", atoi(argv[1])]];
    NSURL *b = [NSURL URLWithString:[NSString stringWithFormat:@"http://127.0.0.1:%d/", atoi(argv[2])]];
    Responses *nav = [Responses new];
    nav.isolated = YES;
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:[nav configurationWithBridge:nil]];
    [nav attach:view];
    NSArray *chain = @[@"/hop", @"/final"];
    load(view, nav, [a URLByAppendingPathComponent:@"start"], [a URLByAppendingPathComponent:@"final"], chain);
    marker(view, YES);
    load(view, nav, [a URLByAppendingPathComponent:@"cross"], nil, @[@"/turn"]);
    load(view, nav, [b URLByAppendingPathComponent:@"return"], nil, @[]);
    load(view, nav, [a URLByAppendingPathComponent:@"veto"], nil, @[@"/vetoed"]);
    load(view, nav, [a URLByAppendingPathComponent:@"download"], nil, @[@"/attachment"]);
    load(view, nav, [a URLByAppendingPathComponent:@"attachment"], nil, @[]);
    load(view, nav, [a URLByAppendingPathComponent:@"binary"], nil, @[]);
    NSURL *inlinePage = [a URLByAppendingPathComponent:@"inline"];
    load(view, nav, inlinePage, inlinePage, @[]);
    load(view, nav, [b URLByAppendingPathComponent:@"start"], [b URLByAppendingPathComponent:@"final"], chain);
    marker(view, YES);
    replace(view, nav, [a URLByAppendingPathComponent:@"pending"], [b URLByAppendingPathComponent:@"attachment"], nil);
    replace(view, nav, [a URLByAppendingPathComponent:@"pending"], [b URLByAppendingPathComponent:@"next"], nil);
    replace(view, nav, [a URLByAppendingPathComponent:@"slow"], [b URLByAppendingPathComponent:@"fresh"],
            [NSString stringWithUTF8String:argv[3]]);
    replace(view, nav, [a URLByAppendingPathComponent:@"immediate"], [b URLByAppendingPathComponent:@"last"], nil);
    NSURL *same = [a URLByAppendingPathComponent:@"repeat"];
    replace(view, nav, same, same, nil);
    // WebKit retains NSURLProtocol properties on a reload. A committed
    // command is spent: the host must still be able to veto the reload.
    __block int reloads = 0;
    __weak MyphpWebNavigation *weak = nav;
    nav.send = ^(NSArray *event) {
        if ([event[0] isEqual:@"state"] || [event[0] isEqual:@"title"]) return;
        check([event[0] isEqual:@"policy"] && [event[4] boolValue] && ![event[5] boolValue]
              && [event[2] isEqual:same.absoluteString], [event componentsJoinedByString:@":"]);
        reloads++;
        dispatch_async(dispatch_get_main_queue(), ^{ [weak decide:[event[1] intValue] allow:NO]; });
    };
    [nav reload:view fromOrigin:NO];
    until(^BOOL{ return reloads && !view.loading && !nav.pending; }, @"reload veto settled");
    check(reloads == 1 && [view.URL isEqual:same], @"no new commit on veto");
    nav.allowsCrossOriginRedirects = YES;
    load(view, nav, [a URLByAppendingPathComponent:@"away-veto"], nil, @[@"/vetoed"]);
    load(view, nav, [a URLByAppendingPathComponent:@"cross"], [b URLByAppendingPathComponent:@"other"],
         @[@"/turn", @"/other"]);
    load(view, nav, [b URLByAppendingPathComponent:@"return"], [a URLByAppendingPathComponent:@"old"], @[@"/old"]);
    [nav detach:view];
    return 0;
} }
