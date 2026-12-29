/**
 * The studio's invitations as the host's studio page keeps them, and the day's stage as the control room's console keeps
 * it (the second half: "the day's stage") (docs/features/
 * online-competitions/contracts/phase-1b.md §4, §8) - pure, no DOM, pinned by tests/online-console-harness.mjs.
 *
 * Every participant's latest invitation, by participant id, from the answers of `online_studio_invite` /
 * `online_studio_end` and of the studio's JSON (`online_studio`, asked for JSON): {id, participantId, status,
 * invitedAtMs, expiresAtMs, answeredAtMs?, onAirFromMs, onAirToMs, connectionLostAtMs?, name?}.
 *
 * - An invitation only moves forward (invited → joined → ended; invited → declined / expired / ended): two answers about
 *   the same one keep the later status, whichever arrived last - a slow poll never takes a "Thank you" back.
 * - Another invitation of the same participant replaces it when it is newer (invited later).
 * - `invited` past its expiry is `expired` (StudioInvite::statusAt() on the server, as of the server's time here).
 */

// Polling the studio's JSON: often while an invitation waits for its answer or a guest is on air, rarely otherwise
// (another moderator's invitation, a guest leaving by themselves)
export const OPEN_POLL_MS = 3000;
export const IDLE_POLL_MS = 20000;

const RANK = { invited: 0, joined: 1, declined: 2, expired: 2, ended: 2 };

function isInvite(invite) {
    return invite !== null
        && typeof invite === 'object'
        && typeof invite.id === 'string'
        && typeof invite.participantId === 'string'
        && typeof invite.status === 'string'
        && Object.prototype.hasOwnProperty.call(RANK, invite.status);
}

function finite(value) {
    return typeof value === 'number' && Number.isFinite(value) ? value : null;
}

function invitedAt(invite) {
    return finite(invite.invitedAtMs) ?? -Infinity;
}

/**
 * The status as of the server's time: an invitation nobody answered in time is expired
 */
export function inviteStatusAt(invite, serverNowMs) {
    if (!isInvite(invite)) {
        return null;
    }

    const expiresAtMs = finite(invite.expiresAtMs);

    if (invite.status === 'invited' && expiresAtMs !== null && Number.isFinite(serverNowMs) && serverNowMs >= expiresAtMs) {
        return 'expired';
    }

    return invite.status;
}

/**
 * How an ended invitation ended, for the people reading it: `lost` - the guest was gone (no page of theirs was there any
 * more, the server ended it), `withdrawn` - before anybody was on air (`onAirToMs` is there only for a guest who joined,
 * RealtimeKit has no webhook for `onAirFromMs`), else `ended`. Any other status is what it says.
 */
export function inviteOutcome(invite, status) {
    if (status !== 'ended') {
        return status;
    }

    if (finite(invite.connectionLostAtMs) !== null) {
        return 'lost';
    }

    return finite(invite.onAirFromMs) === null && finite(invite.onAirToMs) === null ? 'withdrawn' : 'ended';
}

/**
 * The participant's latest invitation from what was known and what just arrived
 */
export function mergeInvite(known, incoming) {
    if (!isInvite(incoming)) {
        return isInvite(known) ? known : null;
    }

    if (!isInvite(known)) {
        return { ...incoming };
    }

    if (known.id !== incoming.id) {
        const newer = invitedAt(incoming) !== invitedAt(known) ? invitedAt(incoming) > invitedAt(known) : incoming.id > known.id;

        return newer ? { ...incoming } : known;
    }

    // The same invitation: never backwards
    const status = RANK[incoming.status] >= RANK[known.status] ? incoming.status : known.status;

    return {
        ...known,
        ...incoming,
        status,
        name: incoming.name ?? known.name,
        country: incoming.country ?? known.country,
        answeredAtMs: finite(incoming.answeredAtMs) ?? finite(known.answeredAtMs),
        onAirFromMs: finite(incoming.onAirFromMs) ?? finite(known.onAirFromMs),
        onAirToMs: finite(incoming.onAirToMs) ?? finite(known.onAirToMs),
        connectionLostAtMs: finite(incoming.connectionLostAtMs) ?? finite(known.connectionLostAtMs),
    };
}

