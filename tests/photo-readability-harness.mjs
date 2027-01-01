// Runs assets/photo_readability.js (is a picked photo empty or unreadable, which message a lost save gets, which photos
// "Save without the photo" may take out, what the telemetry may say about an error - and image_compression.js's choice
// between a photo and its shrunk copy) for the cases tests/PhotoReadabilityScriptTest.php hands over on stdin, and prints
// each answer as JSON. A rejection of any function is itself an answer ({rejected: …}) - none of them may reject.

import { readFileSync } from 'node:fs';
import { describeError, isEmptyPhoto, isInMemory, isInstantPhotoFailure, photoInMemory, photosToSaveWithout, probePhoto, refusalOf, saveFailureKind } from '../assets/photo_readability.js';
import { photoToSend, smallerOrOriginal } from '../assets/image_compression.js';

const cases = JSON.parse(readFileSync(0, 'utf8'));

function errorOf(description) {
    const error = new Error(description.message ?? '');
    error.name = description.name ?? 'Error';

    return error;
}

// A picked file as the browser hands it over: `read` says what asking for its first byte does
function fakeFile(description) {
    if (description === null) {
        return null;
    }

    if ('blob' in description) {
        return new Blob([Buffer.from(description.blob, 'base64')]);
    }

    const file = { size: description.size, name: description.name ?? 'IMG_0001.jpg' };

    if (description.read === 'no-slice') {
        return file;
    }

    file.slice = () => {
        switch (description.read) {
            case 'slice-throws':
                throw errorOf({ name: 'TypeError', message: 'slice is broken' });
            case 'no-array-buffer':
                return {};
            case 'throws':
                return { arrayBuffer: () => { throw errorOf({ name: 'TypeError', message: 'arrayBuffer is broken' }); } };
            case 'not-a-promise':
                return { arrayBuffer: () => new ArrayBuffer(1) };
            case 'rejects':
                return { arrayBuffer: () => Promise.reject(errorOf(description.error ?? { name: 'NotReadableError', message: 'The requested file could not be read' })) };
            case 'hangs':
                return { arrayBuffer: () => new Promise(() => {}) };
            case 'slow':
                return { arrayBuffer: () => new Promise((resolve) => setTimeout(() => resolve(new ArrayBuffer(1)), description.afterMs)) };
            case 'no-bytes':
                return { arrayBuffer: () => Promise.resolve(new ArrayBuffer(0)) };
            case 'garbage':
                return { arrayBuffer: () => Promise.resolve(undefined) };
            default:
                return { arrayBuffer: () => Promise.resolve(new ArrayBuffer(1)) };
        }
    };

    return file;
}

function fakeResponse(description) {
    return {
        json: () => {
            switch (description.body) {
                case 'hangs':
                    return new Promise(() => {});
                case 'rejects':
                    return Promise.reject(new SyntaxError('Unexpected token'));
                case 'throws':
                    throw new TypeError('body used already');
                default:
                    return Promise.resolve(description.body);
            }
        },
    };
}

// A real file whose reading is ours: `whole` / `parts` say what happens, `log` when each whole read begins and ends
function picked(description, log = []) {
    const bytes = description.bytes ?? 1000;
    const file = new File([new Uint8Array(bytes).fill(7)], description.name ?? 'IMG_0001.heic', { type: description.type ?? 'image/heic', lastModified: 1_700_000_000_000 });
    const act = (how, real) => {
        switch (how) {
            case 'refused':
                return Promise.reject(errorOf({ name: 'NotReadableError', message: 'The requested file could not be read' }));
            case 'hangs':
                return new Promise(() => {});
            case 'throws':
                throw new TypeError('arrayBuffer is broken');
            case 'nothing':
                return Promise.resolve(new ArrayBuffer(0));
            case 'less':
                return Promise.resolve(new ArrayBuffer(bytes - 1));
            default:
                return real();
        }
    };
    const whole = file.arrayBuffer.bind(file);
    const slice = file.slice.bind(file);
    file.arrayBuffer = async () => {
        log.push('begins ' + file.name);
        await new Promise((resolve) => setTimeout(resolve, 5));
        log.push('ends ' + file.name);

        return act(description.whole, whole);
    };
    file.slice = (start, end) => ({ arrayBuffer: () => act(end - start > 1 ? description.parts : 'ok', () => slice(start, end).arrayBuffer()) });

    if (description.whole === 'not-there') {
        file.arrayBuffer = undefined;
    }

    if (description.size !== undefined) {
        Object.defineProperty(file, 'size', { value: description.size });
    }

    return file;
}

async function answer(testCase) {
    switch (testCase.fn) {
        case 'empty':
            return isEmptyPhoto(fakeFile(testCase.file));
        case 'probe': {
            const startedAt = Date.now();
            const result = await probePhoto(fakeFile(testCase.file), testCase.timeoutMs ?? 50);

            return { ...result, tookMs: Date.now() - startedAt };
        }
        case 'memory': {
            const file = picked(testCase.file);
            const read = await photoInMemory(file, testCase.timeoutMs ?? 50);
            const copy = read.file !== file;

            return {
                sent: copy ? 'copy' : 'picked',
                unreadable: read.unreadable,
                error: read.error,
                same: !copy || (read.file.name === file.name && read.file.type === file.type && read.file.lastModified === file.lastModified
                    && Buffer.from(await read.file.arrayBuffer()).equals(Buffer.from(new Uint8Array(file.size).fill(7)))),
                // Asked again, for the picked file and for the copy: no second read, no second copy
                again: (await photoInMemory(file)).file === read.file && (await photoInMemory(read.file)).file === read.file,
                inMemory: isInMemory(read.file),
            };
        }
        case 'memory-in-a-row': {
            const log = [];
            const files = testCase.files.map((description) => picked(description, log));
            const reads = await Promise.all([...files, files[0]].map((file) => photoInMemory(file, 50)));

            return { log, copies: reads.map((read, index) => read.file !== (files[index] ?? files[0])), oneCopy: reads[0].file === reads.at(-1).file };
        }
        case 'to-send': {
            const file = picked(testCase.file);
            const { file: sent, ...rest } = await photoToSend(file);

            return { sent: sent === file ? 'picked' : 'copy', ...rest };
        }
        case 'describe':
            return describeError(testCase.raw !== undefined ? testCase.raw : errorOf(testCase.error), testCase.hide ?? []);
        case 'failure':
            return saveFailureKind(testCase.save);
        case 'instant':
            return isInstantPhotoFailure(testCase.save);
        case 'without':
            return photosToSaveWithout(testCase.form);
        case 'smaller': {
            // Which of the two the form goes on with: the shrunk copy, or the photo as picked
            const original = { size: testCase.original };
            const compressed = testCase.compressed === null ? null : { size: testCase.compressed };

            return smallerOrOriginal(compressed, original) === original ? 'original' : 'compressed';
        }
        case 'refusal':
            return refusalOf(fakeResponse(testCase.response), testCase.timeoutMs ?? 50);
        default:
            throw new Error('Unknown case ' + testCase.fn);
    }
}

const answers = [];

for (const testCase of cases) {
    try {
        answers.push(await answer(testCase));
    } catch (error) {
        answers.push({ rejected: String(error) });
    }
}

process.stdout.write(JSON.stringify(answers));
// Promises that never settle (a read that hangs) must not keep the run alive
process.exit(0);
