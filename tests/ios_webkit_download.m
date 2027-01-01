// Real loopback WKDownload; the test replaces scene eligibility and
// the Files export presentation. No persistent destination.
#import <UIKit/UIKit.h>
#import <WebKit/WebKit.h>
#import <unistd.h>
#import <fcntl.h>
#import <sys/stat.h>

// Simulate a full volume only at the checkpoint writer, never fill the host disk.
static BOOL failWrite;
static ssize_t fixture_write(int fd, const void *buffer, size_t length) {
    if (!failWrite) return write(fd, buffer, length);
    errno = ENOSPC;
    return -1;
}
#define write fixture_write
#import "WebDownload.h"
#undef write
#import "LoopbackNavigation.h"
#import "WebContinuation.h"

static void check(BOOL ok, NSString *why) {
    if (!ok) { NSLog(@"FAIL: %@", why); exit(1); }
}
#define until(...) untilLine(__LINE__, __VA_ARGS__)
static void untilLine(int line, BOOL (^ready)(void)) {
    NSDate *end = [NSDate dateWithTimeIntervalSinceNow:25];
    while (!ready()) {
        check(end.timeIntervalSinceNow > 0, [NSString stringWithFormat:@"download callback timed out at line %d", line]);
        CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true);
    }
}

// Model UIKit returning before the remote document picker is attached.
@interface ExportPresenter : UIViewController
@property(nonatomic, strong) UIDocumentPickerViewController *picker;
@property(nonatomic, copy) void (^completed)(void);
@end
@implementation ExportPresenter
- (void)presentViewController:(UIViewController *)controller animated:(BOOL)animated completion:(void (^)(void))completion {
    self.picker = (UIDocumentPickerViewController *)controller;
    self.completed = completion;
}
@end

@interface ExportAudit : MyphpWebDownload
@property(nonatomic, copy) void (^expire)(void);
@property(nonatomic) int grants, releases;
@end
@implementation ExportAudit
#ifndef MYPHP_TEST_DOWNLOAD_DEADLINE
- (NSTimeInterval)inactivityLimit {
    return [self.target.path isEqual:@"/export-no-headers"] || [self.target.path isEqual:@"/export-stalled"] ? 1 : [super inactivityLimit];
}
#endif
- (long long)segmentProgress:(long long)reported {
    // Hold back the last notification for a staged Range prefix and two non-resumable transfers.
    if ([self.target.path isEqual:@"/range-ok"] || [self.target.path isEqual:@"/export-continued"] ||
        [self.target.path isEqual:@"/export-stream"]) reported = MIN(reported, 249856);
    return [super segmentProgress:reported];
}
- (UIBackgroundTaskIdentifier)beginTime:(void (^)(void))expire {
    if ([self.target.path isEqual:@"/export-away-denied"]) return UIBackgroundTaskInvalid;
    self.expire = expire;
    return ++self.grants;
}
- (void)endTime:(UIBackgroundTaskIdentifier)task {
    check(task == ++self.releases, @"release each scene grant exactly once");
}
- (void)download:(WKDownload *)download decideDestinationUsingResponse:(NSURLResponse *)response
 suggestedFilename:(NSString *)name completionHandler:(void (^)(NSURL *))reply {
    [super download:download decideDestinationUsingResponse:response suggestedFilename:name completionHandler:reply];
    if (![self.target.path hasPrefix:@"/export-away"]) return;
    [self leaveScene];
    [self leaveScene];
    if (!self.finish) return;
    check(self.grants == 1 && !self.canPause, @"only one active grant");
    void (^stale)(void) = self.expire;
    [self returnToScene];
    [self leaveScene];
    stale();
    check(self.finish && self.grants == 2 && self.releases == 1, @"stale expiration does not cancel later grant");
    if ([self.target.path isEqual:@"/export-away-expire"]) self.expire();
}
- (void)exportFile:(UIViewController *)parent {
    check(!self.away && self.valid() && !self.inactivity, @"Files never inherits the network deadline");
    NSURL *destination = self.file;
    if ([self.target.path isEqual:@"/export-large"]) {
        check(web_export_reserved == 268435456, @"payload budget held through Files");
        int fd = open(destination.fileSystemRepresentation, O_RDONLY);
        unsigned char block[65536], expected[65536];
        for (int i = 0; i < 256; ++i) {
            memset(expected, i, sizeof(expected));
            for (int j = 0; j < 16; ++j)
                check(read(fd, block, sizeof(block)) == sizeof(block) && !memcmp(block, expected, sizeof(block)), @"large stream bytes");
        }
        check(read(fd, block, 1) == 0, @"large EOF");
        close(fd);
        puts("PASS: streamed 256 MiB verified in 64 KiB blocks");
    } else if ([self.target.path isEqual:@"/range-ok"] || [self.target.path isEqual:@"/range-relaunch"]) {
        NSData *data = [NSData dataWithContentsOfURL:destination];
        check(data.length == 1048576, @"resumed length");
        const unsigned char *bytes = data.bytes;
        for (NSUInteger i = 0; i < data.length; i++) check(bytes[i] == i % 251, @"exact resumed bytes");
    } else {
        if (self.redirected) {
            check(self.redirects == 2 && [self.target.path isEqual:@"/export-local"]
                && [self.redirected.path isEqual:@"/export-final"] && !self.validator && !self.canPause,
                @"same-origin chain keeps original identity and cannot resume");
        }
        check([destination.lastPathComponent isEqual:@"Download.txt"], @"ignore hostile filename");
        check([[NSData dataWithContentsOfURL:destination] isEqual:[@"fixture" dataUsingEncoding:NSUTF8StringEncoding]], @"export bytes");
    }
    ExportPresenter *presenter = [ExportPresenter new];
    [super exportFile:presenter];
    UIDocumentPickerViewController *picker = presenter.picker;
    check(picker && picker == self.picker && picker.delegate == self && presenter.completed && self.finish
        && [NSFileManager.defaultManager fileExistsAtPath:destination.path], @"keep bytes during asynchronous presentation");
    if ([self.target.path isEqual:@"/export-cancel"]) [self documentPickerWasCancelled:picker];
    else [self documentPicker:picker didPickDocumentsAtURLs:@[destination]];
    presenter.completed(); // A late completion cannot restart a closed job.
    check(![NSFileManager.defaultManager fileExistsAtPath:destination.path], @"staging cleanup");
}
@end

