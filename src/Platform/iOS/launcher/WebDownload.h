// One explicit download and one export sheet. No website-selected path,
// arbitrary application directory, unsolicited save or automatic opening.
#import <UIKit/UIKit.h>
#import "WebCheckpoint.h"

// Append only the sampled prefix. WebKit may have written additional bytes
// between the sample and cancellation. The next Range starts at the sample.
static BOOL web_append_segment(int source, NSURL *file, off_t start, off_t bytes) {
    int out = open(file.fileSystemRepresentation, O_WRONLY | O_NOFOLLOW | (start ? O_APPEND : O_CREAT | O_EXCL), 0600);
    struct stat info;
    BOOL ok = out >= 0 && !fstat(out, &info) && S_ISREG(info.st_mode) && info.st_size == start;
    char buffer[65536];
    while (ok && bytes > 0) {
        ssize_t n = read(source, buffer, MIN((off_t)sizeof(buffer), bytes));
        ok = n > 0 && write(out, buffer, n) == n;
        bytes -= n;
    }
    close(source);
    return out >= 0 && !close(out) && ok;
}

// Main-queue budget for the declared payloads, including paused checkpoints
// and pending Files sheets. It is not a measurement of free device storage.
static const unsigned long long web_export_limit = 256ULL * 1024 * 1024;
static unsigned long long web_export_reserved;

@class MyphpWebDownload;
static void (*web_continue_download)(MyphpWebDownload *);

@interface MyphpWebDownload : NSObject <WKDownloadDelegate, UIDocumentPickerDelegate, UIAdaptivePresentationControllerDelegate>
@property(nonatomic, strong) WKDownload *transfer;
@property(nonatomic, strong) NSTimer *inactivity;
@property(nonatomic, weak) WKWebView *owner;
@property(nonatomic, strong) NSURL *target;
@property(nonatomic, copy) BOOL (^canRedirect)(NSURL *);
@property(nonatomic, strong) NSURL *redirected;
@property(nonatomic) NSUInteger redirects;
@property(nonatomic, strong) NSURL *file;
@property(nonatomic, strong) NSURL *segment;
@property(nonatomic, copy) NSString *validator;
@property(nonatomic, strong) NSData *expectedResponse;
@property(nonatomic) BOOL retainingPrefix;
@property(nonatomic) BOOL requiresPDF;
@property(nonatomic, copy) NSString *mime;
@property(nonatomic) long long offset;
@property(nonatomic) BOOL paused;
@property(nonatomic) BOOL acceptingBytes;
@property(nonatomic) BOOL away;
@property(nonatomic) BOOL deferredFinish;
@property(nonatomic, strong) NSProgress *systemProgress;
@property(nonatomic, copy) void (^completeSystemTask)(BOOL);
@property(nonatomic) NSUInteger generation;
@property(nonatomic) UIBackgroundTaskIdentifier task;
@property(nonatomic) unsigned long long expected;
@property(nonatomic, copy) NSString *exportName;
@property(nonatomic, weak) UIDocumentPickerViewController *picker;
@property(nonatomic, copy) BOOL (^valid)(void);
@property(nonatomic, copy) void (^finish)(NSString *);
@property(nonatomic) int identifier;
@property(nonatomic) long long received;
@property(nonatomic, copy) void (^progress)(long long, long long, int);
@end

