/**
 * Live video of the online competitions, whoever carries it (docs/features/online-competitions/venue.md §2.4): every
 * video key answer names its `provider` and joinRoom() loads that adapter - livekit_session.js (our LiveKit, the
 * default; an answer without `provider` is LiveKit's) or realtimekit_session.js (Cloudflare RealtimeKit). Both resolve
 * to the same session (joinRoom, onParticipants, onConnectionState, attach, publish, unpublish, replaceTrack, leave,
 * setSubscribers, onData); RealtimeKit's also has setVoices(). Each SDK stays a chunk of its own, loaded on join.
 *
 * The pages import from here, never from an adapter. keyOptions() reads a key answer: what joinRoom() needs, or null for
 * an answer a page cannot join with. A participant's answer may carry `hidden`: people they blocked (the site's blocklist) -
 * the pages never get to see them, whoever carries the video (RealtimeKit's adapter does not even ask for them).
 */

import { joinRoom as joinLiveKit } from './livekit_session.js';

export {
    SOURCE_CAMERA,
    SOURCE_MICROPHONE,
    SOURCE_SCREEN_SHARE,
    DEFAULT_SIMULCAST_LAYERS,
    parseIdentity,
    isModerator,
} from './livekit_session.js';

export const PROVIDER_LIVEKIT = 'livekit';
export const PROVIDER_REALTIMEKIT = 'realtimekit';

/**
 * The join options of a video key answer (`compete_api_video_token`, `online_video_token`, `online_watch_token`):
 * {provider, token, url, identity, voices} - null when it lacks what its provider needs (LiveKit: `url` and `token`,
 * RealtimeKit: `token`)
 */
export function keyOptions(data) {
    if (data === null || typeof data !== 'object' || typeof data.token !== 'string' || data.token === '') {
        return null;
    }

    const provider = data.provider === PROVIDER_REALTIMEKIT ? PROVIDER_REALTIMEKIT : PROVIDER_LIVEKIT;

    if (provider === PROVIDER_LIVEKIT && typeof data.url !== 'string') {
        return null;
    }

    return {
        provider,
        token: data.token,
        url: typeof data.url === 'string' ? data.url : '',
        identity: typeof data.identity === 'string' ? data.identity : null,
        voices: Array.isArray(data.voices) ? data.voices.filter((voice) => typeof voice === 'string') : undefined,
        ...(Array.isArray(data.hidden) ? { hidden: data.hidden.filter((identity) => typeof identity === 'string') } : {}),
    };
}

/**
 * The people of a LiveKit room without those the viewer blocked - a second screen of theirs (`p:…:screen`) neither.
 */
export function withoutHidden(list, hidden) {
    return list.filter(({ identity }) => !hidden.some((one) => identity === one || String(identity).startsWith(`${one}:`)));
}

/**
 * @param {object} options  joinRoom() options of the adapter, plus `provider` (keyOptions())
 * @param {function(): Promise<object>} [options.loadRealtimeKitAdapter]  realtimekit_session.js - replaced in tests
 */
export async function joinRoom({
    provider = PROVIDER_LIVEKIT,
    loadRealtimeKitAdapter = () => import(/* webpackChunkName: "realtimekit-session" */ './realtimekit_session.js'),
    ...options
}) {
    if (provider === PROVIDER_REALTIMEKIT) {
        const adapter = await loadRealtimeKitAdapter();

        return adapter.joinRoom(options);
    }

    const { identity, voices, hidden = [], ...liveKitOptions } = options;
    const session = await joinLiveKit(liveKitOptions);

    if (hidden.length === 0) {
        return session;
    }

    return Object.assign(Object.create(session), {
        onParticipants: (fn) => session.onParticipants((list) => fn(withoutHidden(list, hidden))),
    });
}