// No signed scene: create a real request but substitute the OS grant.
static NSProgress *systemProgress;
static int completedTasks;
static void grantTransfer(MyphpWebDownload *job) {
    check(job.expected > 32*1024*1024 && !job.away && job.acceptingBytes, @"approved large body only");
    systemProgress = [NSProgress progressWithTotalUnitCount:0];
    BOOL success = [job.target.path isEqual:@"/export-large"];
    check([job continueTransfer:job.transfer progress:systemProgress completion:^(BOOL ok) {
        check(ok == success, @"system completion state");
        completedTasks++;
    }], @"attached foreground task");
    check(![job continueTransfer:job.transfer progress:systemProgress completion:^(BOOL ok) {}], @"no duplicate grant");
    [job leaveScene];
    check(((ExportAudit *)job).grants == 0, @"no overlapping UIKit lease");
}

@interface DownloadAudit : MyphpWebNavigation
@end
@implementation DownloadAudit
- (BOOL)secureFileContext:(WKWebView *)view {
    check(![super secureFileContext:view], @"no real secure scene in loopback probe");
    return !view.hidden && !view.loading && !self.terminated && !self.starting && !self.provisional;
}
- (MyphpWebDownload *)newTransfer { return [ExportAudit new]; }
@end

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 2 || argc == 4, @"port [phase partition]");
    NSString *phase = argc == 4 ? @(argv[2]) : nil;
    NSUUID *identifier = phase ? [[NSUUID alloc] initWithUUIDString:@(argv[3])] : nil;
    if ([phase isEqual:@"clear"]) {
        // A CLI executable has no UIApplication bootstrapping WebKit's main
        // run loop. Initialize it before asynchronous data-store removal.
        WKWebViewConfiguration *bootstrap = [WKWebViewConfiguration new];
        bootstrap.websiteDataStore = WKWebsiteDataStore.nonPersistentDataStore;
        WKWebView *initial = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,1,1) configuration:bootstrap];
        check(initial && [NSFileManager.defaultManager fileExistsAtPath:web_checkpoint_url(identifier).path], @"retained before clear");
        check(web_checkpoint_clear(identifier) && web_checkpoint_clear(identifier)
            && ![NSFileManager.defaultManager fileExistsAtPath:web_checkpoint_url(identifier).path], @"idempotent clear");
        NSURL *expired = web_checkpoint_url(identifier);
        int fd = open(expired.fileSystemRepresentation, O_CREAT | O_EXCL | O_RDWR, 0600);
        WebCheckpoint record = {.total = 2, .created = (int64_t)NSDate.date.timeIntervalSince1970 - 86401};
        check(fd >= 0 && write(fd, "x", 1) == 1 && web_checkpoint_io(fd, 1, record, YES), @"expired prefix");
        close(fd);
        off_t offset = 0;
        check(web_checkpoint_open(expired, &offset, &record, web_export_limit) < 0
            && ![NSFileManager.defaultManager fileExistsAtPath:expired.path], @"expired checkpoint rejected and retired");
        if (@available(iOS 17.0, *)) {
            __block BOOL removed = NO;
            [WKWebsiteDataStore removeDataStoreForIdentifier:identifier completionHandler:^(NSError *error) {
                check(!error, @"remove fixture store");
                removed = YES;
            }];
            until(^BOOL{ return removed; });
        }
        return 0;
    }
    MyphpWebDownload *probe = [MyphpWebDownload new];
    check([probe inactivityLimit] == 30, @"production inactivity bound");
    probe.acceptingBytes = YES;
    probe.expected = 1024;
    probe.offset = 512;
    check([probe segmentProgress:40] == 40, @"ordinary progress uses WebKit");
    probe.validator = @"\"v1\"";
    check([probe segmentProgress:40] == 0, @"no pause before a staged prefix exists");
    NSURL *file = [NSFileManager.defaultManager.temporaryDirectory URLByAppendingPathComponent:NSUUID.UUID.UUIDString];
    probe.segment = file;
    check([[NSMutableData dataWithLength:100] writeToURL:file atomically:YES] &&
        [probe segmentProgress:40] == 100 && [probe segmentProgress:120] == 100, @"use actual prefix, not reported count");
    NSURL *link = [file URLByAppendingPathExtension:@"link"];
    probe.segment = link;
    check([NSFileManager.defaultManager createSymbolicLinkAtURL:link withDestinationURL:file error:nil] &&
        [probe segmentProgress:40] == 0, @"do not follow links");
    probe.segment = file;
    check([[NSMutableData dataWithLength:512] writeToURL:file atomically:YES] &&
        [probe segmentProgress:40] == 0, @"a full segment is not a checkpoint or a receipt");
    probe.validator = nil;
    probe.offset = 0;
    probe.expected = 512;
    probe.received = 40;
    check([probe segmentProgress:40] == 40, @"do not infer ordinary completion");
    probe.segment = link;
    check([probe segmentProgress:40] == 40, @"ignore ordinary symlink");
    probe.segment = file;
    check([[NSMutableData dataWithLength:100] writeToURL:file atomically:YES] &&
        [probe segmentProgress:50] == 50 && [probe segmentProgress:40] == 100 && !probe.canPause,
        @"only stalled ordinary progress consults the prefix; no new pause eligibility");
    probe.received = 0;
    probe.systemProgress = [NSProgress progressWithTotalUnitCount:512];
    probe.systemProgress.completedUnitCount = 40;
    check([probe segmentProgress:40] == 100 && probe.received == 0, @"system progress does not publish foreground bytes");
    check([NSFileManager.defaultManager removeItemAtURL:link error:nil] &&
        [NSFileManager.defaultManager removeItemAtURL:file error:nil], @"remove sample fixtures");
    NSURL *url = [NSURL URLWithString:[NSString stringWithFormat:@"http://127.0.0.1:%d/upload-form", atoi(argv[1])]];
    DownloadAudit *nav = [DownloadAudit new];
    nav.isolated = YES;
    nav.scriptless = web_ios26();
    WKWebViewConfiguration *config = [nav configurationWithBridge:nil];
    if (@available(iOS 17.0, *)) {
        if (phase) config.websiteDataStore = [WKWebsiteDataStore dataStoreForIdentifier:identifier];
    }
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,640,480) configuration:config];
    [nav attach:view];
    __block NSString *offer = nil, *result = nil;
    __block BOOL finished = NO, pausable = NO;
    __block int current = 0, last = 0, status = 0;
    __block long long received = 0, total = -1;
    nav.send = ^(NSArray *event) {
        if ([event[0] isEqual:@"finish"]) finished = YES;
        if ([event[0] isEqual:@"downloadLink"]) offer = event[2];
        if ([event[0] isEqual:@"transfer"]) {
            int token = [event[1] intValue];
            if (token != current) {
                check(token > current && (!current || status >= 3), @"retire previous transfer");
                last = current;
                current = token;
                received = 0;
                total = -1;
                status = 0;
            }
            check(status < 3 && [event[2] longLongValue] >= received, @"monotonic active transfer");
            received = [event[2] longLongValue];
            total = [event[3] longLongValue];
            status = [event[4] intValue];
            pausable = [event[5] boolValue];
        }
        if ([event[0] isEqual:@"export"]) {
            result = event[1];
            check(web_export_reserved == 0, @"retired budget");
            if ([result isEqual:@"saved"] && total == 268435456) {
                check(status == 3 && received == total && [event isEqual:@[@"export", @"saved", @"Download.bin", @268435456]], @"large receipt");
            } else if ([result isEqual:@"saved"] && total == 1048576) {
                check(status == 3 && received == total && [event isEqual:@[@"export", @"saved", @"Download.bin", @1048576]], @"resumed receipt");
            } else if ([result isEqual:@"saved"]) {
                check(status == 3 && received == 7 && total == 7, @"completed after export");
                check([event isEqual:@[@"export", @"saved", @"Download.txt", @7]], @"verified export receipt only");
            } else check(event.count == 2, @"no receipt on failure or cancellation");
        }
        check(![event[0] isEqual:@"fail"] && ![event[0] isEqual:@"gone"], event[0]);
    };
    check([nav loadURL:url inView:view] != nil, @"fixture");
    until(^BOOL{ return finished; });
    if (phase) {
        NSURL *slot = web_checkpoint_url(identifier);
        BOOL seed = [phase isEqual:@"seed"];
        if (!seed) check([NSFileManager.defaultManager fileExistsAtPath:slot.path], @"checkpoint survived process restart");
        if ([phase isEqual:@"tamper"]) {
            int fd = open(slot.fileSystemRepresentation, O_WRONLY);
            check(fd >= 0 && pwrite(fd, "X", 1, 0) == 1, @"corrupt prefix");
            close(fd);
        }
        [view callAsyncJavaScript:@"const a=document.createElement('a');a.href='/range-relaunch?secret=fixture';a.download='test';a.click()"
            arguments:@{} inFrame:nil inContentWorld:WKContentWorld.defaultClientWorld completionHandler:nil];
        until(^BOOL{ return offer != nil; });
        check(!nav.download && !result, @"fresh confirmation required");
        [nav downloadURL:offer inView:view];
        if (seed) {
            until(^BOOL{ return received == 262144 || result; });
            check(!result && [nav.download pause], @"pause before restart");
            until(^BOOL{ return status == 2 || result; });
            check(!result && [nav.download defer] && ![nav.download defer] && ![nav.download resume:view], @"defer exactly once");
        }
        until(^BOOL{ return result != nil; });
        NSLog(@"phase %@: %@", phase, result);
        check([result isEqual:seed ? @"deferred" : [phase isEqual:@"resume"] ? @"saved" : @"fail"], phase);
        if (seed) {
            NSData *data = [NSData dataWithContentsOfURL:slot];
            check(data.length == 262144 + sizeof(WebCheckpoint), @"bounded checkpoint");
            for (NSString *secret in @[@"secret=fixture", @"\"v1\"", @"/range-relaunch"]) {
                check([data rangeOfData:[secret dataUsingEncoding:NSUTF8StringEncoding] options:0
                    range:NSMakeRange(0, data.length)].location == NSNotFound, @"no URL or validator");
            }
            check(![NSFileManager.defaultManager fileExistsAtPath:web_checkpoint_url(NSUUID.UUID).path], @"partition isolation");
            MyphpWebDownload *other = [MyphpWebDownload new];
            other.target = [NSURL URLWithString:[offer stringByAppendingString:@"-changed"]];
            check(![other claimCheckpoint:view] && [NSFileManager.defaultManager fileExistsAtPath:slot.path], @"different URL cannot claim");
        } else check(![NSFileManager.defaultManager fileExistsAtPath:slot.path], @"one-shot claim");
        [nav detach:view];
        return 0;
    }
