/**
 * Live video of the online competitions (docs/features/online-competitions/venue.md §2.4): every video key answer names
 * its `provider` and joinRoom() loads that provider's adapter - realtimekit_session.js (Cloudflare RealtimeKit), the only
 * one; a second one would be added here and resolve to the same session (SESSION_METHODS - the adapter's harness checks
 * every one of them). setVoices() is the lounge's (venue-parts.md §4): who may be heard as the server decided it - a
 * microphone not on the list is reported as none, so it is neither subscribed nor played. setCameras() is the same for
 * cameras (the lounge's cameras, venue-parts.md §4 "As built: F2"; null - the default - = not filtered, so the console,
 * the studio and the watch page see what they saw). The SDK stays a chunk of its own, loaded on join.
 *
 * The pages import from here, never from an adapter. keyOptions() reads a key answer: what joinRoom() needs, or null for
 * an answer a page cannot join with.
 *
 * **Who is who comes from our server** (people.js, the `people` option every page gives): an entry a page gets carries the
 * participant's `id` and the `name`, `country` and `avatar` this viewer may see - never what the room says (RealtimeKit has
 * numbers only). A participant who is not in the answer (blocked, not of this event, or not read yet) is not in the
 * list at all - fail closed -, and RealtimeKit's adapter asks for no picture and no voice of theirs. A host who is not in it
 * keeps the voice, the instructions of the round, without a name or a camera.
 *
 * **Host pages** (`showUnnamed`: the control room, the studio) see everybody anyway, so they never lose a camera or a
 * voice because the names are late or the read fails: such an entry comes with `name: null` and `nameLoading: true`. A participant's page keeps the last names it had (people.js).
 * The entry of the viewer's own participant - their other device - carries `own: true`, an entry the strip of "other
 * participants" may show `strip: true` (the answer's own mark). A camera the lounge's list names (setCameras(); the
 * adapter marks it `listed`) is shown even when the answer has no video id for it: `id` null, no name - the lounge pairs
 * it with its person by the venue answer (lounge_panel.js), the strip never shows it.
 */

export { SOURCE_CAMERA, SOURCE_MICROPHONE, SOURCE_SCREEN_SHARE } from './live_sources.js';

/**
 * What an adapter's session offers - a page may call each of these
 */
export const SESSION_METHODS = Object.freeze([
    'onParticipants',
    'onConnectionState',
    'attach',
    'publish',
    'unpublish',
    'replaceTrack',
    'leave',
    'setVoices',
    'setCameras',
]);

export const PROVIDER_REALTIMEKIT = 'realtimekit';

/**
 * The join options of a video key answer (`compete_api_video_token`, `online_video_token`, `online_watch_token`):
 * {provider, token, identity, voices} - null for an answer this page cannot join with: no token, or a provider it does
 * not know (a container of another release answered - the pages ask again after their usual wait)
 */
export function keyOptions(data) {
    if (data === null || typeof data !== 'object' || typeof data.token !== 'string' || data.token === '') {
        return null;
    }

    if (data.provider !== PROVIDER_REALTIMEKIT) {
        return null;
    }

    return {
        provider: data.provider,
        token: data.token,
        identity: typeof data.identity === 'string' ? data.identity : null,
        voices: Array.isArray(data.voices) ? data.voices.filter((voice) => typeof voice === 'string') : undefined,
    };
}

/**
 * Would a page show or play this entry now, if it knew who it is?
 */
function isWaitedFor(entry, showsCameras) {
    return entry.microphone !== null
        || entry.screen !== null
        || entry.heldBack?.microphone === true
        || ((entry.camera !== null || entry.heldBack?.camera === true) && showsCameras());
}

/**
 * The people of a room as the pages show them - see above. `missed` is told about everybody the directory does not know.
 */
