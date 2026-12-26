// Test builds only: exercise the launcher's older SDK branches, not an
// older OS. Import Apple headers with the real SDK and restore its macros
// immediately. Only a reduction is allowed, never a capability upgrade.
#import <UIKit/UIKit.h>
#import <WebKit/WebKit.h>
#if !defined(MYPHP_TEST_WEBKIT_SDK) || MYPHP_TEST_WEBKIT_SDK >= 270000 || MYPHP_TEST_WEBKIT_SDK > __IPHONE_OS_VERSION_MAX_ALLOWED
#error "Expected a simulated pre-27 iOS SDK"
#endif
#pragma push_macro("__IPHONE_OS_VERSION_MAX_ALLOWED")
#undef __IPHONE_OS_VERSION_MAX_ALLOWED
#define __IPHONE_OS_VERSION_MAX_ALLOWED MYPHP_TEST_WEBKIT_SDK
#import "../src/Platform/iOS/launcher/WebNavigation.h"
#pragma pop_macro("__IPHONE_OS_VERSION_MAX_ALLOWED")
