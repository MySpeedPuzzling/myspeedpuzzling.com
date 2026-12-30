// Turbo throws a page away and loads it once more when its sheets or scripts (data-turbo-track="reload") are not those of the
// page on the screen. The server cannot know that, and the page it throws away had already used up a one-time message. So
// every request for a whole page says in eight digits what the page on the screen has, and the server keeps the message for
// the second load (src/EventSubscriber/PageLoadedAgainSubscriber.php). Turbo's own signature is asked, never a copy of its
// rule; when it has none, nothing is said and all is as before.

const HEADER = 'X-Tracked-Parts';

/** CRC-32 of the text in UTF-8, as PHP's hash('crc32b') writes it */
export function crc32(text) {
    let crc = 0xffffffff;

    for (const byte of new TextEncoder().encode(text)) {
        crc ^= byte;

        for (let bit = 0; bit < 8; bit++) {
            crc = (crc >>> 1) ^ (crc & 1 ? 0xedb88320 : 0);
        }
    }

    return ((crc ^ 0xffffffff) >>> 0).toString(16).padStart(8, '0');
}

export function installTrackedParts(session, doc = document) {
    // A form too: the page its redirect ends at is the one with the message, and fetch() takes the header along
    doc.addEventListener('turbo:before-fetch-request', ({ detail: { fetchOptions } }) => {
        if ('Turbo-Frame' in fetchOptions.headers) return;

        const signature = session.view?.snapshot?.headSnapshot?.trackedElementSignature;

        if (typeof signature === 'string') fetchOptions.headers[HEADER] = crc32(signature);
    });
}
