// Feedback is generated from the adjacent native entry, never a screenshot,
// a page-supplied title, or a speculative request. Hide labels by default.
static NSString *web_swipe_host(NSURL *url, BOOL enabled) {
    if (!enabled || ![url.scheme.lowercaseString isEqual:@"https"] || url.user || url.password ||
        url.query || url.fragment || (url.port && url.port.integerValue != 443)) return nil;
    NSString *host = url.host.lowercaseString;
    if (!host.length || host.length > 50 || [host containsString:@"xn--"] ||
        [host hasSuffix:@".local"] || [host hasSuffix:@".internal"]) return nil;
    NSRange match = [host rangeOfString:@"^(?:[a-z0-9][a-z0-9-]*\\.)+[a-z]{2,}$"
                                options:NSRegularExpressionSearch];
    return match.location == 0 && match.length == host.length ? host : nil;
}

@interface MyphpHistoryCard : UIControl
@property(nonatomic, strong) UIView *badge;
@property(nonatomic, strong) UILabel *host;
@property(nonatomic) CGFloat sign;
@property(nonatomic) BOOL reduced;
- (instancetype)initWithBounds:(CGRect)bounds sign:(CGFloat)sign host:(NSString *)host;
- (void)reveal:(CGFloat)distance;
@end

@implementation MyphpHistoryCard
- (instancetype)initWithBounds:(CGRect)bounds sign:(CGFloat)sign host:(NSString *)host {
    if (!(self = [super initWithFrame:bounds])) return nil;
    _sign = sign;
    _reduced = UIAccessibilityIsReduceMotionEnabled();
    self.backgroundColor = UIColor.secondarySystemBackgroundColor;
    self.accessibilityElementsHidden = YES;
    self.clipsToBounds = YES;
    _badge = [[UIView alloc] initWithFrame:CGRectMake(0, 0, 64, 64)];
    _badge.userInteractionEnabled = NO;
    _badge.layer.cornerRadius = 32;
    _badge.backgroundColor = UIColor.systemBlueColor;
    UIImageSymbolConfiguration *symbol = [UIImageSymbolConfiguration configurationWithPointSize:26
        weight:UIImageSymbolWeightSemibold];
    UIImageView *arrow = [[UIImageView alloc] initWithImage:
        [UIImage systemImageNamed:sign > 0 ? @"arrow.left" : @"arrow.right" withConfiguration:symbol]];
    arrow.tintColor = UIColor.whiteColor;
    arrow.center = CGPointMake(32, 32);
    [_badge addSubview:arrow];
    [self addSubview:_badge];
    if (host) {
        _host = [UILabel new];
        _host.font = [UIFont preferredFontForTextStyle:UIFontTextStyleHeadline];
        _host.text = host;
        [_host sizeToFit];
        [self addSubview:_host];
    }
    return self;
}

- (void)reveal:(CGFloat)distance {
    CGFloat width = self.bounds.size.width;
    CGFloat x = self.reduced ? width / 2 : (self.sign > 0 ? distance / 2 : width - distance / 2);
    CGFloat y = self.bounds.size.height / 2;
    self.badge.center = CGPointMake(x, y);
    self.host.center = CGPointMake(x, y + 56);
    self.host.hidden = (self.reduced ? width : distance) < self.host.bounds.size.width + 32;
    CGFloat scale = self.reduced ? 1 : MAX(0.1875, MIN(1, distance / 80));
    self.badge.transform = CGAffineTransformMakeScale(scale, scale);
    self.badge.alpha = distance > width * .53 ? 1 : .66;
    if (self.reduced) self.alpha = MIN(.95, distance / width);
}
@end
