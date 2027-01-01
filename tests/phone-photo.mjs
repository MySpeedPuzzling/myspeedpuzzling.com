// A photo as the device hands it over, for the harnesses of the places that upload one: `empty…` has no bytes, `stuck…` gives
// its first byte and no more (the file changed, or is not all there), anything else can be read.
// `window` = the harness' own, where its File is the one of jsdom - which cannot be read without this.
export function phonePhoto(name, window = globalThis) {
    window.Blob.prototype.arrayBuffer ??= function () {
        return new Promise((resolve, reject) => {
            const reader = new window.FileReader();
            reader.onload = () => resolve(reader.result);
            reader.onerror = () => reject(reader.error);
            reader.readAsArrayBuffer(this);
        });
    };

    const file = new window.File([name.startsWith('empty') ? '' : 'x'.repeat(10)], name, { type: name.endsWith('.txt') ? 'text/plain' : 'image/jpeg', lastModified: 1_700_000_000_000 });

    if (name.startsWith('stuck')) {
        const refused = () => Promise.reject(Object.assign(new Error(`The requested file ${name} could not be read`), { name: 'NotReadableError' }));
        const slice = file.slice.bind(file);
        file.arrayBuffer = refused;
        file.slice = (start, end) => (end - start > 1 ? { arrayBuffer: refused } : slice(start, end));
    }

    return file;
}

/** What is sent in the place of the picked file: `another` object, which says the same about itself */
export const asCopy = (sent, picked) => ({ another: sent !== picked, name: sent.name, type: sent.type, date: sent.lastModified === picked.lastModified, size: sent.size });
