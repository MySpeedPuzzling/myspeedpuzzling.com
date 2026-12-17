/**
 * Live video of the online competitions, whoever carries it (docs/features/online-competitions/venue.md §2.4): every
 * video key answer names its `provider` and joinRoom() loads that adapter - livekit_session.js (our LiveKit, the
 * default; an answer without `provider` is LiveKit's) or realtimekit_session.js (Cloudflare RealtimeKit). Both resolve
 * to the same session (joinRoom, onParticipants, onConnectionState, attach, publish, unpublish, replaceTrack, leave,
 * setSubscribers, onData); RealtimeKit's also has setVoices(). Each SDK stays a chunk of its own, loaded on join.
 *
 * The pages import from here, never from an adapter. keyOptions() reads a key answer: what joinRoom() needs, or null for
 * an answer a page cannot join with.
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
    };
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

    const { identity, voices, ...liveKitOptions } = options;

    return joinLiveKit(liveKitOptions);
}