#if __IPHONE_OS_VERSION_MAX_ALLOWED >= 260000
    if (@available(iOS 26.0, *)) {
        NSString *bundle = @"org.example.preview";
        NSDictionary *info = @{@"UIBackgroundModes":@[@"processing"],
            @"BGTaskSchedulerPermittedIdentifiers":@[@"org.example.preview.myphp.download.*"]};
        NSString *prefix = web_continuation_prefix(bundle, info);
        check(prefix && !web_continuation_prefix(@"other", info) && !web_continuation_prefix(bundle, @{}), @"exact opt-in");
        BGContinuedProcessingTaskRequest *request = web_continuation_request(prefix, @"Preview", 268435456);
        check([request.identifier hasPrefix:prefix] && [request.title isEqual:@"Preview"] && request.subtitle.length
            && request.strategy == BGContinuedProcessingTaskRequestSubmissionStrategyFail, @"immediate-only task request");
    }
#endif
    web_continue_download = grantTransfer;
    for (NSString *path in @[@"/export", @"/export-cancel", @"/export-hop", @"/export-local", @"/export-foreign", @"/export-loop", @"/export-invalid", @"/export-big", @"/export-no-headers", @"/export-stalled", @"/export-large"]) {
        if ([path isEqual:@"/export-local"]) nav.allowsSameOriginDownloadRedirects = YES;
        offer = result = nil;
        [view callAsyncJavaScript:@"const a=document.createElement('a');a.href=path;a.download='unsafe';document.body.append(a);a.click()"
            arguments:@{@"path":path} inFrame:nil inContentWorld:WKContentWorld.defaultClientWorld
            completionHandler:^(id value, NSError *error){ check(!error, error.description); }];
        until(^BOOL{ return offer != nil; });
        check([offer hasSuffix:path] && !nav.download, @"offer only");
        NSLog(@"checking transfer: %@", path);
        double start = NSProcessInfo.processInfo.systemUptime;
        [nav downloadURL:offer inView:view];
        if (web_continue_download && [path isEqual:@"/export-large"]) {
            until(^BOOL{ return nav.download.deferredFinish || result; });
            check(!result && completedTasks == 1 && systemProgress.completedUnitCount == 268435456
                && systemProgress.totalUnitCount == 268435456, @"system completion is not Files completion");
            [nav.download returnToScene];
        }
        if ([path isEqual:@"/export-no-headers"] || [path isEqual:@"/export-stalled"]) {
            BOOL body = [path isEqual:@"/export-stalled"];
            if (body) until(^BOOL{ return received > 0 || result; });
            NSURL *directory = nav.download.file.URLByDeletingLastPathComponent;
            check(!result && (body ? received > 0 && directory : !directory), @"stall phase");
            // Wait on the result, not a fixed sleep. Keep all other callback deadlines unchanged.
            NSTimeInterval deadline = [nav.download inactivityLimit];
            while (!result && NSProcessInfo.processInfo.systemUptime - start < deadline + 5)
                CFRunLoopRunInMode(kCFRunLoopDefaultMode, .01, true);
            double elapsed = NSProcessInfo.processInfo.systemUptime - start;
            check(elapsed >= deadline - .1 && elapsed < deadline + 5, @"stall elapsed outside deadline");
            check([result isEqual:@"fail"] && !nav.download && !web_export_reserved &&
                (!directory || ![NSFileManager.defaultManager fileExistsAtPath:directory.path]), @"idle transfer released");
            NSLog(@"PASS: %@ retired without receipt after %.2f s (limit %.0f s)", path, elapsed, deadline);
        }
        until(^BOOL{ return result != nil; });
        if ([path isEqual:@"/export-big"]) check(total == -1, @"reject over cap before selecting destination");
        NSString *expected = ([path isEqual:@"/export"] || [path isEqual:@"/export-large"] || [path isEqual:@"/export-local"]) ? @"saved" : [path isEqual:@"/export-cancel"] ? @"cancel" : @"fail";
        check([result isEqual:expected] && !nav.download && [view.URL isEqual:url], [NSString stringWithFormat:@"%@: %@", path, result]);
        result = nil;
        [nav downloadURL:offer inView:view];
        check([result isEqual:@"fail"] && !nav.download, @"no replay");
    }
    puts("PASS: confirmed download redirects, default and foreign refusal, hop cap, final identity and exact bytes");
    if (web_continue_download) {
        offer = result = nil;
        [view callAsyncJavaScript:@"const a=document.createElement('a');a.href='/export-continued';a.download='test';a.click()"
            arguments:@{} inFrame:nil inContentWorld:WKContentWorld.defaultClientWorld completionHandler:nil];
        until(^BOOL{ return offer != nil; });
        [nav downloadURL:offer inView:view];
        until(^BOOL{ return systemProgress.completedUnitCount == 262144 || result; });
        MyphpWebDownload *job = nav.download;
        WKDownload *source = job.transfer;
        NSLog(@"system progress: %lld, foreground: %lld", systemProgress.completedUnitCount, received);
        check(!result && job.away && received == 0 && systemProgress.totalUnitCount == 67108864, @"inactive system progress only");
        [job expireTransfer:source];
        [job expireTransfer:source];
        check(completedTasks == 2 && [result isEqual:@"cancel"] && !job.file && !web_export_reserved, @"system cancellation once");
        check(![job continueTransfer:source progress:systemProgress completion:^(BOOL ok) {}], @"late grant refused");
        puts("PASS: continued request, simulated system grant, progress and expiry, foreground-only Files");
    }
    offer = result = nil;
    [view callAsyncJavaScript:@"const a=document.createElement('a');a.href='/export-stream';a.download='test';a.click()"
        arguments:@{} inFrame:nil inContentWorld:WKContentWorld.defaultClientWorld completionHandler:nil];
    until(^BOOL{ return offer != nil; });
    [nav downloadURL:offer inView:view];
    until(^BOOL{ return (total == 1048576 && received == 262144) || result; });
    NSURL *partial = nav.download.file;
    check(!result && received == 262144 && status == 1 && partial && last && ![nav cancelTransfer:last], @"partial and stale cancel");
    check(!pausable && ![nav controlTransfer:current resume:NO inView:view], @"no validator, no pause");
    check([nav cancelTransfer:current] && ![nav cancelTransfer:current], @"cancel once");
    check(status == 4 && [result isEqual:@"cancel"] && !nav.download, @"canceled before Files");
    check(![NSFileManager.defaultManager fileExistsAtPath:partial.URLByDeletingLastPathComponent.path], @"partial cleanup");
    NSLog(@"PASS: partial WKDownload %lld/%lld, stale and duplicate cancel rejected", received, total);
    for (NSString *path in @[@"/range-ok", @"/range-change", @"/range-ignored", @"/range-wrong", @"/range-cancel", @"/range-io"]) {
        offer = result = nil;
        [view callAsyncJavaScript:@"const a=document.createElement('a');a.href=path;a.download='test';a.click()"
            arguments:@{@"path":path} inFrame:nil inContentWorld:WKContentWorld.defaultClientWorld completionHandler:nil];
        until(^BOOL{ return offer != nil; });
        // The cancelled transfer may also have stopped at exactly 256 KiB.
        int previous = current;
        [nav downloadURL:offer inView:view];
        until(^BOOL{ return (current > previous && received == 262144) || result != nil; });
        NSURL *dir = nav.download.file.URLByDeletingLastPathComponent;
        check(!result && pausable && ![nav controlTransfer:last resume:NO inView:view], @"range advertised; no stale pause");
        NSTimer *oldDeadline = nav.download.inactivity;
        check(oldDeadline.valid, @"live segment deadline");
        failWrite = [path isEqual:@"/range-io"];
        check([nav controlTransfer:current resume:NO inView:view] && ![nav controlTransfer:current resume:NO inView:view], @"pause once");
        until(^BOOL{ return status == 2 || result; });
        check(!oldDeadline.valid && !nav.download.inactivity, @"pausing retires the deadline");
        if (failWrite) {
            check([result isEqual:@"fail"] && !nav.download && ![NSFileManager.defaultManager fileExistsAtPath:dir.path], @"ENOSPC cleanup");
            puts("PASS: simulated ENOSPC during checkpoint; no export, no receipt, no retained staging");
            failWrite = NO;
            continue;
        }
        check(!result && !pausable && received == 262144 && web_export_reserved == 1048576, @"checkpoint");
        check(![nav.download defer], @"ephemeral cannot persist a checkpoint");
        if ([path isEqual:@"/range-cancel"]) {
            MyphpWebDownload *other = [MyphpWebDownload new];
            other.target = [NSURL URLWithString:@"/export-overlap" relativeToURL:url].absoluteURL;
            other.valid = ^BOOL{ return YES; };
            __block BOOL refused = NO;
            other.finish = ^(NSString *outcome) { refused = [outcome isEqual:@"fail"]; };
            other.progress = ^(long long n, long long bytes, int state) { check(bytes == -1, @"overlap refused before staging"); };
            [other start:view];
            until(^BOOL{ return refused; });
            check(web_export_reserved == 1048576, @"second transfer cannot consume paused budget");
            check([nav cancelTransfer:current] && [result isEqual:@"cancel"], @"cancel paused");
        } else {
            check(![nav controlTransfer:last resume:YES inView:view], @"stale resume");
            check([nav controlTransfer:current resume:YES inView:view] && ![nav controlTransfer:current resume:YES inView:view], @"resume once");
            [oldDeadline fire];
            check(nav.download.inactivity.valid && nav.download.inactivity != oldDeadline, @"resume gets its own deadline");
            if ([path isEqual:@"/range-ok"]) {
                until(^BOOL{ return received == 524288 || result; });
                check(!result && pausable && [nav controlTransfer:current resume:NO inView:view], @"second checkpoint");
                until(^BOOL{ return status == 2 || result; });
                check(!result && [nav controlTransfer:current resume:YES inView:view], @"second resume");
            }
            until(^BOOL{ return result != nil; });
            check([result isEqual:[path isEqual:@"/range-ok"] ? @"saved" : @"fail"], path);
        }
        check(!nav.download && ![NSFileManager.defaultManager fileExistsAtPath:dir.path], @"remove checkpoint");
    }
    puts("PASS: paused at 262144 and 524288; exact Range resume, ETag change, ignored or wrong range and paused cancel");
    for (NSString *path in @[@"/export-away", @"/export-away-hidden", @"/export-away-expire", @"/export-away-denied"]) {
        offer = result = nil;
        [view callAsyncJavaScript:@"const a=document.createElement('a');a.href=path;a.download='test';a.click()"
            arguments:@{@"path":path} inFrame:nil inContentWorld:WKContentWorld.defaultClientWorld completionHandler:nil];
        until(^BOOL{ return offer != nil; });
        [nav downloadURL:offer inView:view];
        ExportAudit *job = (ExportAudit *)nav.download;
        until(^BOOL{ return result || job.deferredFinish; });
        check(job.releases == job.grants, @"expiration, denial or completion balanced");
        BOOL hidden = [path hasSuffix:@"hidden"];
        BOOL save = [path isEqual:@"/export-away"];
        if (save || hidden) {
            check(!result && job.deferredFinish && !job.picker && !job.exportName && web_export_reserved == 7, @"no inactive export");
            job.expire();
            check(!result, @"late expiration after network finish");
            view.hidden = hidden;
            [job returnToScene];
            [job returnToScene];
            view.hidden = NO;
        }
        check([result isEqual:save ? @"saved" : @"cancel"] && !nav.download && !job.file && !web_export_reserved, path);
    }
    puts("PASS: simulated scene grants, stale expiration, delayed export, hidden owner, denial and expiry cleanup");
    [nav detach:view];
    return 0;
} }