export function withPeople(list, people, missed = () => {}, { showUnnamed = false } = {}) {
    const shown = [];

    for (const entry of list) {
        if (entry.kind === 'participant' || entry.kind === 'screen') {
            const person = people.person(entry.identity);

            if (person === null) {
                if (entry.listed === true && entry.kind === 'participant') {
                    // A camera on the server's list of the lounge (setCameras(), F2): the lounge knows it by its video id
                    // and names it by its own answer - shown at once, nobody asked; never on the strip
                    shown.push({ ...entry, id: null, name: '', country: null, avatar: null });

                    continue;
                }

                missed(entry);

                if (showUnnamed) {
                    shown.push({ ...entry, id: null, name: null, country: null, avatar: null, nameLoading: true });
                }
            } else {
                const own = people.self !== null && people.self !== undefined && person.id.toLowerCase() === people.self;
                shown.push({
                    ...entry,
                    id: person.id,
                    name: person.name,
                    country: person.country ?? null,
                    avatar: person.avatar ?? null,
                    ...(own ? { own: true } : {}),
                    // The strip of "other participants" shows only these (OnlinePeople::stripPeopleOf()) - fewer while the
                    // answer is too old to trust (people.js onStrip())
                    ...((people.onStrip?.(person) ?? person.strip === true) ? { strip: true } : {}),
                    // Who agreed to be seen while others puzzle - only where the answer's age is watched
                    ...(people.isShownWhilePuzzling?.(person) === true ? { whilePuzzling: true } : {}),
                });
            }
        } else if (entry.kind === 'moderator') {
            const host = people.host(entry.identity);

            if (host === null && entry.name === '') {
                missed(entry);
            }

            shown.push(host === null ? entry : { ...entry, name: host.name ?? '' });
        } else {
            shown.push(entry);
        }
    }

    return shown;
}

/**
 * The session with the people of our server: its list is told again when they change, and when the page shows more than
 * before (lookAgain())
 */
function sessionWithPeople(session, people, showsCameras, showUnnamed) {
    // The microphone of somebody `people` does not name is held back, never in `microphone` (realtimekit_session.js entries())
    const missed = (entry) => people.missed(entry.identity, {
        soon: isWaitedFor(entry, showsCameras),
        voice: (entry.microphone ?? null) !== null || entry.heldBack?.microphone === true,
    });
    const tell = new Set();
    // An answer that came while the room was being joined
    session.peopleChanged?.();
    const offPeople = people.onChange(() => {
        session.peopleChanged?.();
        [...tell].forEach((listener) => listener());
    });

    return Object.assign(Object.create(session), {
        onParticipants(fn) {
            let list = [];
            const listener = () => fn(withPeople(list, people, missed, { showUnnamed }));
            tell.add(listener);
            const off = session.onParticipants((next) => {
                list = next;
                listener();
            });

            return () => {
                tell.delete(listener);
                off();
            };
        },
        lookAgain() {
            [...tell].forEach((listener) => listener());
        },
        leave() {
            offPeople();
            tell.clear();

            return session.leave();
        },
    });
}

/**
 * @param {object} options  joinRoom() options of the adapter, plus `provider` (keyOptions())
 * @param {PeopleDirectory} options.people  who is who for this viewer (people.js)
 * @param {function(): boolean} [options.showsCameras]  does the page show cameras now, and has it room for one more? Who it
 *   would show is looked up at once, everybody else within 10-15 s (people.js missed())
 * @param {boolean} [options.showUnnamed]  a host's page: cameras and voices also before their names are known (above)
 * @param {function(): Promise<object>} [options.loadRealtimeKitAdapter]  realtimekit_session.js - replaced in tests
 */
export async function joinRoom({
    provider,
    people,
    showsCameras = () => true,
    showUnnamed = false,
    loadRealtimeKitAdapter = () => import(/* webpackChunkName: "realtimekit-session" */ './realtimekit_session.js'),
    ...options
}) {
    // Read while the room is being joined
    const off = people.onChange(() => {});

    try {
        if (provider !== PROVIDER_REALTIMEKIT) {
            throw new Error(`Live video: no adapter for the provider "${provider}"`);
        }

        const adapter = await loadRealtimeKitAdapter();

        return sessionWithPeople(await adapter.joinRoom({
            ...options,
            isKnown: showUnnamed ? () => true : (identity) => people.person(identity) !== null || people.host(identity) !== null,
        }), people, showsCameras, showUnnamed);
    } finally {
        off();
    }
}
