#import <WebKit/WebKit.h>

#if TARGET_OS_IOS
#import "LocationAccess.h"
#import "WebFind.h"
#import "WebIcon.h"
#import "WebSwipe.h"
#import "WebUpload.h"
#import "WebDownload.h"
typedef struct {
    CGFloat y;
    CGFloat zoom;
    CGFloat pageZoom;
    CGSize viewport;
    CGSize content;
    UIEdgeInsets insets;
} MyphpHistoryOffset;
#endif

// Owned by the launcher, not by a web document. WebKit holds delegates weakly.
// Only the isolated view uses our navigation and UI delegates; trusted app
// frontends keep their existing bridge and WebKit defaults.
@interface MyphpWebNavigation : NSObject <WKNavigationDelegate, WKUIDelegate>
@property(nonatomic, copy) void (^send)(NSArray *event);
@property(nonatomic) BOOL isolated;
@property(nonatomic) BOOL scriptless;
@property(nonatomic) BOOL stopped;
@property(nonatomic) BOOL terminated;
@property(nonatomic) BOOL recoveryLoading;
@property(nonatomic) NSUInteger processGeneration;
@property(nonatomic, weak) WKNavigation *active;
@property(nonatomic, copy) NSURL *requested;
@property(nonatomic, copy) NSURL *approved;
@property(nonatomic, strong) WKNavigation *provisional;
@property(nonatomic, copy) NSURL *provisionalOrigin;
@property(nonatomic) BOOL allowsCrossOriginRedirects;
@property(nonatomic, weak) WKNavigation *redirectCommand;
@property(nonatomic) NSUInteger originChanges;
@property(nonatomic) BOOL allowsFormReturn;
@property(nonatomic) NSUInteger formReturnLimit;
@property(nonatomic) NSUInteger formsLeft;
@property(nonatomic) BOOL allowsCrossOriginFrames;
@property(nonatomic) BOOL allowsSameOriginDownloadRedirects;
@property(nonatomic, copy) NSURL *entryOrigin;
@property(nonatomic, copy) NSURL *returnOrigin;
@property(nonatomic, weak) WKNavigation *returnCommand;
@property(nonatomic, strong) WKNavigation *starting;
@property(nonatomic, copy) NSString *requestLabel;
@property(nonatomic, copy) NSString *provisionalLabel;
@property(nonatomic, strong) WKBackForwardListItem *historyItem;
@property(nonatomic) BOOL historyChecked;
@property(nonatomic, strong) WKBackForwardListItem *historyContinuation;
@property(nonatomic, strong) NSMapTable<WKBackForwardListItem *, NSValue *> *offsets;
@property(nonatomic, strong) WKNavigation *revisit;
#if TARGET_OS_IOS
@property(nonatomic, strong) MyphpWebFind *find;
@property(nonatomic) BOOL faviconRequests;
@property(nonatomic) BOOL allowsFileUploads;
@property(nonatomic, weak) WKWebView *mediaView;
@property(nonatomic) int mediaDocument;
@property(nonatomic) int mediaPrompts;
@property(nonatomic, copy) NSArray<NSString *> *repostLabels;
@property(nonatomic, copy) NSArray<NSString *> *linkLabels;
@property(nonatomic) NSUInteger linkGeneration;
@property(nonatomic, copy) NSDictionary<NSString *, NSString *> *contentModes;
@property(nonatomic) BOOL repost;
@property(nonatomic, strong) UIAlertController *repostAlert;
@property(nonatomic, strong) MyphpWebUpload *upload;
@property(nonatomic, strong) MyphpWebDownload *download;
@property(nonatomic, strong) NSURL *downloadOffer;
@property(nonatomic, weak) WKNavigation *pdfResponse;
@property(nonatomic) BOOL showingPDF;
@property(nonatomic, weak) UIPrintInteractionController *printer;
@property(nonatomic) NSUInteger iconGeneration;
@property(nonatomic, strong) UIScrollView *waitingScroll;
@property(nonatomic, copy) NSString *layoutKey;
@property(nonatomic, weak) WKNavigation *repairReload;
@property(nonatomic, copy) void (^layoutReady)(void);
#endif
@property(nonatomic, weak) WKBackForwardListItem *departing;
@property(nonatomic, weak) WKBackForwardListItem *revisitItem;
@property(nonatomic, weak) WKBackForwardListItem *restoredItem;
@property(nonatomic, strong) NSHashTable<WKNavigation *> *retired;
@property(nonatomic, copy) NSURL *committed;
@property(nonatomic, copy) NSString *address;
@property(nonatomic, strong) NSNumber *secureContent;
@property(nonatomic) int ticket;
@property(nonatomic, copy) void (^pending)(WKNavigationActionPolicy);
@property(nonatomic, copy) NSURL *candidate;
@end

#if TARGET_OS_IOS
@class MyphpWebPopup;
@interface MyphpWebNavigation () <UIGestureRecognizerDelegate>
@property(nonatomic, strong) MyphpWebPopup *popup;
@property(nonatomic) int popupContext;
@property(nonatomic) NSTimeInterval popupDeadline;
- (void)closePopup;
@property(nonatomic, strong) UITapGestureRecognizer *pressObserver;
@property(nonatomic, strong) UIPanGestureRecognizer *historyPan;
@property(nonatomic, weak) WKBackForwardListItem *swipeFrom;
@property(nonatomic, weak) WKBackForwardListItem *swipeTo;
@property(nonatomic, copy) NSURL *swipeDestination;
@property(nonatomic) CGRect swipeFrame;
@property(nonatomic) BOOL swipeForward;
@property(nonatomic) CGFloat swipeSign;
@property(nonatomic) int swipeTicket;
@property(nonatomic) BOOL showHistoryHosts;
@property(nonatomic, strong) UIView *historyViewport;
@property(nonatomic, strong) MyphpHistoryCard *historyCard;
@property(nonatomic, strong) UIViewPropertyAnimator *swipeAnimator;
@property(nonatomic, strong) WKNavigation *swipeNavigation;
- (WKNavigation *)traverse:(WKWebView *)view forward:(BOOL)forward;
@end
#endif

// Standard mode requires the public per-origin location decision callback.
// A newer SDK cannot add that callback to an older WebKit.
#if TARGET_OS_IOS
static BOOL web_isolated_urls_available(void) {
#if __IPHONE_OS_VERSION_MAX_ALLOWED >= 270000
    if (@available(iOS 27.0, *)) return YES;
#endif
    return NO;
}
#endif

// NSURLProtocol properties are local metadata, not HTTP fields. On 26
// they narrow the action to a pending native command, never authorize a
// URL on their own. Keep the OS/SDK and permission gates independent.
static NSString *const web_request_key = @"myphp.navigation.request";
static BOOL web_ios26(void) {
#if TARGET_OS_IOS && __IPHONE_OS_VERSION_MAX_ALLOWED >= 260000
    if (@available(iOS 27.0, *)) return NO;
    if (@available(iOS 26.0, *)) return YES;
#endif
    return NO;
}

#if TARGET_OS_IOS
// Only a host that explicitly delegates geolocation to the system, has
// no location declarations and holds no grant may opt in on iOS 26.
// Never extend the 27-only media, popup or form-return capabilities.
static BOOL web_ios26_system_location(void) {
    return web_ios26() && NSBundle.mainBundle.infoDictionary[@"MyPHPWebKitSystemLocationOnIOS26"] == (__bridge id)kCFBooleanTrue
        && location_undeclared_and_ungranted();
}

static BOOL web_ios26_urls(BOOL scriptless) {
    return scriptless ? web_ios26() : web_ios26_system_location();
}
#endif

static BOOL web_https(NSURL *url) {
    return [url.scheme.lowercaseString isEqualToString:@"https"] && url.host.length && !url.user && !url.password;
}

// iOS 26 can escape the literal fragment delimiter of an opaque URL in
// absoluteString. The original URL bytes distinguish '#' from a real '%23'.
// Never percent-decode the address or change the HTTPS origin predicate.
static NSString *web_blank_address(NSURL *url) {
    if (url.baseURL || ![url.scheme isEqualToString:@"about"]) return nil;
    NSString *address = [[NSString alloc] initWithData:url.dataRepresentation encoding:NSUTF8StringEncoding];
    return [address isEqualToString:@"about:blank"] || [address hasPrefix:@"about:blank#"] ? address : nil;
}

static BOOL web_blank(NSURL *url) {
    return web_blank_address(url) != nil;
}

static BOOL web_origin(NSURL *url, NSURL *origin) {
    if (web_blank(origin)) return web_blank(url);
    return web_https(url) && web_https(origin) && [url.host.lowercaseString isEqualToString:origin.host.lowercaseString]
        && [(url.port ?: @443) isEqual:(origin.port ?: @443)];
}

static BOOL web_response(NSURLResponse *response, BOOL displayable, NSURL *origin) {
    if (!displayable || !web_origin(response.URL, origin)) return NO;
    if (![response isKindOfClass:NSHTTPURLResponse.class]) return YES;
    NSString *value = [(NSHTTPURLResponse *)response valueForHTTPHeaderField:@"Content-Disposition"];
    return ![[value.lowercaseString stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet] hasPrefix:@"attachment"];
}

#if TARGET_OS_IOS
@interface MyphpWebPopup : MyphpWebNavigation <UIAdaptivePresentationControllerDelegate>
@property(nonatomic, weak) MyphpWebNavigation *owner;
@property(nonatomic, strong) UINavigationController *panel;
@property(nonatomic, strong) NSURL *source;
@end
#endif

@implementation MyphpWebNavigation
- (WKWebViewConfiguration *)configurationWithBridge:(id<WKScriptMessageHandler>)bridge {
    return [self configurationWithBridge:bridge session:nil];
}
- (WKWebViewConfiguration *)configurationWithBridge:(id<WKScriptMessageHandler>)bridge session:(WKWebsiteDataStore *)store {
    WKWebViewConfiguration *config = [WKWebViewConfiguration new];
    if (self.isolated) {
        config.websiteDataStore = store && !store.isPersistent ? store : WKWebsiteDataStore.nonPersistentDataStore;
        config.preferences.javaScriptCanOpenWindowsAutomatically = NO;
        if (self.scriptless) config.defaultWebpagePreferences.allowsContentJavaScript = NO;
    } else if (bridge) {
        [config.userContentController addScriptMessageHandler:bridge name:@"myphp"];
    }
    return config;
}
- (NSArray *)keys {
    if (!self.isolated) return @[@"loading", @"canGoBack", @"canGoForward"];
    NSArray *keys = @[@"loading", @"canGoBack", @"canGoForward", @"title", @"URL", @"hasOnlySecureContent", @"serverTrust"];
#if TARGET_OS_IOS
    if (web_isolated_urls_available() && !self.scriptless)
        return [keys arrayByAddingObjectsFromArray:@[@"cameraCaptureState", @"microphoneCaptureState"]];
#endif
    return keys;
}
#if TARGET_OS_IOS
// Project 100 ms ahead, with Chromium iOS's minimum travel and 53% commit threshold.
static BOOL web_history_distance(CGFloat width, CGFloat inward, CGFloat vertical, CGFloat velocity) {
    return width > 40 && inward > MAX(32, fabs(vertical)) && inward + velocity * 0.1 > width * 0.53;
}

