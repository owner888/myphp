#import <WebKit/WebKit.h>

// WKContentRuleListStore caches compiled filters, not website data. All
// callbacks arrive on the main queue. The application serializes the same
// logical rule ID, including stale cache removal, without blocking that queue.
static WKContentRuleListStore *g_rule_store;

static void web_set_rules(WKWebView *view, NSArray<WKContentRuleList *> *lists) {
    WKUserContentController *controller = view.configuration.userContentController;
    [controller removeAllContentRuleLists];
    for (WKContentRuleList *list in lists) [controller addContentRuleList:list];
}

static void web_compile_rules(NSString *name, NSString *identifier, NSString *source,
                              void (^finish)(WKContentRuleList *, NSString *)) {
    if (!g_rule_store) g_rule_store = WKContentRuleListStore.defaultStore;
    WKContentRuleListStore *store = g_rule_store;
    if (!store || !name || !identifier || !source) {
        finish(nil, @"WebKit rule store or UTF-8 source unavailable");
        return;
    }
    [store lookUpContentRuleListForIdentifier:identifier completionHandler:^(WKContentRuleList *cached, NSError *lookupError) {
        if (cached) {
            finish(cached, nil);
            return;
        }
        [store compileContentRuleListForIdentifier:identifier encodedContentRuleList:source
            completionHandler:^(WKContentRuleList *list, NSError *error) {
                if (!list || error) {
                    finish(nil, error.userInfo[NSHelpAnchorErrorKey] ?: error.localizedDescription ?: @"WebKit made no rule list");
                    return;
                }
                // Match ContentRules::stale: never remove another ID sharing
                // a prefix. A failed compile must leave the previous list alone.
                [store getAvailableContentRuleListIdentifiers:^(NSArray<NSString *> *names) {
                    NSString *prefix = [name stringByAppendingString:@"-"];
                    NSCharacterSet *invalid = [NSCharacterSet characterSetWithCharactersInString:@"0123456789abcdef"].invertedSet;
                    dispatch_group_t removals = dispatch_group_create();
                    for (NSString *old in names) {
                        if (old.length != identifier.length || ![old hasPrefix:prefix] || [old isEqual:identifier]
                            || [[old substringFromIndex:prefix.length] rangeOfCharacterFromSet:invalid].location != NSNotFound) continue;
                        dispatch_group_enter(removals);
                        [store removeContentRuleListForIdentifier:old completionHandler:^(NSError *failure) {
                            if (failure) NSLog(@"[myphp-ios] Could not remove obsolete content rules: %ld", (long)failure.code);
                            dispatch_group_leave(removals);
                        }];
                    }
                    dispatch_group_notify(removals, dispatch_get_main_queue(), ^{ finish(list, nil); });
                }];
            }];
    }];
}
