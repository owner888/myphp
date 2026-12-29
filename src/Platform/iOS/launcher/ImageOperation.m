// One queue operation for an already sized, downscaled VP8L still.
// A later display tick need not submit the render, even if the UI is busy.
#import <Foundation/Foundation.h>
#import <CoreImage/CoreImage.h>

@interface MyPHPImageOperation : NSOperation
- (instancetype)initWithData:(NSData *)data context:(CIContext *)context
                  colorSpace:(CGColorSpaceRef)space width:(NSUInteger)width height:(NSUInteger)height;
- (void *)takePixels;
@end

@implementation MyPHPImageOperation {
    NSData *_data;
    CIContext *_context;
    CGColorSpaceRef _space;
    NSUInteger _width, _height;
    void *_pixels;
}

- (instancetype)initWithData:(NSData *)data context:(CIContext *)context
                  colorSpace:(CGColorSpaceRef)space width:(NSUInteger)width height:(NSUInteger)height {
    if ((self = [super init])) {
        _data = data;
        _context = context;
        _space = CGColorSpaceRetain(space);
        _width = width;
        _height = height;
    }
    return self;
}

- (void)main {
    @autoreleasepool {
        CIImage *image = [CIImage imageWithData:_data options:@{kCIImageApplyOrientationProperty: @YES}];
        if (!image || self.cancelled) return;
        CGSize size = image.extent.size;
        if (!_width || !_height || _width > size.width || _height > size.height ||
            _width > SIZE_MAX / 4 / _height) return;

        // Same factors and output origin as CoreImage::render. PHP has
        // rounded both dimensions, which can slightly change the aspect.
        double scale = _height / size.height;
        CIFilter *filter = [CIFilter filterWithName:@"CILanczosScaleTransform"];
        [filter setValue:image forKey:kCIInputImageKey];
        [filter setValue:@(scale) forKey:kCIInputScaleKey];
        [filter setValue:@((_width / size.width) / scale) forKey:kCIInputAspectRatioKey];
        CIImage *output = filter.outputImage;
        if (!output || self.cancelled) return;
        CGRect bounds = output.extent;
        bounds.size = CGSizeMake(_width, _height);
        _pixels = calloc(_height, _width * 4);
        if (!_pixels) return;
        [_context render:output toBitmap:_pixels rowBytes:_width * 4 bounds:bounds
                  format:kCIFormatRGBA8 colorSpace:_space];
    }
}

// The UI calls this after waitUntilFinished. The queue retains an abandoned
// operation through main, so cancellation never frees a live render target.
- (void *)takePixels {
    void *result = _pixels;
    _pixels = NULL;
    return result;
}

- (void)dealloc {
    free(_pixels);
    CGColorSpaceRelease(_space);
}
@end