// The page edge can be in the middle of a split window. An implicit
// WebKit gesture would move the cursor without the host traversal token.
- (void)enableHistorySwipes {
    WKWebView *view = self.mediaView;
    if (!self.isolated || !view || self.historyPan) return;
    // Keep placement, hit testing and pan coordinates stationary in a split
    // window. Only the live child moves, clipped to its own viewport.
    UIView *viewport = [[UIView alloc] initWithFrame:view.frame];
    viewport.clipsToBounds = YES;
    viewport.hidden = view.hidden;
    [view.superview insertSubview:viewport belowSubview:view];
    [viewport addSubview:view];
    view.frame = viewport.bounds;
    self.historyViewport = viewport;
    UIPanGestureRecognizer *pan = [[UIPanGestureRecognizer alloc] initWithTarget:self action:@selector(historyPanChanged:)];
    pan.maximumNumberOfTouches = 1;
    pan.allowedTouchTypes = @[@(UITouchTypeDirect)];
    pan.delegate = self;
    [view addGestureRecognizer:pan];
    [view.scrollView.panGestureRecognizer requireGestureRecognizerToFail:pan];
    self.historyPan = pan;
}

- (void)cancelHistorySwipe {
    self.swipeFrom = nil;
    self.swipeTo = nil;
    self.swipeDestination = nil;
    self.swipeNavigation = nil;
    if (self.swipeAnimator.state == UIViewAnimatingStateActive) [self.swipeAnimator stopAnimation:YES];
    self.swipeAnimator = nil;
    if (self.historyCard) {
        [self.mediaView.layer removeAnimationForKey:@"myphp.history"];
        [self.historyCard removeFromSuperview];
        self.historyCard = nil;
    }
}

- (BOOL)canSwipeIn:(WKWebView *)view {
    UIScrollView *scroll = view.scrollView;
    return view && view == self.historyPan.view && view.window.isKeyWindow && !view.hidden
        && view.window.windowScene.activationState == UISceneActivationStateForegroundActive
        && !view.window.rootViewController.presentedViewController
        && !self.terminated && !self.stopped && !self.pending && !self.provisional && !self.starting
        && !self.repost && !self.upload && !self.mediaPrompts && !view.loading
        && !scroll.zooming && !scroll.decelerating && scroll.zoomScale <= scroll.minimumZoomScale + 0.001
        && web_https(self.committed) && [view.URL.absoluteString isEqual:self.address];
}

- (BOOL)startHistorySwipe:(UITouch *)touch {
    WKWebView *view = self.mediaView;
    if (self.historyCard) return NO;
    [self cancelHistorySwipe];
    CGFloat x = [touch locationInView:view].x;
    CGFloat width = CGRectGetWidth(view.bounds);
    if (width <= 40 || (x > 20 && x < width - 20) || ![self canSwipeIn:view]) return NO;
    // Leave horizontally scrollable content (including nested carousels)
    // and zoomed documents entirely to WebKit.
    for (UIView *v = touch.view; v && v != view; v = v.superview) {
        if (![v isKindOfClass:UIScrollView.class]) continue;
        UIScrollView *scroll = (UIScrollView *)v;
        if (scroll.scrollEnabled && (scroll.alwaysBounceHorizontal ||
            scroll.contentSize.width > CGRectGetWidth(scroll.bounds) + 1)) return NO;
    }
    self.swipeSign = x > width / 2 ? -1 : 1;
    BOOL forward = (self.swipeSign < 0) != (view.effectiveUserInterfaceLayoutDirection == UIUserInterfaceLayoutDirectionRightToLeft);
    WKBackForwardList *list = view.backForwardList;
    WKBackForwardListItem *to = forward ? list.forwardItem : list.backItem;
    if (!web_https(to.URL) || ![list.currentItem.URL.absoluteString isEqual:self.address]) return NO;
    self.swipeForward = forward;
    self.swipeFrom = list.currentItem;
    self.swipeTo = to;
    self.swipeDestination = to.URL;
    self.swipeTicket = self.ticket;
    self.swipeFrame = self.historyViewport.frame;
    return YES;
}

- (BOOL)gestureRecognizerShouldBegin:(UIGestureRecognizer *)gesture {
    if (gesture != self.historyPan) return YES;
    CGPoint v = [self.historyPan velocityInView:gesture.view];
    return self.swipeFrom && self.swipeTo && self.swipeSign * v.x > fabs(v.y);
}

// WebKit may already be highlighting the pressed element when a pan
// begins. Allow its observers, but not another scrolling pan, zoom or
// a recognizer outside this document.
- (BOOL)gestureRecognizer:(UIGestureRecognizer *)gesture
 shouldRecognizeSimultaneouslyWithGestureRecognizer:(UIGestureRecognizer *)other {
    return gesture == self.historyPan && [other.view isDescendantOfView:self.mediaView]
        && ![other isKindOfClass:UIPanGestureRecognizer.class]
        && ![other isKindOfClass:UIPinchGestureRecognizer.class];
}

- (BOOL)historySwipeValid {
    WKWebView *view = self.mediaView;
    WKBackForwardList *list = view.backForwardList;
    return self.swipeFrom && self.swipeTo && self.ticket == self.swipeTicket
        && CGRectEqualToRect(self.historyViewport.frame, self.swipeFrame)
        && [self.swipeDestination isEqual:self.swipeTo.URL]
        && self.swipeFrom == list.currentItem
        && self.swipeTo == (self.swipeForward ? list.forwardItem : list.backItem)
        && [self canSwipeIn:view];
}

// WebKit can retain an intermediate accessibility origin after a real
// view transform has snapped back. Only translate the presentation layer;
// the document and its accessibility coordinates never leave the viewport.
- (void)moveHistoryPage:(CGFloat)distance duration:(NSTimeInterval)duration {
    MyphpHistoryCard *card = self.historyCard;
    [card reveal:distance];
    if (card.reduced) return;
    CALayer *layer = self.mediaView.layer;
    NSNumber *target = @(self.swipeSign * distance);
    CABasicAnimation *slide = [CABasicAnimation animationWithKeyPath:@"transform.translation.x"];
    CALayer *visible = duration ? layer.presentationLayer : nil;
    slide.fromValue = visible ? @(visible.transform.m41) : target;
    slide.toValue = target;
    slide.duration = duration;
    slide.timingFunction = [CAMediaTimingFunction functionWithName:kCAMediaTimingFunctionEaseOut];
    slide.fillMode = kCAFillModeForwards;
    slide.removedOnCompletion = NO;
    [layer addAnimation:slide forKey:@"myphp.history"];
}

- (void)revealHistoryPage {
    if (!self.swipeNavigation) return;
    self.swipeNavigation = nil;
    MyphpHistoryCard *card = self.historyCard;
    __weak MyphpWebNavigation *weak = self;
    [UIView animateWithDuration:card.reduced ? 0 : .16 animations:^{
        card.alpha = 0;
    } completion:^(BOOL finished) {
        if (weak.historyCard == card) [weak cancelHistorySwipe];
    }];
}

- (void)finishHistorySwipe:(BOOL)commit {
    if (!commit || !self.historyCard || ![self historySwipeValid]) {
        [self cancelHistorySwipe];
        return;
    }
    // Traversal supersedes the previous command. Transfer the neutral cover
    // across that reset, never the gesture or a cached copy of the document.
    MyphpHistoryCard *card = self.historyCard;
    WKWebView *view = self.mediaView;
    BOOL forward = self.swipeForward;
    [self.historyViewport bringSubviewToFront:card];
    self.historyCard = nil;
    [view.layer removeAnimationForKey:@"myphp.history"];
    [self cancelHistorySwipe];
    WKNavigation *navigation = [self traverse:view forward:forward];
    if (!navigation) {
        [card removeFromSuperview];
        if (self.send) self.send(@[@"state", @(view.loading), @(view.canGoBack), @(view.canGoForward)]);
        return;
    }
    self.historyCard = card;
    self.swipeNavigation = navigation;
    // A slow response must never trap the user behind the preview.
    [card addTarget:self action:@selector(cancelHistorySwipe) forControlEvents:UIControlEventTouchDown];
    if (!view.loading && !self.starting && !self.pending) [self revealHistoryPage];
}

- (void)historyPanChanged:(UIPanGestureRecognizer *)pan {
    if (![self historySwipeValid]) {
        [self cancelHistorySwipe];
        return;
    }
    UIView *viewport = self.historyViewport;
    CGFloat width = viewport.bounds.size.width;
    CGPoint delta = [pan translationInView:viewport];
    CGFloat travel = self.swipeSign * delta.x;
    if (pan.state == UIGestureRecognizerStateBegan) {
        NSString *host = web_swipe_host(self.swipeDestination, self.showHistoryHosts);
        if (host && ![host isEqual:web_swipe_host(self.swipeTo.initialURL, YES)]) host = nil;
        self.historyCard = [[MyphpHistoryCard alloc] initWithBounds:viewport.bounds sign:self.swipeSign host:host];
        [viewport insertSubview:self.historyCard atIndex:self.historyCard.reduced ? 1 : 0];
    }
    if (!self.historyCard) return;
    if (pan.state == UIGestureRecognizerStateBegan || pan.state == UIGestureRecognizerStateChanged) {
        [self moveHistoryPage:MIN(width, MAX(0, travel)) duration:0];
        return;
    }
    BOOL commit = pan.state == UIGestureRecognizerStateEnded &&
        web_history_distance(width, travel, delta.y, self.swipeSign * [pan velocityInView:viewport].x);
    if (self.historyCard.reduced) {
        [self finishHistorySwipe:commit];
        return;
    }
    __weak MyphpWebNavigation *weak = self;
    MyphpHistoryCard *card = self.historyCard;
    NSTimeInterval duration = commit ? .25 : .1;
    self.swipeAnimator = [[UIViewPropertyAnimator alloc] initWithDuration:duration
        curve:UIViewAnimationCurveEaseOut animations:^{ [weak moveHistoryPage:commit ? width : 0 duration:duration]; }];
    [self.swipeAnimator addCompletion:^(UIViewAnimatingPosition end) {
        MyphpWebNavigation *owner = weak;
        if (owner.historyCard != card) return;
        owner.swipeAnimator = nil;
        [owner finishHistorySwipe:commit && end == UIViewAnimatingPositionEnd];
    }];
    [self.swipeAnimator startAnimation];
}

