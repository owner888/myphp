// Synthetic loopback document. Every view uses the same names and URL.
// Commit the IDB write before reload so an empty read cannot pass as isolation.
async function storage(marker) {
    const request = r => new Promise((resolve, reject) => {
        r.onsuccess = () => resolve(r.result);
        r.onerror = () => reject(r.error);
    });
    const key = 'probe';
    if (marker) {
        document.cookie = `client=${marker}; Path=/; Max-Age=3600`;
        localStorage.setItem(key, marker);
        sessionStorage.setItem(key, marker);
        const cache = await caches.open(key);
        await cache.put('/entry', new Response(marker));
    }
    const databases = await indexedDB.databases();
    let value = '';
    if (marker || databases.some(db => db.name === key)) {
        const opening = indexedDB.open(key, 1);
        opening.onupgradeneeded = () => opening.result.createObjectStore(key);
        const db = await request(opening);
        try {
            if (marker) {
                const tx = db.transaction(key, 'readwrite');
                tx.objectStore(key).put(marker, key);
                await new Promise((resolve, reject) => {
                    tx.oncomplete = resolve;
                    tx.onabort = () => reject(tx.error);
                });
            }
            value = await request(db.transaction(key).objectStore(key).get(key));
        } finally {
            db.close();
        }
    }
    const entry = await caches.match('/entry');
    return [document.cookie, localStorage.getItem(key) ?? '', sessionStorage.getItem(key) ?? '',
        value, entry ? await entry.text() : null, (await caches.keys()).length, databases.length];
}
