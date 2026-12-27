// One isolated view, two cacheable pages (same or different origins) and a new branch.
// Inspect synthetic page state; no scripts implement navigation or restoration.
#import <UIKit/UIKit.h>
#import "LoopbackNavigation.h"

static void check(BOOL ok, NSString *message) {
    if (!ok) { NSLog(@"FAIL: %@", message); exit(1); }
}

static void until(BOOL (^ready)(void), NSString *message) {
    NSDate *deadline = [NSDate dateWithTimeIntervalSinceNow:5];
    while (!ready()) {
        check(deadline.timeIntervalSinceNow > 0, message);
        // Like a UIKit event turn, drain temporary WebKit objects between callbacks.
        @autoreleasepool { CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true); }
    }
}

static id inspect(WKWebView *view, NSString *expr) {
    __block id result = nil;
    [view evaluateJavaScript:expr completionHandler:^(id value, NSError *error) {
        check(!error, error.description);
        result = value;
    }];
    until(^BOOL{ return result != nil; }, @"inspection completed");
    return result;
}

@interface HistoryDelegate : MyphpWebNavigation
@property(nonatomic) int denials;
@end
@implementation HistoryDelegate
- (void)webView:(WKWebView *)view shouldGoToBackForwardListItem:(WKBackForwardListItem *)item
 willUseInstantBack:(BOOL)instant completionHandler:(void (^)(BOOL))reply API_AVAILABLE(ios(26.0)) {
    [super webView:view shouldGoToBackForwardListItem:item willUseInstantBack:instant completionHandler:^(BOOL allow) {
        if (!allow) self.denials++;
        if (allow && instant && !web_origin(item.URL, self.committed)) {
            check(web_ios26() && !self.pending && self.starting && !self.historyContinuation
                  && [self.approved isEqual:item.URL], @"only the approved 26 continuation may use Instant Back");
        }
        reply(allow);
    }];
}
- (void)webView:(WKWebView *)view decidePolicyForNavigationAction:(WKNavigationAction *)action
 decisionHandler:(void (^)(WKNavigationActionPolicy))reply {
    [super webView:view decidePolicyForNavigationAction:action decisionHandler:^(WKNavigationActionPolicy policy) {
        if (policy == WKNavigationActionPolicyCancel) self.denials++;
        reply(policy);
    }];
}
@end

static void refused(WKWebView *view, HistoryDelegate *nav, BOOL forward, BOOL host) {
    NSURL *visible = nav.committed;
    int before = nav.denials;
    __block int policies = 0;
    __block NSArray *state = nil;
    __weak MyphpWebNavigation *weak = nav;
    nav.send = ^(NSArray *event) {
        check([event[0] isEqual:@"state"] || [event[0] isEqual:@"policy"], @"denial cannot publish a new document");
        if ([event[0] isEqual:@"policy"]) {
            check([event[6] boolValue], @"veto only the explicit history target");
            policies++;
            dispatch_async(dispatch_get_main_queue(), ^{ [weak decide:[event[1] intValue] allow:NO]; });
        } else {
            state = event;
        }
    };
    if (host) {
        check([nav traverse:view forward:forward] != nil, @"start history veto");
    } else {
        inspect(view, forward ? @"history.forward(); true" : @"history.back(); true");
    }
    until(^BOOL{ return nav.denials > before && !view.loading; }, @"history denied");
    if (!host) {
        check(!state && !policies && nav.denials == before + 1 && !nav.pending
              && [view.backForwardList.currentItem.URL isEqual:visible] && [view.URL isEqual:visible]
              && view.canGoBack == !forward && view.canGoForward == forward, @"script denied before any toolbar change");
        return;
    }
    // WebKit moves the cursor before action policy and rolls it back asynchronously.
    until(^BOOL{ return [view.backForwardList.currentItem.URL isEqual:visible]
        && [state isEqual:@[@"state", @NO, @(!forward), @(forward)]]; }, @"history cursor and toolbar restored");
    check(!nav.starting && !nav.historyItem && !nav.historyChecked && !nav.historyContinuation
          && !nav.pending && nav.denials == before + 1, @"one-shot grant cleared");
    check(!nav.departing && !nav.revisit, @"a denied traversal cannot schedule a scroll correction");
    check(policies == host && [nav.committed isEqual:visible] && [view.URL isEqual:visible], @"denial preserved document");
}

