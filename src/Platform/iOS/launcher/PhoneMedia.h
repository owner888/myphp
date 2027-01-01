// Included by main.m. All delegates return data on the UIKit queue, never through an FFI closure.
#import <AVFoundation/AVFoundation.h>
#import <AVKit/AVKit.h>

static NSMutableArray *mediaEvents;
static NSString *mediaResponse;
static NSMutableDictionary<NSNumber *, id> *mediaPlayers;

static const char *mediaJSON(id value) {
    NSData *bytes = [NSJSONSerialization dataWithJSONObject:value options:0 error:NULL];
    mediaResponse = [[NSString alloc] initWithData:bytes encoding:NSUTF8StringEncoding];
    return mediaResponse.UTF8String;
}

static NSDictionary *mediaError(NSString *reason) {
    return @{@"error": reason ?: @"Phone media operation failed"};
}

static void mediaSend(NSDictionary *event) {
    if (!mediaEvents) mediaEvents = [NSMutableArray array];
    [mediaEvents addObject:event];
    phone_wake();
}

static void mediaAnswer(NSNumber *ticket, id value, NSString *error) {
    if (!ticket) { request_update(); return; }
    if (error) mediaSend(@{@"ticket":ticket, @"error":error});
    else mediaSend(@{@"ticket":ticket, @"value":value ?: NSNull.null});
}

@interface MyphpCamera : NSObject <UINavigationControllerDelegate, UIImagePickerControllerDelegate>
@property(nonatomic, strong) NSNumber *ticket;
@property(nonatomic) CGFloat limit, quality;
@end

static MyphpCamera *cameraDelegate;

@implementation MyphpCamera
- (void)imagePickerControllerDidCancel:(UIImagePickerController *)picker {
    [picker dismissViewControllerAnimated:YES completion:^{
        cameraDelegate = nil;
        mediaAnswer(self.ticket, nil, nil);
    }];
}

- (void)imagePickerController:(UIImagePickerController *)picker didFinishPickingMediaWithInfo:(NSDictionary *)info {
    UIImage *photo = info[UIImagePickerControllerOriginalImage];
    [picker dismissViewControllerAnimated:YES completion:^{
        cameraDelegate = nil;
        dispatch_async(dispatch_get_global_queue(QOS_CLASS_USER_INITIATED, 0), ^{
            @autoreleasepool {
                NSError *error = nil;
                NSString *path = photoJPEG(photo, self.limit, self.quality, &error);
                NSString *why = path ? nil : (error.localizedDescription ?: @"Camera returned no JPEG");
                dispatch_async(dispatch_get_main_queue(), ^{ mediaAnswer(self.ticket, path, why); });
            }
        });
    }];
}
@end

static BOOL hasUsage(NSString *key) {
    id text = [NSBundle.mainBundle objectForInfoDictionaryKey:key];
    return [text isKindOfClass:NSString.class] && [text length] != 0;
}

static NSDictionary *takePhoto(NSDictionary *req) {
    if (!hasUsage(@"NSCameraUsageDescription")) return mediaError(@"Missing NSCameraUsageDescription in ios.infoPlist");
    if (![UIImagePickerController isSourceTypeAvailable:UIImagePickerControllerSourceTypeCamera])
        return mediaError(@"No camera available");
    if (cameraDelegate) return mediaError(@"Camera already in use");
    cameraDelegate = [MyphpCamera new];
    cameraDelegate.ticket = req[@"ticket"];
    cameraDelegate.limit = [req[@"max"] doubleValue];
    cameraDelegate.quality = [req[@"quality"] doubleValue];
    MyphpSceneHost *host = current_host();
    [AVCaptureDevice requestAccessForMediaType:AVMediaTypeVideo completionHandler:^(BOOL allowed) {
        dispatch_async(dispatch_get_main_queue(), ^{
            UIViewController *root = host->window.rootViewController;
            if (!allowed || !root.view.window || root.presentedViewController) {
                cameraDelegate = nil;
                mediaAnswer(req[@"ticket"], nil, allowed ? @"Camera presentation unavailable" : @"Camera permission denied");
                return;
            }
            UIImagePickerController *picker = [UIImagePickerController new];
            picker.sourceType = UIImagePickerControllerSourceTypeCamera;
            picker.cameraCaptureMode = UIImagePickerControllerCameraCaptureModePhoto;
            picker.modalPresentationStyle = UIModalPresentationFullScreen;
            picker.delegate = cameraDelegate;
            [root presentViewController:picker animated:YES completion:nil];
        });
    }];
    return @{};
}

