// Optional continued execution for an already-admitted user download.
// Never move a WebKit request, cookies or credentials to a URLSession.
#if __IPHONE_OS_VERSION_MAX_ALLOWED >= 260000
#import <BackgroundTasks/BackgroundTasks.h>

static NSString *web_continuation_prefix(NSString *bundle, NSDictionary *info) {
    if (!bundle.length) return nil;
    NSString *prefix = [bundle stringByAppendingString:@".myphp.download."];
    id identifiers = info[@"BGTaskSchedulerPermittedIdentifiers"], modes = info[@"UIBackgroundModes"];
    if (![identifiers isKindOfClass:NSArray.class] || ![modes isKindOfClass:NSArray.class]
        || ![modes containsObject:@"processing"] || ![identifiers containsObject:[prefix stringByAppendingString:@"*"]]) return nil;
    return prefix;
}

API_AVAILABLE(ios(26.0))
static BGContinuedProcessingTaskRequest *web_continuation_request(NSString *prefix, NSString *title, long long bytes) {
    NSString *identifier = [prefix stringByAppendingString:NSUUID.UUID.UUIDString];
    NSString *size = [NSByteCountFormatter stringFromByteCount:bytes countStyle:NSByteCountFormatterCountStyleFile];
    BGContinuedProcessingTaskRequest *request = [[BGContinuedProcessingTaskRequest alloc]
        initWithIdentifier:identifier title:title subtitle:[@"↓ " stringByAppendingString:size]];
    // No queued launches after the page closes. Denial leaves the ordinary
    // foreground download and the existing brief UIKit grace period intact.
    request.strategy = BGContinuedProcessingTaskRequestSubmissionStrategyFail;
    return request;
}

API_AVAILABLE(ios(26.0))
static void web_request_continuation(MyphpWebDownload *job) {
    NSBundle *bundle = NSBundle.mainBundle;
    NSString *prefix = web_continuation_prefix(bundle.bundleIdentifier, bundle.infoDictionary);
    NSString *title = [bundle objectForInfoDictionaryKey:@"CFBundleDisplayName"] ?: [bundle objectForInfoDictionaryKey:@"CFBundleName"];
    if (!prefix || !title.length) return;
    BGContinuedProcessingTaskRequest *request = web_continuation_request(prefix, title, job.expected);
    __weak MyphpWebDownload *weakJob = job;
    __weak WKDownload *weakSource = job.transfer;
    BGTaskScheduler *scheduler = BGTaskScheduler.sharedScheduler;
    if (![scheduler registerForTaskWithIdentifier:request.identifier usingQueue:dispatch_get_main_queue()
          launchHandler:^(__kindof BGTask *task) {
        MyphpWebDownload *live = weakJob;
        WKDownload *source = weakSource;
        if (![task isKindOfClass:BGContinuedProcessingTask.class] || !source ||
            ![live continueTransfer:source progress:((BGContinuedProcessingTask *)task).progress
                completion:^(BOOL ok) {
                    task.expirationHandler = nil;
                    [task setTaskCompletedWithSuccess:ok];
                }]) {
            [task setTaskCompletedWithSuccess:NO];
            return;
        }
        task.expirationHandler = ^{
            void (^expire)(void) = ^{ [weakJob expireTransfer:weakSource]; };
            if (NSThread.isMainThread) expire();
            else dispatch_async(dispatch_get_main_queue(), expire);
        };
    }]) return;
    dispatch_async(dispatch_get_global_queue(QOS_CLASS_UTILITY, 0), ^{
#if __IPHONE_OS_VERSION_MAX_ALLOWED >= 270000
        if (@available(iOS 27.0, *)) {
            [scheduler submitTaskRequest:request completionHandler:^(NSError *error) {
                if (error) NSLog(@"MyPHP: continued download unavailable (%ld)", (long)error.code);
            }];
            return;
        }
#endif
        NSError *error = nil;
        if (![scheduler submitTaskRequest:request error:&error])
            NSLog(@"MyPHP: continued download unavailable (%ld)", (long)error.code);
    });
}
#endif
