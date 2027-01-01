/**
 * A photo the phone cannot read (docs/features/photo-uploads/README.md "A photo the phone cannot read").
 *
 * 2026-11-14: a phone handed the add-result form a photo of 0 bytes. The background upload was refused (`empty`), the
 * photo was to go with the form instead, and every Save then died in the browser within 30-80 ms - the page blamed the
 * connection. Such a photo must never block a save: it is taken out of the form and the player is told.
 *
 * The decisions live here, without the DOM, so they run under node (tests/PhotoReadabilityScriptTest.php). Nothing in
 * this file throws: whenever a check cannot tell, the answer is "readable" / "the network" - what the form did before.
 */

// Reading one byte takes no time; a device that needs longer (a photo still coming from the cloud) is not judged
export const PROBE_TIMEOUT_MS = 1500;
// The whole photo (photoInMemory): time enough for one that still comes from the cloud, after it the photo goes as picked
export const READ_TIMEOUT_MS = 15000;
// What the page holds in memory at once - a few photos the browser could not shrink, not a phone's whole memory
export const MEMORY_BUDGET_BYTES = 120_000_000;
const CHECK_PART_BYTES = 1024 * 1024;
// A save that dies this fast, online, never left the browser - the connection had no time to be slow
export const FAST_FAILURE_MS = 1000;
// ...and one that took this long was the connection
export const SLOW_FAILURE_MS = 10000;
export const ERROR_TEXT_MAX = 200;
// The new puzzle's box photo on the add form (PuzzleAddFormType) - required, unlike a result's finished photo
export const BOX_PHOTO_FIELD = 'puzzlePhoto';

const TIMED_OUT = Symbol('timed out');

export function isEmptyPhoto(file) {
    try {
        return Boolean(file) && typeof file.size === 'number' && file.size === 0;
    } catch (error) {
        return false;
    }
}

/**
 * Can the browser read this photo at all? One byte is asked for.
 *
 * - 0 bytes → `empty`
 * - the read is refused (NotReadableError, NotFoundError...) or comes back without the byte → `unreadable`
 * - the read does not finish in time, or the check itself misbehaves → readable: the photo goes on as it always did
 *
 * @param {Blob|File|null} file
 * @param {number} timeoutMs
 * @returns {Promise<{unreadable: null|'empty'|'unreadable', error: null|string}>} never rejects
 */
export async function probePhoto(file, timeoutMs = PROBE_TIMEOUT_MS) {
    const readable = { unreadable: null, error: null };
    let timer = null;

    try {
        if (!file) {
            return readable;
        }

        if (isEmptyPhoto(file)) {
            return { unreadable: 'empty', error: null };
        }

        if (typeof file.slice !== 'function') {
            return readable;
        }

        const firstByte = file.slice(0, 1);

        if (!firstByte || typeof firstByte.arrayBuffer !== 'function') {
            return readable;
        }

        const reading = firstByte.arrayBuffer().then(
            (buffer) => ({ buffer }),
            (error) => ({ error }),
        );
        const timeout = new Promise((resolve) => {
            timer = setTimeout(() => resolve(TIMED_OUT), timeoutMs);
        });

        const outcome = await Promise.race([reading, timeout]);

        if (outcome === TIMED_OUT) {
            return readable;
        }

        if ('error' in outcome) {
            return { unreadable: 'unreadable', error: describeError(outcome.error, [file.name]) };
        }

        // The file says it has bytes and gives none
        if (outcome.buffer && typeof outcome.buffer.byteLength === 'number' && outcome.buffer.byteLength === 0) {
            return { unreadable: 'unreadable', error: 'EmptyRead' };
        }

        return readable;
    } catch (error) {
        return readable;
    } finally {
        if (timer !== null) {
            clearTimeout(timer);
        }
    }
}

// The picked file → its one read: the pick and a Save right after it get the same copy
const reads = new WeakMap();
// Copies, and photos the browser drew itself (shrunk, cropped, turned): no file of the device behind them
const inMemory = new WeakSet();
let queue = Promise.resolve();
let bytesHeld = 0;
const released = typeof FinalizationRegistry === 'function' ? new FinalizationRegistry((bytes) => { bytesHeld -= bytes; }) : null;

/** A photo the browser made itself: it needs no read, and keeps what photo_metadata.js remembers about it */
export function rememberInMemory(file) {
    try {
        inMemory.add(file);
    } catch (error) {
        // It is read once more then
    }

    return file;
}

export function isInMemory(file) {
    return inMemory.has(file);
}

/**
 * A photo that is sent as it was picked is only a reference to a file of the phone: the browser reads it while it sends
 * it, minutes later, and when the file changed meanwhile or cannot be read to its end, the request dies with "Failed to
 * fetch" - again at every try. So the whole photo is read once, when it is picked, and the copy is sent
 * (docs/features/photo-uploads/README.md "A photo the phone cannot read").
 *
 * - read → `file` is the copy: the same name, type and date
 * - 0 bytes, or the read fails → `unreadable`, the player is told at once
 * - no answer in time, not enough memory, an old browser, the check itself misbehaves → `file` is the picked one: it
 *   goes as it always did
 *
 * One photo after another over the whole page, and a file is read once however often it is asked for.
 *
 * @param {File} file
 * @returns {Promise<{file: File, unreadable: null|'empty'|'unreadable', error: null|string}>} never rejects
 */