/**
 * A new map with the invitation(s) merged in, by participant
 *
 * @param {Map<string, object>} invites
 * @param {object|object[]} incoming one invitation or a list
 * @returns {Map<string, object>}
 */
export function mergeInvites(invites, incoming) {
    const next = new Map(invites instanceof Map ? invites : []);

    for (const invite of Array.isArray(incoming) ? incoming : [incoming]) {
        if (isInvite(invite)) {
            const participantId = invite.participantId.toLowerCase();
            next.set(participantId, mergeInvite(next.get(participantId) ?? null, { ...invite, participantId }));
        }
    }

    return next;
}

/**
 * What a participant's tile offers about the studio:
 * - status: the invitation's as of now, null when never invited; `withdrawn` / `lost` for an ended one (inviteOutcome());
 * - open: waiting for the answer or on air (another invitation is refused meanwhile);
 * - onAir: they took the studio's key and have not left;
 * - canInvite: a finisher without an open invitation; canEnd: an open one ("Withdraw" / "Thank you");
 * - remainingMs: how long the invitation still waits for the answer.
 */
export function inviteView(invite, serverNowMs, finished = false) {
    const status = inviteOutcome(invite, inviteStatusAt(invite, serverNowMs));
    const open = status === 'invited' || status === 'joined';

    return {
        status,
        open,
        onAir: status === 'joined' && finite(invite.onAirFromMs) !== null && finite(invite.onAirToMs) === null,
        canInvite: finished === true && !open,
        canEnd: open,
        remainingMs: status === 'invited' && Number.isFinite(serverNowMs) ? Math.max(0, finite(invite.expiresAtMs) - serverNowMs) : null,
    };
}

/**
 * Something is happening in the studio: an invitation waits for its answer, or a guest is (going) on air
 */
export function hasOpenInvite(invites, serverNowMs) {
    for (const invite of invites instanceof Map ? invites.values() : []) {
        const status = inviteStatusAt(invite, serverNowMs);

        if (status === 'invited' || status === 'joined') {
            return true;
        }
    }

    return false;
}

export function studioPollDelay(invites, serverNowMs) {
    return hasOpenInvite(invites, serverNowMs) ? OPEN_POLL_MS : IDLE_POLL_MS;
}

// The host's studio page in a hidden tab (OBS or another window in front) keeps asking while something is happening:
// each ask tells the server the studio page is there, and a guest left alone ends 3 minutes after it was last seen
// (StudioGuestsLeftAlone::ALONE_AFTER_MS). Well inside that, also under a browser's throttling of hidden tabs (≥ 1 min)
export const HIDDEN_BEAT_MS = 30000;

/**
 * How long a hidden studio page waits before it asks again - null = it does not ask while hidden. It asks while it is in
 * the studio room (`present`: invitations are sent from the control room or the moderation list, so a background
 * studio page may know of none, and a guest joining it must still find a host there) or knows of an open invitation
 */
export function hiddenStudioPollDelay(invites, serverNowMs, present = false) {
    return present || hasOpenInvite(invites, serverNowMs) ? HIDDEN_BEAT_MS : null;
}

// Asked this long ago without an answer: "Mei has not answered yet" - the host stops waiting for them
export const LATE_AFTER_MS = 30_000;
// How long an invitation lives (StudioInvite::EXPIRES_AFTER_SECONDS)
export const INVITE_LIVES_MS = 120_000;

export function invitedLongAgo(expiresAtMs, serverNowMs) {
    return Number.isFinite(expiresAtMs) && Number.isFinite(serverNowMs) && expiresAtMs - serverNowMs <= INVITE_LIVES_MS - LATE_AFTER_MS;
}

// ---------------------------------------------------------------- the day's stage (control room, "Bring to the stage")
//
// The control room's camera tiles bring a finisher to the participants' stage (design/stage-and-broadcast.md §10 A3):
// the stage's own acts `ask_guest` / `thank_guest`, its state `online_stage_state` of the round's day. That state lists
// only the people asked (waiting for their answer, `expiresAtMs`) and those standing on it (`onStage`) - a snapshot, no
// history: whoever is not in it is neither. So a newer snapshot replaces the older one whole (stageSnapshot()), and one
// older than what is shown is dropped (newerStage()) - a slow poll never takes back the answer of a click.

