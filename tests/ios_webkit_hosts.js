// No CSP or CORS dependency. Compare the element outcomes and execution
// markers to the Host headers logged independently by both listeners.
if (window.myphp || window.webkit?.messageHandlers?.myphp) throw Error('Unexpected bridge');
window.markers = [];
const result = {};
for (const name of names) {
    const host = name + ':' + port;
    result[host] = await new Promise(resolve => {
        const node = document.createElement('script');
        node.onload = () => resolve('loaded');
        node.onerror = () => resolve('error');
        node.src = 'http://' + host + '/authority.js?' + phase;
        document.head.append(node);
    });
}
return {...result, markers};