export function photoInMemory(file, timeoutMs = READ_TIMEOUT_MS) {
    const asPicked = { file, unreadable: null, error: null };

    try {
        if (!file || inMemory.has(file)) {
            return Promise.resolve(asPicked);
        }

        let reading = reads.get(file);

        if (reading === undefined) {
            reading = queue.then(() => readWhole(file, timeoutMs)).catch(() => asPicked);
            reads.set(file, reading);
            // Without the answer: the queue must not hold the last photo
            queue = reading.then(() => {});
        }

        return reading;
    } catch (error) {
        return Promise.resolve(asPicked);
    }
}

async function readWhole(file, timeoutMs) {
    const asPicked = { file, unreadable: null, error: null };
    const probe = await probePhoto(file);

    if (probe.unreadable !== null) {
        return { file, ...probe };
    }

    if (typeof file.arrayBuffer !== 'function' || !(bytesHeld + file.size <= MEMORY_BUDGET_BYTES)) {
        return asPicked;
    }

    const outcome = await settledWithin(file.arrayBuffer(), timeoutMs);

    if (outcome === TIMED_OUT) {
        return asPicked;
    }

    if ('error' in outcome) {
        // Too little memory for the whole photo fails the same way: read in parts that are not kept, it can still be sent
        return await readsInParts(file, timeoutMs)
            ? asPicked
            : { file, unreadable: 'unreadable', error: describeError(outcome.error, [file.name]) };
    }

    if (outcome.value.byteLength === 0) {
        return { file, unreadable: 'unreadable', error: 'EmptyRead' };
    }

    // Never another photo than the picked one
    if (outcome.value.byteLength !== file.size) {
        return asPicked;
    }

    const copy = rememberInMemory(new File([outcome.value], file.name, { type: file.type, lastModified: file.lastModified }));

    if (released !== null) {
        bytesHeld += copy.size;
        released.register(copy, copy.size);
    }

    return { file: copy, unreadable: null, error: null };
}

/** false only when a part cannot be read - out of time counts as readable */
async function readsInParts(file, timeoutMs) {
    const until = Date.now() + timeoutMs;

    for (let start = 0; start < file.size; start += CHECK_PART_BYTES) {
        const left = until - Date.now();
        const outcome = left > 0 ? await settledWithin(file.slice(start, start + CHECK_PART_BYTES).arrayBuffer(), left) : TIMED_OUT;

        if (outcome === TIMED_OUT) {
            return true;
        }

        if ('error' in outcome) {
            return false;
        }
    }

    return true;
}

/** {value} or {error} of the promise, TIMED_OUT when it takes longer - never rejects */
function settledWithin(promise, timeoutMs) {
    return new Promise((resolve) => {
        const timer = setTimeout(() => resolve(TIMED_OUT), timeoutMs);

        promise.then((value) => resolve({ value }), (error) => resolve({ error })).finally(() => clearTimeout(timer));
    });
}

/**
 * "TypeError: Failed to fetch", "NotReadableError: The requested file could not be read…" - for the telemetry, so the
 * next case explains itself. No file name, no path, no address ever leaves the browser in it.
 *
 * @param {*} error
 * @param {Array<string|undefined|null>} hide texts to leave out (the photo's file name)
 * @returns {null|string}
 */