// Observe the beginning only. Refuse the touch for this recognizer so
// WebKit retains its own tap, selection, scroll and pinch handling.
- (BOOL)gestureRecognizer:(UIGestureRecognizer *)gesture shouldReceiveTouch:(UITouch *)touch {
    if (gesture == self.historyPan) {
        if (gesture.numberOfTouches) {
            [self cancelHistorySwipe];
            return NO;
        }
        return [self startHistorySwipe:touch];
    }
    if (gesture == self.pressObserver && gesture.view && !gesture.view.hidden && !self.terminated && self.send)
        self.send(@[@"press"]);
    return NO;
}
#endif
- (void)attach:(WKWebView *)view {
    if (self.isolated) {
        view.navigationDelegate = self;
        view.UIDelegate = self;
        view.allowsLinkPreview = NO;
#if TARGET_OS_IOS
        self.mediaView = view;
        UITapGestureRecognizer *observer = [UITapGestureRecognizer new];
        observer.allowedPressTypes = @[];
        observer.cancelsTouchesInView = NO;
        observer.delaysTouchesBegan = NO;
        observer.delaysTouchesEnded = NO;
        observer.delegate = self;
        self.pressObserver = observer;
        [view addGestureRecognizer:observer];
#endif
    }
    for (NSString *key in self.keys) [view addObserver:self forKeyPath:key options:0 context:NULL];
}
#if TARGET_OS_IOS
// Hold WebKit's original decision. Never copy the POST body or rebuild a
// request. The host's navigation policy alone cannot authorize a replay.
- (BOOL)canRepost {
    WKWebView *view = self.mediaView;
    return self.isolated && !self.terminated && !self.stopped && !self.provisional
        && !self.download && !self.upload && !view.hidden && view.window.isKeyWindow
        && view.window.windowScene && view.window.windowScene.activationState == UISceneActivationStateForegroundActive
        && self.secureContent.boolValue && view.serverTrust && view.hasOnlySecureContent
        && web_origin(self.candidate, self.committed) && web_origin(view.URL, self.committed);
}
- (void)answerRepost:(int)ticket send:(BOOL)send {
    if (!self.repost || !self.pending || ticket != self.ticket || !self.repostAlert) return;
    self.repostAlert = nil;
    self.repost = NO;
    [self decide:ticket allow:send && [self canRepost]];
}
- (BOOL)presentRepost:(UIAlertController *)alert {
    UIViewController *parent = self.mediaView.window.rootViewController;
    if (!parent || parent.isBeingDismissed || parent.presentedViewController) return NO;
    [parent presentViewController:alert animated:YES completion:nil];
    return alert.presentingViewController != nil;
}
- (void)cancelRepost {
    if (self.repost) [self decide:self.ticket allow:NO];
}
#endif
- (void)decide:(int)ticket allow:(BOOL)allow {
    if (!self.pending || ticket != self.ticket) return;
#if TARGET_OS_IOS
    if (!allow || self.repost) [self cancelHistorySwipe];
    if (self.repost) {
        if (allow && self.repostLabels.count == 3 && [self canRepost]) {
            if (self.repostAlert) return;
            __weak MyphpWebNavigation *weak = self;
            UIAlertController *alert = [UIAlertController alertControllerWithTitle:self.candidate.host
                message:self.repostLabels[0] preferredStyle:UIAlertControllerStyleAlert];
            [alert addAction:[UIAlertAction actionWithTitle:self.repostLabels[1] style:UIAlertActionStyleCancel
                handler:^(UIAlertAction *action) { [weak answerRepost:ticket send:NO]; }]];
            [alert addAction:[UIAlertAction actionWithTitle:self.repostLabels[2] style:UIAlertActionStyleDefault
                handler:^(UIAlertAction *action) { [weak answerRepost:ticket send:YES]; }]];
            self.repostAlert = alert;
            if ([self presentRepost:alert]) return;
        }
        allow = NO;
        self.repost = NO;
        [self.repostAlert dismissViewControllerAnimated:NO completion:nil];
        self.repostAlert = nil;
    }
#endif
    void (^reply)(WKNavigationActionPolicy) = self.pending;
    self.pending = nil;
    if (!allow && self.returnCommand) {
        self.returnCommand = nil;
        self.returnOrigin = nil;
    }
    if (allow) self.approved = self.candidate;
    else if (self.starting && !self.requested) [self retire:self.starting];
    else if (!self.provisional) {
        [self discardDeparture];
        self.revisit = nil;
    }
    self.candidate = nil;
    reply(allow ? WKNavigationActionPolicyAllow : WKNavigationActionPolicyCancel);
}
// A vetoed departure must not leave a stale offset on the visible entry.
- (void)discardDeparture {
    WKBackForwardListItem *item = self.departing;
    if (item) [self.offsets removeObjectForKey:item];
    self.departing = nil;
}
// The same URL can be requested twice before either action reaches us.
// Retire identities, never URLs or error codes, before cancelling a ticket.
- (void)retire:(WKNavigation *)navigation {
    if (!navigation) return;
    if (!self.retired) self.retired = NSHashTable.weakObjectsHashTable;
    [self.retired addObject:navigation];
    if (navigation == self.starting || navigation == self.provisional) [self discardDeparture];
    if (self.revisit == navigation) self.revisit = nil;
    [self endProvisional:navigation];
}
#if TARGET_OS_IOS
- (void)cancelFileActions {
    [self.printer dismissAnimated:NO];
    self.printer.printFormatter = nil;
    self.printer = nil;
    self.downloadOffer = nil;
    [self.download cancel];
    [self.upload cancel];
}
- (BOOL)secureFileContext:(WKWebView *)view {
    return self.isolated && !self.terminated && !self.pending && !self.starting && !self.provisional
        && !view.loading && !view.hidden && view.window.isKeyWindow && view.window.windowScene
        && view.window.windowScene.activationState == UISceneActivationStateForegroundActive
        && self.secureContent.boolValue && view.serverTrust && view.hasOnlySecureContent
        && [self.address isEqual:view.URL.absoluteString] && web_origin(self.committed, view.URL);
}
// Only a selected UIKit action can report a link. Do not use the page's
// menu, follow the target, or load a preview in another WebKit instance.
- (BOOL)canShowLinkMenu:(WKWebView *)view {
    // Like blockedLink, this is a URL action, not a permission, export or
    // assertion of trust. A cached HTTPS page may have no serverTrust.
    return (self.linkLabels.count == 4 || self.linkLabels.count == 5) && self.isolated && self.send && view && view == self.mediaView
        && !self.terminated && !self.pending && !self.starting && !self.provisional && !self.stopped
        && !self.repost && !self.upload && !self.historyCard && !view.loading && !view.hidden
        && view.window.isKeyWindow && view.window.windowScene
        && view.window.windowScene.activationState == UISceneActivationStateForegroundActive
        && view.hasOnlySecureContent && web_origin(self.committed, view.URL)
        && [self.address isEqual:view.URL.absoluteString] && [view.URL isEqual:view.backForwardList.currentItem.URL];
}
- (void)webView:(WKWebView *)view contextMenuConfigurationForElement:(WKContextMenuElementInfo *)element
 completionHandler:(void (^)(UIContextMenuConfiguration *))reply {
    NSURL *url = element.linkURL;
    NSString *source = self.address;
    NSUInteger generation = ++self.linkGeneration;
    int ticket = self.ticket;
    __weak MyphpWebNavigation *weak = self;
    __weak WKWebView *weakView = view;
    // A nil configuration can invite WebKit's data-detector fallback.
    // Always supply our own provider, even for a rejected destination.
    reply([UIContextMenuConfiguration configurationWithIdentifier:nil previewProvider:nil
        actionProvider:^UIMenu *(NSArray<UIMenuElement *> *suggested) {
            MyphpWebNavigation *owner = weak;
            if (![owner canShowLinkMenu:weakView] || generation != owner.linkGeneration
                || ticket != owner.ticket || ![source isEqual:owner.address]
                || !web_https(url) || url.absoluteString.length > 4096 || url.host.length > 32
                || (url.port && url.port.integerValue != 443)) return nil;
            NSArray *commands = @[@"open", @"new", @"background", @"copy", @"download"];
            NSArray *symbols = @[@"arrow.right", @"plus.square", @"square.on.square", @"link", @"arrow.down.circle"];
            NSMutableArray *items = [NSMutableArray array];
            for (NSUInteger i = 0; i < owner.linkLabels.count; ++i) {
                if (i == 4 && (![owner secureFileContext:weakView] || owner.download
                    || !web_origin(url, owner.committed))) continue;
                NSString *command = commands[i];
                [items addObject:[UIAction actionWithTitle:owner.linkLabels[i]
                    image:[UIImage systemImageNamed:symbols[i]] identifier:nil handler:^(UIAction *action) {
                        MyphpWebNavigation *nav = weak;
                        if (generation != nav.linkGeneration || ticket != nav.ticket
                            || ![source isEqual:nav.address] || ![nav canShowLinkMenu:weakView]) return;
                        if ([command isEqual:@"download"]) {
                            if (nav.linkLabels.count != 5 || ![nav secureFileContext:weakView] || nav.download
                                || !web_origin(url, nav.committed)) return;
                            nav.downloadOffer = url;
                        }
                        ++nav.linkGeneration;
                        nav.send(@[@"linkAction", source, url.absoluteString, command]);
                    }]];
            }
            return [UIMenu menuWithTitle:url.host children:items];
        }]);
}
// No automatic grants. Mask bits only allow WebKit to ask, independently
// of OS consent. The user must enable every kind in a combined request.
- (BOOL)mediaDeclared:(int)mask {
    for (int bit = 1; bit <= 2; bit <<= 1) {
        if (!(mask & bit)) continue;
        NSString *key = bit == 1 ? @"NSCameraUsageDescription" : @"NSMicrophoneUsageDescription";
        NSString *text = [NSBundle.mainBundle objectForInfoDictionaryKey:key];
        if (![text isKindOfClass:NSString.class] ||
            ![text stringByTrimmingCharactersInSet:NSCharacterSet.whitespaceAndNewlineCharacterSet].length) return NO;
    }
    return YES;
}
- (BOOL)canUseSecureDocument:(WKWebView *)view {
    return view && view == self.mediaView && self.isolated && !self.scriptless && web_isolated_urls_available()
        && web_https(self.committed) && [self secureFileContext:view] && !self.upload && !self.download;
}
- (void)stopBlockedCapture {
    WKWebView *view = self.mediaView;
    if (!view || self.scriptless || !web_isolated_urls_available()) return;
    if (!(self.mediaPrompts & 1) && view.cameraCaptureState != WKMediaCaptureStateNone)
        [view setCameraCaptureState:WKMediaCaptureStateNone completionHandler:nil];
    if (!(self.mediaPrompts & 2) && view.microphoneCaptureState != WKMediaCaptureStateNone)
        [view setMicrophoneCaptureState:WKMediaCaptureStateNone completionHandler:nil];
}
- (void)resetMedia {
    [self closePopup];
    ++self.linkGeneration;
    self.mediaPrompts = 0;
    self.mediaDocument = 0;
    [self stopBlockedCapture];
}
- (int)mediaContext:(WKWebView *)view address:(NSString *)address {
    if (![self.address isEqual:address] || ![self canUseSecureDocument:view] || ![self mediaDeclared:3]) return 0;
    static int nextContext;
    if (!self.mediaDocument) self.mediaDocument = ++nextContext;
    return self.mediaDocument;
}
- (BOOL)changeMedia:(int)mask context:(int)context {
    if (context <= 0 || self.mediaDocument != context || mask < 0 || mask > 3) return NO;
    if (mask && (![self canUseSecureDocument:self.mediaView] || ![self mediaDeclared:mask])) return NO;
    self.mediaPrompts = mask;
    [self stopBlockedCapture];
    return YES;
}
- (MyphpWebDownload *)newTransfer { return [MyphpWebDownload new]; }
- (BOOL)cancelTransfer:(int)identifier {
    if (identifier <= 0 || self.download.identifier != identifier || !self.download.finish) return NO;
    [self.download cancel];
    return YES;
}
- (BOOL)controlTransfer:(int)identifier resume:(BOOL)resume inView:(WKWebView *)view {
    if (identifier <= 0 || self.download.identifier != identifier) return NO;
    return resume ? [self.download resume:view] : [self.download pause];
}
- (void)downloadURL:(NSString *)target inView:(WKWebView *)view {
    NSURL *url = self.downloadOffer;
    self.downloadOffer = nil;
    [self startExport:url target:target inView:view pdf:NO];
}
- (void)savePDF:(NSString *)target inView:(WKWebView *)view {
    NSURL *url = self.showingPDF && [self.address isEqual:target] ? self.committed : nil;
    [self startExport:url target:target inView:view pdf:YES];
}
- (void)startExport:(NSURL *)url target:(NSString *)target inView:(WKWebView *)view pdf:(BOOL)pdf {
    if (![target isEqual:url.absoluteString] || !web_origin(url, self.committed) || self.upload
        || self.download || ![self secureFileContext:view]) {
        if (self.send) self.send(@[@"export", @"fail"]);
        return;
    }
    MyphpWebDownload *transfer = [self newTransfer];
    transfer.target = url;
    transfer.requiresPDF = pdf;
    if (!pdf && self.allowsSameOriginDownloadRedirects) {
        transfer.canRedirect = ^BOOL(NSURL *next) { return web_origin(next, url); };
    }
    __weak MyphpWebNavigation *weak = self;
    __weak WKWebView *weakView = view;
    static int nextTransfer;
    int identifier = ++nextTransfer;
    transfer.identifier = identifier;
    transfer.progress = ^(long long received, long long total, int state) {
        MyphpWebNavigation *owner = weak;
        if (owner.send && owner.download.identifier == identifier)
            owner.send(@[@"transfer", @(identifier), @(received), @(total), @(state), @(owner.download.canPause)]);
    };
    transfer.valid = ^BOOL{ return [weak secureFileContext:weakView]; };
    transfer.finish = ^(NSString *result) {
        MyphpWebNavigation *owner = weak;
        MyphpWebDownload *finished = owner.download;
        owner.download = nil;
        if (!owner.send) return;
        // Only report the generated staging basename and verified length, not the Files URL.
        if ([result isEqual:@"saved"] && finished.exportName.length && finished.expected)
            owner.send(@[@"export", result, finished.exportName, @(finished.expected)]);
        else owner.send(@[@"export", result]);
    };
    self.download = transfer;
    transfer.progress(0, -1, 1);
    [transfer start:view];
}
#endif
- (void)supersede {
    self.entryOrigin = nil;
    self.returnOrigin = nil;
    self.returnCommand = nil;
#if TARGET_OS_IOS
    [self cancelHistorySwipe];
    [self resetMedia];
    [self cancelFileActions];
#endif
    [self discardDeparture];
    self.revisit = nil;
    self.restoredItem = nil;
    self.requestLabel = nil;
    self.provisionalLabel = nil;
    self.historyItem = nil;
    self.historyContinuation = nil;
    self.historyChecked = NO;
    [self retire:self.starting];
    [self retire:self.provisional];
    [self decide:self.ticket allow:NO];
}
- (void)stop:(WKWebView *)view {
    self.stopped = YES;
    self.requested = nil;
    [self supersede];
    [view stopLoading];
}
- (void)stopFind {
#if TARGET_OS_IOS
    [self.find stop];
    self.find = nil;
#endif
}
- (void)detach:(WKWebView *)view {
#if TARGET_OS_IOS
    self.faviconRequests = NO;
    if (self.linkLabels) {
        view.allowsLinkPreview = NO;
        self.linkLabels = nil;
    }
    ++self.iconGeneration;
    [self cancelHistorySwipe];
    if (self.historyPan) {
        self.historyPan.delegate = nil;
        [view removeGestureRecognizer:self.historyPan];
        self.historyPan = nil;
        UIView *viewport = self.historyViewport;
        [view removeFromSuperview];
        [viewport.superview insertSubview:view belowSubview:viewport];
        view.frame = viewport.frame;
        [viewport removeFromSuperview];
        self.historyViewport = nil;
    }
    if (self.pressObserver) {
        self.pressObserver.delegate = nil;
        [view removeGestureRecognizer:self.pressObserver];
        self.pressObserver = nil;
    }
#endif
    [self stopFind];
    for (NSString *key in self.keys) [view removeObserver:self forKeyPath:key];
    [self stop:view];
    self.offsets = nil;
    view.navigationDelegate = nil;
    view.UIDelegate = nil;
}
- (BOOL)begin:(NSURL *)url html:(BOOL)html {
    if (!self.isolated) return YES;
    // A bundled document has no network base or authority. Only the host may
    // start a new HTTPS origin. Never authorize a scheme by string prefix.
    if (html ? url != nil : !web_https(url)) {
        self.send(@[@"fail", url.absoluteString ?: @"", @(NSURLErrorUnsupportedURL), @"Unsupported isolated page URL", NSURLErrorDomain]);
        return NO;
    }
#if TARGET_OS_IOS
    if (!html && !web_isolated_urls_available() && !web_ios26_urls(self.scriptless)) {
        self.send(@[@"fail", url.absoluteString, @(NSURLErrorUnsupportedURL),
                    @"Scripted isolated URLs require iOS 27 and SDK 27 or an eligible iOS 26 system location opt-in", NSURLErrorDomain]);
        return NO;
    }
#endif
    [self supersede];
    self.stopped = NO;
    self.requested = url ?: [NSURL URLWithString:@"about:blank"];
    return YES;
}
- (void)loadHTML:(NSString *)html base:(NSURL *)base inView:(WKWebView *)view {
    if (![self begin:base html:YES]) return;
    WKNavigation *navigation = [view loadHTMLString:html baseURL:base];
    if (self.isolated) {
        self.starting = navigation;
        if (!navigation) self.requested = nil;
    }
}
- (WKNavigation *)loadURL:(NSURL *)url inView:(WKWebView *)view {
    if (![self begin:url html:NO] || !url) return nil;
#if TARGET_OS_IOS
    // An address-bar load can leave the first page before WebKit copies its
    // last scroll to the history entry. Remember it before loadRequest changes
    // the cursor, just as for a toolbar traversal.
    if (self.isolated && web_https(self.committed) && [self.committed isEqual:view.URL]
        && [view.backForwardList.currentItem.URL.absoluteString isEqual:self.address])
        [self rememberOffset:view];
#endif
    NSMutableURLRequest *request = [NSMutableURLRequest requestWithURL:url];
    if (self.isolated && web_ios26()) {
        self.requestLabel = NSUUID.UUID.UUIDString;
        [NSURLProtocol setProperty:self.requestLabel forKey:web_request_key inRequest:request];
    }
    WKNavigation *navigation = [view loadRequest:request];
    if (self.isolated && self.allowsCrossOriginRedirects) {
        self.redirectCommand = navigation;
        self.originChanges = 0;
#if TARGET_OS_IOS
        if (navigation && self.allowsFormReturn && web_isolated_urls_available() && !self.scriptless) {
            self.entryOrigin = [NSURL URLWithString:@"/" relativeToURL:url].absoluteURL;
        }
#endif
    }
    if (self.isolated) {
        self.starting = navigation;
        if (!navigation) {
            [self discardDeparture];
            self.requested = nil;
            self.requestLabel = nil;
        }
    }
    return navigation;
}
#if TARGET_OS_IOS
// WebKit can cache the live document before it updates the history offset.
// Keep geometry only, scoped to this view's actual history entries.
- (void)rememberOffset:(WKWebView *)view {
    WKBackForwardListItem *item = view.backForwardList.currentItem;
    if (!item) return;
    UIScrollView *scroll = view.scrollView;
    [self.offsets removeObjectForKey:item];
    if (view.loading || scroll.zooming || scroll.contentOffset.y <= -scroll.adjustedContentInset.top
        || scroll.contentOffset.y + scroll.bounds.size.height > scroll.contentSize.height + scroll.adjustedContentInset.bottom) return;
    MyphpHistoryOffset position = {scroll.contentOffset.y, scroll.zoomScale, view.pageZoom, scroll.bounds.size,
                                   scroll.contentSize, scroll.adjustedContentInset};
    if (!self.offsets) self.offsets = NSMapTable.weakToStrongObjectsMapTable;
    self.departing = item;
    [self.offsets setObject:[NSValue valueWithBytes:&position objCType:@encode(MyphpHistoryOffset)] forKey:item];
}
// The content process can finish before UIKit replaces the previous document's
// contentSize. Observe just this handoff, never scroll events or a PHP timer.
- (void)setRevisit:(WKNavigation *)navigation {
    if (_waitingScroll) {
        [_waitingScroll removeObserver:self forKeyPath:_layoutKey];
        _layoutKey = nil;
        _waitingScroll = nil;
        _layoutReady = nil;
    }
    _revisit = navigation;
    if (!navigation) _repairReload = nil;
}
// WebKit sometimes restores the old center itself, even with identical text
// layout. Recognize only that exact displacement, never an arbitrary offset.
static BOOL web_centered_expansion(UIScrollView *scroll, MyphpHistoryOffset position) {
    CGFloat delta = scroll.bounds.size.height - position.viewport.height;
    return delta > 0 && scroll.bounds.size.width == position.viewport.width &&
        CGSizeEqualToSize(scroll.contentSize, position.content) &&
        fabs(scroll.contentOffset.y - (position.y - delta / 2)) < 1;
}
- (void)applyOffset:(MyphpHistoryOffset)position toView:(WKWebView *)view {
    UIScrollView *scroll = view.scrollView;
    if (scroll.tracking || scroll.dragging || scroll.decelerating || scroll.zooming
        || scroll.zoomScale != position.zoom
        || !UIEdgeInsetsEqualToEdgeInsets(scroll.adjustedContentInset, position.insets)) return;
    CGFloat top = -position.insets.top;
    CGFloat current = scroll.contentOffset.y;
    CGFloat y = position.y;
    // Dismissing the address keyboard can expand only the viewport height.
    // With the same wrapping and document size, keep the top line rather than
    // shifting a correct native restoration by half the keyboard height.
    BOOL resized = scroll.bounds.size.width != position.viewport.width ||
        (scroll.bounds.size.height != position.viewport.height && !CGSizeEqualToSize(scroll.contentSize, position.content));
    BOOL zoomed = view.pageZoom != position.pageZoom;
    if (resized || zoomed) {
        // Keep WebKit's own adjustment unless the view is at the top or
        // still has the exact pre-reflow offset. Preserve the reading center.
        // On 26 a cross-process restore can supply a third, stale offset
        // after reflow. The page opted in to automatic restoration.
        if (!web_ios26() && fabs(current - top) > 0.5 && fabs(current - position.y) > 1) return;
        CGFloat oldHeight = position.viewport.height - position.insets.top - position.insets.bottom;
        CGFloat height = scroll.bounds.size.height - position.insets.top - position.insets.bottom;
        if (oldHeight <= 0 || height <= 0 || position.content.height <= oldHeight
            || scroll.contentSize.height <= height) return;
        CGFloat center = (position.y - top + oldHeight / 2) / position.content.height;
        y = top + MIN(scroll.contentSize.height - height, MAX(0, center * scroll.contentSize.height - height / 2));
    } else {
        if (!CGSizeEqualToSize(scroll.contentSize, position.content) ||
            (fabs(current - top) > 0.5 && !web_centered_expansion(scroll, position))) return;
        y = MAX(top, MIN(y, scroll.contentSize.height + position.insets.bottom - scroll.bounds.size.height));
    }
    if (fabs(current - y) < 1) return;
    self.restoredItem = view.backForwardList.currentItem;
    [scroll setContentOffset:CGPointMake(scroll.contentOffset.x, y) animated:NO];
}
- (void)restoreOffset:(WKWebView *)view navigation:(WKNavigation *)navigation {
    WKBackForwardListItem *item = view.backForwardList.currentItem;
    NSValue *saved = item && item == self.revisitItem ? [self.offsets objectForKey:item] : nil;
    if (!saved) { self.revisit = nil; return; }
    [self.offsets removeObjectForKey:item];
    // Only read the page's opt-out and geometry. No DOM content or script scrolling.
    __weak MyphpWebNavigation *weak = self;
    [view evaluateJavaScript:@"history.scrollRestoration === 'auto' ? [document.scrollingElement?.scrollHeight, scrollY] : null"
                    inFrame:nil inContentWorld:WKContentWorld.defaultClientWorld completionHandler:^(id layout, NSError *error) {
        id height = [layout isKindOfClass:NSArray.class] && [layout count] == 2 ? layout[0] : nil;
        MyphpWebNavigation *nav = weak;
        if (navigation != nav.revisit) return;
        if (error || ![height isKindOfClass:NSNumber.class] || [height doubleValue] <= 0) {
            nav.revisit = nil;
            return;
        }
        MyphpHistoryOffset position;
        [saved getValue:&position size:sizeof(position)];
        UIScrollView *scroll = view.scrollView;
        CGFloat expected = [height doubleValue] * view.pageZoom * scroll.zoomScale;
        // Both 26 and 27 can report DOM zero while UIKit still has the
        // old offset. Even an unchanged y can trigger KVO before reset.
        // After dismissing the keyboard, UIKit can also publish the correct
        // offset at layout, then animate it back to the DOM's zero.
        BOOL expanded = scroll.bounds.size.width == position.viewport.width
            && scroll.bounds.size.height > position.viewport.height && view.pageZoom == position.pageZoom
            && fabs(expected - position.content.height) <= 2;
        BOOL lateReset = [layout[1] isEqual:@0] && (expanded ||
            (navigation == nav.repairReload && fabs(scroll.contentOffset.y - position.y) < 1));
        void (^apply)(void) = ^{
            MyphpWebNavigation *owner = weak;
            if (navigation != owner.revisit || fabs(scroll.contentSize.height - expected) > 2) return;
            if (lateReset) {
                if (scroll.tracking || scroll.dragging || scroll.decelerating || scroll.zooming) {
                    owner.revisit = nil;
                    return;
                }
                // A reset can animate. Neither repeated notifications at
                // the old position nor intermediate offsets are the top.
                if (fabs(scroll.contentOffset.y + scroll.adjustedContentInset.top) > .01 &&
                    !(expanded && web_centered_expansion(scroll, position))) {
                    if ([owner.layoutKey isEqual:@"contentSize"]) {
                        [scroll removeObserver:owner forKeyPath:owner.layoutKey];
                        owner.layoutKey = @"contentOffset";
                        [scroll addObserver:owner forKeyPath:owner.layoutKey options:0 context:NULL];
                    }
                    return;
                }
            }
            owner.revisit = nil;
            if (!view.loading && view.backForwardList.currentItem == item) [owner applyOffset:position toView:view];
        };
        BOOL laidOut = fabs(scroll.contentSize.height - expected) <= 2;
        if (laidOut && (!lateReset || fabs(scroll.contentOffset.y + scroll.adjustedContentInset.top) <= .01 ||
            (expanded && web_centered_expansion(scroll, position)))) {
            apply();
            return;
        }
        nav.waitingScroll = scroll;
        nav.layoutReady = apply;
        nav.layoutKey = laidOut ? @"contentOffset" : @"contentSize";
        [scroll addObserver:nav forKeyPath:nav.layoutKey options:0 context:NULL];
        // A dynamic document might never match. Expire, never force, a correction.
        int64_t lifetime = lateReset ? 2 * NSEC_PER_SEC : NSEC_PER_SEC / 2;
        dispatch_after(dispatch_time(DISPATCH_TIME_NOW, lifetime), dispatch_get_main_queue(), ^{
            if (weak.revisit == navigation) weak.revisit = nil;
        });
    }];
}
#endif
- (WKNavigation *)reload:(WKWebView *)view fromOrigin:(BOOL)force {
    [self discardDeparture];
    self.revisit = nil;
    // A reload after a live restoration may still read the old zero,
    // even when WebKit restored the page without our offset correction.
    WKBackForwardListItem *item = self.restoredItem;
#if TARGET_OS_IOS
    if (item && item == view.backForwardList.currentItem) [self rememberOffset:view];
    else item = nil;
#endif
    WKNavigation *navigation = force ? [view reloadFromOrigin] : [view reload];
    if (item && [self.offsets objectForKey:item]) {
        self.revisitItem = item;
        self.revisit = navigation;
#if TARGET_OS_IOS
        self.repairReload = navigation;
#endif
    }
    return navigation;
}
#if TARGET_OS_IOS && __IPHONE_OS_VERSION_MAX_ALLOWED >= 260000
// WebKit consults this delegate before moving the history cursor, including
// for script traversals. The item identifies the destination, not the caller.
// Do not let an unrequested cross-origin restore reach the page (or toolbar).
- (void)webView:(WKWebView *)view shouldGoToBackForwardListItem:(WKBackForwardListItem *)item
 willUseInstantBack:(BOOL)instant completionHandler:(void (^)(BOOL))reply {
    if (web_origin(item.URL, self.committed)) {
        reply(YES);
        return;
    }
    // Only a host traversal may continue to the action's separate identity
    // and app-veto checks. Instant Back might omit that second decision.
    // iOS 26 may ask again (sometimes Instant Back) *after* the regular action
    // and the app's affirmative decision. Spend that continuation once,
    // only on this exact adjacent entry and still-live host command.
    if (web_ios26() && self.historyContinuation && item == self.historyContinuation
        && self.starting && !self.pending && !self.terminated && !self.stopped
        && [self.approved isEqual:item.URL] && view.backForwardList.currentItem == item) {
        self.historyContinuation = nil;
        reply(YES);
        return;
    }
    BOOL expected = self.historyItem && item == self.historyItem && self.starting;
    BOOL proceed = expected && !self.historyChecked && !instant && !self.stopped && !self.terminated;
    if (proceed) self.historyChecked = YES;
    if (expected && !proceed) [self retire:self.starting];
    reply(proceed);
}
#endif
// Only an explicit host traversal can cross origins. Snapshot the adjacent
// entry before WebKit moves the cursor, then match the returned navigation.
- (WKNavigation *)traverse:(WKWebView *)view forward:(BOOL)forward {
    if (!self.isolated) return forward ? [view goForward] : [view goBack];
    WKBackForwardListItem *item = forward ? view.backForwardList.forwardItem : view.backForwardList.backItem;
    if (!item) return nil;
    BOOL cross = !web_origin(item.URL, self.committed);
    if (cross) {
        // A 26 command needs the pre-cursor item delegate, then the
        // matching action and native start. Never infer it from a URL.
        BOOL supported = NO;
#if TARGET_OS_IOS
        supported = web_ios26_urls(self.scriptless);
#endif
#if (__IPHONE_OS_VERSION_MAX_ALLOWED >= 270000) || (__MAC_OS_X_VERSION_MAX_ALLOWED >= 270000)
        if (@available(iOS 27.0, macOS 27.0, *)) supported = YES;
#endif
        if (!supported || !web_https(item.URL) || !web_https(self.committed)
            || ![view.backForwardList.currentItem.URL.absoluteString isEqual:self.address]) return nil;
    }
    [self supersede];
    self.requested = nil;
    self.stopped = NO;
#if TARGET_OS_IOS
    if (web_https(item.URL) && web_https(self.committed)
        && [view.backForwardList.currentItem.URL.absoluteString isEqual:self.address]) [self rememberOffset:view];
#endif
    WKNavigation *navigation = forward ? [view goForward] : [view goBack];
    if (!navigation) [self discardDeparture];
    if (cross && navigation) {
        self.starting = navigation;
        self.historyItem = item;
    }
    if (navigation && (cross || [self.offsets objectForKey:item])) {
        self.revisitItem = item;
        self.revisit = navigation;
    }
    return navigation;
}
// A local reload must use the original HTML, not an empty about:blank. Only
// the still-pending decision may start it. Stop and replacement both retire it.
- (void)reissue:(NSString *)html ticket:(int)ticket inView:(WKWebView *)view {
    if (!self.pending || ticket != self.ticket) return;
    BOOL valid = !self.stopped && web_blank(self.committed) && web_blank(self.candidate);
    [self decide:ticket allow:NO];
    if (valid) [self loadHTML:html base:nil inView:view];
}
- (void)webView:(WKWebView *)view didStartProvisionalNavigation:(WKNavigation *)navigation {
    if (navigation && [self.retired containsObject:navigation]) return;
    if (web_ios26() && self.starting && self.starting != navigation) {
        [self retire:navigation];
        [self stop:view];
        return;
    }
    // WebKit still supplies the native identity at start on iOS 26.
    // Only that navigation may carry the consumed label into redirects.
    self.provisionalLabel = nil;
    if (navigation && self.starting == navigation) {
        self.provisionalLabel = self.requestLabel;
        self.requestLabel = nil;
        self.requested = nil;
        self.starting = nil;
        self.historyContinuation = nil;
        self.historyItem = nil;
    }
    if (navigation != self.returnCommand) {
        self.returnOrigin = nil;
        self.returnCommand = nil;
    }
    self.provisional = navigation;
#if TARGET_OS_IOS
    [self resetMedia];
    [self cancelFileActions];
#endif
    self.provisionalOrigin = self.approved;
    // Loss ends the old load in PHP. An immediate retry can keep WebKit's
    // loading bit true across both requests, without a new KVO transition.
    if (self.terminated && view.loading && !self.recoveryLoading) {
        self.recoveryLoading = YES;
        self.send(@[@"state", @YES, @(view.canGoBack), @(view.canGoForward)]);
    }
}
- (void)endProvisional:(WKNavigation *)navigation {
    if (navigation == self.redirectCommand) {
        self.redirectCommand = nil;
        self.entryOrigin = nil;
    }
    if (navigation == self.returnCommand) {
        self.returnOrigin = nil;
        self.returnCommand = nil;
    }
    if (navigation && navigation == self.starting) {
        self.starting = nil;
        self.historyItem = nil;
        self.historyContinuation = nil;
        self.historyChecked = NO;
        self.requested = nil;
        self.requestLabel = nil;
    }
    if (navigation != self.provisional) return;
    self.provisionalLabel = nil;
    self.provisional = nil;
    self.provisionalOrigin = nil;
}
#if TARGET_OS_IOS
// WebKit calls this instead of the shorter selector. Run the existing
// policy exactly once and return the same preferences (including JS).
- (void)webView:(WKWebView *)view decidePolicyForNavigationAction:(WKNavigationAction *)action
 preferences:(WKWebpagePreferences *)preferences
 decisionHandler:(void (^)(WKNavigationActionPolicy, WKWebpagePreferences *))reply {
    NSURL *url = action.request.URL;
    NSString *mode = self.isolated && action.targetFrame.mainFrame && web_https(url)
        && (!url.port || url.port.integerValue == 443) ? self.contentModes[url.host.lowercaseString] : nil;
    [self webView:view decidePolicyForNavigationAction:action decisionHandler:^(WKNavigationActionPolicy policy) {
        if (policy == WKNavigationActionPolicyAllow) {
            if ([mode isEqual:@"desktop"]) preferences.preferredContentMode = WKContentModeDesktop;
            if ([mode isEqual:@"mobile"]) preferences.preferredContentMode = WKContentModeMobile;
        }
        reply(policy, preferences);
    }];
}
#endif
- (void)webView:(WKWebView *)view decidePolicyForNavigationAction:(WKNavigationAction *)action
 decisionHandler:(void (^)(WKNavigationActionPolicy))reply {
    NSURL *url = action.request.URL;
    if (action.shouldPerformDownload) {
        reply(WKNavigationActionPolicyCancel);
#if TARGET_OS_IOS
        WKSecurityOrigin *source = action.sourceFrame.securityOrigin;
        if (action.sourceFrame.mainFrame && action.sourceFrame.webView == view
            && action.navigationType == WKNavigationTypeLinkActivated && [action.request.HTTPMethod isEqual:@"GET"]
            && [source.protocol isEqual:self.committed.scheme] && [source.host isEqual:self.committed.host]
            && source.port == self.committed.port.integerValue && web_origin(url, self.committed)
            && url.absoluteString.length <= 4096 && !self.download && !self.upload && [self secureFileContext:view]) {
            self.downloadOffer = url;
            self.send(@[@"downloadLink", self.address, url.absoluteString]);
        }
#endif
        return;
    }
    BOOL newWindow = !action.targetFrame;
#if TARGET_OS_IOS
    // WebKit can ask for a new-window policy before creating the related view.
    // Only the synchronous UIDelegate callback consumes the one-shot grant.
    if (newWindow && [self permitsPopup:action inView:view]) {
        reply(WKNavigationActionPolicyAllow);
        return;
    }
#endif
    if (newWindow || (action.targetFrame.mainFrame && action.navigationType == WKNavigationTypeLinkActivated
                      && !web_origin(url, self.committed))) {
        // LinkActivated includes scripted clicks. Only offer the cancelled
        // destination for review, never treat this as permission or a gesture.
        WKSecurityOrigin *source = action.sourceFrame.securityOrigin;
        BOOL offer = self.isolated && !self.terminated && !self.starting && !self.provisional && !self.pending
            && action.navigationType == WKNavigationTypeLinkActivated && action.sourceFrame.mainFrame
            && [action.request.HTTPMethod isEqual:@"GET"] && web_https(self.committed) && web_https(url)
            && [source.protocol isEqual:self.committed.scheme] && [source.host isEqual:self.committed.host]
            && source.port == self.committed.port.integerValue && self.address.length && url.absoluteString.length <= 4096;
        reply(WKNavigationActionPolicyCancel);
        if (offer) self.send(@[@"blockedLink", self.address, url.absoluteString, @(newWindow)]);
        return;
    }
#if TARGET_OS_IOS
    BOOL repost = action.navigationType == WKNavigationTypeFormResubmitted && [action.request.HTTPMethod isEqual:@"POST"];
    if (repost && (!action.targetFrame.mainFrame || !web_origin(url, self.committed) || !self.repostLabels)) {
        reply(WKNavigationActionPolicyCancel);
        return;
    }
#endif
    if (self.allowsCrossOriginFrames && action.targetFrame.mainFrame && action.sourceFrame
        && !action.sourceFrame.mainFrame) {
        reply(WKNavigationActionPolicyCancel);
        return;
    }
    if (!action.targetFrame.mainFrame) {
        BOOL allow = web_origin(url, self.committed);
        if (self.allowsCrossOriginFrames && self.isolated && web_https(self.committed)) {
            // A foreign child must not be able to POST back to the parent
            // simply because the destination matches the committed origin.
            WKSecurityOrigin *source = action.sourceFrame.securityOrigin;
            BOOL local = [source.protocol isEqual:self.committed.scheme] && [source.host isEqual:self.committed.host]
                && source.port == self.committed.port.integerValue;
            BOOL read = web_https(url) && [action.request.HTTPMethod isEqual:@"GET"]
                && !action.request.HTTPBody && !action.request.HTTPBodyStream;
            allow = read || (allow && local);
        }
        reply(allow ? WKNavigationActionPolicyAllow : WKNavigationActionPolicyCancel);
        return;
    }
    WKNavigation *navigation = nil;
#if (__IPHONE_OS_VERSION_MAX_ALLOWED >= 270000) || (__MAC_OS_X_VERSION_MAX_ALLOWED >= 270000)
    if (@available(iOS 27.0, macOS 27.0, *)) navigation = action.mainFrameNavigation;
#endif
    if (navigation && ([self.retired containsObject:navigation]
        || ((self.requested || self.historyItem) && self.starting && navigation != self.starting))) {
        reply(WKNavigationActionPolicyCancel);
        return;
    }
    BOOL labelledHop = NO;
    if (web_ios26()) {
        NSString *label = [NSURLProtocol propertyForKey:web_request_key inRequest:action.request];
        BOOL other = action.navigationType == WKNavigationTypeOther;
        BOOL first = self.requestLabel && self.starting && other && [self.requestLabel isEqual:label]
            && [self.requested isEqual:url] && !self.stopped;
        labelledHop = self.provisional && self.provisionalLabel && other
            && [self.provisionalLabel isEqual:label] && !self.stopped;
        // Stale commands cannot spend or cancel a newer decision. Reload
        // and history can inherit old labels; use their ordinary policy.
        if ((self.requestLabel && !first) || (other && label && !first && !labelledHop)
            || (self.provisionalLabel && !labelledHop)) {
            reply(WKNavigationActionPolicyCancel);
            return;
        }
    }
    BOOL history = NO;
    if (self.historyItem) {
        BOOL expected = web_ios26() ? self.historyChecked && self.starting : navigation && navigation == self.starting;
        self.historyChecked = NO;
        history = expected && action.navigationType == WKNavigationTypeBackForward
            && self.historyItem == view.backForwardList.currentItem && [self.historyItem.URL isEqual:url];
        if (history && web_ios26()) self.historyContinuation = self.historyItem;
        self.historyItem = nil;
        if (!history) {
            [self retire:self.starting];
            reply(WKNavigationActionPolicyCancel);
            return;
        }
    }
    [self decide:self.ticket allow:NO];
    if (self.requested && [url isEqual:self.requested] && action.navigationType == WKNavigationTypeOther) {
        // After Stop or loss before the first commit, both the retired HTML and its
        // retry can ask about about:blank before either starts. With no
        // action identity, only didStart can consume the matching retry.
        // Never extend this to a live document, links or network URLs.
        BOOL localRetry = !navigation && !self.committed && self.starting && web_blank(url);
        if (!localRetry) self.requested = nil;
        self.approved = url;
        reply(WKNavigationActionPolicyAllow);
        return;
    }
    // WebKit asks about a server hop BEFORE didReceiveServerRedirect. Pin it
    // to the approved load, never to the page that happens to be visible.
    // WebKit keeps FormSubmitted on a 303 GET and subsequent server hops.
    BOOL formHop = navigation && navigation == self.returnCommand
        && action.navigationType == WKNavigationTypeFormSubmitted && [action.request.HTTPMethod isEqual:@"GET"];
    BOOL redirect = self.provisional && (navigation == self.provisional || labelledHop)
        && (action.navigationType == WKNavigationTypeOther || formHop) && web_https(self.provisionalOrigin);
    // Without a matching navigation identity require both origins. For a
    // base-less document refuse even fragment links synchronously: a deferred
    // veto may arrive too late. Only reload can reissue the local HTML.
    BOOL documentAction = web_origin(url, self.committed)
        && (!web_blank(self.committed) || (!self.stopped && action.navigationType == WKNavigationTypeReload));
    // A direct host GET can change origins only after policy approves this
    // exact hop. A script navigation, form, reload or history is not that GET.
    BOOL cross = self.provisionalOrigin && !web_origin(url, self.provisionalOrigin);
    BOOL returning = navigation && navigation == self.returnCommand && web_origin(url, self.returnOrigin);
    BOOL eligible = redirect && self.allowsCrossOriginRedirects && web_https(url)
        && [action.request.HTTPMethod isEqual:@"GET"] && !action.request.HTTPBody && !action.request.HTTPBodyStream
        && (returning || (self.redirectCommand == self.provisional && self.originChanges < 8));
    if (self.requested || (cross && !eligible)
        || ((redirect || history) ? self.stopped : !documentAction)) {
        reply(WKNavigationActionPolicyCancel);
        return;
    }
    // A provider reached by a single host redirect may submit to itself.
    // Only a bounded sequence of local main-frame forms may return via GET to
    // the initiating origin. No cross-site POST, inferred identity or replay.
    if (self.returnOrigin && !self.provisional) {
        WKSecurityOrigin *source = action.sourceFrame.securityOrigin;
        if (navigation && !self.returnCommand && action.navigationType == WKNavigationTypeFormSubmitted
            && action.sourceFrame.mainFrame && action.sourceFrame.webView == view
            && [source.protocol isEqual:self.committed.scheme] && [source.host isEqual:self.committed.host]
            && source.port == self.committed.port.integerValue && [action.request.HTTPMethod isEqual:@"POST"]
            && web_origin(url, self.committed)) self.returnCommand = navigation;
        else self.returnOrigin = nil;
    }
    // The existing willNavigate callback can narrow, never expand, native policy.
    // At most one outstanding main-frame decision. No reentry into PHP.
    if (cross) {
        WKNavigation *command = self.provisional;
        __weak MyphpWebNavigation *weak = self;
        self.pending = ^(WKNavigationActionPolicy policy) {
            MyphpWebNavigation *owner = weak;
            if (policy == WKNavigationActionPolicyAllow && command == owner.provisional
                && !owner.stopped && (returning ? command == owner.returnCommand && web_origin(url, owner.returnOrigin)
                                                : command == owner.redirectCommand)) {
                owner.provisionalOrigin = url;
                if (returning) owner.returnOrigin = nil;
                else owner.originChanges++;
                reply(policy);
            } else reply(WKNavigationActionPolicyCancel);
        };
    } else self.pending = reply;
#if TARGET_OS_IOS
    self.repost = repost;
#endif
    self.candidate = url;
    self.ticket = self.ticket == INT_MAX ? 1 : self.ticket + 1;
    self.send(@[@"policy", @(self.ticket), web_blank_address(url) ?: url.absoluteString, @(action.navigationType == WKNavigationTypeLinkActivated),
                @(action.navigationType == WKNavigationTypeReload), @(redirect), @(history)]);
}
- (void)webView:(WKWebView *)view decidePolicyForNavigationResponse:(WKNavigationResponse *)response
 decisionHandler:(void (^)(WKNavigationResponsePolicy))reply {
    NSURLResponse *r = response.response;
    NSURL *origin = response.forMainFrame ? (self.provisionalOrigin ?: self.approved) : self.committed;
    // A delayed main response without a live start, or for an earlier
    // destination, must not retire the current command or its policy.
    if (web_ios26() && response.forMainFrame && web_https(r.URL)
        && (!self.provisional || self.starting || self.pending
            || ![[r.URL.absoluteString componentsSeparatedByString:@"#"].firstObject
                 isEqual:[self.approved.absoluteString componentsSeparatedByString:@"#"].firstObject])) {
        reply(WKNavigationResponsePolicyCancel);
        return;
    }
    if (!response.forMainFrame && self.isolated && self.allowsCrossOriginFrames
        && web_https(self.committed) && web_https(r.URL)) origin = r.URL;
    BOOL allow = web_response(r, response.canShowMIMEType, origin);
    WKNavigation *navigation = self.provisional;
#if (__IPHONE_OS_VERSION_MAX_ALLOWED >= 270000) || (__MAC_OS_X_VERSION_MAX_ALLOWED >= 270000)
    if (@available(iOS 27.0, macOS 27.0, *)) navigation = response.mainFrameNavigation ?: navigation;
#endif
    // A fresh response is not a live history restoration.
    if (response.forMainFrame && self.revisit && navigation == self.revisit
        && ![self.restoredItem.URL isEqual:r.URL]) self.revisit = nil;
    if (response.forMainFrame && navigation && [self.retired containsObject:navigation]) {
        reply(WKNavigationResponsePolicyCancel);
        return;
    }
#if TARGET_OS_IOS
    if (response.forMainFrame && navigation && navigation == self.provisional) {
        self.pdfResponse = allow && [r.MIMEType.lowercaseString isEqual:@"application/pdf"] ? navigation : nil;
    }
#endif
    if (!allow && response.forMainFrame) {
        // Cancellation can produce a second, generic interruption callback.
        [self retire:navigation];
        self.send(@[@"fail", r.URL.absoluteString ?: @"", @(NSURLErrorBadServerResponse), @"Blocked page response", NSURLErrorDomain]);
    }
    reply(allow ? WKNavigationResponsePolicyAllow : WKNavigationResponsePolicyCancel);
}
- (void)webView:(WKWebView *)view didReceiveServerRedirectForProvisionalNavigation:(WKNavigation *)navigation {
    if (navigation == self.provisional && view.URL && !web_origin(view.URL, self.provisionalOrigin)) {
        NSURL *blocked = view.URL;
        [self stop:view];
        self.send(@[@"fail", blocked.absoluteString, @(NSURLErrorBadServerResponse), @"Blocked cross-origin redirect", NSURLErrorDomain]);
    }
}
- (void)webView:(WKWebView *)view didCommitNavigation:(WKNavigation *)navigation {
    if (navigation && [self.retired containsObject:navigation]) return;
    NSURL *back = nil;
    NSUInteger remaining = 0;
    if (navigation && navigation == self.redirectCommand && self.originChanges == 1
        && self.entryOrigin && !web_origin(view.URL, self.entryOrigin)) {
        back = self.entryOrigin;
        remaining = MIN(3, MAX(1, self.formReturnLimit));
    } else if (navigation && navigation == self.returnCommand && self.returnOrigin
               && self.formsLeft > 1 && web_origin(view.URL, self.committed)) {
        // Continue on the same provider after an intermediate form response.
        // Never carry back the previous navigation object, request or body.
        back = self.returnOrigin;
        remaining = self.formsLeft - 1;
    }
    [self endProvisional:navigation];
    self.returnOrigin = back;
    self.formsLeft = remaining;
    self.departing = nil;
    self.restoredItem = nil;
    if (navigation != self.revisit) self.revisit = nil;
#if TARGET_OS_IOS
    if (navigation && navigation == self.revisit && navigation != self.repairReload
        && self.revisitItem == view.backForwardList.currentItem) self.restoredItem = self.revisitItem;
#endif
    if (!self.revisit && view.backForwardList.currentItem) [self.offsets removeObjectForKey:view.backForwardList.currentItem];
    [self stopFind];
    self.terminated = NO;
    self.active = navigation;
    self.committed = view.URL;
#if TARGET_OS_IOS
    self.showingPDF = navigation && self.pdfResponse == navigation;
    self.pdfResponse = nil;
    if (navigation && navigation == self.swipeNavigation) [self revealHistoryPage];
    else [self cancelHistorySwipe];
    [self resetMedia];
    [self cancelFileActions];
    ++self.iconGeneration;
#endif
    self.secureContent = nil;
#if TARGET_OS_IOS
    // A cached process can still have the previous layout viewport. Publish
    // the actual bounds at commit, before WebKit restores its history position.
    if (self.revisit) {
        [view setNeedsLayout];
        [view layoutIfNeeded];
    }
#endif
    self.address = web_blank_address(view.URL) ?: view.URL.absoluteString ?: @"";
    self.send(@[@"commit", self.address]);
}
// Do not infer connection security from an address or pending navigation.
// WebKit already enforced system trust. This is not a trust exception.
- (void)publishSecurity:(WKWebView *)view {
    if (self.terminated || self.starting || self.provisional
        || ![self.committed.scheme.lowercaseString isEqual:@"https"]
        || ![self.address isEqual:view.URL.absoluteString]
        || ![view.URL isEqual:view.backForwardList.currentItem.URL]) return;
    NSNumber *value = @(view.serverTrust != NULL && view.hasOnlySecureContent);
    if ([value isEqual:self.secureContent]) return;
    self.secureContent = value;
#if TARGET_OS_IOS
    if (!value.boolValue) [self resetMedia];
#endif
    self.send(@[@"security", self.address, value]);
}
#if TARGET_OS_IOS
- (void)readFavicon:(WKWebView *)view {
    NSString *address = self.address;
    if (!self.isolated || !self.faviconRequests || self.terminated || !web_https(view.URL)
        || ![view.URL.absoluteString isEqual:address] || !web_origin(view.URL, self.committed)) return;
    NSUInteger generation = ++self.iconGeneration;
    __weak MyphpWebNavigation *weak = self;
    web_read_icon(view, address, ^(NSString *png) {
        MyphpWebNavigation *owner = weak;
        if (!png || !owner.faviconRequests || owner.terminated || owner.iconGeneration != generation
            || owner.starting || owner.provisional || ![owner.address isEqual:address]) return;
        owner.send(@[@"favicon", address, png]);
    });
}
#endif
- (void)webView:(WKWebView *)view didFinishNavigation:(WKNavigation *)navigation {
    if (self.terminated || (navigation && [self.retired containsObject:navigation])) return;
#if TARGET_OS_IOS
    if (navigation && navigation == self.revisit) [self restoreOffset:view navigation:navigation];
#endif
    if (self.active == navigation) {
        self.active = nil;
        [self publishSecurity:view];
#if TARGET_OS_IOS
        [self readFavicon:view];
#endif
        if ([self.committed.scheme.lowercaseString isEqual:@"https"] && [self.address isEqual:view.URL.absoluteString]) {
            self.send(@[@"title", view.title ?: @""]);
        }
    }
    self.send(@[@"finish"]);
}
- (void)failed:(NSError *)error {
#if TARGET_OS_IOS
    [self cancelHistorySwipe];
#endif
    if ([error.domain isEqualToString:NSURLErrorDomain] && error.code == NSURLErrorCancelled) return;
    NSURL *failed = error.userInfo[NSURLErrorFailingURLErrorKey];
    NSString *url = failed.absoluteString ?: self.approved.absoluteString ?: @"";
    self.send(@[@"fail", url, @(error.code), error.localizedDescription, error.domain]);
}
- (void)webView:(WKWebView *)view didFailProvisionalNavigation:(WKNavigation *)navigation withError:(NSError *)error {
    if (navigation == self.provisional) [self discardDeparture];
    [self endProvisional:navigation];
    if (navigation == self.revisit) self.revisit = nil;
    if (navigation && [self.retired containsObject:navigation]) return;
    [self failed:error];
}
- (void)webView:(WKWebView *)view didFailNavigation:(WKNavigation *)navigation withError:(NSError *)error {
    if (navigation == self.revisit) self.revisit = nil;
    if (navigation && [self.retired containsObject:navigation]) return;
    [self failed:error];
}
- (void)webViewWebContentProcessDidTerminate:(WKWebView *)view {
    self.terminated = YES;
    self.recoveryLoading = NO;
    self.processGeneration++;
    [self retire:self.active];
    self.active = nil;
    self.approved = nil;
    [self stopFind];
    [self supersede];
    self.offsets = nil;
    self.requested = nil;
    self.send(@[@"gone"]);
}
- (void)observeValueForKeyPath:(NSString *)key ofObject:(id)object change:(NSDictionary *)change context:(void *)context {
#if TARGET_OS_IOS
    if ([key isEqual:@"cameraCaptureState"] || [key isEqual:@"microphoneCaptureState"]) {
        if (self.mediaPrompts && ![self canUseSecureDocument:object]) [self resetMedia];
        else [self stopBlockedCapture];
        if (self.send) self.send(@[@"capture", @(self.mediaView.cameraCaptureState), @(self.mediaView.microphoneCaptureState)]);
        return;
    }
    if (object == self.waitingScroll && [key isEqualToString:self.layoutKey]) {
        if (self.layoutReady) dispatch_async(dispatch_get_main_queue(), self.layoutReady);
        return;
    }
#endif
    WKWebView *view = object;
    if (self.terminated && ([key isEqualToString:@"title"] || [key isEqualToString:@"URL"])) return;
    if ([key isEqualToString:@"hasOnlySecureContent"] || [key isEqualToString:@"serverTrust"]) {
        if (self.secureContent && !view.loading) [self publishSecurity:view];
        return;
    }
    if ([key isEqualToString:@"title"]) {
        if (view.title.length) self.send(@[@"title", view.title]);
    } else if ([key isEqualToString:@"URL"]) {
        // URL alone may already name a provisional load. Publish only same-document
        // changes reflected in the current item. HTML without a base URL has no item.
        NSURL *url = view.URL;
        BOOL local = web_blank(self.committed);
        if (view.loading) return;
        NSString *address = local ? web_blank_address(url) : url.absoluteString;
        if (!local && (!web_origin(url, self.committed) || ![url isEqual:view.backForwardList.currentItem.URL])) return;
        if (address && ![self.address isEqualToString:address]) {
            self.address = address;
#if TARGET_OS_IOS
            [self cancelFileActions];
#endif
            self.send(@[@"address", self.address]);
        }
    } else {
#if TARGET_OS_IOS
        if ([key isEqual:@"loading"] && !view.loading) [self revealHistoryPage];
#endif
        if (self.terminated) self.recoveryLoading = view.loading;
        self.send(@[@"state", @(view.loading), @(view.canGoBack), @(view.canGoForward)]);
    }
}
#if TARGET_OS_IOS
- (void)closePopup {
    self.popupContext = 0;
    self.popupDeadline = 0;
    MyphpWebPopup *popup = self.popup;
    if (!popup) return;
    self.popup = nil;
    popup.owner = nil;
    WKWebView *child = popup.mediaView;
    if (@available(iOS 15.0, *)) [child pauseAllMediaPlaybackWithCompletionHandler:nil];
    [popup detach:child];
    [popup.panel dismissViewControllerAnimated:YES completion:nil];
    popup.panel = nil;
}
- (int)popupContextForAddress:(NSString *)address {
    WKWebView *view = self.mediaView;
    if (self.popup || [self isKindOfClass:MyphpWebPopup.class] || ![self.address isEqual:address]
        || ![self canUseSecureDocument:view] || self.committed.host.length > 32) return 0;
    static int generation;
    if (!self.popupContext) {
        generation = generation == INT_MAX ? 1 : generation + 1;
        self.popupContext = generation;
    }
    return self.popupContext;
}
- (BOOL)allowPopup:(int)context {
    if (context <= 0 || context != self.popupContext || ![self canUseSecureDocument:self.mediaView]) return NO;
    self.popupContext = 0;
    self.popupDeadline = NSProcessInfo.processInfo.systemUptime + 20;
    return YES;
}
- (BOOL)permitsPopup:(WKNavigationAction *)action inView:(WKWebView *)view {
    if (!self.popupDeadline || self.popupDeadline <= NSProcessInfo.processInfo.systemUptime
        || self.popup || action.targetFrame || action.navigationType != WKNavigationTypeOther
        || action.shouldPerformDownload || ![action.request.HTTPMethod isEqual:@"GET"]
        || !action.sourceFrame.mainFrame || action.sourceFrame.webView != view
        || ![self canUseSecureDocument:view] || !web_origin(action.request.URL, self.committed)) return NO;
    WKSecurityOrigin *source = action.sourceFrame.securityOrigin;
    return [source.protocol isEqual:self.committed.scheme] && [source.host isEqual:self.committed.host]
        && source.port == self.committed.port.integerValue;
}
#endif
- (WKWebView *)webView:(WKWebView *)view createWebViewWithConfiguration:(WKWebViewConfiguration *)configuration
 forNavigationAction:(WKNavigationAction *)action windowFeatures:(WKWindowFeatures *)features {
#if TARGET_OS_IOS
    UIViewController *root = view.window.rootViewController;
    if (![self permitsPopup:action inView:view] || !root || root.presentedViewController
        || configuration.websiteDataStore != view.configuration.websiteDataStore
        || configuration.userContentController != view.configuration.userContentController) return nil;
    self.popupDeadline = 0;
    MyphpWebPopup *popup = [MyphpWebPopup new];
    self.popup = popup;
    popup.owner = self;
    popup.isolated = YES;
    popup.source = self.committed;
    popup.committed = self.committed;
    __weak MyphpWebPopup *weak = popup;
    popup.send = ^(NSArray *event) {
        if ([event[0] isEqual:@"policy"]) {
            dispatch_async(dispatch_get_main_queue(), ^{
                MyphpWebPopup *child = weak;
                [child decide:[event[1] intValue] allow:child.owner && web_origin(child.candidate, child.source)];
            });
        } else if ([event[0] isEqual:@"gone"] || [event[0] isEqual:@"fail"]) {
            dispatch_async(dispatch_get_main_queue(), ^{ [weak.owner closePopup]; });
        }
    };
    // WebKit requires the supplied configuration for a real window.opener.
    WKWebView *child = [[WKWebView alloc] initWithFrame:CGRectZero configuration:configuration];
    [popup attach:child];
    UIViewController *content = [UIViewController new];
    content.view = child;
    content.navigationItem.title = self.committed.host;
    content.navigationItem.leftBarButtonItem = [[UIBarButtonItem alloc]
        initWithBarButtonSystemItem:UIBarButtonSystemItemClose target:self action:@selector(closePopup)];
    popup.panel = [[UINavigationController alloc] initWithRootViewController:content];
    popup.panel.modalPresentationStyle = UIModalPresentationFormSheet;
    popup.panel.presentationController.delegate = popup;
    [root presentViewController:popup.panel animated:YES completion:nil];
    return child;
#else
    return nil;
#endif
}
- (void)webView:(WKWebView *)view didReceiveAuthenticationChallenge:(NSURLAuthenticationChallenge *)challenge
 completionHandler:(void (^)(NSURLSessionAuthChallengeDisposition, NSURLCredential *))reply {
    BOOL trust = [challenge.protectionSpace.authenticationMethod isEqualToString:NSURLAuthenticationMethodServerTrust];
    reply(trust ? NSURLSessionAuthChallengePerformDefaultHandling : NSURLSessionAuthChallengeCancelAuthenticationChallenge, nil);
}
- (void)webView:(WKWebView *)view authenticationChallenge:(NSURLAuthenticationChallenge *)challenge shouldAllowDeprecatedTLS:(void (^)(BOOL))reply { reply(NO); }
- (void)webView:(WKWebView *)view requestMediaCapturePermissionForOrigin:(WKSecurityOrigin *)origin initiatedByFrame:(WKFrameInfo *)frame
 type:(WKMediaCaptureType)type decisionHandler:(void (^)(WKPermissionDecision))reply {
#if TARGET_OS_IOS
    int required = type == WKMediaCaptureTypeCamera ? 1 : type == WKMediaCaptureTypeMicrophone ? 2
        : type == WKMediaCaptureTypeCameraAndMicrophone ? 3 : 0;
    if (required && self.mediaDocument && (self.mediaPrompts & required) == required
        && frame.mainFrame && frame.webView == view && [self canUseSecureDocument:view] && [self mediaDeclared:required]
        && [origin.protocol isEqual:self.committed.scheme] && [origin.host isEqual:self.committed.host]
        && origin.port == self.committed.port.integerValue && [frame.securityOrigin.protocol isEqual:origin.protocol]
        && [frame.securityOrigin.host isEqual:origin.host] && frame.securityOrigin.port == origin.port) {
        reply(WKPermissionDecisionPrompt);
        return;
    }
#endif
    reply(WKPermissionDecisionDeny);
}
- (void)webView:(WKWebView *)view requestDeviceOrientationAndMotionPermissionForOrigin:(WKSecurityOrigin *)origin
 initiatedByFrame:(WKFrameInfo *)frame decisionHandler:(void (^)(WKPermissionDecision))reply { reply(WKPermissionDecisionDeny); }
