// iOS host metadata and current app authorization only. This is not a
// geolocation request, a per-origin decision or a promise about later access.
#import <CoreLocation/CoreLocation.h>

static BOOL location_metadata_clear(NSDictionary *info) {
    if (![info isKindOfClass:NSDictionary.class]) return NO;
    for (NSString *key in info) {
        if ([key hasPrefix:@"NSLocation"]) return NO;
        if ([key isEqual:@"UIBackgroundModes"] || [key hasPrefix:@"UIBackgroundModes-"]
            || [key hasPrefix:@"UIBackgroundModes~"]) {
            id modes = info[key];
            if (![modes isKindOfClass:NSArray.class] || [modes containsObject:@"location"]) return NO;
        }
    }
    return YES;
}

static BOOL location_not_granted(CLAuthorizationStatus status) {
    return status == kCLAuthorizationStatusNotDetermined || status == kCLAuthorizationStatusRestricted
        || status == kCLAuthorizationStatusDenied;
}

static BOOL location_undeclared_and_ungranted(void) {
    if (!NSThread.isMainThread) return NO;
    NSBundle *bundle = NSBundle.mainBundle;
    NSDictionary *localized = bundle.localizedInfoDictionary;
    if (!location_metadata_clear(bundle.infoDictionary) || (localized && !location_metadata_clear(localized))) return NO;
    // No authorization request, updates, delegate or stored location.
    CLLocationManager *manager = [CLLocationManager new];
    return manager && location_not_granted(manager.authorizationStatus);
}
