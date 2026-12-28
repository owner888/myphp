// Simulator CLI, no location request or privacy settings changes. Also run
// with a synthetic purpose string linked into the main executable.
#import <Foundation/Foundation.h>
#import <UIKit/UIKit.h>
#import "../src/Platform/iOS/launcher/WebNavigation.h"

static void check(BOOL ok, NSString *message) {
    if (!ok) { NSLog(@"FAIL: %@", message); exit(1); }
}

int main(int argc, char **argv) { @autoreleasepool {
    check(argc == 2, @"expected a metadata case");
    BOOL purpose = !strcmp(argv[1], "purpose");
    BOOL opted = !strcmp(argv[1], "system");
    check(purpose || opted || !strcmp(argv[1], "clean") || !strcmp(argv[1], "number"), @"unexpected case");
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
    check(web_ios26_system_location() == (web_ios26() && opted), @"typed opt-in, OS and app preflight");
    if (web_ios26()) {
        MyphpWebNavigation *nav = [MyphpWebNavigation new];
        nav.isolated = YES;
        __block int failures = 0;
        nav.send = ^(NSArray *event) {
            check([event[0] isEqual:@"fail"] && [event[2] intValue] == NSURLErrorUnsupportedURL, @"unsupported mode");
            failures++;
        };
        NSURL *url = [NSURL URLWithString:@"https://example.invalid/"];
        check([nav begin:url html:NO] == opted && failures == !opted, @"scripted preflight before any request");
        nav.scriptless = YES;
        check([nav begin:url html:NO], @"explicit static mode remains available");
    }
    check(before == manager.authorizationStatus, @"no change to OS authorization");
    printf("PASS: location preflight %s, no authorization change\n", argv[1]);
    return 0;
} }