static BOOL pcmInput;
static NSString *previousCategory;
static NSString *previousMode;
static AVAudioSessionCategoryOptions previousOptions;
static AVAudioRecorder *fileRecorder;
static NSNumber *recordingID;

// The UIKit thread owns the session. Players and the mixer share it; a live mic takes precedence.
static NSUInteger playbackUsers;
static BOOL manualPlayback, duplexPlayback, moviePlayback;

static BOOL configureAudio(BOOL recording, NSError **error) {
    AVAudioSession *session = AVAudioSession.sharedInstance;
    BOOL duplex = recording || duplexPlayback;
    NSString *category = duplex ? AVAudioSessionCategoryPlayAndRecord : AVAudioSessionCategoryPlayback;
    NSString *mode = moviePlayback && !duplex ? AVAudioSessionModeMoviePlayback : AVAudioSessionModeDefault;
    AVAudioSessionCategoryOptions options = duplex ? AVAudioSessionCategoryOptionDefaultToSpeaker : 0;
    return ([session.category isEqual:category] && session.categoryOptions == options && [session.mode isEqual:mode])
        || [session setCategory:category mode:mode options:options error:error];
}

static void restoreAudio(void) {
    AVAudioSession *session = AVAudioSession.sharedInstance;
    NSError *error = nil;
    if (playbackUsers) {
        if (!configureAudio(NO, &error))
            NSLog(@"MyPHP: could not restore playback: %@", error);
        return;
    }
    if (![session setActive:NO withOptions:AVAudioSessionSetActiveOptionNotifyOthersOnDeactivation error:&error])
        NSLog(@"MyPHP: could not deactivate audio: %@", error);
    if (previousCategory && ![session setCategory:previousCategory mode:previousMode options:previousOptions error:&error])
        NSLog(@"MyPHP: could not restore audio session: %@", error);
    previousCategory = nil;
    previousMode = nil;
}

static BOOL beginAudio(BOOL input, NSError **error) {
    AVAudioSession *session = AVAudioSession.sharedInstance;
    if (!previousCategory) {
        previousCategory = session.category;
        previousMode = session.mode;
        previousOptions = session.categoryOptions;
    }
    BOOL recording = input || pcmInput || fileRecorder != nil;
    if (!configureAudio(recording, error)) {
        if (!pcmInput && !fileRecorder) restoreAudio();
        return NO;
    }
    if (![session setActive:YES error:error]) {
        if (!pcmInput && !fileRecorder) restoreAudio();
        return NO;
    }
    if (!input) playbackUsers++;
    return YES;
}

static void endPlayback(void) {
    if (playbackUsers && --playbackUsers == 0 && !pcmInput && !fileRecorder) restoreAudio();
}

static void endInput(void) {
    pcmInput = NO;
    restoreAudio();
}

@interface MyphpRecording : NSObject <AVAudioRecorderDelegate>
@property(nonatomic, strong) NSNumber *ticket;
@property(nonatomic, copy) NSString *failure;
@end
static MyphpRecording *recordDelegate;
@implementation MyphpRecording
- (void)audioRecorderEncodeErrorDidOccur:(AVAudioRecorder *)recorder error:(NSError *)error {
    dispatch_async(dispatch_get_main_queue(), ^{
        if (recorder == fileRecorder) self.failure = error.localizedDescription ?: @"AAC encoding failed";
    });
}
- (void)audioRecorderDidFinishRecording:(AVAudioRecorder *)recorder successfully:(BOOL)success {
    dispatch_async(dispatch_get_main_queue(), ^{
        if (recorder != fileRecorder) return;
        if (!success || !self.ticket) self.failure = self.failure ?: @"Recording interrupted";
        if (!self.ticket) return;
        mediaAnswer(self.ticket, @YES, self.failure);
        fileRecorder = nil;
        recordingID = nil;
        recordDelegate = nil;
        endInput();
    });
}
@end

