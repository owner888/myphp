// AVFoundation owns network buffering, decoding and timing. Retire all observations before releasing an item.
@interface MyphpPlayer : NSObject
@property(nonatomic, strong) NSNumber *key;
@property(nonatomic, strong) AVPlayer *player;
@property(nonatomic, strong) UIView *clip;
@property(nonatomic, strong) AVPlayerLayer *layer;
@property(nonatomic, strong) AVPlayerViewController *controller;
@property(nonatomic, strong) AVPictureInPictureController *pip;
@property(nonatomic, strong) UIButton *closeButton;
@property(nonatomic, copy) NSString *state;
@property(nonatomic, strong) NSMutableDictionary<NSNumber *, id> *boundaries;
@property(nonatomic, strong) NSMutableDictionary<NSString *, AVMediaSelectionGroup *> *groups;
@property(nonatomic) float speed;
@property(nonatomic) BOOL desired, ready, ended, closed, audioActive;
@property(nonatomic) NSUInteger seeking, generation;
@property(nonatomic) UIInterfaceOrientation previous;
@end

static MyphpPlayer *fullscreenPlayer;

@implementation MyphpPlayer
- (void)releaseAudio {
    if (!self.audioActive) return;
    self.audioActive = NO;
    endPlayback();
}

- (void)send:(NSString *)state error:(NSString *)why {
    if (self.closed || [self.state isEqual:state] || [self.state isEqual:@"failed"]) return;
    self.state = state;
    if ([state isEqual:@"paused"] || [state isEqual:@"ended"] || [state isEqual:@"failed"])
        [self releaseAudio];
    if (why) mediaSend(@{@"id":self.key, @"state":state, @"error":why});
    else mediaSend(@{@"id":self.key, @"state":state});
}

- (BOOL)activateAudio {
    if ([self.state isEqual:@"failed"] || self.closed) return NO;
    if (self.audioActive) return YES;
    NSError *error = nil;
    self.audioActive = beginAudio(NO, &error);
    if (!self.audioActive) {
        self.desired = NO;
        [self.player pause];
        [self send:@"failed" error:error.localizedDescription ?: @"Cannot activate playback"];
    }
    return self.audioActive;
}

- (void)sync {
    if (!self.ready || self.closed || self.ended || self.seeking) return;
    switch (self.player.timeControlStatus) {
        case AVPlayerTimeControlStatusPlaying:
            if (![self activateAudio]) return; // native AVKit controls can start playback directly
            self.desired = YES;
            [self send:@"playing" error:nil];
            break;
        case AVPlayerTimeControlStatusWaitingToPlayAtSpecifiedRate:
            [self send:@"buffering" error:nil];
            break;
        case AVPlayerTimeControlStatusPaused:
            if (![self.state isEqual:@"ready"]) [self send:@"paused" error:nil];
            break;
    }
}

- (void)play {
    self.desired = YES;
    if (self.ended) { [self seek:0]; return; }
    if (self.ready && [self activateAudio]) self.player.rate = self.speed;
}

- (void)pause {
    self.desired = NO;
    [self.player pause];
    if (self.ready && !self.ended) [self send:@"paused" error:nil];
}

- (void)seek:(double)seconds {
    if (!self.ready) return;
    self.ended = NO;
    NSUInteger generation = ++self.generation;
    self.seeking = generation;
    __weak MyphpPlayer *weak = self;
    [self.player seekToTime:CMTimeMakeWithSeconds(seconds, 600) toleranceBefore:kCMTimeZero toleranceAfter:kCMTimeZero
        completionHandler:^(BOOL finished) {
            dispatch_async(dispatch_get_main_queue(), ^{
                MyphpPlayer *p = weak;
                if (!p || p.closed || generation != p.seeking) return;
                p.seeking = 0;
                if (p.desired) [p sync];
                else [p send:@"paused" error:nil];
            });
        }];
    // Do not gate playback on the seek completion: some HLS streams preroll only at nonzero rate.
    if (self.desired) [self play];
}

