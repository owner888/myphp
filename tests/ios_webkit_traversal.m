// Simulator only. Seed two different origins with local HTML, no server,
// then attach the production navigation delegate and exercise real history.
#import <UIKit/UIKit.h>
#import "../src/Platform/iOS/launcher/WebNavigation.h"

static void check(BOOL ok, NSString *message) {
    if (!ok) { NSLog(@"FAIL: %@", message); exit(1); }
}

static void until(BOOL (^ready)(void), NSString *label) {
    NSDate *end = [NSDate dateWithTimeIntervalSinceNow:5];
    while (!ready() && end.timeIntervalSinceNow > 0) {
        @autoreleasepool { CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true); }
    }
    check(ready(), label);
}

@interface TraversalAudit : MyphpWebNavigation
@property(nonatomic) int denials;
@end

@implementation TraversalAudit
- (void)webView:(WKWebView *)view shouldGoToBackForwardListItem:(WKBackForwardListItem *)item
 willUseInstantBack:(BOOL)instant completionHandler:(void (^)(BOOL))reply API_AVAILABLE(ios(26.0)) {
    check(item == view.backForwardList.backItem, @"exact adjacent item before movement");
    [super webView:view shouldGoToBackForwardListItem:item willUseInstantBack:instant completionHandler:^(BOOL allow) {
        check(!allow, @"unrequested history denied at the first decision");
        self.denials++;
        reply(allow);
    }];
}
- (void)webView:(WKWebView *)view decidePolicyForNavigationAction:(WKNavigationAction *)action
 decisionHandler:(void (^)(WKNavigationActionPolicy))reply {
    reply(WKNavigationActionPolicyCancel);
    check(NO, @"unexpected action after item refusal");
}
@end