@implementation MyphpWebDownload
- (instancetype)init {
    if ((self = [super init])) _task = UIBackgroundTaskInvalid;
    return self;
}
- (UIBackgroundTaskIdentifier)beginTime:(void (^)(void))expire {
    return [UIApplication.sharedApplication beginBackgroundTaskWithName:@"MyPHP WebKit download" expirationHandler:expire];
}
- (void)endTime:(UIBackgroundTaskIdentifier)task {
    [UIApplication.sharedApplication endBackgroundTask:task];
}
- (void)releaseTime {
    ++self.generation;
    UIBackgroundTaskIdentifier task = self.task;
    self.task = UIBackgroundTaskInvalid;
    if (task != UIBackgroundTaskInvalid) [self endTime:task];
}
// Bind a grant to one segment. A resumed request must get a new grant.
- (BOOL)continueTransfer:(WKDownload *)source progress:(NSProgress *)progress completion:(void (^)(BOOL))completion {
    if (!source || source != self.transfer || !self.finish || !self.acceptingBytes || self.away ||
        !self.valid() || !progress || self.completeSystemTask) return NO;
    self.systemProgress = progress;
    progress.totalUnitCount = self.expected;
    progress.completedUnitCount = self.received;
    self.completeSystemTask = completion;
    return YES;
}
- (void)expireTransfer:(WKDownload *)source {
    if (source && self.transfer == source && self.completeSystemTask) [self cancel];
}
- (void)finishSystemTask:(BOOL)success {
    void (^complete)(BOOL) = self.completeSystemTask;
    if (!complete) return;
    self.completeSystemTask = nil;
    if (success) self.systemProgress.completedUnitCount = self.expected;
    self.systemProgress = nil;
    complete(success);
}
// Bound a silent WebKit start or body independently of NSURLRequest's
// transport timeout. A timeout is failure, never permission to retry.
- (NSTimeInterval)inactivityLimit { return 30; }
- (void)stopTracking {
    [self.inactivity invalidate];
    self.inactivity = nil;
}
- (void)noteActivity {
    if (!self.finish) return;
    NSTimeInterval limit = [self inactivityLimit];
    if (self.inactivity) {
        self.inactivity.fireDate = [NSDate dateWithTimeIntervalSinceNow:limit];
        return;
    }
    __weak MyphpWebDownload *weak = self;
    self.inactivity = [NSTimer scheduledTimerWithTimeInterval:limit repeats:NO block:^(NSTimer *timer) {
        MyphpWebDownload *job = weak;
        if (job.inactivity != timer || !job.finish) return;
        WKDownload *source = job.transfer;
        [job end:@"fail"];
        [source cancel:nil];
    }];
}
// No new requests or Files presentation from the inactive scene.
- (void)leaveScene {
    if (self.away || !self.finish || !self.acceptingBytes || !self.transfer) return;
    self.away = YES;
    if (self.completeSystemTask) return;
    [self stopTracking];
    NSUInteger generation = ++self.generation;
    __weak MyphpWebDownload *weak = self;
    self.task = [self beginTime:^{
        MyphpWebDownload *live = weak;
        if (live.away && live.generation == generation) [live cancel];
    }];
    if (self.task == UIBackgroundTaskInvalid) [self cancel];
}
- (void)returnToScene {
    if (!self.away || !self.finish) return;
    self.away = NO;
    [self releaseTime];
    if (!self.valid()) { [self cancel]; return; }
    if (self.deferredFinish) {
        self.deferredFinish = NO;
        [self downloadDidFinish:self.transfer];
    } else {
        [self noteActivity];
        [self sample];
    }
}
// Sample NSProgress only during the transfer. Do not enqueue a PHP callback
// for each chunk, or keep a retired download alive with the next tick.
- (BOOL)canPause {
    return !self.away && self.validator && self.transfer && self.acceptingBytes && self.received > self.offset
        && self.received < (long long)self.expected;
}
- (long long)segmentProgress:(long long)reported {
    if (!self.acceptingBytes) return reported;
    // Ordinary downloads use WebKit while its count advances. If the last
    // update was coalesced, the staged prefix can still prove activity.
    if (!self.validator) {
        long long previous = self.systemProgress ? self.systemProgress.completedUnitCount : self.received;
        if (reported > previous) return reported;
    }
    // Range always needs a real partial prefix. Never infer completion from size.
    struct stat info;
    if (!self.segment || lstat(self.segment.fileSystemRepresentation, &info) ||
        !S_ISREG(info.st_mode) || info.st_size <= 0 || info.st_size >= (long long)self.expected - self.offset)
        return self.validator ? 0 : reported;
    return self.validator ? info.st_size : MAX(info.st_size, reported);
}
- (void)sample {
    if ((self.away && !self.systemProgress) || !self.finish || !self.transfer || !self.expected) return;
    NSUInteger generation = self.generation;
    long long received = self.offset + [self segmentProgress:self.transfer.progress.completedUnitCount];
    if (self.systemProgress && received > self.systemProgress.completedUnitCount && received < (long long)self.expected) {
        [self noteActivity];
        self.systemProgress.completedUnitCount = received;
    }
    if (!self.away && received > self.received && received < (long long)self.expected) {
        if (!self.systemProgress) [self noteActivity];
        self.received = received;
        self.progress(received, self.expected, 1);
    }
    __weak WKDownload *source = self.transfer;
    __weak MyphpWebDownload *weak = self;
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, NSEC_PER_SEC / 8), dispatch_get_main_queue(), ^{
        if (source && weak.transfer == source && weak.generation == generation) [weak sample];
    });
}
- (void)end:(NSString *)status {
    void (^finish)(NSString *) = self.finish;
    if (!finish) return;
    self.finish = nil;
    [self stopTracking];
    [self finishSystemTask:NO];
    [self releaseTime];
    web_export_reserved -= self.expected;
    self.valid = nil;
    self.transfer.delegate = nil;
    self.transfer = nil;
    self.picker.delegate = nil;
    self.picker = nil;
    if (self.file) {
        [NSFileManager.defaultManager removeItemAtURL:self.file.URLByDeletingLastPathComponent error:nil];
        self.file = nil;
    }
    int state = [status isEqual:@"saved"] ? 3 : [status isEqual:@"cancel"] ? 4 : 5;
    if (self.progress) self.progress(self.received, self.expected ? (long long)self.expected : -1, state);
    self.progress = nil;
    finish(status);
}
- (void)cancel {
    if (!self.finish) return;
    UIDocumentPickerViewController *picker = self.picker;
    WKDownload *download = self.deferredFinish ? nil : self.transfer;
    [self end:@"cancel"];
    [download cancel:nil];
    if (picker.presentingViewController) [picker dismissViewControllerAnimated:NO completion:nil];
}
- (NSURL *)checkpoint:(WKWebView *)view {
    if (@available(iOS 17.0, *)) {
        WKWebsiteDataStore *store = view.configuration.websiteDataStore;
        return store.isPersistent ? web_checkpoint_url(store.identifier) : nil;
    }
    return nil;
}
- (BOOL)defer {
    if (!self.finish || !self.paused || !self.valid() || self.retainingPrefix) return NO;
    NSURL *slot = [self checkpoint:self.owner];
    if (!slot || !self.validator || !self.offset) return NO;
    NSURL *file = self.file;
    int fd = open(file.fileSystemRepresentation, O_RDWR | O_NOFOLLOW);
    if (fd < 0) return NO;
    WebCheckpoint record = {.total = self.expected, .created = (int64_t)NSDate.date.timeIntervalSince1970};
    web_checkpoint_digest(self.target.absoluteString, record.target);
    web_response_digest(self.mime, self.validator, record.response);
    self.retainingPrefix = YES;
    off_t offset = self.offset;
    dispatch_async(dispatch_get_global_queue(QOS_CLASS_UTILITY, 0), ^{
        BOOL ok = web_checkpoint_io(fd, offset, record, YES);
        close(fd);
        dispatch_async(dispatch_get_main_queue(), ^{
            if (!self.finish) return;
            BOOL retained = ok && self.valid() && [[self checkpoint:self.owner] isEqual:slot]
                && [NSFileManager.defaultManager setAttributes:@{NSFileProtectionKey:NSFileProtectionComplete}
                    ofItemAtPath:file.path error:nil]
                && !rename(file.fileSystemRepresentation, slot.fileSystemRepresentation);
            [self end:retained ? @"deferred" : @"fail"];
        });
    });
    return YES;
}
// Only after a fresh confirmed one-shot offer, never at startup.
- (BOOL)claimCheckpoint:(WKWebView *)view {
    NSURL *slot = [self checkpoint:view];
    if (!slot) return NO;
    WebCheckpoint record;
    off_t offset;
    int fd = web_checkpoint_open(slot, &offset, &record, web_export_limit);
    if (fd < 0) return NO;
    unsigned char target[CC_SHA256_DIGEST_LENGTH];
    web_checkpoint_digest(self.target.absoluteString, target);
    if (memcmp(record.target, target, sizeof(target))) { close(fd); return NO; }
    NSURL *dir = [NSFileManager.defaultManager.temporaryDirectory URLByAppendingPathComponent:NSUUID.UUID.UUIDString isDirectory:YES];
    NSURL *file = [dir URLByAppendingPathComponent:@"Download"];
    if (record.total > web_export_limit - web_export_reserved ||
        ![NSFileManager.defaultManager createDirectoryAtURL:dir withIntermediateDirectories:NO
            attributes:@{NSFilePosixPermissions:@0700} error:nil]) {
        close(fd);
        [self end:@"fail"];
        return YES;
    }
    self.file = file;
    if (rename(slot.fileSystemRepresentation, file.fileSystemRepresentation)) {
        close(fd);
        [self end:@"fail"];
        return YES;
    }
    self.expected = record.total;
    web_export_reserved += record.total;
    self.expectedResponse = [NSData dataWithBytes:record.response length:sizeof(record.response)];
    self.offset = self.received = offset;
    dispatch_async(dispatch_get_global_queue(QOS_CLASS_UTILITY, 0), ^{
        BOOL ok = web_checkpoint_io(fd, offset, record, NO);
        close(fd);
        dispatch_async(dispatch_get_main_queue(), ^{
            if (!self.finish) return;
            if (!ok || !self.valid()) { [self end:@"fail"]; return; }
            self.progress(self.received, self.expected, 1);
            [self start:view];
        });
    });
    return YES;
}
- (void)start:(WKWebView *)view {
    NSMutableURLRequest *request = [NSMutableURLRequest requestWithURL:self.target cachePolicy:NSURLRequestReloadIgnoringLocalCacheData timeoutInterval:30];
    self.owner = view;
    if (!self.offset && [self claimCheckpoint:view]) return;
    if (self.offset) {
        [request setValue:[NSString stringWithFormat:@"bytes=%lld-", self.offset] forHTTPHeaderField:@"Range"];
        if (self.validator) [request setValue:self.validator forHTTPHeaderField:@"If-Range"];
    }
    [self noteActivity];
    __weak MyphpWebDownload *weak = self;
    [view startDownloadUsingRequest:request completionHandler:^(WKDownload *download) {
        MyphpWebDownload *job = weak;
        if (!job.finish || !job.valid() || !job.owner || download.webView != job.owner ||
            ![download.originalRequest.URL isEqual:job.target]) {
            [download cancel:nil];
            [job end:@"fail"];
            return;
        }
        job.transfer = download;
        download.delegate = job;
        [job noteActivity];
    }];
}
- (void)download:(WKDownload *)download willPerformHTTPRedirection:(NSHTTPURLResponse *)response
 newRequest:(NSURLRequest *)request decisionHandler:(void (^)(WKDownloadRedirectPolicy))reply {
    // Keep the original user-approved URL for identity. A Range or If-Range
    // validator must never be forwarded to a different resource.
    if (download == self.transfer && self.finish && self.canRedirect && self.valid()
        && !self.offset && !self.acceptingBytes && self.redirects < 3
        && [response.URL isEqual:(self.redirected ?: self.target)]
        && [request.HTTPMethod isEqual:@"GET"] && !request.HTTPBody && !request.HTTPBodyStream
        && request.URL.absoluteString.length <= 4096 && self.canRedirect(request.URL)) {
        [self noteActivity];
        self.redirected = request.URL;
        self.redirects++;
        reply(WKDownloadRedirectPolicyAllow);
        return;
    }
    reply(WKDownloadRedirectPolicyCancel);
    if (download == self.transfer) [self end:@"fail"];
}
- (void)download:(WKDownload *)download didReceiveAuthenticationChallenge:(NSURLAuthenticationChallenge *)challenge
 completionHandler:(void (^)(NSURLSessionAuthChallengeDisposition, NSURLCredential *))reply {
    BOOL trust = [challenge.protectionSpace.authenticationMethod isEqual:NSURLAuthenticationMethodServerTrust];
    reply(trust ? NSURLSessionAuthChallengePerformDefaultHandling : NSURLSessionAuthChallengeCancelAuthenticationChallenge, nil);
}
- (void)download:(WKDownload *)download decideDestinationUsingResponse:(NSURLResponse *)response
 suggestedFilename:(NSString *)suggestion completionHandler:(void (^)(NSURL *))reply {
    // Never use either the URL or the suggested name as a path component.
    NSDictionary *allowed = @{@"application/pdf":@"pdf", @"image/png":@"png", @"image/jpeg":@"jpg",
                              @"text/plain":@"txt", @"application/zip":@"zip", @"application/octet-stream":@"bin"};
    NSString *ext = allowed[response.MIMEType.lowercaseString ?: @""];
    if (download != self.transfer) { reply(nil); return; }
    NSHTTPURLResponse *http = [response isKindOfClass:NSHTTPURLResponse.class] ? (id)response : nil;
    NSString *etag = [http valueForHTTPHeaderField:@"ETag"];
    NSString *range = [http valueForHTTPHeaderField:@"Content-Range"];
    BOOL resuming = self.offset > 0;
    // A relaunch has no raw ETag to send. Require an exact 206 with
    // the original strong validator and MIME before accepting bytes.
    if (resuming && self.expectedResponse && etag.length > 0 && etag.length <= 512 && ext) {
        unsigned char key[CC_SHA256_DIGEST_LENGTH];
        web_response_digest(response.MIMEType.lowercaseString, etag, key);
        if (![self.expectedResponse isEqual:[NSData dataWithBytes:key length:sizeof(key)]]) {
            reply(nil);
            [self end:@"fail"];
            return;
        }
        self.mime = response.MIMEType.lowercaseString;
        self.validator = etag;
    }
    BOOL validRange = resuming
        ? http.statusCode == 206 && [etag isEqual:self.validator] && [response.MIMEType.lowercaseString isEqual:self.mime]
          && [range isEqual:[NSString stringWithFormat:@"bytes %lld-%llu/%llu", self.offset, self.expected-1, self.expected]]
          && response.expectedContentLength == (long long)self.expected - self.offset
        : http.statusCode == 200 && !range;
    if (!ext || (self.requiresPDF && ![ext isEqual:@"pdf"]) || !self.finish || !self.valid() || self.acceptingBytes || !validRange
        || ![response.URL isEqual:(self.redirected ?: self.target)] || ![response isKindOfClass:NSHTTPURLResponse.class]
        || response.expectedContentLength <= 0
        || (!resuming && (unsigned long long)response.expectedContentLength > web_export_limit - web_export_reserved)
        || [((NSHTTPURLResponse *)response) valueForHTTPHeaderField:@"Content-Encoding"].length) {
        reply(nil);
        [self end:@"fail"];
        return;
    }
    [self noteActivity];
    if (resuming) {
        if (self.expectedResponse) {
            NSURL *named = [self.file URLByAppendingPathExtension:ext];
            if (![NSFileManager.defaultManager moveItemAtURL:self.file toURL:named error:nil]) {
                reply(nil);
                [self end:@"fail"];
                return;
            }
            self.file = named;
            self.expectedResponse = nil;
        }
        self.segment = [self.file.URLByDeletingLastPathComponent URLByAppendingPathComponent:NSUUID.UUID.UUIDString];
        self.acceptingBytes = YES;
        reply(self.segment);
        if (web_continue_download && self.acceptingBytes && self.expected-self.offset > 32*1024*1024) web_continue_download(self);
        [self sample];
        return;
    }
    if (!self.redirected && [[[http valueForHTTPHeaderField:@"Accept-Ranges"] lowercaseString] isEqual:@"bytes"]
        && etag.length >= 3 && etag.length <= 512
        && [etag rangeOfString:@"^\"[!#-~]+\"$" options:NSRegularExpressionSearch].length == etag.length) {
        self.validator = etag;
        self.mime = response.MIMEType.lowercaseString;
    }
    NSURL *dir = [NSFileManager.defaultManager.temporaryDirectory URLByAppendingPathComponent:NSUUID.UUID.UUIDString isDirectory:YES];
    if (![NSFileManager.defaultManager createDirectoryAtURL:dir withIntermediateDirectories:NO
              attributes:@{NSFilePosixPermissions:@0700} error:nil]) {
        reply(nil);
        [self end:@"fail"];
        return;
    }
    self.expected = response.expectedContentLength;
    web_export_reserved += self.expected;
    self.file = [dir URLByAppendingPathComponent:[@"Download" stringByAppendingPathExtension:ext]];
    self.segment = self.validator ? [dir URLByAppendingPathComponent:NSUUID.UUID.UUIDString] : self.file;
    self.acceptingBytes = YES;
    self.progress(0, self.expected, 1);
    reply(self.segment);
    if (web_continue_download && self.acceptingBytes && self.expected > 32*1024*1024) web_continue_download(self);
    [self sample];
}
- (void)exportFile:(UIViewController *)parent {
    if (!parent || parent.presentedViewController || parent.isBeingDismissed) { [self end:@"fail"]; return; }
    UIDocumentPickerViewController *picker = [[UIDocumentPickerViewController alloc] initForExportingURLs:@[self.file] asCopy:YES];
    picker.delegate = self;
    picker.presentationController.delegate = self;
    self.picker = picker;
    // Files starts a remote controller. Neither presentation relationship
    // need exist on return; keep the staged file until UIKit answers.
    __weak MyphpWebDownload *weak = self;
    [parent presentViewController:picker animated:YES completion:^{
        MyphpWebDownload *job = weak;
        if (!job.finish || job.picker != picker) {
            if (picker.presentingViewController) [picker dismissViewControllerAnimated:NO completion:nil];
        } else if (!picker.presentingViewController) {
            [job end:@"fail"];
        } else {
            picker.presentationController.delegate = job;
        }
    }];
}
- (void)verifyExport:(WKWebView *)view {
    if (!self.finish) return;
    NSDictionary *info = [NSFileManager.defaultManager attributesOfItemAtPath:self.file.path error:nil];
    if (!self.valid() || ![info.fileType isEqual:NSFileTypeRegular] || !info.fileSize || info.fileSize != self.expected) {
        [self end:@"fail"];
        return;
    }
    self.transfer.delegate = nil;
    self.transfer = nil;
    if (self.received != (long long)self.expected) {
        self.received = self.expected;
        self.progress(self.received, self.expected, 1);
    }
    self.exportName = self.file.lastPathComponent;
    [self exportFile:view.window.rootViewController];
}
// Read through an already-open descriptor: cancellation can unlink the
// staging file. Never parse opaque resume data or trust a replacement 200.
- (int)openSegment:(long long)bytes exact:(BOOL)exact {
    int fd = open(self.segment.fileSystemRepresentation, O_RDONLY | O_NOFOLLOW);
    struct stat info;
    if (fd >= 0 && !fstat(fd, &info) && S_ISREG(info.st_mode)
        && (exact ? info.st_size == bytes : info.st_size >= bytes)) return fd;
    if (fd >= 0) close(fd);
    return -1;
}
- (void)append:(int)fd finalView:(WKWebView *)view {
    if (!self.finish || !self.valid()) { close(fd); [self end:@"fail"]; return; }
    NSURL *file = self.file, *segment = self.segment;
    long long start = self.offset, end = view ? (long long)self.expected : self.received;
    dispatch_async(dispatch_get_global_queue(QOS_CLASS_UTILITY, 0), ^{
        BOOL ok = web_append_segment(fd, file, start, end-start);
        [NSFileManager.defaultManager removeItemAtURL:segment error:nil];
        dispatch_async(dispatch_get_main_queue(), ^{
            if (!self.finish) return;
            if (!ok || !self.valid()) { [self end:@"fail"]; return; }
            if (view) { [self verifyExport:view]; return; }
            self.offset = end;
            self.paused = YES;
            self.progress(end, self.expected, 2);
        });
    });
}
- (BOOL)pause {
    if (!self.finish || !self.valid() || !self.canPause) return NO;
    int fd = [self openSegment:self.received-self.offset exact:NO];
    if (fd < 0) return NO;
    WKDownload *download = self.transfer;
    [self stopTracking];
    [self finishSystemTask:NO];
    self.transfer = nil;
    self.acceptingBytes = NO;
    download.delegate = nil;
    [download cancel:^(NSData *unused) { [self append:fd finalView:nil]; }];
    return YES;
}
- (BOOL)resume:(WKWebView *)view {
    if (!self.finish || !self.valid() || !self.paused || self.retainingPrefix || !view || view != self.owner) return NO;
    self.paused = NO;
    self.progress(self.received, self.expected, 1);
    [self start:view];
    return YES;
}
- (void)downloadDidFinish:(WKDownload *)download {
    if (!self.finish || self.transfer != download) return;
    [self stopTracking];
    self.acceptingBytes = NO;
    if (self.completeSystemTask) {
        NSDictionary *info = [NSFileManager.defaultManager attributesOfItemAtPath:self.segment.path error:nil];
        BOOL valid = [info.fileType isEqual:NSFileTypeRegular] && info.fileSize == self.expected-self.offset;
        [self finishSystemTask:valid];
        if (!valid) { [self end:@"fail"]; return; }
    }
    if (self.away) {
        self.deferredFinish = YES;
        [self releaseTime];
        return;
    }
    if (!download.webView || download.webView != self.owner || !self.valid()) { [self end:@"fail"]; return; }
    if (self.offset) {
        int fd = [self openSegment:(long long)self.expected-self.offset exact:YES];
        if (fd < 0) { [self end:@"fail"]; return; }
        self.transfer.delegate = nil;
        self.transfer = nil;
        [self append:fd finalView:download.webView];
        return;
    }
    if (self.validator && ![NSFileManager.defaultManager moveItemAtURL:self.segment toURL:self.file error:nil]) {
        [self end:@"fail"];
        return;
    }
    [self verifyExport:download.webView];
}
- (void)download:(WKDownload *)download didFailWithError:(NSError *)error resumeData:(NSData *)resumeData {
    if (download == self.transfer) [self end:@"fail"];
}
- (void)presentationControllerDidDismiss:(UIPresentationController *)controller {
    if (controller.presentedViewController == self.picker) [self end:@"cancel"];
}
- (void)documentPickerWasCancelled:(UIDocumentPickerViewController *)picker {
    if (picker == self.picker) [self end:@"cancel"];
}
- (void)documentPicker:(UIDocumentPickerViewController *)picker didPickDocumentsAtURLs:(NSArray<NSURL *> *)urls {
    if (picker == self.picker) [self end:urls.count ? @"saved" : @"cancel"];
}
@end
