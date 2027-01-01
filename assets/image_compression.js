import { photoInMemory, rememberInMemory } from './photo_readability.js';

/**
 * Shrinks a photo in the browser before upload: at most 2000 px on the longer side, JPEG.
 * A 5-12 MB phone photo becomes ~0.5 MB - fast on mobile data and far below the server's
 * 10 MB limit. Shared by the add form (submit_prevention_controller) and multiscan quick-add.
 */
export const COMPRESS_THRESHOLD_BYTES = 500 * 1024;
export const MAX_DIMENSION = 2000;
export const JPEG_QUALITY = 0.85;

export function shouldCompress(file) {
    return Boolean(file)
        && file.size > COMPRESS_THRESHOLD_BYTES
        && file.type !== 'image/gif'
        && file.type.startsWith('image/');
}

export function calculateDimensions(originalWidth, originalHeight) {
    let width = originalWidth;
    let height = originalHeight;

    if (width <= MAX_DIMENSION && height <= MAX_DIMENSION) {
        return { width, height };
    }

    if (width > height) {
        height = Math.round(height * (MAX_DIMENSION / width));
        width = MAX_DIMENSION;
    } else {
        width = Math.round(width * (MAX_DIMENSION / height));
        height = MAX_DIMENSION;
    }

    return { width, height };
}

export function compressImage(file) {
    return new Promise((resolve, reject) => {
        const url = URL.createObjectURL(file);
        const img = new Image();

        img.onload = () => {
            URL.revokeObjectURL(url);

            try {
                const { width, height } = calculateDimensions(img.naturalWidth, img.naturalHeight);

                const canvas = document.createElement('canvas');
                canvas.width = width;
                canvas.height = height;

                const ctx = canvas.getContext('2d');
                ctx.drawImage(img, 0, 0, width, height);

                canvas.toBlob(
                    (blob) => {
                        if (!blob) {
                            reject(new Error('Canvas toBlob returned null'));
                            return;
                        }

                        const fileName = file.name.replace(/\.[^.]+$/, '.jpg');
                        resolve(rememberInMemory(new File([blob], fileName, {
                            type: 'image/jpeg',
                            lastModified: Date.now(),
                        })));
                    },
                    'image/jpeg',
                    JPEG_QUALITY,
                );
            } catch (error) {
                reject(error);
            }
        };

        img.onerror = () => {
            URL.revokeObjectURL(url);
            reject(new Error('Failed to load image'));
        };

        img.src = url;
    });
}

/**
 * The compressed copy when it is worth using: smaller than the original - and not empty (a canvas that gave back a
 * blob of 0 bytes would replace a good photo with nothing). Else the original.
 */
export function smallerOrOriginal(compressed, original) {
    return compressed && compressed.size > 0 && compressed.size < original.size ? compressed : original;
}

/**
 * The smaller of the original and its compressed copy - never fails: a browser that cannot
 * decode the photo (some HEIC outside Safari) just sends the original.
 */
export async function compressedOrOriginal(file) {
    if (!shouldCompress(file)) {
        return file;
    }

    try {
        return smallerOrOriginal(await compressImage(file), file);
    } catch (error) {
        return file;
    }
}

/**
 * The photo as it is sent: the shrunk copy, or - kept as picked - the original read into memory (photoInMemory), so the
 * phone's file is not needed any more. `shrunk` = its EXIF is gone, what was read before goes with it.
 *
 * @param {File} file
 * @returns {Promise<{file: File, shrunk: boolean, unreadable: null|'empty'|'unreadable', error: null|string}>} never rejects
 */
export async function photoToSend(file) {
    const prepared = await compressedOrOriginal(file);

    return prepared !== file
        ? { file: prepared, shrunk: true, unreadable: null, error: null }
        : { ...await photoInMemory(file), shrunk: false };
}
