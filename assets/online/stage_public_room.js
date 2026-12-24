/**
 * The public stage meeting `stage:{event}:{day}` beside the hall (venue-parts.md §3 "As built: A0" + "As built: S", the
 * spike "two RealtimeKit meetings on one page"): who is on the Stage publishes into it too, so spectators ("Watch the
 * stage", online_stage_watch) watch without ever being in the hall - no puzzle camera, no Lounge microphone ever reaches
 * them, because only the Stage's own people publish there.
 *
 * The two call sites, made once a page is in the hall:
 * - the hosts' stage page (online_stage_controller.js `joined()`): `role: 'host'` - joining the Stage is going live, so
 *   the host is in the public meeting while the event allows spectators (`online_stage_public_key`: 409
 *   `spectators_off` = not now, asked again every RECHECK_MS);
 * - a compete page (compete_video_runtime.js `hallJoined()`): `role: 'guest'` - only while the stage answer lists this
 *   person as standing (standingOnStage(), told by stage_panel.js on every draw and `false` when the panel goes - their
 *   round's countdown and start are no screens of it); everybody else never joins it. A hidden page (`pagehide`) leaves
 *   at once, on both roles. The server does not rely on any of this: StageMeetingRemoval takes a guest out of the
 *   meeting wherever standing ends, and the key is refused to anybody not standing at that moment.
 *
 * **Mirroring, not a second publisher.** The hall session is the page's one publisher: what the page publishes there
 * (camera, microphone, a host's shared screen), replaces or unpublishes, and every mute or unmute of those publications,
 * is done to the public session too - each session sends its own clone of the page's track (track_copies.js), so
 * neither stops the other's. The camera goes to the public meeting smaller: hosts at HOST_CAMERA (the spike: the
 * host's CPU doubled at 1080p, 720p kept it at 45-65 %), guests at GUEST_CAMERA (the Lounge camera's size).
 *
 * The public session subscribes to nobody (a people directory that knows nobody - live_session.js fails closed), so a
 * publisher downloads nothing from it. Removed there (spectators turned off: SpectatorsSwitched empties the meeting, a
 * Thank you) or disconnected: left, and asked again after RECHECK_MS. Nothing here ever throws into the hall: a public
 * room that cannot be reached never touches the hall.
 *
 * joinPublicRoom({role, hall}) → null (nothing to do: no hall, or no address to ask) | {leave(): void}
 *
 * Test seams (tests/online-stage-watch-harness.mjs): `doc`, `request` (fetch), `join` (live_session.js joinRoom),
 * `timers`.
 */

import { joinRoom, keyOptions } from './live_session.js';
import { PeopleDirectory } from './people.js';

export const HOST_CAMERA = Object.freeze({ width: 1280, height: 720 });
export const GUEST_CAMERA = Object.freeze({ width: 640, height: 360 });
// Spectators off, a refused or failed key, a removal: asked again this long after
export const RECHECK_MS = 30000;

// The hosts' stage page: its state address carries the event, its CSRF token the hosts' API (StageHostApi)
const HOST_URLS_ATTRIBUTE = 'data-online-stage-urls-value';
const HOST_CSRF_ATTRIBUTE = 'data-online-stage-csrf-token-value';
const HOST_DAY_ATTRIBUTE = 'data-online-stage-day-value';
// The compete page's stage panel mount: `/api/compete/{token}/stage` (stage_panel.js URL_ATTRIBUTE)
const GUEST_STAGE_ATTRIBUTE = 'data-compete-stage-url';

