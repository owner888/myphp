// Only the simulator loopback fixture serves this document. Each call starts
// with WebKit's transient script activation, not a physical tap.
async function exercise(kind) {
    if (!isSecureContext || document.visibilityState !== 'visible' || !navigator.userActivation.isActive)
        throw Error('Expected a visible secure document with activation');
    if (window.myphp || window.webkit?.messageHandlers?.myphp) throw Error('Unexpected bridge');

    switch (kind) {
    case 'camera':
    case 'microphone':
    case 'combined': {
        const constraints = {video: kind !== 'microphone', audio: kind !== 'camera'};
        try {
            const stream = await navigator.mediaDevices.getUserMedia(constraints);
            stream.getTracks().forEach(track => track.stop());
            return 'granted';
        } catch (error) {
            return error.name;
        }
    }
    case 'location':
        return new Promise(resolve => navigator.geolocation.getCurrentPosition(
            () => resolve('granted'), error => resolve(`error:${error.code}`)));
    case 'motion':
        return DeviceMotionEvent.requestPermission();
    case 'orientation':
        return DeviceOrientationEvent.requestPermission();
    case 'file': {
        const input = document.createElement('input');
        input.type = 'file';
        document.body.append(input);
        return new Promise(resolve => {
            input.onchange = () => resolve('changed');
            input.oncancel = () => resolve(`cancel:${input.files.length}`);
            input.showPicker();
        });
    }
    case 'popup':
        return window.open('/popup', '_blank') === null ? 'blocked' : 'opened';
    case 'link': {
        const link = document.createElement('a');
        link.target = '_blank';
        link.href = '/new-tab';
        document.body.append(link);
        link.click();
        return 'clicked';
    }
    case 'dialogs':
        return !confirm('Test') && prompt('Test', 'value') === null ? 'dismissed' : 'accepted';
    case 'notifications':
        // Do not invoke a new consent path if a later SDK exposes notifications.
        return typeof Notification === 'undefined' ? 'unavailable' : 'needs review';
    default:
        throw Error('Unknown exercise');
    }
}