- (void)observeValueForKeyPath:(NSString *)path ofObject:(id)object change:(NSDictionary *)change context:(void *)context {
    dispatch_async(dispatch_get_main_queue(), ^{
        if (self.closed) return;
        AVPlayerItem *item = self.player.currentItem;
        if (item.status == AVPlayerItemStatusFailed || self.player.status == AVPlayerStatusFailed) {
            [self send:@"failed" error:item.error.localizedDescription ?: self.player.error.localizedDescription ?: @"Playback failed"];
        } else if (item.status == AVPlayerItemStatusReadyToPlay && !self.ready) {
            self.ready = YES;
            [self send:@"ready" error:nil];
        } else {
            if (self.ended && self.player.rate > 0) self.ended = NO;
            [self sync];
        }
    });
}

- (void)finished:(NSNotification *)n {
    dispatch_async(dispatch_get_main_queue(), ^{
        if (self.closed || self.seeking) return;
        self.ended = YES;
        self.desired = NO;
        NSError *error = n.userInfo[AVPlayerItemFailedToPlayToEndTimeErrorKey];
        if ([n.name isEqual:AVPlayerItemFailedToPlayToEndTimeNotification])
            [self send:@"failed" error:error.localizedDescription ?: @"Playback failed"];
        else [self send:@"ended" error:nil];
    });
}

- (void)background:(NSNotification *)n {
    if (!self.pip.isPictureInPictureActive) [self pause];
}

- (void)open:(AVURLAsset *)asset request:(NSDictionary *)request {
    self.key = request[@"id"];
    self.speed = 1;
    AVPlayerItem *item = [AVPlayerItem playerItemWithAsset:asset];
    // Keep Dolby Vision dynamic metadata with the original samples all the way to AVKit.
    item.appliesPerFrameHDRDisplayMetadata = YES;
    self.player = [AVPlayer playerWithPlayerItem:item];
    [item addObserver:self forKeyPath:@"status" options:NSKeyValueObservingOptionInitial context:NULL];
    [self.player addObserver:self forKeyPath:@"timeControlStatus" options:0 context:NULL];
    [self.player addObserver:self forKeyPath:@"status" options:0 context:NULL];
    NSNotificationCenter *center = NSNotificationCenter.defaultCenter;
    [center addObserver:self selector:@selector(finished:) name:AVPlayerItemDidPlayToEndTimeNotification object:item];
    [center addObserver:self selector:@selector(finished:) name:AVPlayerItemFailedToPlayToEndTimeNotification object:item];
    [center addObserver:self selector:@selector(background:) name:UIApplicationDidEnterBackgroundNotification object:nil];
}

- (void)place:(NSArray *)rect {
    if (!rect.count) { self.clip.hidden = YES; return; }
    if (!self.clip) {
        self.clip = [UIView new];
        self.clip.userInteractionEnabled = NO;
        self.clip.clipsToBounds = YES;
        self.layer = [AVPlayerLayer playerLayerWithPlayer:self.controller ? nil : self.player];
        // AVPlayerLayer already opts into HDR. Do not downgrade its high range or change the Metal UI.
        self.layer.backgroundColor = UIColor.blackColor.CGColor;
        [self.clip.layer addSublayer:self.layer];
        [current_host()->view insertSubview:self.clip belowSubview:current_host()->over_view];
    }
    CGRect frame = CGRectMake([rect[0] doubleValue], [rect[1] doubleValue], [rect[2] doubleValue], [rect[3] doubleValue]);
    CGRect clip = CGRectIntersection(frame, CGRectMake([rect[4] doubleValue], [rect[5] doubleValue],
        [rect[6] doubleValue], [rect[7] doubleValue]));
    self.clip.hidden = CGRectIsEmpty(clip);
    if (self.clip.hidden) return;
    [CATransaction begin];
    [CATransaction setDisableActions:YES];
    self.clip.frame = clip;
    self.layer.frame = CGRectOffset(frame, -clip.origin.x, -clip.origin.y);
    [CATransaction commit];
}

- (void)done { [self fullscreen:NO systemControls:NO]; }

