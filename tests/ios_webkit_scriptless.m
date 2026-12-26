// Exercise WebKit's document setting, not a script shim or a navigation
// timeout. A positive control proves each fixture script actually runs.
#import <UIKit/UIKit.h>
#import "../src/Platform/iOS/launcher/WebNavigation.h"

static void check(BOOL value, NSString *why) {
    if (!value) { NSLog(@"FAIL: %@", why); exit(1); }
}

@interface Completion : NSObject <WKNavigationDelegate>
@property(nonatomic) BOOL finished;
@end
@implementation Completion
- (void)webView:(WKWebView *)view didFinishNavigation:(WKNavigation *)navigation { self.finished = YES; }
@end

static void verify(NSURL *url, BOOL scriptless) {
    MyphpWebNavigation *nav = [MyphpWebNavigation new];
    nav.isolated = YES;
    nav.scriptless = scriptless;
    WKWebViewConfiguration *config = [nav configurationWithBridge:nil];
    check(config.defaultWebpagePreferences.allowsContentJavaScript == !scriptless
          && !config.websiteDataStore.persistent && !config.userContentController.userScripts.count, @"page configuration");
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:config];
    Completion *completion = [Completion new];
    view.navigationDelegate = completion;
    [view loadRequest:[NSURLRequest requestWithURL:url]];
    NSDate *deadline = [NSDate dateWithTimeIntervalSinceNow:8];
    while (!completion.finished || view.loading || ![view.title isEqual:@"Static"]) {
        check(deadline.timeIntervalSinceNow > 0, @"document load");
        CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true);
    }
    __block BOOL done = NO;
    [view evaluateJavaScript:@"document.querySelector('button').click();"
        "[document.readyState,document.querySelector('main').textContent,"
        "frames[0].document.querySelector('p').textContent,!!window.inlineRan,!!window.childRan,"
        "!!window.loaded,!!window.clicked,!!window.myphp,!!window.webkit?.messageHandlers?.myphp]"
        completionHandler:^(id result, NSError *error) {
            NSNumber *ran = @(!scriptless);
            check(!error && [result isEqual:@[@"complete",@"Readable",@"Child",ran,ran,ran,ran,@NO,@NO]],
                  error.description ?: [result componentsJoinedByString:@":"]);
            done = YES;
        }];
    while (!done) {
        check(deadline.timeIntervalSinceNow > 0, @"host inspection");
        CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true);
    }
}

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 2 && atoi(argv[1]) > 0, @"loopback port");
    NSURL *url = [NSURL URLWithString:[NSString stringWithFormat:@"http://127.0.0.1:%d/static", atoi(argv[1])]];
    verify(url, NO);
    verify(url, YES);
    puts("PASS: inline, child frame, load and click handlers ran only in control; static text and host inspection retained");
    return 0;
} }
