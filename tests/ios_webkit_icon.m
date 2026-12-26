// The HTTP adapter narrows the transport to the ephemeral fixture ports.
// Exercise actual WebKit fetch policy, not a substitute URLSession.
#import <UIKit/UIKit.h>
#import "LoopbackNavigation.h"

static void check(BOOL ok, NSString *why) {
    if (!ok) { NSLog(@"FAIL: %@", why); exit(1); }
}
static void until(BOOL (^ready)(void)) {
    NSDate *end = [NSDate dateWithTimeIntervalSinceNow:8];
    while (!ready()) {
        check(end.timeIntervalSinceNow > 0, @"icon callback");
        CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true);
    }
}
static void refused(WKWebView *view, NSString *candidate) {
    __block BOOL done = NO;
    [view callAsyncJavaScript:@"document.querySelector('link').href = href" arguments:@{@"href":candidate}
        inFrame:nil inContentWorld:WKContentWorld.defaultClientWorld completionHandler:^(id value, NSError *error) {
            check(!error, error.description);
            web_read_icon(view, view.URL.absoluteString, ^(NSString *png) {
                check(!png, @"invalid candidate produced an icon");
                done = YES;
            });
        }];
    until(^BOOL{ return done; });
}

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 3, @"fixture ports");
    NSURL *url = [NSURL URLWithString:[NSString stringWithFormat:@"http://127.0.0.1:%d/icon-page", atoi(argv[1])]];
    MyphpWebNavigation *nav = [MyphpWebNavigation new];
    nav.isolated = YES;
    nav.scriptless = YES;
    nav.faviconRequests = YES;
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:[nav configurationWithBridge:nil]];
    __block int icons = 0;
    nav.send = ^(NSArray *event) {
        check(![event[0] isEqual:@"fail"] && ![event[0] isEqual:@"gone"], event[0]);
        if (![event[0] isEqual:@"favicon"]) return;
        NSData *bytes = [[NSData alloc] initWithBase64EncodedString:event[2] options:0];
        UIImage *image = [UIImage imageWithData:bytes];
        check([event[1] isEqual:url.absoluteString] && bytes.length <= 12288
              && CGSizeEqualToSize(image.size, CGSizeMake(32,32)), @"same document, 32pt PNG");
        icons++;
    };
    [nav attach:view];
    check([nav loadURL:url inView:view] != nil, @"scriptless load");
    until(^BOOL{ return icons == 1; });
    refused(view, [NSString stringWithFormat:@"http://127.0.0.1:%d/icon.png", atoi(argv[2])]);
    refused(view, @"/icon-redirect");
    refused(view, @"/oversize");
    refused(view, @"data:image/svg+xml,invalid");
    check(icons == 1, @"one icon only");
    [nav detach:view];
    check(!nav.faviconRequests, @"detach invalidates icon subscription");
    return 0;
} }