- (void)fullscreen:(BOOL)on systemControls:(BOOL)systemControls {
    if ((fullscreenPlayer == self) == on) return;
    UIViewController *root = current_host()->window.rootViewController;
    UIWindowScene *scene = current_host()->window.windowScene;
    if (on) {
        [fullscreenPlayer done];
        self.previous = scene.interfaceOrientation;
        fullscreenPlayer = self;
        // Custom chrome stays above the native AVPlayerLayer in the full-window GPU pass.
        if (systemControls) {
            self.layer.player = nil;
            self.controller = [AVPlayerViewController new];
            self.controller.allowsPictureInPicturePlayback = NO;
#if __IPHONE_OS_VERSION_MAX_ALLOWED >= 260000
            if (@available(iOS 26.0, *)) self.controller.preferredDisplayDynamicRange = AVDisplayDynamicRangeHigh;
#endif
            self.controller.player = self.player;
            [root addChildViewController:self.controller];
            UIView *screen = self.controller.view;
            screen.frame = root.view.bounds;
            screen.autoresizingMask = UIViewAutoresizingFlexibleWidth | UIViewAutoresizingFlexibleHeight;
            [root.view addSubview:screen];
            [self.controller didMoveToParentViewController:root];
            UIButton *done = [UIButton buttonWithType:UIButtonTypeClose];
            done.translatesAutoresizingMaskIntoConstraints = NO;
            [done addTarget:self action:@selector(done) forControlEvents:UIControlEventTouchUpInside];
            self.closeButton = done;
            [root.view addSubview:done];
            [NSLayoutConstraint activateConstraints:@[
                [done.trailingAnchor constraintEqualToAnchor:root.view.safeAreaLayoutGuide.trailingAnchor constant:-12],
                [done.topAnchor constraintEqualToAnchor:root.view.safeAreaLayoutGuide.topAnchor constant:8]
            ]];
        }
    } else {
        fullscreenPlayer = nil;
        [self.closeButton removeFromSuperview];
        self.closeButton = nil;
        [self.controller willMoveToParentViewController:nil];
        self.controller.player = nil;
        [self.controller.view removeFromSuperview];
        [self.controller removeFromParentViewController];
        self.controller = nil;
        self.layer.player = self.player;
    }
    [root setNeedsUpdateOfSupportedInterfaceOrientations];
    [root setNeedsStatusBarAppearanceUpdate];
    UIInterfaceOrientationMask mask = on ? UIInterfaceOrientationMaskLandscape
        : (self.previous ? (1UL << self.previous) : UIInterfaceOrientationMaskPortrait);
    [scene requestGeometryUpdateWithPreferences:[[UIWindowSceneGeometryPreferencesIOS alloc] initWithInterfaceOrientations:mask]
        errorHandler:^(NSError *error) { NSLog(@"MyPHP: orientation request denied: %@", error); }];
    mediaSend(@{@"id":self.key, @"fullscreen":@(on)});
}

- (void)loadGroup:(NSString *)kind ticket:(NSNumber *)ticket {
    AVMediaCharacteristic type = [kind isEqual:@"audible"] ? AVMediaCharacteristicAudible : AVMediaCharacteristicLegible;
    __weak MyphpPlayer *weak = self;
    [self.player.currentItem.asset loadMediaSelectionGroupForMediaCharacteristic:type
        completionHandler:^(AVMediaSelectionGroup *group, NSError *error) {
        dispatch_async(dispatch_get_main_queue(), ^{
            MyphpPlayer *p = weak;
            if (!p || p.closed || error) {
                mediaAnswer(ticket, nil, error.localizedDescription ?: @"Media item closed");
                return;
            }
            if (!p.groups) p.groups = [NSMutableDictionary dictionary];
            if (group) p.groups[kind] = group;
            NSMutableArray *options = [NSMutableArray array];
            for (AVMediaSelectionOption *option in group.options) {
                [options addObject:@{@"index":@(options.count), @"name":option.displayName,
                    @"language":option.extendedLanguageTag ?: @"", @"playable":@(option.playable),
                    @"default":@([option isEqual:group.defaultOption])}];
            }
            mediaAnswer(ticket, @{@"empty":@(group.allowsEmptySelection), @"options":options}, nil);
        });
    }];
}

