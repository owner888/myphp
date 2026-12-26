#import <UIKit/UIKit.h>
#import <WebKit/WebKit.h>

// WKFindResult reports a boolean, not ranges. Ask the web view's public
// find delegate for its searchable object without presenting a second bar.
@interface MyphpFindOptions : UITextSearchOptions
@property(nonatomic) BOOL matchCase;
@end
@implementation MyphpFindOptions
- (UITextSearchMatchMethod)wordMatchMethod { return UITextSearchMatchMethodContains; }
- (NSStringCompareOptions)stringCompareOptions { return self.matchCase ? 0 : NSCaseInsensitiveSearch; }
@end

@interface MyphpWebFind : NSObject <UITextSearchAggregator>
@property(nonatomic, weak) WKWebView *view;
@property(nonatomic, strong) UITextSearchingFindSession *session;
@property(nonatomic, copy) NSString *query;
@property(nonatomic) BOOL matchCase, backward, ready;
@property(nonatomic) NSInteger active;
@property(nonatomic) int ticket;
@property(nonatomic, copy) void (^send)(NSArray *);
@end

@implementation MyphpWebFind {
    NSMutableOrderedSet<UITextRange *> *_ranges;
}

- (BOOL)start:(WKWebView *)view {
    self.view = view;
    view.findInteractionEnabled = YES;
    UIFindInteraction *interaction = view.findInteraction;
    id<UIFindInteractionDelegate> delegate = interaction.delegate;
    UIFindSession *session = [delegate findInteraction:interaction sessionForView:view];
    if (![session isKindOfClass:UITextSearchingFindSession.class]
        || ![(UITextSearchingFindSession *)session searchableObject]) {
        view.findInteractionEnabled = NO;
        return NO;
    }
    self.session = (UITextSearchingFindSession *)session;
    if ([delegate respondsToSelector:@selector(findInteraction:didBeginFindSession:)])
        [delegate findInteraction:interaction didBeginFindSession:session];
    _ranges = [NSMutableOrderedSet orderedSet];
    MyphpFindOptions *options = [MyphpFindOptions new];
    options.matchCase = self.matchCase;
    [self.session.searchableObject performTextSearchWithQueryString:self.query usingOptions:options resultAggregator:self];
    return YES;
}

- (void)stop {
    @synchronized (self) {
        self.send = nil;
        [_ranges removeAllObjects];
    }
    [self.session.searchableObject clearAllDecoratedFoundText];
    UIFindInteraction *interaction = self.view.findInteraction;
    id<UIFindInteractionDelegate> delegate = interaction.delegate;
    if ([delegate respondsToSelector:@selector(findInteraction:didEndFindSession:)])
        [delegate findInteraction:interaction didEndFindSession:self.session];
    self.session = nil;
    self.view.findInteractionEnabled = NO;
}

- (void)advance:(BOOL)backward ticket:(int)ticket {
    id<UITextSearching> object = self.session.searchableObject;
    NSInteger count;
    UITextRange *previous = nil, *range = nil;
    @synchronized (self) {
        count = _ranges.count;
        if (self.active > count) self.active = 0;
        if (self.active) {
            previous = _ranges[self.active - 1];
            self.active = (self.active - 1 + (backward ? count - 1 : 1)) % count + 1;
        } else if (count) {
            self.active = backward ? count : 1;
        }
        if (count) range = _ranges[self.active - 1];
    }
    if (previous && previous != range)
        [object decorateFoundTextRange:previous inDocument:nil usingStyle:UITextSearchFoundTextStyleFound];
    if (range) {
        [object decorateFoundTextRange:range inDocument:nil usingStyle:UITextSearchFoundTextStyleHighlighted];
        if ([object respondsToSelector:@selector(scrollRangeToVisible:inDocument:)])
            [object scrollRangeToVisible:range inDocument:nil];
    }
    self.send(@[@"find", @(ticket), @(count), @(self.active)]);
}

// WebKit supplies its results in document order, with nil document IDs.
// Only native ranges are retained; the event contains no query or page text.
- (NSOrderedSet *)allFoundRanges {
    @synchronized (self) { return [_ranges copy]; }
}
- (void)foundRange:(UITextRange *)range forSearchString:(NSString *)text inDocument:(UITextSearchDocumentIdentifier)document {
    @synchronized (self) {
        if (self.send && [text isEqualToString:self.query]) [_ranges addObject:range];
    }
}
- (void)invalidateFoundRange:(UITextRange *)range inDocument:(UITextSearchDocumentIdentifier)document {
    @synchronized (self) { [_ranges removeObject:range]; }
}
- (void)invalidate {
    @synchronized (self) { [_ranges removeAllObjects]; }
}
- (void)finishedSearching {
    dispatch_async(dispatch_get_main_queue(), ^{
        if (!self.send || self.ready) return;
        self.ready = YES;
        for (UITextRange *range in self.allFoundRanges)
            [self.session.searchableObject decorateFoundTextRange:range inDocument:nil usingStyle:UITextSearchFoundTextStyleFound];
        [self advance:self.backward ticket:self.ticket];
    });
}
@end