// Polling the stage's state from the control room: often while somebody is asked (their answer turns the tile); as the Stage
// page itself while this host is live - muted on another device or in another browser nothing else tells this page; less while
// somebody stands on the stage (only their leaving changes it - an interview takes minutes), rarely otherwise (the state
// is the stage page's whole read - slides, board, wall)
export const STAGE_OPEN_POLL_MS = 3000;
export const STAGE_LIVE_POLL_MS = 5000;
export const STAGE_STANDING_POLL_MS = 8000;
export const STAGE_IDLE_POLL_MS = 15000;

// The scenes in which the phones show the stage's people (stage_layout.js: no scene = no stage, the break shows nobody)
const SCENES_WITH_PEOPLE = ['host', 'presentation', 'results', 'live'];

/**
 * The stage as the control room needs it, from an `online_stage_state` answer (also a refused act's 409, which carries
 * the state) - null for anything else
 *
 * @returns {null|{serverNowMs: number, live: boolean, sign: (string|null), shown: boolean, max: number, open: boolean, guests: Map<string, {inviteId: string, participantId: string, onStage: boolean, expiresAtMs: (number|null)}>}}
 */
export function stageSnapshot(data) {
    if (data === null || typeof data !== 'object' || !Array.isArray(data.guests) || !Number.isFinite(data.serverNowMs)) {
        return null;
    }

    const guests = new Map();

    for (const guest of data.guests) {
        if (guest !== null && typeof guest === 'object' && typeof guest.inviteId === 'string' && typeof guest.participantId === 'string') {
            const participantId = guest.participantId.toLowerCase();
            guests.set(participantId, { inviteId: guest.inviteId, participantId, onStage: guest.onStage === true, expiresAtMs: finite(guest.expiresAtMs) });
        }
    }

    return {
        serverNowMs: data.serverNowMs,
        live: data.live === true,
        // What this host is now (StageHostView `me.sign`): off, live, muted, away
        sign: typeof data.me?.sign === 'string' ? data.me.sign : null,
        // Nobody gets their picture - only when the server says so
        cameraOff: data.me?.camera === false,
        // The phones show the stage's people now: a scene that has them (the preview's, as every page draws it)
        shown: SCENES_WITH_PEOPLE.includes(data.stage?.scene),
        max: Number.isInteger(data.maxGuests) && data.maxGuests > 0 ? data.maxGuests : 4,
        // The lounge is open (LoungeDay::isOpenAt(), a host's close) - nobody can be asked while it is not
        open: data.lounge?.open === true,
        guests,
    };
}

/**
 * Whether the incoming snapshot may replace the one shown: not older than it
 */
export function newerStage(known, incoming) {
    return incoming !== null && (known === null || incoming.serverNowMs >= known.serverNowMs);
}

/**
 * Somebody waits for their answer (and has time left) or stands on the stage
 */
export function stageIsBusy(stage, serverNowMs) {
    for (const guest of stage?.guests?.values() ?? []) {
        if (guest.onStage || (guest.expiresAtMs !== null && guest.expiresAtMs > serverNowMs)) {
            return true;
        }
    }

    return false;
}

export function stagePollDelay(stage, serverNowMs) {
    const guests = [...(stage?.guests?.values() ?? [])];

    if (guests.some((guest) => !guest.onStage && guest.expiresAtMs !== null && guest.expiresAtMs > serverNowMs)) {
        return STAGE_OPEN_POLL_MS;
    }

    if (['live', 'muted', 'away'].includes(stage?.sign)) {
        return STAGE_LIVE_POLL_MS;
    }

    return stageIsBusy(stage, serverNowMs) ? STAGE_STANDING_POLL_MS : STAGE_IDLE_POLL_MS;
}

