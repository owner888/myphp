// WKWebView has no public favicon event. Keep the read, decode and raster
// in the same WebKit sandbox. Never load site bytes in an app URLSession,
// interpolate page text into code or hand arbitrary image bytes to PHP.
#import <WebKit/WebKit.h>

static void web_read_icon(WKWebView *view, NSString *address, void (^done)(NSString *)) {
    NSString *source =
        @"if (location.href !== expected) return null;"
         "const link = document.querySelector('link[rel~=icon i][href]');"
         "if (!link || link.href.length > 180000) return null;"
         "const url = new URL(link.href);"
         "const max = 131072;"
         "let bytes;"
         "if (url.protocol === 'data:') {"
         "  if (!url.href.startsWith('data:image/png;base64,')) return null;"
         "  const data = atob(url.href.slice(22));"
         "  if (data.length > max) return null;"
         "  bytes = Uint8Array.from(data, c => c.charCodeAt(0));"
         "} else {"
         "  if (url.origin !== location.origin || url.protocol !== location.protocol"
         "      || url.username || url.password || url.href.length > 4096) return null;"
         "  const r = await fetch(url.href, {mode:'same-origin',credentials:'omit',redirect:'error',"
         "      referrerPolicy:'no-referrer',signal:AbortSignal.timeout(4000)});"
         "  if (!r.ok || !r.body || Number(r.headers.get('Content-Length')) > max) return null;"
         "  const reader = r.body.getReader();"
         "  const buffer = new Uint8Array(max); let used = 0;"
         "  for (;;) {"
         "    const part = await reader.read(); if (part.done) break;"
         "    if (part.value.length > max - used) { await reader.cancel(); return null; }"
         "    buffer.set(part.value, used); used += part.value.length;"
         "  }"
         "  bytes = buffer.subarray(0, used);"
         "}"
         "if (bytes.length < 24 || location.href !== expected) return null;"
         "const header = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);"
         "if (header.getUint32(0) === 0x89504e47) {"
         "  if (header.getUint32(16) > 1024 || header.getUint32(20) > 1024) return null;"
         "} else if (header.getUint32(0) !== 0x00000100) return null;"
         "const image = await createImageBitmap(new Blob([bytes]), {resizeWidth:32,resizeHeight:32});"
         "try {"
         "  if (location.href !== expected) return null;"
         "  const canvas = document.createElement('canvas'); canvas.width = canvas.height = 32;"
         "  canvas.getContext('2d').drawImage(image,0,0,32,32);"
         "  return canvas.toDataURL('image/png');"
         "} finally { image.close(); }";
    [view callAsyncJavaScript:source arguments:@{@"expected":address} inFrame:nil
        inContentWorld:WKContentWorld.defaultClientWorld completionHandler:^(id result, NSError *error) {
            NSString *prefix = @"data:image/png;base64,";
            if (error || ![result isKindOfClass:NSString.class] || ![result hasPrefix:prefix]
                || [result length] > 16384) { done(nil); return; }
            done([result substringFromIndex:prefix.length]);
        }];
}