typedef NS_ENUM(int, Step) { Open, Back, Forward, Reload, Force };

static void visit(WKWebView *view, MyphpWebNavigation *nav, Step step, NSURL *url, BOOL back, BOOL forward) {
    BOOL cross = (step == Back || step == Forward) && !web_origin(url, nav.committed);
    __block int commits = 0, finishes = 0, policies = 0;
    __block BOOL loading = NO;
    __block NSArray *state = nil;
    __weak MyphpWebNavigation *weak = nav;
    nav.send = ^(NSArray *event) {
        NSString *kind = event[0];
        if ([kind isEqual:@"policy"]) {
            policies++;
            check([event[2] isEqual:url.absoluteString] && ![event[5] boolValue], @"requested history URL");
            check([event[4] boolValue] == (step == Reload || step == Force), @"reload classification");
            check([event[6] boolValue] == cross, @"only explicit cross-origin history gets a grant");
            dispatch_async(dispatch_get_main_queue(), ^{ [weak decide:[event[1] intValue] allow:YES]; });
        } else if ([kind isEqual:@"state"]) {
            loading |= [event[1] boolValue];
            state = event;
        } else if ([kind isEqual:@"commit"]) {
            check([event[1] isEqual:url.absoluteString], @"commit target");
            commits++;
        } else if ([kind isEqual:@"finish"]) {
            finishes++;
        } else {
            check([kind isEqual:@"title"], event.description);
        }
    };
    WKNavigation *navigation = nil;
    switch (step) {
        case Open: navigation = [nav loadURL:url inView:view]; break;
        case Back: navigation = [nav traverse:view forward:NO]; break;
        case Forward: navigation = [nav traverse:view forward:YES]; break;
        case Reload: navigation = [nav reload:view fromOrigin:NO]; break;
        case Force: navigation = [nav reload:view fromOrigin:YES]; break;
    }
    check(navigation != nil, @"navigation started");
    until(^BOOL{ return finishes && !view.loading && [view.title isEqual:url.path]; },
          [NSString stringWithFormat:@"history and title settled: %@", url.path]);
    until(^BOOL{ return !nav.revisit; }, @"scroll restoration resolved");
    check(!nav.waitingScroll && !nav.layoutReady && !nav.layoutKey, @"no stale geometry observer");
    check(commits == 1 && finishes == 1 && policies == (step == Open ? 0 : 1), @"one document lifecycle");
    check(loading && [state isEqual:@[@"state", @NO, @(back), @(forward)]], @"native toolbar snapshot");
    check(!nav.pending && !nav.starting && !nav.historyItem && !nav.historyChecked
          && !nav.historyContinuation && !nav.provisional && [nav.address isEqual:url.absoluteString],
          @"no pending navigation or stale address");
    check([nav.committed isEqual:url] && [view.URL isEqual:url] && [view.backForwardList.currentItem.URL isEqual:url],
          @"committed, visible and current history URLs agree");
    // The fixture has at most one entry on either side of the cursor.
    check(view.canGoBack == back && view.canGoForward == forward
          && view.backForwardList.backList.count == back && view.backForwardList.forwardList.count == forward,
          @"history cursor and length");
}

static void document(WKWebView *view, int offset, NSString *draft, int memory, BOOL restored) {
    // WebKit restores scrolling asynchronously, after the navigation callbacks.
    until(^BOOL{ return fabs(view.scrollView.contentOffset.y - offset) < 1; }, @"native scroll position");
    NSArray *expected = @[view.URL.path, @(offset), draft, @(memory), @(restored)];
    NSString *expr = @"[location.pathname, scrollY, document.querySelector('input').value, window.memory || 0, window.restored]";
    // A reload can report the old UIKit offset just before it resets to
    // zero. Require the DOM and native view to agree in the same turn.
    until(^BOOL{ return [inspect(view, expr) isEqual:expected] && fabs(view.scrollView.contentOffset.y - offset) < 1; },
          [NSString stringWithFormat:@"expected DOM and native offset %@", expected]);
    if (!restored && memory) {
        until(^BOOL{ return [inspect(view, @"window.settled === scrollY") boolValue]; }, @"page observed the exact scroll offset");
    }
}

