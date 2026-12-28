// Runs the real sendToNative() of assets/native_bridge.js in jsdom for tests/NativeBridgeShareScriptTest.php: what a
// page hands the shells' `share` component. The shells download an image only from a path of the app's own site, so
// an absolute URL of this site must go as its path + query (Share did nothing in both apps, 2026-12-11), while another
// site's URL and a link to share stay as they are. Prints one JSON object of the messages the shell would receive.
//
// By hand: node tests/native-bridge-share-harness.mjs

import { createRequire, registerHooks } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

// The bridge library itself is the shell's business: a stub module stands in for it
registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/hotwire-native-bridge') {
            return { url: 'data:text/javascript,export default {}', format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html data-bridge-components="share link-menu"><body></body></html>', { url: 'https://myspeedpuzzling.test/en/added-time/0193' });
globalThis.window = dom.window;
globalThis.document = dom.window.document;

const sent = [];
window.isNativeApp = true;
window.HotwireNative = { web: { send: (message) => sent.push(message) } };

const { sendToNative, sitePathOf } = await import('../assets/native_bridge.js');

const facts = {};

try {
    await sendToNative('share', 'share', { imageUrl: 'https://myspeedpuzzling.test/en/result/0193/story.jpg?l=en&s=abc%2B1', title: 'My finish' });
    await sendToNative('share', 'share', { imageUrl: '/en/result-image/0193?v=2', title: 'Card' });
    await sendToNative('share', 'share', { imageUrl: 'https://elsewhere.test/picture.jpg' });
    await sendToNative('share', 'share', { url: 'https://myspeedpuzzling.test/en/puzzle/1?return=/en/hub', title: 'A puzzle' });

    facts.imageUrls = sent.map((message) => message.data.imageUrl ?? null);
    facts.links = sent.map((message) => message.data.url ?? null);
    facts.titles = sent.map((message) => message.data.title ?? null);
    facts.metadata = sent[0].data.metadata.url;
    facts.notAdvertised = await sendToNative('barcode-scanner', 'scan', { imageUrl: 'https://myspeedpuzzling.test/x.jpg' });
    facts.sentAfterRefusal = sent.length;
    facts.empty = sitePathOf('');
    facts.notString = sitePathOf(null);
    facts.otherPort = sitePathOf('https://myspeedpuzzling.test:8443/x.jpg');

    // The library comes while the first message waits for it: the second one may not overtake it. After them one leaves at once
    const { web } = window.HotwireNative;
    delete window.HotwireNative;
    sent.length = 0;
    const first = sendToNative('share', 'first');
    window.HotwireNative = { web };
    const second = sendToNative('share', 'second');
    facts.whileWaiting = sent.length;
    await Promise.all([first, second]);
    sendToNative('share', 'third');
    facts.order = sent.map((message) => message.event);
} catch (error) {
    facts.crashed = String(error?.stack ?? error);
}

process.stdout.write(JSON.stringify(facts));