const UUID = /[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i;

// The guest rooms that wait to be told whether their person stands on the stage (one per page in practice)
const guestRooms = new Set();
let standingNow = false;

/**
 * stage_panel.js tells, on every draw, whether this page's person stands on the stage now (guestPlace() `on`)
 */
export function standingOnStage(standing) {
    standingNow = standing === true;
    guestRooms.forEach((room) => room.standing(standingNow));
}

/**
 * Where the host's page asks for its key: `POST /online-stage/{competitionId}/public-key` with `{day}` - read off the
 * page's own state address (`/online-stage/{id}/state?day=…`) - and the CSRF token. Null on a page without them
 */
export function hostRequest(doc) {
    const element = doc?.querySelector?.(`[${HOST_URLS_ATTRIBUTE}]`) ?? null;

    if (element === null) {
        return null;
    }

    let urls;

    try {
        urls = JSON.parse(element.getAttribute(HOST_URLS_ATTRIBUTE) ?? '');
    } catch (e) {
        return null;
    }

    const stateUrl = typeof urls?.state === 'string' ? urls.state : '';
    const competitionId = stateUrl.match(UUID)?.[0] ?? null;

    if (competitionId === null) {
        return null;
    }

    // The page's own day (data-online-stage-day-value), else the one its state address asks for
    let day = element.getAttribute(HOST_DAY_ATTRIBUTE) || null;

    if (day === null) {
        try {
            day = new URL(stateUrl, 'https://x.invalid').searchParams.get('day');
        } catch (e) {
            day = null;
        }
    }

    const csrf = doc.querySelector(`[${HOST_CSRF_ATTRIBUTE}]`)?.getAttribute(HOST_CSRF_ATTRIBUTE) ?? '';

    return {
        url: `/online-stage/${competitionId.toLowerCase()}/public-key`,
        init: {
            method: 'POST',
            cache: 'no-store',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
            body: JSON.stringify({ day }),
        },
    };
}

/** The guest's: `POST /api/compete/{token}/stage/public-key` - null on a page without the stage panel */
export function guestRequest(doc) {
    const url = doc?.querySelector?.(`[${GUEST_STAGE_ATTRIBUTE}]`)?.getAttribute(GUEST_STAGE_ATTRIBUTE) ?? '';

    if (url === '') {
        return null;
    }

    return {
        url: `${url.replace(/\/+$/, '')}/public-key`,
        init: { method: 'POST', cache: 'no-store', credentials: 'same-origin', headers: { Accept: 'application/json' } },
    };
}

/**
 * The tracks the hall publishes, kept to be sent to the public session as well - and the wrapping that keeps them.
 * Returns {tracks, restore}: `tracks` = Map(track → {source, muted}), `restore()` gives the hall its own methods back.
 */
export function mirrorHall(hall, onChange) {
    const tracks = new Map();
    const own = Object.prototype.hasOwnProperty;
    const saved = {};

    const wrapPublication = (track, publication) => {
        if (publication === null || typeof publication !== 'object' || publication.__stageMirrored === true) {
            return publication;
        }

        const mute = publication.mute?.bind(publication);
        const unmute = publication.unmute?.bind(publication);

        try {
            Object.defineProperty(publication, '__stageMirrored', { value: true });

            if (mute !== undefined) {
                publication.mute = async (...args) => {
                    const result = await mute(...args);
                    const entry = tracks.get(track);

                    if (entry !== undefined) {
                        entry.muted = true;
                        onChange({ kind: 'mute', track });
                    }

                    return result;
                };
            }

            if (unmute !== undefined) {
                publication.unmute = async (...args) => {
                    const result = await unmute(...args);
                    const entry = tracks.get(track);

                    if (entry !== undefined) {
                        entry.muted = false;
                        onChange({ kind: 'unmute', track });
                    }

                    return result;
                };
            }
        } catch (e) {
            // A publication that cannot be wrapped: its mutes are not mirrored, the hall is untouched
        }

        return publication;
    };

    const wrap = (name, after) => {
        const original = hall[name];

        if (typeof original !== 'function') {
            return;
        }

        saved[name] = own.call(hall, name) ? original : undefined;
        hall[name] = function mirrored(...args) {
            const result = original.apply(this, args);

            Promise.resolve(result).then((value) => after(args, value), () => {});

            return result;
        };
    };

    wrap('publish', ([track, options], publication) => {
        if (track === null || typeof track !== 'object') {
            return;
        }

        const source = options?.source ?? null;
        tracks.set(track, { source, muted: publication?.isMuted === true || track.enabled === false });
        wrapPublication(track, publication);
        onChange({ kind: 'publish', track });
    });

    wrap('unpublish', ([track]) => {
        if (tracks.delete(track)) {
            onChange({ kind: 'unpublish', track });
        }
    });

    wrap('replaceTrack', ([oldTrack, newTrack], publication) => {
        const entry = tracks.get(oldTrack) ?? { source: null, muted: false };
        tracks.delete(oldTrack);
        tracks.set(newTrack, entry);
        wrapPublication(newTrack, publication);
        onChange({ kind: 'replace', track: newTrack, oldTrack });
    });

    const restore = () => {
        for (const [name, original] of Object.entries(saved)) {
            if (original === undefined) {
                delete hall[name];
            } else {
                hall[name] = original;
            }
        }
    };

    return { tracks, restore };
}

/**
 * @param {{role: 'host'|'guest', hall: object, doc?: Document, request?: Function, join?: Function, timers?: object}} options
 * @returns {null|{leave: function(): void}}
 */
export function joinPublicRoom({
    role,
    hall,
    doc = globalThis.document,
    request = (...args) => globalThis.fetch(...args),
    join = joinRoom,
    timers = { set: (task, ms) => globalThis.setTimeout(task, ms), clear: (timer) => globalThis.clearTimeout(timer) },
} = {}) {
    try {
        if (hall === null || typeof hall !== 'object' || typeof hall.publish !== 'function') {
            return null;
        }

        const ask = role === 'host' ? hostRequest(doc) : (role === 'guest' ? guestRequest(doc) : null);

        if (ask === null) {
            return null;
        }

        return publicRoom({ role, hall, ask, request, join, timers, view: doc?.defaultView ?? null });
    } catch (e) {
        console.warn('The public stage could not be prepared - the hall goes on without it', e);

        return null;
    }
}

function publicRoom({ role, hall, ask, request, join, timers, view }) {
    let left = false;
    let session = null;
    let joining = false;
    let retryTimer = null;
    let wanted = role === 'host';
    // The page is hidden (pagehide): out of the public meeting until it is shown again
    let hidden = false;
    const unwanted = () => left || !wanted || hidden;
    // The public session's publication of each hall track
    const sent = new Map();
    // One change at a time, in order: a publish never overtakes the unpublish before it
    let queue = Promise.resolve();
    const nobody = new PeopleDirectory({ load: async () => ({ people: [], hosts: [] }) });

    const later = (task) => {
        queue = queue.then(task).catch((e) => console.info('The public stage: a track change failed', e));

        return queue;
    };

    const publishOne = async (track) => {
        const entry = mirror.tracks.get(track);

        if (session === null || entry === undefined || sent.has(track) || track.readyState === 'ended') {
            return;
        }

        const options = entry.source === null ? undefined : { source: entry.source };
        const publication = await session.publish(track, options);
        sent.set(track, publication);

        if (entry.muted) {
            await publication?.mute?.();
        }
    };

    const mirror = mirrorHall(hall, (change) => {
        if (session === null || left) {
            return;
        }

        const current = session;

        later(async () => {
            if (session !== current) {
                return;
            }

            if (change.kind === 'publish') {
                await publishOne(change.track);
            } else if (change.kind === 'unpublish') {
                sent.delete(change.track);
                await current.unpublish(change.track);
            } else if (change.kind === 'replace') {
                if (sent.has(change.oldTrack)) {
                    const publication = await current.replaceTrack(change.oldTrack, change.track);
                    sent.delete(change.oldTrack);
                    sent.set(change.track, publication);
                } else {
                    await publishOne(change.track);
                }
            } else if (change.kind === 'mute') {
                await sent.get(change.track)?.mute?.();
            } else if (change.kind === 'unmute') {
                await sent.get(change.track)?.unmute?.();
            }
        });
    });

    const drop = () => {
        const going = session;
        session = null;
        sent.clear();
        going?.leave?.()?.catch?.(() => {});
    };

    const scheduleRetry = () => {
        timers.clear(retryTimer);
        retryTimer = null;

        if (unwanted()) {
            return;
        }

        retryTimer = timers.set(() => {
            retryTimer = null;
            enter();
        }, RECHECK_MS);
    };

    const enter = async () => {
        if (unwanted() || joining || session !== null) {
            return;
        }

        joining = true;

        try {
            const response = await request(ask.url, ask.init);
            let data = null;

            try {
                data = await response.json();
            } catch (e) {
                data = null;
            }

            const key = response.ok ? keyOptions(data) : null;

            if (key === null || unwanted()) {
                scheduleRetry();

                return;
            }

            const next = await join({ ...key, people: nobody, showsCameras: () => false });

            if (unwanted()) {
                next.leave?.()?.catch?.(() => {});

                return;
            }

            session = next;
            next.onConnectionState?.(({ state }) => {
                if (state === 'disconnected' && session === next) {
                    drop();
                    scheduleRetry();
                }
            });
            await next.limitCamera?.(role === 'host' ? HOST_CAMERA : GUEST_CAMERA);

            for (const track of mirror.tracks.keys()) {
                await later(() => publishOne(track));
            }
        } catch (e) {
            console.info('The public stage could not be joined - asked again later', e);
            drop();
            scheduleRetry();
        } finally {
            joining = false;
        }
    };

    const room = {
        standing(standing) {
            if (left || standing === wanted) {
                return;
            }

            wanted = standing;

            if (standing) {
                enter();
            } else {
                timers.clear(retryTimer);
                retryTimer = null;
                drop();
            }
        },
        leave() {
            if (left) {
                return;
            }

            left = true;
            timers.clear(retryTimer);
            retryTimer = null;
            guestRooms.delete(room);
            view?.removeEventListener?.('pagehide', onHide);
            view?.removeEventListener?.('pageshow', onShow);
            mirror.restore();
            drop();
        },
    };

    // A page hidden (closed, another address, kept in the back/forward cache) is out of the public meeting at once - never
    // a camera left publishing to spectators from a page nobody sees; shown again from that cache = asked again if wanted
    const onHide = () => {
        hidden = true;
        timers.clear(retryTimer);
        retryTimer = null;
        drop();
    };
    const onShow = () => {
        if (!hidden) {
            return;
        }

        hidden = false;

        if (!left && wanted) {
            enter();
        }
    };
    view?.addEventListener?.('pagehide', onHide);
    view?.addEventListener?.('pageshow', onShow);

    if (role === 'guest') {
        guestRooms.add(room);
        wanted = false;
        room.standing(standingNow);
    } else {
        enter();
    }

    return { leave: () => room.leave() };
}