// Check rendered CSS dimensions too: a cached process can report a new
// window width or pageZoom while its document is still laid out at the old size.
static void layoutReady(WKWebView *view, CGFloat zoom, BOOL centered) {
    CGFloat width = view.bounds.size.width, height = view.bounds.size.height;
    until(^BOOL{
        NSArray *layout = inspect(view, @"[document.documentElement.clientWidth, innerHeight, "
            "document.documentElement.scrollHeight, document.elementFromPoint(innerWidth/2,innerHeight/2)?.id, "
            "window.restored, window.memory, scrollY]");
        return fabs([layout[0] doubleValue] * zoom - width) < 2
            && fabs([layout[1] doubleValue] * zoom - height) < 2
            && fabs([layout[2] doubleValue] * zoom - view.scrollView.contentSize.height) < 2
            && (!centered || ([layout[3] isEqual:@"p12"] && [layout[4] isEqual:@YES] && [layout[5] isEqual:@12]
                && fabs([layout[6] doubleValue] * zoom - view.scrollView.contentOffset.y) < 2));
    }, [NSString stringWithFormat:@"article layout %.0fx%.0f at %.2f, centered=%d", width, height, zoom, centered]);
}

// Change the bounds or zoom while the article is in the back/forward cache.
// With uniform responsive sections, restoring the relative center keeps p12.
static void geometry(WKWebView *view, MyphpWebNavigation *nav, NSURL *one, NSURL *two) {
    NSURL *article = [NSURL URLWithString:@"/article" relativeToURL:two].absoluteURL;
    BOOL cross = !web_origin(one, two);
    view.frame = CGRectMake(0,0,1024,768);
    visit(view, nav, Open, one, NO, NO);
    visit(view, nav, Open, article, YES, NO);
    layoutReady(view, 1, NO);
    inspect(view, @"window.memory=12");
    const CGSize sizes[] = {{768,1024}, {420,800}, {1024,768}, {768,1024}, {1024,768}};
    for (int i = 0; i < 5; i++) {
        // Cross-origin page processes retain their own zoom. Zoom the
        // actual article before leaving it. Same-origin zoom changes while away.
        if (cross && i == 3) {
            view.pageZoom = 1.5;
            layoutReady(view, 1.5, NO);
        }
        inspect(view, @"window.settled=scrollY;document.getElementById('p12').scrollIntoView({block:'center'});true");
        until(^BOOL{ return [inspect(view, @"scrollY>0 && window.settled===scrollY && "
            "document.elementFromPoint(innerWidth/2,innerHeight/2)?.id==='p12'") boolValue]; }, @"reading section centered");
        visit(view, nav, Back, one, NO, YES);
        if (cross || i < 3) view.frame = (CGRect){{0,0}, sizes[i]};
        else view.pageZoom = i == 3 ? 1.5 : 1;
        [view layoutIfNeeded];
        visit(view, nav, Forward, article, YES, NO);
        CGFloat zoom = (i == 3 || (cross && i == 4)) ? 1.5 : 1;
        layoutReady(view, zoom, YES);
        check(!nav.waitingScroll && !nav.layoutReady, @"no lingering layout observer");
    }
}

// Use the same URL in every isolated view. The server independently checks
// the HttpOnly and script cookie headers for each real navigation.
static int cacheMisses;
static void storageValues(WKWebView *view, NSString *marker, BOOL write, BOOL reload) {
    __block NSArray *values = nil;
    [view callAsyncJavaScript:@"return await storage(marker)" arguments:@{@"marker": write ? marker : @""}
        inFrame:nil inContentWorld:WKContentWorld.pageWorld completionHandler:^(id result, NSError *error) {
            check(!error, error.description);
            values = result;
        }];
    until(^BOOL{ return values != nil; }, @"storage operations completed");
    NSString *cookie = marker.length ? [@"client=" stringByAppendingString:marker] : @"";
    check(values.count == 7 && [[values subarrayWithRange:NSMakeRange(0,4)] isEqual:@[cookie, marker, marker, marker]],
        [NSString stringWithFormat:@"expected storage '%@', got %@", marker, values]);
    if (!marker.length) {
        check(values[4] == NSNull.null && [values[5] isEqual:@0] && [values[6] isEqual:@0],
              @"new view inherited a cache or database");
    } else if (reload && values[4] == NSNull.null) {
        // Also observed with a plain nonpersistent WKWebView. A cache may
        // evict an entry; it must never yield another view's response.
        cacheMisses++;
    } else {
        check([values[4] isEqual:marker] && [values[5] isEqual:@1], @"wrong Cache Storage response");
    }
}

