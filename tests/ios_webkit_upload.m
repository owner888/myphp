// Only the test host substitutes the presenter and the HTTPS/key scene
// check. Real WKUIDelegate, file input, picker callback and DOM bytes.
#import <UIKit/UIKit.h>
#import "LoopbackNavigation.h"

static void check(BOOL ok, NSString *why) {
    if (!ok) { NSLog(@"FAIL: %@", why); exit(1); }
}
static void until(BOOL (^ready)(void)) {
    NSDate *end = [NSDate dateWithTimeIntervalSinceNow:6];
    while (!ready()) {
        check(end.timeIntervalSinceNow > 0, @"upload callback timed out");
        CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true);
    }
}

// Run the production picker construction and delegate setup. Substitute
// only the final presentation, not the app's upload opt-in or file checks.
@interface SelectionPresenter : UIViewController
@property(nonatomic, copy) void (^selected)(UIDocumentPickerViewController *);
@end
@implementation SelectionPresenter
- (void)presentViewController:(UIViewController *)controller animated:(BOOL)animated completion:(void (^)(void))completion {
    check([controller isKindOfClass:UIDocumentPickerViewController.class], @"system document picker");
    // Return without a presentation relationship, as the system Files
    // controller does. Its selection must still resolve WebKit once.
    dispatch_async(dispatch_get_main_queue(), ^{
        check(completion != nil, @"remote presentation has a completion handler");
        self.selected((UIDocumentPickerViewController *)controller);
        completion(); // ignored after the picker has already answered
    });
}
@end

@interface SelectionAudit : MyphpWebNavigation
@property(nonatomic) int refused;
@property(nonatomic) int presented;
@property(nonatomic) BOOL fixture;
@property(nonatomic) BOOL cancel;
@property(nonatomic) BOOL retirePanel;
@property(nonatomic, strong) NSArray<NSURL *> *files;
@end

@implementation SelectionAudit
- (BOOL)secureFileContext:(WKWebView *)view {
    check(![super secureFileContext:view], @"loopback without secure key scene must fail closed");
    return self.fixture && self.isolated && !view.hidden && !self.terminated;
}
- (void)webView:(WKWebView *)view decidePolicyForNavigationAction:(WKNavigationAction *)action
 decisionHandler:(void (^)(WKNavigationActionPolicy))reply {
    [super webView:view decidePolicyForNavigationAction:action decisionHandler:^(WKNavigationActionPolicy policy) {
        if (policy == WKNavigationActionPolicyCancel) self.refused++;
        reply(policy);
    }];
}
- (void)selected:(UIDocumentPickerViewController *)picker {
    self.presented++;
    MyphpWebUpload *upload = self.upload;
    check(upload && picker == upload.picker && picker.delegate == upload
        && picker.allowsMultipleSelection == upload.multiple, @"native picker options and delegate");
    if (self.cancel) [upload documentPickerWasCancelled:picker];
    if (self.retirePanel) [self supersede];
    [upload documentPicker:picker didPickDocumentsAtURLs:self.files];
    [upload documentPickerWasCancelled:picker];
    check(!self.upload && !upload.finish, @"exactly one reply");
}
@end

