// Test-only body supplied by callAsyncJavaScript; the site does not install
// any script. Cross-origin endpoints intentionally send no CORS headers.
if (window.myphp || window.webkit?.messageHandlers?.myphp) throw Error('Unexpected bridge');
window.markers = [];
if (retry) {
    return {warm: await element('script', '/warm.js'), markers};
}
const violations = [];
const reported = new Promise(resolve => {
    document.addEventListener('securitypolicyviolation', event => {
        violations.push(event.effectiveDirective);
        // Six attempts at each origin plus the synthetic file.
        if (violations.length === 13) resolve();
    });
});
function element(tag, url) {
    return new Promise(resolve => {
        const item = document.createElement(tag);
        item.onload = () => resolve(tag === 'img' ? item.naturalWidth : 'loaded');
        item.onerror = () => resolve('error');
        item.src = url;
        document.body.append(item);
    });
}
function xhr(url) {
    return new Promise(resolve => {
        const req = new XMLHttpRequest();
        req.open('GET', url);
        req.onload = () => resolve(req.responseText);
        req.onerror = () => resolve('error');
        req.send();
    });
}
function socket(url) {
    // The control server rejects upgrades. Its request log distinguishes
    // a network failure from WebKit refusing to start a connection.
    return new Promise(resolve => {
        const ws = new WebSocket(url);
        ws.onopen = () => { ws.close(); resolve('opened'); };
        ws.onerror = () => resolve('error');
    }).catch(error => error.name);
}
async function read(url) {
    try { return await (await fetch(url)).text(); } catch { return 'error'; }
}
async function load(origin) {
    const frame = document.createElement('iframe');
    const visible = new Promise(resolve => { frame.onload = resolve; });
    frame.src = origin + '/frame';
    document.body.append(frame);
    if (!restricted && !filtered && origin === location.origin) {
        await visible;
        if (frame.contentDocument.title !== 'Frame') throw Error('Missing child document');
    }
    return Promise.all([
        element('img', origin + '/image'), element('script', origin + '/script'),
        read(origin + '/fetch'), xhr(origin + '/xhr'),
        socket(origin.replace('http:', 'ws:') + '/socket')
    ]);
}
const same = await load(location.origin);
const cross = await load(other);
const local = await read(file);
if (restricted) await reported;
if (extra) {
    const redirects = [
        await element('script', '/local-script'),
        await element('script', '/away-script')
    ];
    const warm = [await element('script', '/warm.js'), await element('script', '/warm.js')];
    return {same, cross, local, markers, violations, redirects, warm};
}
return {same, cross, local, markers, violations};
