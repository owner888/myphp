// Simulator CLI, no location request or privacy settings changes. Also run
// with a synthetic purpose string linked into the main executable.
#import <Foundation/Foundation.h>
#import "../src/Platform/iOS/launcher/LocationAccess.h"

static void check(BOOL ok, NSString *message) {
    if (!ok) { NSLog(@"FAIL: %@", message); exit(1); }
}

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 2, @"expected a metadata case");
    BOOL purpose = !strcmp(argv[1], "purpose");
    check(purpose || !strcmp(argv[1], "clean"), @"unexpected case");
    check(!location_metadata_clear(nil), @"missing metadata");
    check(location_metadata_clear(@{@"NSLocalNetworkUsageDescription":@"Fixture", @"UIBackgroundModes":@[@"audio"]}),
          @"local network and audio are not location");
    for (NSDictionary *bad in @[
        @{@"NSLocationWhenInUseUsageDescription":@""},
        @{@"NSLocationAlwaysAndWhenInUseUsageDescription~ipad":@"Fixture"},
        @{@"NSLocationTemporaryUsageDescriptionDictionary":@{}},
        @{@"UIBackgroundModes":@[@"audio", @"location"]},
        @{@"UIBackgroundModes-iphoneos":@"location"}
    ]) check(!location_metadata_clear(bad), @"unsafe or invalid location metadata");
    check(location_not_granted(kCLAuthorizationStatusNotDetermined)
          && location_not_granted(kCLAuthorizationStatusDenied)
          && location_not_granted(kCLAuthorizationStatusRestricted), @"ungranted states");
    check(!location_not_granted(kCLAuthorizationStatusAuthorizedAlways)
          && !location_not_granted(kCLAuthorizationStatusAuthorizedWhenInUse)
          && !location_not_granted((CLAuthorizationStatus)99), @"existing or unknown grant");
    check(location_metadata_clear(NSBundle.mainBundle.infoDictionary) == !purpose, @"actual main executable metadata");
    CLLocationManager *manager = [CLLocationManager new];
    CLAuthorizationStatus before = manager.authorizationStatus;
    check(location_not_granted(before), @"use an ungranted simulator");
    check(location_undeclared_and_ungranted() == !purpose, @"live metadata and current authorization");
    check(before == manager.authorizationStatus, @"no change to OS authorization");
    printf("PASS: location preflight %s, no authorization change\n", purpose ? "refused purpose" : "clean");
    return 0;
} }