- (void)observeBoundary:(NSNumber *)token seconds:(double)seconds {
    if (!self.boundaries) self.boundaries = [NSMutableDictionary dictionary];
    __weak MyphpPlayer *weak = self;
    NSValue *value = [NSValue valueWithCMTime:CMTimeMakeWithSeconds(seconds, 1000000)];
    self.boundaries[token] = [self.player addBoundaryTimeObserverForTimes:@[value]
        queue:dispatch_get_main_queue() usingBlock:^{
            MyphpPlayer *p = weak;
            if (p && !p.closed && !p.seeking && p.boundaries[token])
                mediaSend(@{@"id":p.key, @"boundary":token});
        }];
}

- (void)removeBoundary:(NSNumber *)token {
    id observer = self.boundaries[token];
    if (observer) [self.player removeTimeObserver:observer];
    [self.boundaries removeObjectForKey:token];
}

- (void)close {
    if (self.closed) return;
    self.closed = YES;
    [self done];
    [self.pip stopPictureInPicture];
    self.pip = nil;
    [NSNotificationCenter.defaultCenter removeObserver:self];
    [self.player.currentItem removeObserver:self forKeyPath:@"status"];
    [self.player removeObserver:self forKeyPath:@"timeControlStatus"];
    [self.player removeObserver:self forKeyPath:@"status"];
    [self.player pause];
    for (NSNumber *token in self.boundaries.allKeys) [self removeBoundary:token];
    [self.player cancelPendingPrerolls];
    [self releaseAudio];
    [self.clip removeFromSuperview];
    self.layer.player = nil;
    self.player = nil;
}
@end

