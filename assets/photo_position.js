/*
 * Where a photo stands behind a square frame (profile_photo_controller.js, docs/features/settings.md "The photo").
 *
 * A position is {x, y, zoom, turn}: x and y move the photo's middle away from the frame's, in sizes of the frame; zoom 1 =
 * the photo's shorter side fills the frame; turn = quarters clockwise. The photo always covers the whole frame.
 */
export const MAX_ZOOM = 4;
export const START = { x: 0, y: 0, zoom: 1, turn: 0 };

/** The photo's two sides as they are seen (turned), in sizes of the frame */
export function sides(photo, position) {
    const shorter = Math.min(photo.width, photo.height);
    const width = (photo.width / shorter) * position.zoom;
    const height = (photo.height / shorter) * position.zoom;

    return position.turn % 2 === 0 ? { width, height } : { width: height, height: width };
}

/** The nearest position that leaves no empty place in the frame */
export function kept(photo, position) {
    const zoom = Math.min(MAX_ZOOM, Math.max(1, position.zoom));
    const turn = ((position.turn % 4) + 4) % 4;
    const { width, height } = sides(photo, { zoom, turn });
    const within = (value, side) => {
        const most = Math.max(0, (side - 1) / 2);

        return Math.min(most, Math.max(-most, value));
    };

    return { x: within(position.x, width), y: within(position.y, height), zoom, turn };
}

export function moved(photo, position, dx, dy) {
    return kept(photo, { ...position, x: position.x + dx, y: position.y + dy });
}

/** Zoomed around a point of the frame (its middle = 0, 0): what is under the fingers stays there */
export function zoomed(photo, position, zoom, at = { x: 0, y: 0 }) {
    const next = Math.min(MAX_ZOOM, Math.max(1, zoom));
    const ratio = next / position.zoom;

    return kept(photo, { ...position, zoom: next, x: at.x - (at.x - position.x) * ratio, y: at.y - (at.y - position.y) * ratio });
}

/** A quarter clockwise; what was in the middle stays there */
export function turned(photo, position) {
    return kept(photo, { ...position, turn: position.turn + 1, x: -position.y, y: position.x });
}

/** The side of the picture to save: what the frame shows of the photo's own pixels, never enlarged past them for nothing */
export function outputSize(photo, position, most) {
    return Math.max(1, Math.min(most, Math.round(Math.min(photo.width, photo.height) / position.zoom)));
}

/** Draws what the frame shows onto a square canvas of `size` px */
export function draw(context, image, photo, position, size) {
    const scale = (position.zoom * size) / Math.min(photo.width, photo.height);

    // A transparent picture saved as a JPEG would turn black
    context.fillStyle = '#fff';
    context.fillRect(0, 0, size, size);
    context.imageSmoothingEnabled = true;
    context.imageSmoothingQuality = 'high';
    context.translate(size / 2 + position.x * size, size / 2 + position.y * size);
    context.rotate((position.turn * Math.PI) / 2);
    context.drawImage(image, (-photo.width * scale) / 2, (-photo.height * scale) / 2, photo.width * scale, photo.height * scale);
}