#if !TARGET_OS_IOS || __IPHONE_OS_VERSION_MAX_ALLOWED >= 270000
- (void)webView:(WKWebView *)view requestGeolocationPermissionForOrigin:(WKSecurityOrigin *)origin
 initiatedByFrame:(WKFrameInfo *)frame decisionHandler:(void (^)(WKPermissionDecision))reply { reply(WKPermissionDecisionDeny); }
#endif
#if TARGET_OS_IOS && __IPHONE_OS_VERSION_MAX_ALLOWED >= 180400
- (BOOL)canUploadInView:(WKWebView *)view {
    return self.allowsFileUploads && !self.download && [self secureFileContext:view];
}
- (void)presentUpload:(MyphpWebUpload *)upload inView:(WKWebView *)view {
    [upload present:view.window.rootViewController];
}
- (void)webView:(WKWebView *)view runOpenPanelWithParameters:(WKOpenPanelParameters *)parameters initiatedByFrame:(WKFrameInfo *)frame
 completionHandler:(void (^)(NSArray<NSURL *> *))reply API_AVAILABLE(ios(18.4)) {
    WKSecurityOrigin *origin = frame.securityOrigin;
    if (!parameters || parameters.allowsDirectories || self.upload || !frame.mainFrame || frame.webView != view
        || ![origin.protocol isEqual:self.committed.scheme] || ![origin.host isEqual:self.committed.host]
        || origin.port != self.committed.port.integerValue || ![self canUploadInView:view]) {
        reply(nil);
        return;
    }
    MyphpWebUpload *upload = [MyphpWebUpload new];
    self.upload = upload;
    upload.multiple = parameters.allowsMultipleSelection;
    NSString *address = self.address;
    __weak MyphpWebNavigation *weak = self;
    __weak WKWebView *weakView = view;
    upload.finish = ^(NSArray<NSURL *> *files) {
        MyphpWebNavigation *owner = weak;
        owner.upload = nil;
        reply(files && [address isEqual:owner.address] && [owner canUploadInView:weakView] ? files : nil);
    };
    [self presentUpload:upload inView:view];
}
#elif !TARGET_OS_IOS
- (void)webView:(WKWebView *)view runOpenPanelWithParameters:(WKOpenPanelParameters *)parameters initiatedByFrame:(WKFrameInfo *)frame
 completionHandler:(void (^)(NSArray<NSURL *> *))reply { reply(nil); }
#endif
@end

#if TARGET_OS_IOS
@implementation MyphpWebPopup
- (void)webViewDidClose:(WKWebView *)view {
    if (view == self.mediaView) [self.owner closePopup];
}
- (void)presentationControllerDidDismiss:(UIPresentationController *)presentation {
    [self.owner closePopup];
}
- (void)webView:(WKWebView *)view decidePolicyForNavigationAction:(WKNavigationAction *)action
 decisionHandler:(void (^)(WKNavigationActionPolicy))reply {
    if (!self.owner || !action.targetFrame.mainFrame || !web_origin(action.request.URL, self.source)
        || action.shouldPerformDownload || action.navigationType == WKNavigationTypeBackForward) {
        reply(WKNavigationActionPolicyCancel);
        return;
    }
    [super webView:view decidePolicyForNavigationAction:action decisionHandler:reply];
}
@end
#endif