static NSDictionary *playerCommand(NSDictionary *req) {
    NSString *op = req[@"op"];
    if ([op isEqual:@"pipSupported"]) {
        NSArray *modes = [NSBundle.mainBundle objectForInfoDictionaryKey:@"UIBackgroundModes"];
        return @{@"value":@([AVPictureInPictureController isPictureInPictureSupported] && [modes containsObject:@"audio"])};
    }
    if ([op isEqual:@"hdrModes"]) {
        NSMutableArray *modes = [NSMutableArray array];
        if (AVPlayer.eligibleForHDRPlayback) {
            // Eligibility alone doesn't distinguish Dolby Vision from PQ or HLG.
#pragma clang diagnostic push
#pragma clang diagnostic ignored "-Wdeprecated-declarations"
            AVPlayerHDRMode flags = AVPlayer.availableHDRModes;
            if (flags & AVPlayerHDRModeHDR10) [modes addObject:@"HDR10"];
            if (flags & AVPlayerHDRModeHLG) [modes addObject:@"HLG"];
            if (flags & AVPlayerHDRModeDolbyVision) [modes addObject:@"Dolby Vision"];
#pragma clang diagnostic pop
        }
        return @{@"value":modes};
    }
    NSNumber *key = req[@"id"];
    double value = [req[@"value"] doubleValue];
    MyphpPlayer *p = mediaPlayers[key];
    if ([op isEqual:@"open"]) {
        NSString *src = req[@"source"];
        NSURL *url = src.isAbsolutePath ? [NSURL fileURLWithPath:src] : [NSURL URLWithString:src];
        if (!url) return mediaError(@"Invalid media URL");
        NSMutableDictionary *options = [NSMutableDictionary dictionary];
        if (req[@"userAgent"]) options[AVURLAssetHTTPUserAgentKey] = req[@"userAgent"];
        NSMutableArray *cookies = [NSMutableArray array];
        for (NSDictionary *c in req[@"cookies"]) {
            NSMutableDictionary *properties = [@{
                NSHTTPCookieName:c[@"name"], NSHTTPCookieValue:c[@"value"],
                NSHTTPCookieDomain:c[@"domain"], NSHTTPCookiePath:c[@"path"]
            } mutableCopy];
            if ([c[@"secure"] boolValue]) properties[NSHTTPCookieSecure] = @"TRUE";
            if (c[@"expires"] != NSNull.null) {
                NSDate *expires = [NSDate dateWithTimeIntervalSince1970:[c[@"expires"] doubleValue]];
                if (expires.timeIntervalSinceNow <= 0) continue;
                properties[NSHTTPCookieExpires] = expires;
            }
            NSHTTPCookie *cookie = [NSHTTPCookie cookieWithProperties:properties];
            if (!cookie) return mediaError(@"Invalid media cookie");
            [cookies addObject:cookie];
        }
        if (cookies.count) options[AVURLAssetHTTPCookiesKey] = cookies;
        AVURLAsset *asset = [[AVURLAsset alloc] initWithURL:url options:options];
        if (!mediaPlayers) mediaPlayers = [NSMutableDictionary dictionary];
        p = [MyphpPlayer new];
        mediaPlayers[key] = p;
        [p open:asset request:req];
    } else if (!p) return mediaError(@"Player closed");
    else if ([op isEqual:@"displayReady"]) return @{@"value":@(p.controller ? p.controller.readyForDisplay : p.layer.readyForDisplay)};
    else if ([op isEqual:@"pipActive"]) return @{@"value":@(p.pip.isPictureInPictureActive)};
    else if ([op isEqual:@"pipPossible"]) {
        NSArray *modes = [NSBundle.mainBundle objectForInfoDictionaryKey:@"UIBackgroundModes"];
        if (p.layer.readyForDisplay && p.clip.window && !p.clip.hidden && !p.controller && [AVPictureInPictureController isPictureInPictureSupported]
            && [modes containsObject:@"audio"]) {
            if (!p.pip) p.pip = [[AVPictureInPictureController alloc] initWithPlayerLayer:p.layer];
            return @{@"value":@(p.pip.isPictureInPicturePossible)};
        }
        return @{@"value":@NO};
    }
    else if ([op isEqual:@"pip"]) {
        if (value && !p.pip.isPictureInPicturePossible) return mediaError(@"Picture in picture is unavailable");
        if (value) [p.pip startPictureInPicture]; else [p.pip stopPictureInPicture];
    }
    else if ([op isEqual:@"mediaGroup"]) [p loadGroup:req[@"type"] ticket:req[@"ticket"]];
    else if ([op isEqual:@"selectedOption"] || [op isEqual:@"selectOption"]) {
        AVMediaSelectionGroup *group = p.groups[req[@"type"]];
        if (!group) return mediaError(@"No media selection group");
        AVPlayerItem *item = p.player.currentItem;
        if ([op isEqual:@"selectedOption"]) {
            AVMediaSelectionOption *selected = [item.currentMediaSelection selectedMediaOptionInMediaSelectionGroup:group];
            NSUInteger index = selected ? [group.options indexOfObject:selected] : NSNotFound;
            return @{@"value":index == NSNotFound ? @(-1) : @(index)};
        }
        NSInteger index = [req[@"index"] integerValue];
        if (index < -1 || index >= (NSInteger)group.options.count || (index < 0 && !group.allowsEmptySelection))
            return mediaError(@"Invalid media selection");
        [item selectMediaOption:index < 0 ? nil : group.options[index] inMediaSelectionGroup:group];
    }
    else if ([op isEqual:@"play"]) [p play];
    else if ([op isEqual:@"pause"]) [p pause];
    else if ([op isEqual:@"seek"]) [p seek:value];
    else if ([op isEqual:@"boundary"]) [p observeBoundary:req[@"token"] seconds:value];
    else if ([op isEqual:@"removeBoundary"]) [p removeBoundary:req[@"token"]];
    else if ([op isEqual:@"place"]) [p place:req[@"rect"]];
    else if ([op isEqual:@"fullscreen"]) [p fullscreen:value != 0 systemControls:[req[@"systemControls"] boolValue]];
    else if ([op isEqual:@"close"]) { [p close]; [mediaPlayers removeObjectForKey:key]; }
    else if ([op isEqual:@"volume"]) p.player.volume = (float)value;
    else if ([op isEqual:@"size"]) {
        CGSize size = p.player.currentItem.presentationSize;
        return @{@"value":@[@(size.width), @(size.height)]};
    }
    else if ([op isEqual:@"speed"]) {
        p.speed = (float)value;
        if (p.player.rate > 0) p.player.rate = p.speed;
    } else if ([op isEqual:@"position"] || [op isEqual:@"duration"]) {
        double t = CMTimeGetSeconds([op isEqual:@"position"] ? p.player.currentTime : p.player.currentItem.duration);
        return @{@"value":@(isfinite(t) && t > 0 ? t : 0)};
    } else return mediaError(@"Unknown media operation");
    return @{};
}
