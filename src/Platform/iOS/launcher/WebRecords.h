// Host-only summaries for one isolated page's WKWebsiteDataStore. Never
// return cookie names, values, origins from other stores or file locations.
static NSMutableDictionary<NSNumber *, NSString *> *g_record_results;

static void finish_web_records(int ticket, id result) {
    NSData *data = result ? [NSJSONSerialization dataWithJSONObject:result options:0 error:nil] : nil;
    if (!g_record_results) g_record_results = [NSMutableDictionary dictionary];
    g_record_results[@(ticket)] = data ? [[NSString alloc] initWithData:data encoding:NSUTF8StringEncoding] : @"null";
    phone_wake();
}

static NSString *web_record_name(WKWebsiteDataRecord *record) {
    NSString *name = record.displayName.lowercaseString;
    // Display names are WebKit groups, not individual URLs. Only expose
    // unambiguous DNS-style labels; never treat an input as a suffix.
    if (!name.length || name.length > 253 || ![name containsString:@"."]) return nil;
    static NSCharacterSet *invalid;
    if (!invalid) invalid = [NSCharacterSet characterSetWithCharactersInString:@"abcdefghijklmnopqrstuvwxyz0123456789-."].invertedSet;
    if ([name rangeOfCharacterFromSet:invalid].location != NSNotFound) return nil;
    for (NSString *label in [name componentsSeparatedByString:@"."]) {
        if (!label.length || label.length > 63 || [label hasPrefix:@"-"] || [label hasSuffix:@"-"]) return nil;
    }
    return name;
}

static void request_web_records(int page_id, int ticket, const char *remove_name) {
    NSString *target = remove_name ? [NSString stringWithUTF8String:remove_name] : nil;
    dispatch_async(dispatch_get_main_queue(), ^{
        WKWebView *view = g_webviews[@(page_id)];
        MyphpWebNavigation *nav = g_navigation[@(page_id)];
        if (!view || !nav.isolated || nav.terminated) { finish_web_records(ticket, nil); return; }
        WKWebsiteDataStore *store = view.configuration.websiteDataStore;
        NSSet *types = WKWebsiteDataStore.allWebsiteDataTypes;
        [store fetchDataRecordsOfTypes:types completionHandler:^(NSArray<WKWebsiteDataRecord *> *records) {
            if (g_webviews[@(page_id)] != view || nav.terminated) { finish_web_records(ticket, nil); return; }
            NSMutableDictionary<NSString *, NSNumber *> *groups = [NSMutableDictionary dictionary];
            NSMutableArray *selected = [NSMutableArray array];
            for (WKWebsiteDataRecord *record in records) {
                NSString *name = web_record_name(record);
                if (!name) continue;
                if (target) {
                    if ([name isEqual:target]) [selected addObject:record];
                } else {
                    groups[name] = [groups[name] boolValue] || [record.dataTypes containsObject:WKWebsiteDataTypeCookies] ? @YES : @NO;
                }
            }
            if (!target) {
                NSMutableArray *rows = [NSMutableArray arrayWithCapacity:groups.count];
                for (NSString *name in [groups.allKeys sortedArrayUsingSelector:@selector(compare:)])
                    [rows addObject:@{@"displayName":name, @"hasCookies":groups[name]}];
                finish_web_records(ticket, rows);
            } else if (selected.count) {
                [store removeDataOfTypes:types forDataRecords:selected completionHandler:^{
                    finish_web_records(ticket, @{@"removed":@YES});
                }];
            } else finish_web_records(ticket, @{@"removed":@NO});
        }];
    });
}