/**
 * Whether a tile's person may be brought to the stage by the clock and their finish (LoungeAccess's `still_solving` and
 * StageGuestRules' extra time, as the control room sees them): a standing finish, or a round that waits without a start
 * or has ended with its extra time over (extra-time.md: "ended" is the limit, who is not done keeps going). From a
 * scheduled start (the stage refuses shortly before GO) through the running round and its extra time only a finisher.
 *
 * @param {boolean} finished
 * @param {null|{screen?: string, inExtraTime?: boolean}} roundView round_state.js deriveView()
 */
export function stageFree(finished, roundView) {
    if (finished === true) {
        return true;
    }

    const screen = roundView?.screen ?? null;

    return screen === 'waiting' || (screen === 'ended' && roundView.inExtraTime !== true);
}

/**
 * What a participant's tile offers about the stage - honest to what the stage's rules let:
 * - status: `asked` (waiting for their answer, remainingMs left; `late`: for LATE_AFTER_MS already), `on_stage` (standing on it and shown), `on_stage_hidden`
 *   (standing on it, but the stage shows nobody now - off air, a break), else null;
 * - canBring: somebody not solving now (`free`: stageFree()) while the lounge is open (the stage's people are the
 *   lounge's: closed before the day's first start, after a host's "Close the lounge", 2 h after the last end - the server
 *   refuses `closed`), neither asked nor on the stage - somebody still solving never (the server refuses `still_solving`);
 *   full: the stage has its maximum of people already (bring is disabled, "The stage is full");
 * - noCamera: Bring is shown disabled, "Camera not set up" - `cameraReady` false: their phone never got ready in this
 *   round, or it is offline (participantView(); nobody could see or hear them - the server refuses `camera_not_ready`);
 * - canWithdraw: asked; canThank: on the stage;
 * - unknown: the stage has not answered yet - nothing is offered.
 */
export function stageTileView(stage, participantId, free, serverNowMs, cameraReady = null) {
    if (stage === null || stage === undefined) {
        return { status: null, remainingMs: null, late: false, canBring: false, full: false, noCamera: false, canWithdraw: false, canThank: false, unknown: true };
    }

    const guest = typeof participantId === 'string' ? stage.guests.get(participantId.toLowerCase()) ?? null : null;
    const asked = guest !== null && !guest.onStage && guest.expiresAtMs !== null && guest.expiresAtMs > serverNowMs;
    const onStage = guest !== null && guest.onStage;
    let taken = 0;

    for (const one of stage.guests.values()) {
        if (one.onStage || (one.expiresAtMs !== null && one.expiresAtMs > serverNowMs)) {
            taken += 1;
        }
    }

    const canBring = free === true && stage.open === true && !asked && !onStage;

    return {
        status: onStage ? (stage.shown ? 'on_stage' : 'on_stage_hidden') : (asked ? 'asked' : null),
        remainingMs: asked ? Math.max(0, guest.expiresAtMs - serverNowMs) : null,
        late: asked && invitedLongAgo(guest.expiresAtMs, serverNowMs),
        canBring,
        full: canBring && taken >= stage.max,
        noCamera: canBring && cameraReady === false,
        canWithdraw: asked,
        canThank: onStage,
        unknown: false,
    };
}

/**
 * The top bar's Stage link: live (the hosts are on air; not while this host's own page loads again - the sign below says
 * "Not live" then, and one page never says both), muted (this host stands on it muted: the head says what the sign says) and how many stand on it / wait for their answer
 */
export function stageLinkView(stage, serverNowMs) {
    let onStage = 0;
    let asked = 0;

    for (const guest of stage?.guests?.values() ?? []) {
        if (guest.onStage) {
            onStage += 1;
        } else if (guest.expiresAtMs !== null && guest.expiresAtMs > serverNowMs) {
            asked += 1;
        }
    }

    return { known: stage !== null && stage !== undefined, live: stage?.live === true && stage.sign !== 'away', muted: stage?.live === true && stage.sign === 'muted', onStage, asked };
}

/**
 * "1:42" - the time an invitation still waits for its answer
 */
export function formatRemaining(ms) {
    const seconds = Number.isFinite(ms) && ms > 0 ? Math.ceil(ms / 1000) : 0;

    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}
