/**
 * The pictures of a solve recorded in advance as the host goes through them (docs/features/online-competitions/
 * venue-parts.md §7, advance_check_controller.js): one list over all its chunks, by the moment each was taken. A chunk is
 * concatenated JPEGs; a frame = its offset and length in it. Pure - tests/online-advance-harness.mjs.
 */

/**
 * @param {{startedAtMs: number, chunks: {url: string, frames: [number, number, number][]}[]}} data
 * @return {{chunk: number, offset: number, length: number, atMs: number}[]} from the start on, in time order
 */
export function framesOf(data) {
    const frames = [];

    (data?.chunks ?? []).forEach((chunk, index) => {
        for (const [offset, length, captureMs] of chunk?.frames ?? []) {
            if ([offset, length, captureMs].every(Number.isFinite) && length > 0 && captureMs >= data.startedAtMs) {
                frames.push({ chunk: index, offset, length, atMs: captureMs });
            }
        }
    });

    return frames.sort((a, b) => a.atMs - b.atMs);
}

/**
 * The last picture at or before a moment - the first one when there is none before it
 */
export function frameAt(frames, atMs) {
    let found = 0;

    frames.forEach((frame, index) => {
        if (frame.atMs <= atMs) {
            found = index;
        }
    });

    return found;
}