static void exercise(WKWebView *view, BOOL multiple, NSString *expected) {
    __block NSString *answer = nil;
    [view callAsyncJavaScript:
        @"const i=document.createElement('input');i.type='file';i.multiple=multi;document.body.append(i);"
         "return new Promise(resolve=>{i.oncancel=()=>resolve('cancel:'+i.files.length);"
         "i.onchange=async()=>{const names=[];for(const f of i.files){"
         "const r=await fetch('/selected',{method:'POST',body:f});if(!r.ok)return resolve('failed');"
         "names.push(await f.text())}resolve(names.join(','))};i.showPicker()})"
        arguments:@{@"multi":@(multiple)} inFrame:nil inContentWorld:WKContentWorld.defaultClientWorld
        completionHandler:^(id result, NSError *error) { check(!error,error.description); answer = result; }];
    until(^BOOL{ return answer != nil; });
    check([answer isEqual:expected], [NSString stringWithFormat:@"expected %@, got %@", expected, answer]);
}

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 4, @"ports and synthetic files");
    NSURL *url = [NSURL URLWithString:[NSString stringWithFormat:@"http://127.0.0.1:%d/upload-form", atoi(argv[1])]];
    NSURL *dir = [NSURL fileURLWithPath:[NSString stringWithUTF8String:argv[2]] isDirectory:YES];
    NSURL *one = [dir URLByAppendingPathComponent:@"one.txt"], *two = [dir URLByAppendingPathComponent:@"two.txt"];
    SelectionAudit *nav = [SelectionAudit new];
    nav.isolated = YES;
    nav.scriptless = web_ios26();
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:[nav configurationWithBridge:nil]];
    [nav attach:view];
    UIWindow *window = [[UIWindow alloc] initWithFrame:view.bounds];
    SelectionPresenter *presenter = [SelectionPresenter new];
    presenter.selected = ^(UIDocumentPickerViewController *picker) { [nav selected:picker]; };
    window.rootViewController = presenter;
    [window.rootViewController.view addSubview:view];
    window.hidden = NO;
    __block BOOL finished = NO;
    __weak MyphpWebNavigation *weak = nav;
    nav.send = ^(NSArray *event) {
        if ([event[0] isEqual:@"finish"]) finished = YES;
        if ([event[0] isEqual:@"policy"]) {
            NSString *path = [NSURL URLWithString:event[2]].path;
            check([path isEqual:@"/multipart"] || [path isEqual:@"/uploaded"], @"only same-origin form and redirect");
            dispatch_async(dispatch_get_main_queue(), ^{ [weak decide:[event[1] intValue] allow:YES]; });
        }
        check(![event.description containsString:@"one.txt"] && ![event.description containsString:@"sample data.bin"]
            && ![event.description containsString:dir.path], @"no filenames or paths in native events");
        check(![event[0] isEqual:@"fail"] && ![event[0] isEqual:@"gone"], event[0]);
    };
    check([nav loadURL:url inView:view] != nil, @"fixture load");
    until(^BOOL{ return finished; });
    nav.files = @[one];
    nav.allowsFileUploads = YES;
    exercise(view, NO, @"cancel:0");
    check(nav.presented == 0, @"no trusted scene");
    nav.fixture = YES;
    exercise(view, NO, @"one");
    nav.files = @[one,two];
    exercise(view, NO, @"cancel:0");
    exercise(view, YES, @"one,two");
    nav.files = @[dir];
    exercise(view, NO, @"cancel:0");
    nav.files = @[[dir URLByAppendingPathComponent:@"link"]];
    exercise(view, NO, @"cancel:0");
    nav.files = @[one];
    nav.cancel = YES;
    exercise(view, NO, @"cancel:0");
    nav.cancel = NO;
    nav.retirePanel = YES;
    exercise(view, NO, @"cancel:0");
    check(nav.presented == 7, @"unexpected picker count");
    nav.retirePanel = NO;
    nav.allowsFileUploads = NO;
    exercise(view, NO, @"cancel:0");
    check(nav.presented == 7, @"disabled tab never presents");
    nav.allowsFileUploads = YES;
    for (int count = 1; count <= 2; count++) {
        if (count == 2) {
            finished = NO;
            check([nav loadURL:url inView:view] != nil, @"return to form");
            until(^BOOL{ return finished; });
            nav.files = @[one, [dir URLByAppendingPathComponent:@"sample data.bin"]];
        }
        __block BOOL ready = NO;
        [view callAsyncJavaScript:@"const i=document.forms[0].elements.files; i.multiple=multi;"
            "return new Promise(resolve=>{i.onchange=()=>resolve(i.files.length); i.oncancel=()=>resolve(0); i.showPicker()})"
            arguments:@{@"multi":@(count == 2)} inFrame:nil inContentWorld:WKContentWorld.defaultClientWorld
            completionHandler:^(id result,NSError *error){ check(!error && [result intValue] == count, @"real form input"); ready = YES; }];
        until(^BOOL{ return ready; });
        if (count == 1) {
            NSString *foreign = [NSString stringWithFormat:@"document.forms[0].action='http://127.0.0.1:%d/rejected';document.forms[0].requestSubmit()", atoi(argv[3])];
            [view evaluateJavaScript:foreign completionHandler:^(id result,NSError *error){ check(!error, @"foreign form activation"); }];
            until(^BOOL{ return nav.refused == 1 && !view.loading; });
            check([view.URL isEqual:url], @"denied upload keeps document");
        }
        finished = NO;
        [view evaluateJavaScript:@"document.forms[0].action='/multipart';document.forms[0].requestSubmit()"
            completionHandler:^(id result,NSError *error){ check(!error, @"native form activation"); }];
        until(^BOOL{ return finished && !view.loading && [view.URL.path isEqual:@"/uploaded"]; });
    }
    check(nav.presented == 9, @"two additional picker presentations");
    puts("PASS: native picker setup, ordinary multipart single/multiple, binary bytes, redirect and foreign POST refusal");
    [nav detach:view];
    window.hidden = YES;
    return 0;
} }