static WKWebView *fresh(MyphpWebNavigation *nav, NSURL *url, NSHashTable *objects, NSString *marker) {
    nav.isolated = YES;
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:[nav configurationWithBridge:nil]];
    WKWebsiteDataStore *store = view.configuration.websiteDataStore;
    check(store && !store.isPersistent && ![objects containsObject:store], @"fresh nonpersistent store");
    [objects addObject:view];
    [objects addObject:nav];
    [objects addObject:store];
    [nav attach:view];
    visit(view, nav, Open, url, NO, NO);
    storageValues(view, @"", NO, NO);
    storageValues(view, marker, YES, NO);
    return view;
}

static void released(NSHashTable *objects, NSUInteger live) {
    until(^BOOL{ @autoreleasepool { return objects.allObjects.count == live; } },
        [NSString stringWithFormat:@"expected %lu live WebKit objects across remaining views", (unsigned long)live]);
}

static void storage(NSURL *url) {
    NSHashTable *objects = NSHashTable.weakObjectsHashTable;
    @autoreleasepool {
        MyphpWebNavigation *b = [MyphpWebNavigation new];
        WKWebView *second;
        @autoreleasepool {
            MyphpWebNavigation *a = [MyphpWebNavigation new];
            WKWebView *first = fresh(a, url, objects, @"A");
            second = fresh(b, url, objects, @"B");
            storageValues(first, @"A", NO, NO);
            visit(first, a, Reload, url, NO, NO);
            storageValues(first, @"A", NO, YES);
            visit(second, b, Force, url, NO, NO);
            storageValues(second, @"B", NO, YES);
            [a detach:first];
        }
        // Reopen immediately; never wait for a cookie purge to isolate a tab.
        MyphpWebNavigation *c = [MyphpWebNavigation new];
        WKWebView *third;
        @autoreleasepool { third = fresh(c, url, objects, @"C"); }
        released(objects, 6);
        visit(third, c, Reload, url, NO, NO);
        storageValues(third, @"C", NO, YES);
        visit(second, b, Reload, url, NO, NO);
        storageValues(second, @"B", NO, YES);
        [b detach:second];
        [c detach:third];
    }
    released(objects, 0);
    @autoreleasepool {
        MyphpWebNavigation *d = [MyphpWebNavigation new];
        WKWebView *last = fresh(d, url, objects, @"D");
        visit(last, d, Force, url, NO, NO);
        storageValues(last, @"D", NO, YES);
        [d detach:last];
    }
    released(objects, 0);
    printf("INFO: Cache Storage misses after reload: %d/5 (retention not required for isolation)\n", cacheMisses);
}

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 3 || argc == 4, @"loopback ports");
    NSURL *base = [NSURL URLWithString:[NSString stringWithFormat:@"http://127.0.0.1:%d/", atoi(argv[1])]];
    if (argc == 4 && !strcmp(argv[3], "storage")) {
        storage([base URLByAppendingPathComponent:@"storage"]);
        return 0;
    }
    NSURL *one = [base URLByAppendingPathComponent:@"one"];
    BOOL cross = atoi(argv[1]) != atoi(argv[2]);
    NSURL *two = [NSURL URLWithString:[NSString stringWithFormat:@"http://%@:%d/two", cross ? @"localhost" : @"127.0.0.1", atoi(argv[2])]];
    HistoryDelegate *nav = [HistoryDelegate new];
    nav.isolated = YES;
    nav.scriptless = argc == 4 && !strcmp(argv[3], "static");
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:[nav configurationWithBridge:nil]];
    [nav attach:view];
    if (nav.scriptless) {
        visit(view, nav, Open, one, NO, NO);
        until(^BOOL{ return view.scrollView.contentSize.height > 2000; }, @"scriptless document laid out");
        // The address keyboard shortens the view without changing text wrapping.
        view.frame = CGRectMake(0,0,640,320);
        [view layoutIfNeeded];
        [view.scrollView setContentOffset:CGPointMake(0, 640) animated:NO];
        visit(view, nav, Open, two, YES, NO);
        check([nav.offsets objectForKey:view.backForwardList.backItem] != nil, @"remember the first scriptless departure");
        view.frame = CGRectMake(0,0,640,480);
        [view layoutIfNeeded];
        check([inspect(view, @"typeof window.restored") isEqual:@"undefined"], @"no site pageshow script");
        refused(view, nav, NO, YES);
        visit(view, nav, Back, one, NO, YES);
        until(^BOOL{ return fabs(view.scrollView.contentOffset.y - 640) < 1; }, @"scriptless first Back after address load");
        visit(view, nav, Forward, two, YES, NO);
        visit(view, nav, Reload, two, YES, NO);
        check([inspect(view, @"typeof window.restored") isEqual:@"undefined"], @"no site script after reload");
        [nav detach:view];
        return 0;
    }
    if (argc == 4) {
        check(!strcmp(argv[3], "geometry"), @"unknown history scenario");
        geometry(view, nav, one, two);
        [nav detach:view];
        check(!nav.offsets && !nav.revisit && !nav.waitingScroll, @"geometry teardown");
        return 0;
    }
    visit(view, nav, Open, one, NO, NO);
    inspect(view, @"window.memory=1;document.querySelector('input').value='alpha';scrollTo(0,640);true");
    document(view, 640, @"alpha", 1, NO);
    visit(view, nav, Open, two, YES, NO);
    check([nav.offsets objectForKey:view.backForwardList.backItem] != nil, @"host departure captured before traversal");
    if (cross) {
        // Exercise denials before editing so no extra actions delay Back.
        refused(view, nav, NO, NO);
        refused(view, nav, NO, YES);
    }
    inspect(view, @"window.memory=2;document.querySelector('input').value='beta';scrollTo(0,1280);true");
    document(view, 1280, @"beta", 2, NO);
    visit(view, nav, Back, one, NO, YES);
    document(view, 640, @"alpha", 1, YES);
    if (cross) {
        check(nav.restoredItem == view.backForwardList.currentItem,
              @"live cross-origin restoration can preserve the next reload without a prior correction");
        refused(view, nav, YES, NO);
        refused(view, nav, YES, YES);
    }
    visit(view, nav, Forward, two, YES, NO);
    document(view, 1280, @"beta", 2, YES);
    visit(view, nav, Reload, two, YES, NO);
    document(view, 1280, @"", 0, NO);
    visit(view, nav, Back, one, NO, YES);
    document(view, 640, @"alpha", 1, YES);
    visit(view, nav, Force, one, NO, YES);
    document(view, 640, @"", 0, NO);
    if (cross) {
        visit(view, nav, Forward, two, YES, NO);
        inspect(view, @"history.scrollRestoration='manual';window.memory=3;document.querySelector('input').value='manual';scrollTo(0,960);true");
        until(^BOOL{ return [inspect(view, @"scrollY===960 && window.settled===960") boolValue]; }, @"manual page scrolled");
        refused(view, nav, NO, YES);
        visit(view, nav, Back, one, NO, YES);
        until(^BOOL{ return [inspect(view, @"scrollY===640") boolValue]; }, @"the other document still scrolls automatically");
        visit(view, nav, Forward, two, YES, NO);
        check([inspect(view, @"history.scrollRestoration") isEqual:@"manual"], @"page owns scroll restoration");
        document(view, 0, @"manual", 3, YES);
        visit(view, nav, Back, one, NO, YES);
    }
    visit(view, nav, Open, [base URLByAppendingPathComponent:@"branch"], YES, NO);
    check([view.backForwardList.backItem.URL isEqual:one] && ![nav traverse:view forward:YES], @"new navigation prunes forward history");
    [nav detach:view];
    check(!nav.offsets && !nav.revisit, @"detaching clears scroll state");
    return 0;
} }
