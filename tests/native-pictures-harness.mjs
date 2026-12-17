// assets/native_pictures.js - pictures handed to the app in parts - with the real bridge library's way of keeping callbacks, for
// tests/NativePicturesScriptTest.php. Prints what each did as JSON.

import { registerHooks, createRequire } from 'node:module';
import { pictureShell } from './picture-share-shell.mjs';

const { JSDOM } = createRequire(import.meta.url)('jsdom');
registerHooks({
    resolve(specifier, context, next) {
        return specifier === '@hotwired/hotwire-native-bridge' ? { url: 'data:text/javascript,', shortCircuit: true } : next(specifier, context);
    },
});

const w = new JSDOM('<!DOCTYPE html>', { url: 'https://msp.test/en/result/1/picture' }).window;
Object.assign(globalThis, { window: w, document: w.document, FileReader: w.FileReader });
const { askAboutPictures, handPictures, takesPictures } = await import('../assets/native_pictures.js');

const results = {};
const large = Buffer.alloc(1_000_000, 0).map((_, i) => i % 251);
const file = (content, type) => new w.File([content], 'x', { type });

async function scenario(name, components, shell, run) {
    w.isNativeApp = components !== null;
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: { userAgent: `Hotwire Native iOS; bridge-components: [${components ?? ''}]` } });
    const callbacks = new Map();
    const urls = new Set();
    let [id, kept] = [0, 0];
    w.HotwireNative = { web: {
        // As the library: the message goes first, its callback is kept until somebody takes it away
        send({ callback, ...message }) {
            id += 1;
            const mine = String(id);
            urls.add(message.data.metadata.url);
            callbacks.set(mine, callback);
            kept = Math.max(kept, callbacks.size);
            setImmediate(() => shell.receive({ ...message, callback: (reply) => callbacks.get(mine)?.(reply) }));

            return mine;
        },
        removeCallbackFor: (gone) => callbacks.delete(gone),
    } };

    results[name] = await run().then((value) => ({ value }), (error) => ({ error: error.message }));
    Object.assign(results[name], { asked: shell.asked.length, parts: shell.parts, largest: shell.largest, kept, left: callbacks.size, urls: [...urls] });
}

const share = async (shell) => {
    const batch = await handPictures([file(large, 'image/jpeg'), file('label', 'image/png')]);
    shell.receive({ event: 'share', data: { batch } });

    return shell.asked[0][1].map(([type, bytes]) => [type, Buffer.from(bytes, 'latin1').equals(type === 'image/png' ? Buffer.from('label') : large)]);
};

const whole = pictureShell();
await scenario('parts', 'share picture-share', whole, () => share(whole));
await scenario('refused', 'picture-share', pictureShell({ picture: ({ part }) => (part === 1 ? 'refused' : 'received') }), () => handPictures([file(large, 'image/jpeg')]));
let wanted = 2;
await scenario('left', 'picture-share', pictureShell(), () => handPictures([file(large, 'image/jpeg')], () => (wanted -= 1) > 0));
await scenario('can', 'picture-share', pictureShell({ can: { saves: false, stories: true } }), askAboutPictures);
await scenario('old', 'share image-actions', pictureShell(), async () => [takesPictures(), await askAboutPictures()]);
await scenario('web', null, pictureShell(), async () => [takesPictures()]);
const timeout = globalThis.setTimeout;
globalThis.setTimeout = (run, delay) => timeout(run, delay / 1000);
await scenario('silent', 'picture-share', pictureShell({ picture: () => null, can: null }), async () => [await askAboutPictures(), await handPictures([file('x', 'image/jpeg')])]);

process.stdout.write(JSON.stringify(results));
process.exit(0);
