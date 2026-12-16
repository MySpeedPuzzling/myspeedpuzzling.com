import { askNative, hasNativeBridgeComponent, sendToNative } from './native_bridge.js';

/**
 * Pictures made in the page, handed straight to the app (docs/features/mobile-apps/share-studio.md, shells from 1.2.0): no
 * upload, no address, several at once. They go one after another, each in parts, the next part only after the app has the one
 * before - a phone never holds more than one part twice.
 */

// Bytes of one part, dividable by three: so each part is whole base64 of its own
const PART = 384 * 1024;

export const takesPictures = () => hasNativeBridgeComponent('picture-share');

/** {saves, stories}: what this phone can do right now. Nothing when the app does not say */
export const askAboutPictures = () => askNative('picture-share', 'connect').catch(() => ({}));

const base64Of = (bytes) => new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(reader.result.slice(reader.result.indexOf(',') + 1));
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(bytes);
});

let batches = 0;
let turn = Promise.resolve();

/**
 * One way out after another: the app holds one batch, so Save tapped right after Share waits until the app has answered Share.
 * `run` has to end on its own (handPictures() and askForThem() do) - however it ends, the next one starts.
 */
export function inTurn(run) {
    const mine = turn.then(run);
    turn = mine.catch(() => {});

    return mine;
}

/**
 * `share`, `save` or `story` for a batch the app holds. True with the app's first answer, false after `wait` ms of silence or once
 * the page was left (`left`, a promise). `answered` gets every answer, also a later one.
 */
export function askForThem(event, batch, { answered, wait, left, data = {} }) {
    return new Promise((resolve, reject) => {
        const timer = setTimeout(() => resolve(false), wait);
        const over = (end, value) => {
            clearTimeout(timer);
            end(value);
        };
        left.then(() => over(resolve, false));
        sendToNative('picture-share', event, { batch, ...data }, (reply) => {
            over(resolve, true);
            answered(reply);
        }).then((sent) => sent || over(reject, new Error('The app does not take the picture')), (error) => over(reject, error));
    });
}

/**
 * The name of the batch the app now holds, for one `share`, `save` or `story` - null when `wanted` said no meanwhile (the page
 * was left). Throws when the app refuses them or stays silent.
 */
export async function handPictures(files, wanted = () => true) {
    const batch = `${Date.now()}-${batches += 1}`;

    for (const [index, file] of files.entries()) {
        const parts = Math.ceil(file.size / PART);

        for (let part = 0; part < parts; part += 1) {
            const data = await base64Of(file.slice(part * PART, (part + 1) * PART));

            if (!wanted()) {
                return null;
            }

            const { result } = await askNative('picture-share', 'picture', { batch, index, count: files.length, type: file.type, part, parts, data });

            if (result !== 'received') {
                throw new Error(`The app does not take the picture (${result})`);
            }
        }
    }

    return wanted() ? batch : null;
}
