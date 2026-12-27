// The two scripts of the zbar barcode decoder (zbar-wasm, then the polyfill that needs it), each run at most once per
// document - shared by the EAN scanner (barcode_scanner_controller.js) and the QR reader (official_results_scan.js).
//
// Why not simply a <script> tag (the apps' error beacon, 2026-12: "zbarWasm is not defined", "barcodeDetectorPolyfill has
// already been declared"): the document outlives Turbo's visits, so a second scanner found the tag of the first one still
// downloading, took it for loaded and ran the polyfill before zbar. The polyfill declares itself with `const`: once it
// has failed it can neither be read nor run again, and that document had no zbar any more. So:
//
// - who asks while a script is on its way waits for that same download;
// - a script that ran is never run again, whatever became of it;
// - the tag goes once it has run - Turbo cannot bring it back with a page's copy.

/** @type {Map<string, Promise<void>>} */
const asked = new Map();

const PRESENT = {
    zbarWasm: () => typeof zbarWasm !== 'undefined',
    barcodeDetectorPolyfill: () => typeof barcodeDetectorPolyfill !== 'undefined',
};

/** Whether the script's global can be used - `typeof` throws for a `const` whose script failed half way */
export function isZbarGlobalReady(name) {
    try {
        return PRESENT[name]();
    } catch {
        return false;
    }
}

/** @param {{src: string, global: 'zbarWasm'|'barcodeDetectorPolyfill'}} script */
export function loadZbarScript({ src, global }) {
    if (isZbarGlobalReady(global)) {
        return Promise.resolve();
    }

    if (!asked.has(src)) {
        asked.set(src, new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = src;
            script.onload = () => {
                script.remove();
                resolve();
            };
            script.onerror = (error) => {
                // It never ran: the next try downloads it again
                script.remove();
                asked.delete(src);
                reject(error);
            };
            document.head.appendChild(script);
        }));
    }

    return asked.get(src);
}