export function describeError(error, hide = []) {
    try {
        if (error === null || error === undefined) {
            return null;
        }

        const name = typeof error.name === 'string' ? error.name : '';
        const message = typeof error.message === 'string' ? error.message : (typeof error === 'string' ? error : '');
        let text = [name, message].filter((part) => part !== '').join(': ');

        if (text === '') {
            return null;
        }

        for (const secret of hide) {
            if (typeof secret === 'string' && secret.length > 2) {
                text = text.split(secret).join('[file]');
            }
        }

        text = text
            .replace(/\b(?:blob|file|content|https?):[^\s'"<>)]+/gi, '[url]')
            .replace(/(?:[A-Za-z]:)?[\\/](?:[^\s\\/'"<>:]+[\\/])+[^\s\\/'"<>:]*/g, '[path]')
            .replace(/\s+/g, ' ')
            .trim();

        return text === '' ? null : text.slice(0, ERROR_TEXT_MAX);
    } catch (failure) {
        return null;
    }
}

/**
 * A lost save that died at once, online, with a photo inside the request. It is what a photo the browser cannot send
 * looks like - and also a connection that broke without saying so (the first request after the camera, a network
 * change, DNS on dead Wi-Fi), and photos travel in the form exactly when the connection is bad.
 *
 * @param {{status?: number, durationMs?: number|null, online?: boolean, photosInForm?: number, discarded?: boolean}} save
 * @returns {boolean}
 */
export function isInstantPhotoFailure(save) {
    try {
        const { status = 0, durationMs = null, online = true, photosInForm = 0, discarded = false } = save || {};

        return photosInForm > 0
            && !discarded
            && online !== false
            && status === 0
            && typeof durationMs === 'number'
            && Number.isFinite(durationMs)
            && durationMs >= 0
            && durationMs < FAST_FAILURE_MS;
    } catch (error) {
        return false;
    }
}

/**
 * A save never got its answer. Which message does the player get?
 *
 * - `either`: it died at once with a photo in the request (the first time), or after a few seconds - it may be the
 *   connection, or the photo. Both are named; the page offers "Try again" and "Save without the photo".
 * - `photo`: it died at once again, right after another such failure (`earlierInstantFailures`) - now the photo is
 *   named. "Save without the photo".
 * - `network`: everything the old message was written for - no photo in the request, offline, the edge's 502/504 after
 *   a slow upload, a long wait, an answer Turbo dropped. No photo button.
 *
 * @param {{status?: number, durationMs?: number|null, online?: boolean, photosInForm?: number, discarded?: boolean,
 *          earlierInstantFailures?: number}} save
 * @returns {'photo'|'either'|'network'}
 */
export function saveFailureKind(save) {
    try {
        const { status = 0, durationMs = null, online = true, photosInForm = 0, discarded = false, earlierInstantFailures = 0 } = save || {};

        if (!(photosInForm > 0) || discarded || online === false || status !== 0) {
            return 'network';
        }

        if (typeof durationMs !== 'number' || !Number.isFinite(durationMs) || durationMs < 0) {
            return 'either';
        }

        if (durationMs < FAST_FAILURE_MS) {
            return earlierInstantFailures > 0 ? 'photo' : 'either';
        }

        return durationMs < SLOW_FAILURE_MS ? 'either' : 'network';
    } catch (error) {
        return 'network';
    }
}

/**
 * "Save without the photo": which of the photos travelling inside the request may be taken out?
 *
 * A result needs no photo - every one of them. A NEW puzzle needs one: its box photo, or in Speed and Relax the finished
 * photo in its place (PuzzleAddFormType). So one of the two goes and the other stays:
 *
 * - the box photo, when the finished one is uploaded already - or when only the box photo is still a file of the phone
 *   (`suspects`), the likelier one to be stuck
 * - else the finished photo, while there is a box photo
 *
 * Nothing to take out = `required`: the button is not offered, the message asks for the photo again. `box`: it is the
 * photo of the box the message speaks of.
 *
 * @param {{inForm?: string[], newPuzzle?: boolean, boxPhotoAvailable?: boolean, finishedPhotoUploaded?: boolean,
 *        finishedPhotoEnough?: boolean, suspects?: string[]}} form `inForm`: the fields whose photo would travel as a
 *        file; `boxPhotoAvailable`: the box photo field holds a photo (as a file or uploaded); `finishedPhotoUploaded`:
 *        its token goes with the form; `finishedPhotoEnough`: the chosen mode takes it instead of the box photo
 * @returns {{drop: string[], required: boolean, box: boolean}}
 */
export function photosToSaveWithout(form) {
    try {
        const { inForm = [], newPuzzle = false, boxPhotoAvailable = false, finishedPhotoUploaded = false, finishedPhotoEnough = false, suspects = [] } = form || {};
        const fields = Array.isArray(inForm) ? inForm.filter((field) => typeof field === 'string') : [];

        if (!newPuzzle) {
            return { drop: fields, required: false, box: false };
        }

        const others = fields.filter((field) => field !== BOX_PHOTO_FIELD);

        if (others.length < fields.length && finishedPhotoEnough) {
            const boxIsStuck = suspects.includes(BOX_PHOTO_FIELD) && !others.some((field) => suspects.includes(field));

            if (others.length === 0 ? finishedPhotoUploaded : boxIsStuck) {
                return { drop: [BOX_PHOTO_FIELD], required: false, box: true };
            }
        }

        const drop = boxPhotoAvailable ? others : [];

        return { drop, required: drop.length === 0, box: drop.length === 0 && fields.includes(BOX_PHOTO_FIELD) };
    } catch (error) {
        return { drop: [], required: false, box: false };
    }
}

/**
 * The upload start's refusal (PhotoUploadStartController: `{"error": "empty"}`) - read without ever holding the upload
 * up: null when the answer cannot be read in time.
 *
 * @param {Response} response
 * @param {number} timeoutMs
 * @returns {Promise<null|string>} never rejects
 */
export async function refusalOf(response, timeoutMs = PROBE_TIMEOUT_MS) {
    let timer = null;

    try {
        const timeout = new Promise((resolve) => {
            timer = setTimeout(() => resolve(null), timeoutMs);
        });
        const data = await Promise.race([response.json().catch(() => null), timeout]);

        return data && typeof data.error === 'string' ? data.error.slice(0, 30) : null;
    } catch (error) {
        return null;
    } finally {
        if (timer !== null) {
            clearTimeout(timer);
        }
    }
}
