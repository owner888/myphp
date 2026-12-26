// A single WKUIDelegate open-panel reply. Only UIKit can supply file
// URLs. No names, paths or bytes cross the app's PHP event channel.
#import <UIKit/UIKit.h>
#import <UniformTypeIdentifiers/UniformTypeIdentifiers.h>

@interface MyphpWebUpload : NSObject <UIDocumentPickerDelegate, UIAdaptivePresentationControllerDelegate>
@property(nonatomic, weak) UIDocumentPickerViewController *picker;
@property(nonatomic) BOOL multiple;
@property(nonatomic, copy) void (^finish)(NSArray<NSURL *> *);
@end

@implementation MyphpWebUpload
- (void)resolve:(NSArray<NSURL *> *)files {
    void (^finish)(NSArray *) = self.finish;
    if (!finish) return;
    self.finish = nil;
    self.picker.delegate = nil;
    self.picker = nil;
    finish(files);
}
- (void)cancel {
    UIDocumentPickerViewController *picker = self.picker;
    [self resolve:nil];
    if (picker.presentingViewController) [picker dismissViewControllerAnimated:NO completion:nil];
}
- (void)present:(UIViewController *)parent {
    if (!parent || parent.presentedViewController || parent.isBeingDismissed) { [self resolve:nil]; return; }
    UIDocumentPickerViewController *picker = [[UIDocumentPickerViewController alloc]
        initForOpeningContentTypes:@[UTTypeData] asCopy:YES];
    picker.allowsMultipleSelection = self.multiple;
    picker.delegate = self;
    picker.presentationController.delegate = self;
    self.picker = picker;
    // Files connects asynchronously. Do not cancel the WebKit reply
    // just because UIKit hasn't installed the remote controller yet.
    __weak MyphpWebUpload *weak = self;
    [parent presentViewController:picker animated:YES completion:^{
        MyphpWebUpload *upload = weak;
        if (!upload.finish || upload.picker != picker) {
            if (picker.presentingViewController) [picker dismissViewControllerAnimated:NO completion:nil];
        } else if (!picker.presentingViewController) {
            [upload resolve:nil];
        } else {
            picker.presentationController.delegate = upload;
        }
    }];
}
- (void)presentationControllerDidDismiss:(UIPresentationController *)controller {
    if (controller.presentedViewController == self.picker) [self resolve:nil];
}
- (void)documentPickerWasCancelled:(UIDocumentPickerViewController *)picker {
    if (picker == self.picker) [self resolve:nil];
}
- (void)documentPicker:(UIDocumentPickerViewController *)picker didPickDocumentsAtURLs:(NSArray<NSURL *> *)urls {
    if (!picker || picker != self.picker || !self.finish) return;
    if (!urls.count || (!self.multiple && urls.count != 1)) { [self resolve:nil]; return; }
    for (NSURL *url in urls) {
        NSNumber *regular = nil, *link = nil;
        if (!url.isFileURL || ![url getResourceValue:&regular forKey:NSURLIsRegularFileKey error:nil]
            || !regular.boolValue || ![url getResourceValue:&link forKey:NSURLIsSymbolicLinkKey error:nil] || link.boolValue) {
            [self resolve:nil];
            return;
        }
    }
    [self resolve:urls];
}
@end