int main(void) { @autoreleasepool {
    TraversalAudit *nav = [TraversalAudit new];
    nav.isolated = YES;
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:[nav configurationWithBridge:nil]];
    for (NSString *url in @[@"https://127.0.0.1:1/one", @"https://localhost:2/two"]) {
        [view loadSimulatedRequest:[NSURLRequest requestWithURL:[NSURL URLWithString:url]]
            responseHTMLString:@"<!doctype html><title>Test</title>"];
        until(^BOOL{ return !view.loading && [view.URL.absoluteString isEqual:url] && [view.title isEqual:@"Test"]; }, @"seed");
    }
    WKBackForwardListItem *current = view.backForwardList.currentItem;
    WKBackForwardListItem *previous = view.backForwardList.backItem;
    check(current && previous && !web_origin(current.URL, previous.URL), @"distinct origins");
    nav.committed = view.URL;
    nav.address = view.URL.absoluteString;
    nav.send = ^(NSArray *event) { check(NO, [@"unexpected page event: " stringByAppendingString:event[0]]); };
    [nav attach:view];
    check(!nav.historyPan && !view.allowsBackForwardNavigationGestures, @"off by default");
    [nav enableHistorySwipes];
    UIPanGestureRecognizer *pan = nav.historyPan;
    [nav enableHistorySwipes];
    check(pan && pan == nav.historyPan && pan.view == view && !view.allowsBackForwardNavigationGestures,
          @"one explicit gesture, not implicit WebKit traversal");
    check(![nav canSwipeIn:view], @"offscreen pages cannot swipe");
    check(!nav.showHistoryHosts && nav.historyViewport.clipsToBounds && view.superview == nav.historyViewport,
          @"one stationary viewport, host labels opt-in");
    NSURL *plain = [NSURL URLWithString:@"https://www.example.com/private-path"];
    check(!web_swipe_host(plain, NO) && [web_swipe_host(plain, YES) isEqual:@"www.example.com"],
          @"only a hostname, never private mode or path");
    for (NSString *s in @[@"http://example.org", @"https://user:pass@example.org/", @"https://example.org/?a=b",
                         @"https://example.org/#fragment", @"https://localhost/", @"https://x.local",
                         @"https://example.org:8443/", @"https://127.0.0.1/", @"https://xn--fsq.org/"]) {
        check(!web_swipe_host([NSURL URLWithString:s], YES), @"redact ineligible destination");
    }
    for (int i = 0; i < 24; ++i) {
        BOOL reduced = i % 3 == 2;
        nav.swipeSign = i % 2 ? 1 : -1;
        nav.historyCard = [[MyphpHistoryCard alloc] initWithBounds:view.bounds sign:nav.swipeSign
            host:web_swipe_host(plain, i % 2)];
        nav.historyCard.reduced = reduced;
        [nav.historyViewport insertSubview:nav.historyCard atIndex:0];
        [nav moveHistoryPage:160 duration:0];
        CABasicAnimation *slide = (CABasicAnimation *)[view.layer animationForKey:@"myphp.history"];
        check(nav.historyCard.accessibilityElementsHidden &&
              (reduced ? !slide : [slide.toValue doubleValue] == nav.swipeSign * 160) &&
              CGAffineTransformIsIdentity(view.transform) &&
              CGRectEqualToRect(nav.historyViewport.frame, CGRectMake(0,0,640,480)),
              @"motion stays within viewport; Reduce Motion keeps document still");
        if (i % 3 == 0) [nav cancelHistorySwipe];
        else if (i % 3 == 1) [nav finishHistorySwipe:YES]; // stale/offscreen
        else [nav supersede];
        check(!nav.historyCard && ![view.layer animationForKey:@"myphp.history"] && nav.historyViewport.subviews.count == 1 &&
              CGAffineTransformIsIdentity(view.transform) && view.backForwardList.currentItem == current,
              @"cancel, supersede and invalid completion remove the cover without moving history");
    }
    puts("PASS: 24 history covers, redaction, fixed clipping, reduced motion, cancellation and stale completion");
    check(!web_history_distance(800, 32, 0, 5000) && !web_history_distance(800, 424, 0, 0)
          && !web_history_distance(800, 500, 0, -900) && !web_history_distance(800, 500, 550, 0)
          && web_history_distance(800, 380, 10, 500), @"short, threshold, reversed, vertical and projected travel");
    if (!web_isolated_urls_available()) {
        check(![nav traverse:view forward:NO], @"an item alone cannot authorize an older host traversal");
    }
    for (NSString *script in @[@"history.back()", @"history.go(-1)"]) {
        int before = nav.denials;
        __block BOOL done = NO;
        [view evaluateJavaScript:script completionHandler:^(id value, NSError *error) {
            check(!error, error.description);
            done = YES;
        }];
        until(^BOOL{ return done && nav.denials > before; }, @"early history refusal");
        check(nav.denials == before + 1 && !view.loading && view.canGoBack && !view.canGoForward
              && view.backForwardList.currentItem == current && view.backForwardList.backItem == previous
              && [view.URL isEqual:current.URL] && !nav.pending, @"history cursor and document preserved");
    }
    if (@available(iOS 26, *)) {
        // The simulated entries above need normal loading. Also exercise
        // the Instant Back decision directly, without starting a request.
        __block int replies = 0;
        [nav webView:view shouldGoToBackForwardListItem:previous willUseInstantBack:YES
            completionHandler:^(BOOL allow) { check(!allow, @"no implicit instant restoration"); replies++; }];
        check(replies == 1 && nav.denials == 3, @"one instant decision");
    }
    nav.historyCard = [[MyphpHistoryCard alloc] initWithBounds:view.bounds sign:1 host:nil];
    [nav.historyViewport insertSubview:nav.historyCard atIndex:0];
    [nav moveHistoryPage:200 duration:.25];
    [nav detach:view];
    check(!nav.historyViewport && !nav.historyCard && !view.superview && ![view.layer animationForKey:@"myphp.history"] && CGAffineTransformIsIdentity(view.transform),
          @"no hidden sibling, viewport or transform survives teardown");
    check(!pan.view && !nav.historyPan && !pan.delegate, @"swipe removed on teardown");
    puts("PASS: script history refused before cursor, toolbar or navigation action");
    return 0;
} }