static NSDictionary *startInput(NSDictionary *req, BOOL pcm) {
    if (pcmInput || fileRecorder) return mediaError(@"Microphone already in use");
    if ([AVCaptureDevice authorizationStatusForMediaType:AVMediaTypeAudio] != AVAuthorizationStatusAuthorized)
        return mediaError(@"Microphone permission required");
    NSError *error = nil;
    if (!beginAudio(YES, &error)) return mediaError(error.localizedDescription);
    if (pcm) { pcmInput = YES; return @{}; }
    NSURL *url = [NSURL fileURLWithPath:req[@"path"]];
    if ([NSFileManager.defaultManager fileExistsAtPath:url.path]) {
        endInput();
        return mediaError(@"Recording exists");
    }
    NSDictionary *settings = @{AVFormatIDKey:@(kAudioFormatMPEG4AAC), AVSampleRateKey:req[@"rate"],
        AVNumberOfChannelsKey:@1, AVEncoderBitRateKey:@64000};
    fileRecorder = [[AVAudioRecorder alloc] initWithURL:url settings:settings error:&error];
    recordDelegate = [MyphpRecording new];
    fileRecorder.delegate = recordDelegate;
    fileRecorder.meteringEnabled = YES;
    if (![fileRecorder record]) {
        fileRecorder = nil;
        recordDelegate = nil;
        endInput();
        return mediaError(error.localizedDescription ?: @"Cannot start AAC recorder");
    }
    recordingID = req[@"id"];
    mediaAnswer(req[@"ticket"], @YES, nil);
    return @{};
}

#include "PhonePlayer.h"

static NSDictionary *mediaCommand(NSDictionary *req) {
    NSString *op = req[@"op"];
    if ([op isEqual:@"camera"]) return takePhoto(req);
    if ([op isEqual:@"permission"])
        return @{@"value":@([AVCaptureDevice authorizationStatusForMediaType:AVMediaTypeAudio])};
    if ([op isEqual:@"request"]) {
        if (!hasUsage(@"NSMicrophoneUsageDescription")) return mediaError(@"Missing NSMicrophoneUsageDescription in ios.infoPlist");
        [AVCaptureDevice requestAccessForMediaType:AVMediaTypeAudio completionHandler:^(BOOL granted) {
            dispatch_async(dispatch_get_main_queue(), ^{
                mediaAnswer(req[@"ticket"], @([AVCaptureDevice authorizationStatusForMediaType:AVMediaTypeAudio]), nil);
            });
        }];
        return @{};
    }
    if ([op isEqual:@"sessionCategory"]) {
        BOOL wasDuplex = duplexPlayback, wasMovie = moviePlayback;
        duplexPlayback = [req[@"category"] isEqual:@"playAndRecord"];
        moviePlayback = [req[@"mode"] isEqual:@"moviePlayback"];
        NSError *error = nil;
        if (!configureAudio(pcmInput || fileRecorder != nil, &error)) {
            duplexPlayback = wasDuplex;
            moviePlayback = wasMovie;
            return mediaError(error.localizedDescription);
        }
        return @{};
    }
    if ([op isEqual:@"sessionActive"]) {
        BOOL active = [req[@"active"] boolValue];
        if (active != manualPlayback) {
            NSError *error = nil;
            if (active && !beginAudio(NO, &error)) return mediaError(error.localizedDescription);
            if (!active) endPlayback();
            manualPlayback = active;
        }
        return @{};
    }
    if ([op isEqual:@"output"]) {
        NSError *error = nil;
        if (!beginAudio(NO, &error)) return mediaError(error.localizedDescription);
        return @{};
    }
    if ([op isEqual:@"outputEnd"]) { endPlayback(); return @{}; }
    if ([op isEqual:@"input"]) return startInput(req, YES);
    if ([op isEqual:@"inputEnd"]) { if (pcmInput) endInput(); return @{}; }
    if ([op isEqual:@"record"]) return startInput(req, NO);
    if ([op isEqual:@"level"] || [op isEqual:@"finish"] || [op isEqual:@"discard"]) {
        if (![req[@"id"] isEqual:recordingID]) return mediaError(@"No active recording");
        if ([op isEqual:@"level"]) {
            if (recordDelegate.failure) return mediaError(recordDelegate.failure);
            [fileRecorder updateMeters];
            return @{@"value":@(MIN(1., pow(10., [fileRecorder peakPowerForChannel:0] / 20.)))};
        }
        if ([op isEqual:@"discard"] || recordDelegate.failure || !fileRecorder.recording) {
            NSString *why = recordDelegate.failure ?: @"Recording interrupted";
            fileRecorder.delegate = nil;
            [fileRecorder stop];
            [fileRecorder deleteRecording];
            fileRecorder = nil;
            recordingID = nil;
            recordDelegate = nil;
            endInput();
            return [op isEqual:@"discard"] ? @{} : mediaError(why);
        }
        recordDelegate.ticket = req[@"ticket"];
        [fileRecorder stop];
        return @{};
    }
    return playerCommand(req);
}
