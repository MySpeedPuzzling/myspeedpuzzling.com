/**
 * Copies of the page's own camera track that must be let go before the camera is opened again
 * (docs/features/online-competitions/venue.md §2.6). A clone of a track keeps the device busy after the original was
 * stopped - `stop()` fires no `ended`, so nobody is told - and many Android phones then refuse the other lens with
 * NotReadableError. Whoever clones a track (realtimekit_session.js) registers how to let the clone go; camera.js lets
 * every copy go before it opens a camera. Nobody registered (no live video, LiveKit - it gets the track itself) =
 * nothing happens and nothing is waited for.
 *
 * No DOM, no state but the registry (a WeakMap: gone with the track).
 */

// The copies are stopped at once; what is waited for is the SDK taking note - never longer than this
export const RELEASE_WAIT_MS = 1000;

const releases = new WeakMap();

/**
 * @param {MediaStreamTrack} track            the page's own track
 * @param {function(): (Promise|void)} release  stops the copy before it returns; may resolve later
 * @returns {function(): void} takes the registration back
 */
export function onTrackRelease(track, release) {
    if (!releases.has(track)) {
        releases.set(track, new Set());
    }

    releases.get(track).add(release);

    return () => {
        releases.get(track)?.delete(release);
    };
}

/**
 * Lets every copy of the track go. Null when there is none - the caller goes on at once, as without live video -,
 * else a promise that never rejects and resolves within `waitMs`.
 *
 * @returns {Promise<void>|null}
 */
export function releaseTrackCopies(track, { waitMs = RELEASE_WAIT_MS, setTimer = (task, ms) => setTimeout(task, ms), clearTimer = (id) => clearTimeout(id) } = {}) {
    const registered = track ? [...(releases.get(track) ?? [])] : [];

    if (registered.length === 0) {
        return null;
    }

    releases.delete(track);
    const pending = registered.map((release) => {
        try {
            return Promise.resolve(release()).catch(() => {});
        } catch (e) {
            return Promise.resolve();
        }
    });

    return new Promise((resolve) => {
        const timer = setTimer(resolve, waitMs);
        Promise.all(pending).then(() => {
            clearTimer(timer);
            resolve();
        });
    });
}
