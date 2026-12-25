// AVFoundation owns network buffering, decoding and timing. Retire all observations before releasing an item.
@interface MyphpPlayer : NSObject
@property(nonatomic, strong) NSNumber *key;
@property(nonatomic, strong) AVPlayer *player;
@property(nonatomic, strong) UIView *clip;
@property(nonatomic, strong) AVPlayerLayer *layer;
@property(nonatomic, strong) AVPlayerViewController *controller;
@property(nonatomic, strong) UIButton *closeButton;
@property(nonatomic, copy) NSString *state;
@property(nonatomic) double start;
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
    self.start = seconds;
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
            if (self.start > 0) [self seek:self.start];
            else if (self.desired) [self play];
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
    [self pause];
}

- (void)open:(NSURL *)url request:(NSDictionary *)request {
    self.key = request[@"id"];
    self.start = [request[@"startAt"] doubleValue];
    self.speed = 1;
    self.desired = [request[@"autoplay"] boolValue];
    [self send:@"loading" error:nil];
    self.player = [AVPlayer playerWithURL:url];
    AVPlayerItem *item = self.player.currentItem;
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
        self.layer.backgroundColor = UIColor.blackColor.CGColor;
        [self.clip.layer addSublayer:self.layer];
        [g_view addSubview:self.clip];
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

- (void)done { [self fullscreen:NO]; }

- (void)fullscreen:(BOOL)on {
    if ((fullscreenPlayer == self) == on) return;
    UIViewController *root = g_window.rootViewController;
    UIWindowScene *scene = g_window.windowScene;
    if (on) {
        [fullscreenPlayer done];
        self.previous = scene.interfaceOrientation;
        fullscreenPlayer = self;
        self.layer.player = nil;
        self.controller = [AVPlayerViewController new];
        self.controller.allowsPictureInPicturePlayback = NO;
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

- (void)close {
    if (self.closed) return;
    self.closed = YES;
    [self done];
    [NSNotificationCenter.defaultCenter removeObserver:self];
    [self.player.currentItem removeObserver:self forKeyPath:@"status"];
    [self.player removeObserver:self forKeyPath:@"timeControlStatus"];
    [self.player removeObserver:self forKeyPath:@"status"];
    [self.player pause];
    [self.player cancelPendingPrerolls];
    [self releaseAudio];
    [self.clip removeFromSuperview];
    self.layer.player = nil;
    self.player = nil;
}
@end

static NSDictionary *playerCommand(NSDictionary *req) {
    NSString *op = req[@"op"];
    NSNumber *key = req[@"id"];
    double value = [req[@"value"] doubleValue];
    MyphpPlayer *p = mediaPlayers[key];
    if ([op isEqual:@"open"]) {
        NSString *src = req[@"source"];
        NSURL *url = src.isAbsolutePath ? [NSURL fileURLWithPath:src] : [NSURL URLWithString:src];
        if (!url) return mediaError(@"Invalid media URL");
        if (!mediaPlayers) mediaPlayers = [NSMutableDictionary dictionary];
        p = [MyphpPlayer new];
        mediaPlayers[key] = p;
        [p open:url request:req];
    } else if (!p) return mediaError(@"Player closed");
    else if ([op isEqual:@"play"]) [p play];
    else if ([op isEqual:@"pause"]) [p pause];
    else if ([op isEqual:@"seek"]) [p seek:value];
    else if ([op isEqual:@"place"]) [p place:req[@"rect"]];
    else if ([op isEqual:@"fullscreen"]) [p fullscreen:value != 0];
    else if ([op isEqual:@"close"]) { [p close]; [mediaPlayers removeObjectForKey:key]; }
    else if ([op isEqual:@"speed"]) {
        p.speed = (float)value;
        if (p.player.rate > 0) p.player.rate = p.speed;
    } else if ([op isEqual:@"position"] || [op isEqual:@"duration"]) {
        double t = CMTimeGetSeconds([op isEqual:@"position"] ? p.player.currentTime : p.player.currentItem.duration);
        return @{@"value":@(isfinite(t) && t > 0 ? t : 0)};
    } else return mediaError(@"Unknown media operation");
    return @{};
}
