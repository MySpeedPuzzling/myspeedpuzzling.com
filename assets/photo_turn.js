import { calculateDimensions } from './image_compression.js';
import { photoMetadataFor, rememberPhotoMetadata } from './photo_metadata.js';
import { rememberInMemory } from './photo_readability.js';

// As the image editor writes its result (image_editor_controller.js)
const QUALITY = 0.92;

/**
 * The photo turned by a quarter clockwise, as a new file: a PNG or WebP keeps its format (a logo its transparency),
 * anything else becomes a JPEG. What the photo's EXIF said goes with it - the canvas drops it
 * (docs/features/upload-image-metadata.md).
 *
 * @param {File} file
 * @returns {Promise<File>} rejects when the browser cannot read or draw the photo - the caller keeps the one it has
 */
export async function turnedPhoto(file) {
    const image = await loadedImage(file);
    const { width, height } = calculateDimensions(image.naturalWidth, image.naturalHeight);

    const canvas = document.createElement('canvas');
    canvas.width = height;
    canvas.height = width;

    const context = canvas.getContext('2d');
    context.translate(height, 0);
    context.rotate(Math.PI / 2);
    context.drawImage(image, 0, 0, width, height);

    const wanted = ['image/png', 'image/webp'].includes(file.type) ? file.type : 'image/jpeg';
    const blob = await new Promise((resolve) => canvas.toBlob(resolve, wanted, QUALITY));

    if (!blob || blob.size === 0) {
        throw new Error('The turned photo is empty');
    }

    // The browser decides in the end: Safari writes no WebP and answers a PNG
    const extension = blob.type === 'image/png' ? '.png' : (blob.type === 'image/webp' ? '.webp' : '.jpg');
    const turned = rememberInMemory(new File([blob], `${(file.name || 'photo').replace(/\.[^.]+$/, '')}${extension}`, {
        type: blob.type,
        lastModified: Date.now(),
    }));

    rememberPhotoMetadata(turned, await photoMetadataFor(file));

    return turned;
}

function loadedImage(file) {
    return new Promise((resolve, reject) => {
        const url = URL.createObjectURL(file);
        const image = new Image();

        image.onload = () => {
            URL.revokeObjectURL(url);
            resolve(image);
        };
        image.onerror = () => {
            URL.revokeObjectURL(url);
            reject(new Error('The photo could not be loaded'));
        };
        image.src = url;
    });
}
