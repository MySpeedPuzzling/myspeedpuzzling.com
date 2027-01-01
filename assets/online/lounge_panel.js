/**
 * The lounge on the compete page (docs/features/online-competitions/venue-parts.md §4 "Lounge") - a panel on the seam
 * (panels.js): the event day's talk after one's own round, its microphones and its chat.
 *
 * - **What it reads**: `GET …/venue` (compete_api.js venue(), LoungeVenue) - the same answer for everybody of the day,
 *   participant ids only: whether the lounge is open, the chat's pace, "Hands only", whose microphone is open, who is in
 *   line, and `heard` (who may be heard, LiveVideoVoices) - plus `me` (why this person may not be in: `still_solving`,
 *   `closed`, `taken_out`; their microphone; their place in line). And `GET …/lounge?after=<seq>` (the chat: personal,
 *   whom the link's player blocked is left out on the server already). Names come from `people` (context.people(),
 *   people.js): **a line whose writer is not in it is not drawn** (blocked, or not known yet - asked for a few times).
 * - **When**: at once when it mounts; on the data-free signals `online.venue` / `online.lounge` after a random 0-2 s,
 *   never closer than 3 s; without a live stream the chat every 20 s, the venue every 7-8 s (a camera may be of somebody
 *   who starts to solve, CAMERAS_WITHOUT_STREAM_MS); again in resumed() (paced_reader.js).
 * - **The server decides who is heard**: "Microphone" asks (`open`) - the answer is a place or a hand in line; the page
 *   publishes its microphone only while the venue answer lists it (CompeteVideoPage lounge({speak})), and plays only the
 *   voices the server lists (`heard` → the session's setVoices()), only while "Hear the talk" is on (round_settings.js
 *   `hearTalk`: on unless its own toggle said off on this device; never while solving). A host's Mute takes the voice off the list: the microphone closes at the next read.
 * - **"Join the talk"** in the window after Done (result_panel.js): the card says `data-lounge-talk="1"` while one tap may
 *   open the microphone (talkReady() - the Microphone button shown, enabled and off), and the window's tap sends
 *   TALK_EVENT on the card: joinTalk() asks by the same rule again and opens it as the button does - never a `stop`.
 * - **Video down** (video_reach.js: the page's video says it cannot reach the server, or there is no video): the
 *   microphone and the talk say "Video can't be reached" with Try again; the chat works on.
 * - **The microphone refused** (the runtime's `micError`: the browser said no, or it could not be published): the line is
 *   the failure with Try again alone, the button off - never "You can speak now". A voice the server opened meanwhile is
 *   given back (one `stop` answered `done` per refusal, after a request on its way, again with a newer answer when it did
 *   not get through - closeRefusedVoice()): nobody could hear it, yet it held a place and was listed to everybody. An
 *   answer read before that is not believed about it (ownVoiceView()). Try again asks for it anew by the Microphone
 *   button's rule - after a stop on its way, also while the cached answer still says "speaking" (micRetried()).
 * - **The chat** is a non-modal `<dialog>` (Android's Back closes `dialog[open]` first): lines as textContent only, at
 *   most MAX_TEXT characters with a counter, Delete on one's own, Report and "Hide this person" (this device only,
 *   HIDDEN_KEY) on the others'. A refusal says why; `too_soon` keeps the text. Once the venue read refuses the person
 *   (taken out, banned, the lounge closed) the Send box goes: the lines read so far stay, one calm line says why.
 *
 * - **Cameras (F2, venue-parts.md §4 "As built: F2")**: the server decides whose camera the lounge may see, as for voices -
 *   `lounge.cameras` (typed source references `{kind, id, round, video}`, `seen` their ids in the video rooms: a tile
 *   comes and goes with the answer that lists it, `people` only names it) and `wall` (the
 *   Puzzle wall: those of one's own round still solving, only with "Participants see each other"). The session reports
 *   no other camera (setCameras()), the tiles receive only what the page shows: three views - Speaker (hosts' cameras and
 *   whoever may be heard), Everyone (the lounge's cameras), Puzzle wall -, pages of PAGE_TILES_WIDE tiles on a computer,
 *   PAGE_TILES_NARROW on a phone, "Next"; a tile tapped is the spotlight (the top layer), every other tile the small one.
 *   "Camera" asks the server (`on` / `off`); the camera goes out for the lounge only while a fresh venue read lists it
 *   (compete_video_runtime.js showsCameraNow()). **Camera as it was**: somebody whose puzzle camera still goes out when
 *   they come in asks for it once by itself, and the page says once that it shows the finished puzzle (CAMERA_TOLD_KEY).
 *   Never over their own last "off" nor a host's stop: the server keeps both (`me.cameraAsItWas`, whichever device said
 *   it). Only the device that holds the camera in the hall has the control (`canShowCamera`) - the server refuses the
 *   others (`not_camera_device`, the request carries the device id).
 * - **An answer speaks only for the cameras that were there when it was read** (compete_video_runtime.js vouches()): one that
 *   went and came back - a new connection, the camera on again - has no tile and is not received until an answer built
 *   after it lists it; that read is asked for at once (confirmCameras()). It may be the round's puzzle camera by now: a
 *   lounge camera whose page was silent lapses on the server, and nothing is sure to tell this page.
 *
 * No DOM at import; storage and the reader's timers are injected (tests/online-lounge-panel-harness.mjs).
 */
import { register } from './panels.js';
import { ConfirmingReads } from './confirming_reads.js';
import { awayGap, CAMERAS_WITHOUT_STREAM_MS, CAMERAS_WITHOUT_STREAM_SPREAD_MS, PacedReader, readDelayFor, STALE_ANSWER_MS, trustedUntilMs } from './paced_reader.js';
import { flagOf } from './people.js';
import { uuidv7 } from '../uuid_v7.js';
import { readClock } from './round_state.js';
import { saveSetting, settingOn } from './round_settings.js';
import { puzzleCard } from './round_puzzle.js';
import { createLoungeTables, TABLE_CHAT_SIGNAL, tableSources } from './lounge_tables.js';

export const VENUE_SIGNAL = 'online.venue';
export const CHAT_SIGNAL = 'online.lounge';
export const HIDDEN_KEY = 'msp:compete:lounge-hidden';
export const MAX_TEXT = 500;
// Between two rounds (loungeApplies()): their device is not set up for the next one yet, so it is in no video - the chat
export const SETTING_UP = Object.freeze(['welcome', 'checklist']);
// Every host, in a list of whose camera may be seen (realtimekit_session.js EVERY_HOST - not imported, that is a chunk)
const EVERY_HOST = 'h:*';
// Who may be heard is trusted this much longer than whose camera may be seen: 15 s from its read without a stream, as on the
// hosts' pages (lounge_sound.js LIST_COUNTS_FOR_MS) - one slow read is no gap in the talk
const VOICES_TRUSTED_LONGER_MS = 6000;
export const SCREENS = Object.freeze(['waiting', 'finished', 'timeup', 'after', 'not_entered', ...SETTING_UP]);
// F2: the views of the cameras, the tiles of one page, how often the cameras of the room are looked at again
export const TABS = Object.freeze(['speaker', 'everyone', 'wall']);
// "8 of 12 microphones open" is said from this many on - below it nobody needs the count (2026-12-21)
export const VOICES_COUNTED_FROM = 8;
export const PAGE_TILES_WIDE = 16;
export const PAGE_TILES_NARROW = 4;
export const WIDE_QUERY = '(min-width: 768px)';
export const TILES_REFRESH_MS = 1000;
// The venue must be read again (a signal, `changesAtMs`, a failed read) and no good answer came for this long: the old
// list of cameras is not trusted any more - no tile, no subscription until one comes (camerasAreStale())
export const STALE_CAMERAS_MS = STALE_ANSWER_MS;
// While cameras are shown here, or one's own camera or microphone is on, the venue is read again this long after the last
// read (+ a spread of its own: a signal has the whole hall read together) although nothing asked for it (checkAnswer())
export const CHECK_MS = 30_000;
export const CHECK_SPREAD_MS = 5000;
// How old the server's shared answer may be when it is read (LoungeVenue::TTL_SECONDS) - an answer says it (`ageMs`)
export const ANSWER_AGE_MAX_MS = 1000;
// ... and the read that confirms a camera starts this long after it came: the server's own work on the answer counts too
export const CONFIRM_AFTER_MS = ANSWER_AGE_MAX_MS + 500;
// The page said what the camera shows (once per device)
export const CAMERA_TOLD_KEY = 'msp:compete:lounge-camera-told';
// "Join the talk" in the window after Done (result_panel.js, which has the same two names - it does not import this chunk):
// the card says whether one tap may open the microphone now ('1' or ''), and the window asks for it with the event on the card
export const TALK_ATTRIBUTE = 'data-lounge-talk';
export const TALK_EVENT = 'compete-lounge:talk';

/**
 * Beside "Get ready" the lounge stands only between two rounds: somebody at the photo consent or the checks of their next
 * one is as free to sit in it as who still reads their result (LoungeAccess lets both in). Before the first round it is
 * not open, and in a round that counts down or runs nobody is sent there.
 */
export function loungeApplies(screen, state) {
    return !SETTING_UP.includes(screen) || (state?.earlierRounds === true && (readClock(state)?.startedAtMs ?? null) === null);
}

function loadHidden(storage) {
    try {
        const list = JSON.parse(storage?.getItem?.(HIDDEN_KEY) ?? '[]');

        return new Set(Array.isArray(list) ? list.filter((id) => typeof id === 'string') : []);
    } catch (e) {
        return new Set();
    }
}

function saveHidden(storage, hidden) {
    try {
        storage?.setItem?.(HIDDEN_KEY, JSON.stringify([...hidden].slice(-200)));
    } catch (e) {
        // A private window: holds for this page
    }
}

/**
 * The chat as drawn: the known lines by number, without deleted ones, writers the viewer may not see or hid left out
 *
 * @returns {{lines: Array<{id: string, own: boolean, host: boolean, name: string, text: string, from: string|null, account: boolean}>, unknownIds: string[]}}
 */
export function chatView(messages, { person, self, hidden }) {
    const lines = [];
    const unknownIds = new Set();
    const me = typeof self === 'string' ? self.toLowerCase() : null;

    for (const message of [...messages.values()].sort((a, b) => a.seq - b.seq)) {
        if (message.host) {
            lines.push({ id: message.id, own: false, host: true, name: '', text: message.text, from: null, account: false });

            continue;
        }

        const own = message.from === me;

        if (!own && hidden.has(message.from)) {
            continue;
        }

        const found = own ? null : person(message.from);

        if (!own && (found === null || typeof found?.name !== 'string')) {
            unknownIds.add(message.from);

            continue;
        }

        lines.push({ id: message.id, own, host: false, name: own ? '' : found.name, text: message.text, from: message.from, account: message.account === true });
    }

    return { lines, unknownIds: [...unknownIds] };
}

/**
 * What of the page's state may change who gets into the lounge (still solving: the round's clock, the person's finish
 * and its review; the screen) - when it changes, the venue is read again (paced), so a finisher's lounge opens without
 * waiting for a signal. Never the times themselves: the server decides, this only says when to ask.
 */
export function accessKey(state, screen) {
    const round = state?.round ?? null;
    const entry = state?.entry ?? null;

    return JSON.stringify([
        screen ?? null,
        round?.id ?? null,
        round?.status ?? null,
        entry?.review ?? null,
        entry?.decidedByPerson ?? null,
        Array.isArray(entry?.runTaps) ? entry.runTaps.length : null,
    ]);
}

/**
 * What the voice row says (one rule for the button, the line and the video):
 * `off` (the lounge is not for them now: why), `chat_only` (no video for them today: no microphone, no hand),
 * `speaking`, `in_line` (place), `forced` (hands only), `free`
 */
export function voiceView(answer) {
    const lounge = answer?.lounge ?? null;
    const me = answer?.me ?? null;

    if (lounge === null || me === null) {
        return { state: 'none' };
    }

    if (me.refused) {
        return { state: 'off', reason: me.refused };
    }

    // No video for them on this day (a simple-timer round): nobody could hear them - the chat only
    if (me.video === false) {
        return { state: 'chat_only' };
    }

    if (me.voice === true) {
        return { state: 'speaking' };
    }

    if (Number.isInteger(me.hand)) {
        return { state: 'in_line', place: me.hand };
    }

    return { state: lounge.handsForced ? 'forced' : 'free' };
}

/**
 * The person's own camera for the lounge, by the venue answer: `none` (not for them now - outside, chat only),
 * `on` (the lounge sees it), `stopped` (a host stopped it), `solved_ahead` (a round they solved in advance has not ended:
 * `me.cameraStaysOff`, its name), `waits` (their round without the box picture is not over: `me.cameraWaits`), `off`. Shown from another device of theirs (`me.cameraDevice`):
 * off here - this one never goes on with it by itself, only with their own "Camera"
 */
export function cameraView(answer, deviceId = null) {
    const view = voiceView(answer);

    // Also without video of their own: the true reason
    if (view.state !== 'none' && view.state !== 'off' && answer?.lounge?.open === true && typeof answer.me.cameraStaysOff === 'string') {
        return 'solved_ahead';
    }

    if (view.state === 'none' || view.state === 'off' || view.state === 'chat_only' || answer?.lounge?.open !== true) {
        return 'none';
    }

    if (answer.me.cameraWaits === true) {
        return 'waits';
    }

    const camera = answer?.me?.camera;

    if (camera === 'on' && typeof answer.me.cameraDevice === 'string' && deviceId !== null && answer.me.cameraDevice !== deviceId) {
        return 'off';
    }

    return camera === 'on' || camera === 'stopped' ? camera : 'off';
}

/**
 * The sources a view shows, in order - only cameras the room has now (`available`: the runtime's loungeCameras(), which
 * the session filters by the server's lists) and the server lists for this view; never the viewer's own:
 * - `everyone`: `lounge.cameras`;
 * - `wall`: `wall` (one's own round, still solving);
 * - `speaker`: the hosts' cameras, then whoever may be heard (`lounge.voices`) and has a camera the lounge shows.
 * Each `{kind: 'participant'|'host', id, identity, round, name, country, avatar, speaking}` - `kind` + `id` the typed
 * source reference (venue-parts.md §3).
 */
export function tileSources(answer, tab, available, self = null, personOf = () => null) {
    const lounge = answer?.lounge ?? null;

    if (lounge === null || !Array.isArray(available)) {
        return [];
    }

    const me = typeof self === 'string' ? self.toLowerCase() : null;
    const participants = available.filter((entry) => entry.kind === 'participant');
    const byId = new Map(participants.filter((entry) => typeof entry.id === 'string').map((entry) => [entry.id.toLowerCase(), entry]));
    const byIdentity = new Map(participants.filter((entry) => typeof entry.identity === 'string').map((entry) => [entry.identity, entry]));
    const voices = new Set(Array.isArray(lounge.voices) ? lounge.voices : []);
    // A camera of the lounge's list by its video id (`video` - shown as soon as the answer lists it, whatever `people`
    // knows yet), else - the Puzzle wall's references - by the person; the name from the room's entry or `people`
    const participant = (ref) => {
        const id = typeof ref?.id === 'string' ? ref.id.toLowerCase() : null;

        if (id === null || id === me) {
            return null;
        }

        const entry = (typeof ref.video === 'string' && ref.video !== '' ? byIdentity.get(ref.video) : undefined) ?? byId.get(id) ?? null;

        if (entry === null) {
            return null;
        }

        let person = null;

        try {
            person = personOf(id) ?? null;
        } catch (e) {
            // Named as the room's entry is
        }

        return {
            kind: 'participant',
            id,
            identity: entry.identity,
            round: typeof ref.round === 'string' ? ref.round : null,
            name: entry.name || person?.name || '',
            country: entry.country ?? person?.country ?? null,
            avatar: entry.avatar ?? person?.avatar ?? null,
            speaking: voices.has(id),
        };
    };
    const shown = (Array.isArray(lounge.cameras) ? lounge.cameras : []).filter((ref) => ref?.kind === 'participant');

    if (tab === 'wall') {
        return (Array.isArray(answer.wall) ? answer.wall : []).filter((ref) => ref?.kind === 'participant').map(participant).filter((entry) => entry !== null);
    }

    if (tab === 'speaker') {
        const hosts = available.filter((entry) => entry.kind === 'moderator').map((entry) => ({
            kind: 'host', id: entry.identity, identity: entry.identity, round: null, name: entry.name ?? '', country: null, avatar: null, speaking: false,
        }));

        return [...hosts, ...shown.filter((ref) => voices.has(String(ref.id).toLowerCase())).map(participant).filter((entry) => entry !== null)];
    }

    return shown.map(participant).filter((entry) => entry !== null);
}

/**
 * One page of the tiles: `page` brought into range, `pages` at least 1
 */
export function pageOf(list, page, size) {
    const pages = Math.max(1, Math.ceil(list.length / size));
    const index = Math.min(Math.max(0, Number.isInteger(page) ? page : 0), pages - 1);

    return { items: list.slice(index * size, (index + 1) * size), page: index, pages };
}

/**
 * The cameras the session may report (setCameras()): the lounge's `seen` and the video ids of the Puzzle wall's people
 * (`people` gives them only to a viewer who may watch them) - null outside the lounge (not filtered)
 */
export function sessionCameras(answer, videoOf) {
    const seen = answer?.lounge?.seen;

    if (!Array.isArray(seen)) {
        return null;
    }

    const wall = (Array.isArray(answer.wall) ? answer.wall : [])
        .map((ref) => (typeof ref?.id === 'string' ? videoOf(ref.id.toLowerCase()) : null))
        .filter((id) => typeof id === 'string' && id !== '');

    return [...new Set([...seen, ...wall])];
}

/**
 * Which connection of each person is the camera the lounge lists: video id → its id, null = the server does not know (then
 * nobody shows it). Not in it: nobody's lounge camera (the Puzzle wall's)
 */
export function cameraConnections(answer) {
    return new Map((Array.isArray(answer?.lounge?.cameras) ? answer.lounge.cameras : [])
        .filter((ref) => typeof ref?.video === 'string')
        .map(({ video, connection }) => [video, typeof connection === 'string' ? connection : null]));
}

/**
 * When to read the venue again because its answer changes by the clock alone (`lounge.changesAtMs`, the server's
 * LoungeAccess::nextChangeAt(): the lounge opens, a scheduled start comes near, a round's time runs out - nothing signals
 * those): ms from now, or null - nothing ahead, or too far ahead to wait for in one go
 */
export function changeReadDelayMs(answer, serverNowMs) {
    return readDelayFor(answer?.lounge?.changesAtMs, serverNowMs);
}

export function createLoungePanel({
    storage = globalThis.localStorage ?? null,
    readerOptions = {},
    now = () => Date.now(),
    wide = () => globalThis.matchMedia?.(WIDE_QUERY)?.matches === true,
    // One-shot timers of the tiles' refresh (re-armed after each), injected by the harness
    tileTimers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) },
} = {}) {
    const random = readerOptions.random ?? Math.random;
    let element = null;
    // The stateless CSRF token of "Block" - only on the page of the link's own signed-in player (compete_lounge_block)
    let blockToken = null;
    // accessKey() of the last update() - null until the first after a mount
    let lastAccessKey = null;
    let context = null;
    let parts = null;
    let venueReader = null;
    let chatReader = null;
    let people = null;
    let offPeople = null;
    let offStage = null;
    let stageWatched = null;
    // Whose voice of the lounge is loud now ("Speaking: …", listenToVoices())
    let offVoices = null;
    let voicesWatched = null;
    let talkers = [];
    let talkingNow = [];
    // The line's room changes with the phone turned or the window's size
    let talkingSize = null;
    let answer = null;
    // When the read behind `answer` started (now()) - the video publishes the microphone only for a read after its join
    let answerAsOfMs = null;
    // When the server had built it, at the latest: what it lists is true as of then (compete_video_runtime.js vouches())
    let camerasAsOfMs = null;
    let failing = false;
    // Since when a newer answer is wanted (null: the one held is current), the latest time one was asked for, when the
    // read under way started, and whether the video was last told "no cameras" for it
    let wantedSinceMs = null;
    let lastWantedAtMs = null;
    let readStartedAtMs = null;
    // How old the answer may grow before it is read again (checkAnswer()), drawn for each
    let checkAfterMs = CHECK_MS;
    let toldStale = false;
    let toldSilent = false;
    // The page was away and has no answer from after it (paced_reader.js awayGap())
    let awayFor = null;
    let messages = new Map();
    let last = null;
    let hear = true;
    let hidden = new Set();
    let said = '';
    let busy = false;
    // "Join the talk" came while a request was on its way (busy): asked again the moment it is over (joinTalk())
    let talkWanted = false;
    // The browser refused the microphone while the server had the voice open: this page gave the place back (a `stop`
    // answered `done`, once per refusal - closeRefusedVoice()); Try again asks for it anew (micRetried()). A stop that
    // failed is sent again with the next venue answer that still lists the voice, never on every draw
    let refusedVoiceClosed = false;
    let refusedStopFailedAt = null;
    // When this page gave the voice back (the stop sent, then answered `done`): an answer read before it still says
    // "speaking" - ownVoiceView() does not believe it (never "You can speak now", never a microphone, on it)
    let voiceGivenBackAtMs = null;
    // Try again was tapped: once a stop on its way is over, the place is asked for anew (micRetried())
    let retryWanted = false;
    // The place this page gave back is still owed: Try again asks for it once - not after the person's own Microphone
    // or Hand, nor after a later refusal while they were not speaking
    let reopenOwed = false;
    // F2: the view of the cameras, its page, the spotlight (a typed source reference), the tiles' elements by key, the
    // tiles handed to the video, "camera as it was" asked once per mount, the page's state (the puzzle picture)
    let tab = 'everyone';
    let page = 0;
    let spotlight = null;
    let tileNodes = new Map();
    let shownTiles = [];
    let tilesOrder = '';
    let autoCameraAsked = false;
    let settingUp = false;
    // The automatic "on" was refused (or not answered): it may be asked again once the server says it may anew
    let autoCameraRefused = false;
    let cameraLine = '';
    let cameraTapped = false;
    // A simple timer's Camera (A4): its line with "Turn on camera" is open, and what a failed open said
    let talkingAsk = false;
    let talkingNote = '';
    let lastState = null;
    let tilesTimer = null;
    // The read at the answer's `changesAtMs` (changeReadDelayMs())
    let changeTimer = null;
    // F3: the tables part (lounge_tables.js), made with the card
    let tables = null;
    // The table the video is at: the person tapped it and the round's camera does not go out now (its plan wins)
    const tableOfVideo = () => (context?.video?.()?.loungeStatus?.()?.roundCamera === true ? null : (tables?.videoTable() ?? null));

    // Every text by its literal key (CompeteTextsTest checks each one against the panel's texts and every locale)
    const refusalText = (reason) => {
        switch (reason) {
            case 'still_solving': return context.t('lounge_refused_still_solving');
            case 'closed': return context.t('lounge_refused_closed');
            case 'taken_out': return context.t('lounge_refused_taken_out');
            case 'not_in_room': return context.t('lounge_refused_not_in_room');
            case 'chat_closed': return context.t('lounge_refused_chat_closed');
            case 'too_soon': return context.t('lounge_refused_too_soon');
            case 'empty': return context.t('lounge_refused_empty');
            case 'too_long': return context.t('lounge_refused_too_long');
            case 'own': return context.t('lounge_refused_own');
            case 'not_found': return context.t('lounge_refused_not_found');
            case 'taken': return context.t('lounge_refused_taken');
            case 'no_lounge': return context.t('lounge_refused_no_lounge');
            case 'too_many': return context.t('lounge_refused_too_many');
            case 'guest': return context.t('lounge_refused_guest');
            case 'solved_ahead': return context.t('lounge_refused_solved_ahead');
            case 'camera_waits': return context.t('lounge_camera_waits');
            case 'camera_stopped': return context.t('lounge_refused_camera_stopped');
            case 'hands_only': return context.t('lounge_refused_hands_only');
            case 'not_camera_device': return context.t('lounge_refused_not_camera_device');
            default: return context.t('lounge_refused');
        }
    };
    const actionText = (kind) => {
        switch (kind) {
            case 'delete': return context.t('lounge_delete');
            case 'report': return context.t('lounge_report');
            case 'block': return context.t('lounge_block');
            default: return context.t('lounge_hide');
        }
    };
    const cameraNoteText = (camera) => {
        switch (camera) {
            case 'solved_ahead': return context.t('lounge_camera_solved_ahead', { round: answer.me.cameraStaysOff });
            case 'waits': return context.t('lounge_camera_waits');
            case 'stopped': return context.t('lounge_camera_stopped');
            // A simple timer's talking camera: what it means stays said while it is on (A4)
            case 'on':
                if (cameraLine !== '') {
                    return cameraLine;
                }

                if (talkingCamera()?.needed !== true) {
                    return '';
                }

                return talkingCamera()?.live === true ? context.t('lounge_talking_camera_on') : talkingNote;
            // The round they solved in advance is over: nothing turns their camera on but their own tap (`me.cameraAgain`)
            case 'off':
                // A simple timer's talking camera the browser did not open (A4)
                if (talkingNote !== '') {
                    return talkingNote;
                }

                return answer?.me?.cameraAgain === true && !cameraTapped ? context.t('lounge_camera_again') : '';
            default: return '';
        }
    };
    const videoText = (state) => {
        if (settingUp && (state === 'away' || state === 'none') && answer?.me?.video === true) {
            return context.t('lounge_video_setting_up');
        }

        switch (state) {
            case 'down': return context.t('lounge_video_down');
            case 'mic_refused': return context.t('lounge_video_mic_refused');
            case 'away': return context.t('lounge_video_away');
            default: return context.t('lounge_video_none');
        }
    };

    const tabText = (name) => {
        switch (name) {
            case 'speaker': return context.t('lounge_tab_speaker');
            case 'wall': return context.t('lounge_tab_wall');
            default: return context.t('lounge_tab_everyone');
        }
    };
    const emptyTilesText = (name) => {
        // Said once: the camera's own line, right above, says why nobody is seen yet
        if (ownCamera() === 'waits') {
            return '';
        }

        switch (name) {
            case 'speaker': return context.t('lounge_tiles_empty_speaker');
            case 'wall': return context.t('lounge_tiles_empty_wall');
            default: return context.t('lounge_tiles_empty_everyone');
        }
    };

    const build = () => {
        const doc = element.ownerDocument;
        const make = (tag, className, text = null) => {
            const node = doc.createElement(tag);
            node.className = className;

            if (text !== null) {
                node.textContent = text;
            }

            return node;
        };

        const card = make('section', 'compete-lounge');
        // "Join the talk" in the window after Done: inside that tap (the gesture a phone wants for sound and microphone)
        card.addEventListener(TALK_EVENT, () => joinTalk());
        const title = make('h2', 'compete-lounge__title', context.t('lounge_title'));
        const line = make('p', 'compete-lounge__line');
        line.setAttribute('role', 'status');

        const voice = make('div', 'compete-lounge__voice');
        // Outlined like the other controls (a solid red Microphone read as "danger / do this now"), solid only while on
        const mic = make('button', 'btn btn-outline-primary btn-sm compete-lounge__mic');
        mic.type = 'button';
        mic.addEventListener('click', () => micPressed());
        const hand = make('button', 'btn btn-outline-secondary btn-sm compete-lounge__hand');
        hand.type = 'button';
        hand.addEventListener('click', () => handPressed());
        const hearSwitch = make('button', 'btn btn-link btn-sm compete-lounge__hear');
        hearSwitch.type = 'button';
        hearSwitch.addEventListener('click', () => {
            hear = !hear;
            saveSetting(storage, 'hearTalk', hear);
            draw();
        });
        const videoLine = make('p', 'compete-lounge__video small mb-0');
        const retry = make('button', 'btn btn-link btn-sm p-0 compete-lounge__retry', context.t('lounge_retry'));
        retry.type = 'button';
        retry.addEventListener('click', () => {
            retryWanted = true;
            context.video?.()?.retryVideo?.();
            context.video?.()?.retryLoungeMicrophone?.();
            micRetried();
        });
        // F2: the person's camera for the lounge, and one line about it (a host's stop, "as it was")
        const camera = make('button', 'btn btn-outline-primary btn-sm compete-lounge__camera');
        camera.type = 'button';
        camera.addEventListener('click', () => cameraPressed());
        const cameraNote = make('p', 'small mb-0 compete-lounge__camera-line');
        cameraNote.setAttribute('role', 'status');
        voice.append(mic, hand, camera, hearSwitch, videoLine, retry);
        // A simple timer's Camera (A4): what it means, then the browser's question only on "Turn on camera"
        const cameraAsk = make('div', 'compete-lounge__camera-ask');
        cameraAsk.setAttribute('role', 'group');
        cameraAsk.hidden = true;
        const cameraAskLine = make('p', 'small mb-2', context.t('lounge_talking_camera_ask'));
        const cameraAskYes = make('button', 'btn btn-primary btn-sm me-2', context.t('lounge_talking_camera_yes'));
        cameraAskYes.type = 'button';
        cameraAskYes.addEventListener('click', () => talkingCameraYes());
        const cameraAskNo = make('button', 'btn btn-outline-secondary btn-sm', context.t('lounge_talking_camera_no'));
        cameraAskNo.type = 'button';
        cameraAskNo.addEventListener('click', () => talkingCameraNo());
        cameraAsk.append(cameraAskLine, cameraAskYes, cameraAskNo);

        // F2: the cameras - views, one page of tiles, the pager
        const cameras = make('div', 'compete-lounge__cameras');
        const tabs = make('div', 'compete-lounge__tabs');
        tabs.setAttribute('role', 'group');
        tabs.setAttribute('aria-label', context.t('lounge_cameras_title'));
        const tabButtons = new Map();

        for (const name of TABS) {
            const button = make('button', 'btn btn-sm compete-lounge__tab', tabText(name));
            button.type = 'button';
            button.setAttribute('data-lounge-tab', name);
            button.addEventListener('click', () => {
                if (tab !== name) {
                    tab = name;
                    page = 0;
                    spotlight = null;
                    draw();
                }
            });
            tabButtons.set(name, button);
            tabs.append(button);
        }

        const grid = make('ul', 'compete-lounge__tiles list-unstyled');
        const empty = make('p', 'small mb-0 compete-lounge__tiles-empty');
        // The line carries no more than the voices (voices_first.js): why names stand where pictures were
        const away = make('p', 'small mb-1 compete-lounge__tiles-away', context.t('lounge_pictures_away'));
        away.setAttribute('role', 'status');
        away.hidden = true;
        const pager = make('div', 'compete-lounge__pager');
        const previous = make('button', 'btn btn-link btn-sm compete-lounge__previous', context.t('lounge_page_previous'));
        previous.type = 'button';
        previous.addEventListener('click', () => {
            page = Math.max(0, page - 1);
            draw();
        });
        const pageText = make('span', 'small compete-lounge__page');
        const next = make('button', 'btn btn-link btn-sm compete-lounge__next', context.t('lounge_page_next'));
        next.type = 'button';
        next.addEventListener('click', () => {
            page += 1;
            draw();
        });
        pager.append(previous, pageText, next);
        cameras.append(tabs, away, grid, empty, pager);

        const openChat = make('button', 'btn btn-outline-primary btn-sm compete-lounge__open');
        openChat.type = 'button';
        openChat.addEventListener('click', () => {
            if (!box.open) {
                // One sheet at a time: "Message the hosts" goes (its own close listener keeps the typed text)
                for (const sheet of element.ownerDocument.querySelectorAll?.('dialog.compete-messages__box[open]') ?? []) {
                    sheet.close();
                }

                box.show();
                text.focus?.();
            }
        });

        // A non-modal <dialog>: Android's system Back closes it (native_overlay_controller.js), the typed text stays
        const box = make('dialog', 'compete-lounge__box');
        box.setAttribute('aria-label', context.t('lounge_chat_title'));
        const boxTitle = make('h3', 'compete-lounge__box-title', context.t('lounge_chat_title'));
        const list = make('ol', 'compete-lounge__lines list-unstyled');
        list.setAttribute('aria-live', 'polite');
        const form = make('form', 'compete-lounge__form');
        const label = make('label', 'visually-hidden', context.t('lounge_text_label'));
        label.htmlFor = 'compete-lounge-text';
        const text = make('textarea', 'form-control form-control-sm');
        text.id = 'compete-lounge-text';
        text.rows = 2;
        text.maxLength = MAX_TEXT;
        const counter = make('span', 'small compete-lounge__count');
        text.addEventListener('input', () => drawCounter());
        const send = make('button', 'btn btn-primary btn-sm', context.t('lounge_send'));
        send.type = 'submit';
        const close = make('button', 'btn btn-link btn-sm', context.t('lounge_close'));
        close.type = 'button';
        close.addEventListener('click', () => {
            box.close();
            // A closed lounge's card goes with its last open chat
            draw();
        });
        const refusal = make('p', 'small mb-0 compete-lounge__said');
        refusal.setAttribute('role', 'status');
        // Why there is no Send box (taken out, banned, the lounge closed): the lines read so far stay above it
        const outside = make('p', 'small mb-1 compete-lounge__outside');
        outside.hidden = true;
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            sendLine();
        });
        form.append(outside, label, text, counter, send, close, refusal);
        box.append(boxTitle, list, form);

        // F3: the tables (lounge_tables.js) - under the hall's cameras, above its chat
        tables = createLoungeTables({
            doc,
            // The page's own function (an arrow - compete_controller.js): the keys are checked in lounge_tables.js (CompeteTextsTest)
            t: context.t,
            api: context.api,
            personName: (id) => people?.personById?.(id)?.name ?? null,
            changed: ({ atOnce = false } = {}) => {
                if (atOnce) {
                    venueWanted();
                    venueReader?.readAtOnce();
                } else {
                    askVenue();
                }

                draw();
            },
            serverNow,
            newId: uuidv7,
            readerOptions,
            streamLive: () => context.streamLive?.() === true,
            timers: tileTimers,
        });

        // Who talks in the lounge now, also somebody whose camera nobody sees: words only, no status role - a screen reader
        // hears the person, not their name at every sentence
        const talking = make('p', 'small compete-lounge__talking');
        talking.hidden = true;
        const talkingNames = make('span', 'compete-lounge__talking-names');
        const talkingMore = make('span', 'compete-lounge__talking-more');
        talkingMore.setAttribute('aria-hidden', 'true');
        const talkingRest = make('span', 'visually-hidden');
        talking.append(talkingNames, talkingMore, talkingRest);

        card.append(title, line, voice, cameraAsk, cameraNote, talking, cameras, tables.element, openChat, box);
        element.replaceChildren(card);

        return {
            card, line, voice, mic, hand, hearSwitch, videoLine, retry, openChat, box, list, text, counter, send, refusal, outside,
            camera, cameraNote, cameraAsk, cameraAskYes, talking, talkingNames, talkingMore, talkingRest, cameras, tabs, tabButtons, away, grid, empty, pager, previous, pageText, next,
        };
    };

    const drawCounter = () => {
        const left = MAX_TEXT - parts.text.value.length;
        parts.counter.textContent = context.tc('lounge_chars_left', left);
    };

    // Standing on the stage (compete_video_page.js standsOnStage()): the stage's guest line is the one place to mute - the
    // lounge's own microphone, camera and Raise hand step aside; told at once when it changes, the video page may come later
    const onStage = () => {
        const videoPage = context.video?.() ?? null;

        if (videoPage !== stageWatched) {
            offStage?.();
            stageWatched = videoPage;
            offStage = videoPage?.onStageStanding?.(() => draw()) ?? null;
        }

        return videoPage?.standsOnStage?.() === true;
    };

    const listenToVoices = () => {
        const videoPage = context.video?.() ?? null;

        if (videoPage !== voicesWatched) {
            offVoices?.();
            talkers = [];
            voicesWatched = videoPage;
            offVoices = videoPage?.onVoices?.(({ lounge }) => {
                talkers = Array.isArray(lounge) ? lounge : [];
                drawTalking();
            }, { lounge: true }) ?? null;
        }
    };

    // The line's place is kept while somebody else's microphone is open: nothing under it moves with the voices
    const drawTalking = () => {
        if (parts === null) {
            return;
        }

        const me = String(context.participantId ?? '').toLowerCase();
        const open = (answer?.lounge?.voices ?? []).some((id) => String(id).toLowerCase() !== me);
        const names = talkers
            // "Hide this person" (this device) hides their name here too
            .filter(({ id }) => id !== null && !hidden.has(String(id).toLowerCase()))
            // By this viewer's `people` alone (masked, blocked: theirs) - whoever it does not know is not named
            .map(({ id }) => people?.personById?.(String(id).toLowerCase())?.name)
            .filter((name) => typeof name === 'string' && name !== '');
        parts.talking.hidden = parts.voice.hidden || !hear || tableOfVideo() !== null || (!open && names.length === 0);
        talkingNow = parts.talking.hidden ? [] : names;
        fitTalking();
    };

    // One line: as many whole names as fit, then "+1" for the rest - never a name cut away unsaid; a screen reader gets
    // them all. A single name wider than the line is the one that ends with "…"
    const fitTalking = () => {
        if (parts === null) {
            return;
        }

        const { talkingNames, talkingMore, talkingRest } = parts;
        let shown = talkingNow.length;

        do {
            const rest = talkingNow.slice(shown);
            talkingNames.textContent = shown === 0 ? '' : `${context.t('lounge_speaking_now')} ${talkingNow.slice(0, shown).join(', ')}`;
            talkingMore.textContent = rest.length === 0 ? '' : `+${rest.length}`;
            talkingRest.textContent = rest.length === 0 ? '' : `, ${rest.join(', ')}`;
            shown -= 1;
        } while (shown > 0 && talkingNames.scrollWidth > talkingNames.clientWidth);
    };

    const listenToPeople = () => {
        people = typeof context.people === 'function' ? context.people() : null;
        offPeople = people?.onChange?.(() => draw()) ?? null;
    };

    // Video down (video_reach.js) or none: no voices, the chat works on. `away`: no room of the day for this device (no
    // entry, a second screen) - only the chat
    const videoState = () => {
        const video = context.video?.() ?? null;
        const status = video?.loungeStatus?.() ?? null;

        if (status === null) {
            return 'none';
        }

        if (status.unreachable === true) {
            return 'down';
        }

        if (status.micError) {
            return 'mic_refused';
        }

        return status.inHall === true ? 'ok' : 'away';
    };

    const ownCamera = () => cameraView(answer, context?.device?.()?.id ?? null);

    const camerasStream = () => context?.camerasStream?.() ?? { live: false };
    // For who may be seen a stream silent for CAMERAS_SILENCE_MS is gone (the page's own streamLive() waits longer)
    const streamIsLive = () => camerasStream().live === true;

    const venueWanted = () => {
        lastWantedAtMs = now();
        wantedSinceMs ??= lastWantedAtMs;
    };

    const askVenue = () => {
        venueWanted();
        venueReader?.signal();
    };

    // Fail closed: what the answer lists may be somebody solving by now, and nothing newer comes
    // (without a live stream nothing says so: then an answer is trusted STALE_WITHOUT_STREAM_MS from its read)
    const camerasTrustedUntilMs = () => trustedUntilMs({
        wantedSinceMs,
        readAtMs: answerAsOfMs,
        stream: camerasStream(),
        away: awayFor,
    });
    const camerasAreStale = () => now() >= camerasTrustedUntilMs();
    const voicesAreStale = () => now() >= camerasTrustedUntilMs() + VOICES_TRUSTED_LONGER_MS;

    // Cameras that came since their answer are read for, not without end for one that keeps going and coming
    const confirming = new ConfirmingReads({ now, answerAgeMs: CONFIRM_AFTER_MS });

    const serverNow = () => {
        try {
            return context?.clock?.serverNow?.() ?? now();
        } catch (e) {
            // The page's clock - else this device's
            return now();
        }
    };

    // The video follows the server's answer: who may be heard, whether this page plays them, whether this person speaks
    const syncVideo = (leaving = false) => {
        const video = context?.video?.() ?? null;

        if (video === null || typeof video.lounge !== 'function') {
            return;
        }

        const lounge = answer?.lounge ?? null;
        const view = ownVoiceView();
        const inside = !leaving && lounge !== null && lounge.open === true && view.state !== 'off' && view.state !== 'chat_only';
        const showCamera = inside && ownCamera() === 'on';
        toldStale = inside && camerasAreStale();
        toldSilent = inside && voicesAreStale();
        // F3: at a table (only after the person's own tap) the video is there instead of the hall - whom the server lists
        // at that table for this viewer; too old an answer = the hosts alone, as in the hall
        const table = inside ? tableOfVideo() : null;
        const own = answer?.me?.table ?? null;

        if (table !== null && own !== null) {
            video.lounge({
                voices: toldSilent ? [EVERY_HOST] : (Array.isArray(own.voices) ? own.voices : [EVERY_HOST]),
                hear: true,
                speak: tables.micOn(),
                speakAsOfMs: answerAsOfMs,
                onHallJoined: () => askVenue(),
                cameras: toldStale ? [EVERY_HOST] : (Array.isArray(own.cameras) ? own.cameras : [EVERY_HOST]),
                cameraConnections: cameraConnections(answer),
                camerasAsOfMs,
                showCamera,
                cameraAsOfMs: answerAsOfMs,
                tiles: toldStale ? [] : shownTiles,
                owns: true,
                table,
                onTableRefused: (refusedTable, code) => {
                    tables?.refused(refusedTable, code);
                    askVenue();
                },
            });

            return;
        }

        video.lounge({
            // ... the hosts alone once the answer is too old: whoever it lists may be solving by now (as their cameras below)
            voices: Array.isArray(lounge?.heard) ? (toldSilent ? [EVERY_HOST] : lounge.heard) : null,
            hear: inside && hear,
            speak: inside && view.state === 'speaking',
            // A rejoined hall publishes nothing on an answer from before it (compete_video_runtime.js speaksNow())
            speakAsOfMs: answerAsOfMs,
            onHallJoined: leaving ? null : () => askVenue(),
            // F2: whose camera the session reports, this person's camera for the lounge (as of the same read), the tiles
            // (too old an answer = no participant's - the hosts' stay: the stage shows them too; null would lift the filter)
            cameras: inside ? (toldStale ? [EVERY_HOST] : sessionCameras(answer, (id) => people?.personById?.(id)?.video ?? null)) : null,
            cameraConnections: inside ? cameraConnections(answer) : null,
            // ... as of when: the list speaks for no camera that came since
            camerasAsOfMs,
            showCamera,
            cameraAsOfMs: answerAsOfMs,
            tiles: inside && !toldStale ? shownTiles : [],
            owns: inside,
        });
    };

    const voice = async (action) => {
        if (busy) {
            return;
        }

        busy = true;
        said = '';
        draw();
        const read = await context.api.loungeVoice({ action });
        busy = false;
        const data = read?.kind === 'ok' ? read.data : null;

        if (data === null) {
            said = context.t('lounge_offline');
        } else if (data.done === false) {
            said = refusalText(data.refused);
        }

        askVenue();
        draw();
        talkAfterBusy();
    };

    // The microphone stopped while the page was away a long while (compete_video_runtime.js pageAway()), the voice still
    // open on the server: shown off, and the one tap opens it again - nothing is asked of the server
    const micHeld = () => context.video?.()?.loungeStatus?.()?.micHeld === true;

    // One tap may open this person's microphone now - the Microphone button's own rule: shown (an open lounge they may be
    // in, with video of theirs today; not Hands only, not in line, not at a table), enabled (the video reachable) and off
    // (or held: shown off). A request on its way (`busy`) does not count - it is over in a moment and joinTalk() waits
    const talkReady = () => {
        const lounge = answer?.lounge ?? null;
        const view = ownVoiceView();
        const inside = lounge !== null && lounge.open === true && view.state !== 'off' && view.state !== 'chat_only';

        return inside
            && (view.state === 'free' || (view.state === 'speaking' && micHeld()))
            && videoState() === 'ok'
            && tableOfVideo() === null;
    };

    // "Join the talk" (the window after Done, TALK_EVENT): the microphone on, never off - asked again by the rule above at
    // the moment of the tap, nothing when it no longer holds (the person lands in the lounge and sees why)
    const joinTalk = () => {
        if (parts === null) {
            return;
        }

        if (busy) {
            talkWanted = true;

            return;
        }

        talkWanted = false;

        if (!talkReady()) {
            return;
        }

        if (ownVoiceView().state === 'speaking') {
            context.video?.()?.resumeLoungeMicrophone?.();
            draw();

            return;
        }

        voice('open');
    };

    const talkAfterBusy = () => {
        if (talkWanted && !busy) {
            joinTalk();
        }

        // A refused microphone's place, given back once the request on its way is over - and Try again's ask after it
        closeRefusedVoice();
        micRetried();
    };
    const micPressed = () => {
        if (ownVoiceView().state === 'speaking' && micHeld()) {
            context.video?.()?.resumeLoungeMicrophone?.();
            draw();

            return;
        }

        reopenOwed = false;
        voice(ownVoiceView().state === 'speaking' ? 'stop' : 'open');
    };
    const handPressed = () => {
        reopenOwed = false;
        voice(ownVoiceView().state === 'in_line' ? 'stop' : 'hand');
    };

    // F2: the person's camera for the lounge - the server decides; `auto` = "camera as it was" (asked once, by itself)
    const camera = async (action, { auto = false } = {}) => {
        if (busy) {
            return;
        }

        busy = true;
        said = '';
        draw();
        const read = await context.api.loungeCamera({ action, deviceId: context.device?.()?.id ?? null });
        busy = false;
        const data = read?.kind === 'ok' ? read.data : null;

        if (auto && data?.done !== true) {
            autoCameraRefused = true;
        }

        if (data === null) {
            said = auto ? '' : context.t('lounge_offline');
        } else if (data.done === false) {
            said = auto ? '' : refusalText(data.refused);
        } else if (auto && data.status === 'on' && storage?.getItem?.(CAMERA_TOLD_KEY) !== '1') {
            // Said once on this device: what their camera shows now
            cameraLine = context.t('lounge_camera_as_it_was');
            // The lounge is behind the result's window right then: said over the page too
            context.notify?.(cameraLine, 'info');

            try {
                storage?.setItem?.(CAMERA_TOLD_KEY, '1');
            } catch (e) {
                // A private window: said again next time
            }
        }

        askVenue();
        draw();
        talkAfterBusy();
    };

    // A simple timer's talking camera (venue-parts.md §3 "As built: A4", talking_camera.js): no puzzle camera is open, so
    // Camera first says what it means and asks the browser only on "Turn on camera" - never before
    const talkingCamera = () => {
        try {
            return context?.video?.()?.talkingCamera?.() ?? null;
        } catch (e) {
            return null;
        }
    };

    // Shown on the server and sending from here: a simple timer's camera shown before a reload is not open on this page -
    // its button offers to turn it on (the tap opens it again), never "Turn my camera off" over a closed lens
    const cameraSendsHere = () => {
        const talking = talkingCamera();

        return ownCamera() === 'on' && !(talking?.needed === true && talking.live !== true);
    };

    const cameraPressed = () => {
        const on = !cameraSendsHere();
        cameraLine = '';
        cameraTapped = true;
        talkingNote = '';

        if (on && talkingCamera()?.needed === true && talkingCamera()?.live !== true) {
            talkingAsk = true;
            draw();

            return;
        }

        if (!on) {
            context.video?.()?.stopTalkingCamera?.();
        }

        camera(on ? 'on' : 'off');
    };

    const talkingFailureText = (outcome) => {
        switch (outcome) {
            case 'denied': return context.t('lounge_talking_camera_denied');
            case 'none': return context.t('lounge_talking_camera_none');
            default: return context.t('lounge_talking_camera_failed');
        }
    };

    // "Turn on camera": the browser's own question comes now; only an open camera is told to the server
    const talkingCameraYes = async () => {
        talkingAsk = false;

        if (busy) {
            return;
        }

        busy = true;
        draw();
        const outcome = await (context.video?.()?.openTalkingCamera?.() ?? Promise.resolve('failed'));
        busy = false;

        if (outcome !== 'ok') {
            // Closed while the browser asked (the countdown, the page left): nothing went wrong to tell
            talkingNote = outcome === 'stopped' ? '' : talkingFailureText(outcome);
            draw();

            return;
        }

        camera('on');
    };

    const talkingCameraNo = () => {
        talkingAsk = false;
        draw();
    };

    // "Camera as it was": their puzzle camera still goes out as they come in - it stays on for the lounge, once per mount,
    // never over a host's stop or their own "off" (kept by the server, any device's), and only once their round ran
    // (`me.cameraAsItWas`: after their Done or the round's end - never while they wait for it, their puzzle would be on it
    // at GO). Refused, it is not used up: asked again once the server takes `cameraAsItWas` back and gives it anew - never
    // on every read, a refusal that stays (Hands only) would be asked for without end
    const cameraAsItWas = () => {
        if (autoCameraRefused && answer?.me?.cameraAsItWas !== true) {
            autoCameraRefused = false;
            autoCameraAsked = false;
        }

        if (busy || autoCameraAsked || answer?.me?.cameraAsItWas !== true || ownCamera() !== 'off') {
            return;
        }

        if (context.video?.()?.loungeStatus?.()?.publishing !== true) {
            return;
        }

        autoCameraAsked = true;
        camera('on', { auto: true });
    };

    // The tiles' elements: kept by key (a <video> moved or rebuilt would blink), made when a source first shows
    const tileNode = (source) => {
        const key = `${source.kind}:${source.id}`;
        let node = tileNodes.get(key);

        if (node === undefined) {
            const doc = element.ownerDocument;
            const item = doc.createElement('li');
            item.className = 'compete-lounge__tile';
            const button = doc.createElement('button');
            button.type = 'button';
            button.className = 'compete-lounge__tile-button';
            button.addEventListener('click', () => {
                spotlight = spotlight !== null && spotlight.kind === source.kind && spotlight.id === source.id ? null : { kind: source.kind, id: source.id };
                draw();
            });
            const videoElement = doc.createElement('video');
            videoElement.className = 'compete-lounge__tile-video';
            videoElement.muted = true;
            videoElement.autoplay = true;
            videoElement.playsInline = true;
            videoElement.setAttribute('playsinline', '');
            const caption = doc.createElement('span');
            caption.className = 'compete-lounge__tile-name';
            const picture = doc.createElement('img');
            picture.className = 'compete-lounge__tile-puzzle';
            picture.alt = '';
            picture.hidden = true;
            const speaking = doc.createElement('span');
            speaking.className = 'compete-lounge__tile-speaking';
            speaking.hidden = true;
            button.append(videoElement, picture, caption, speaking);
            item.append(button);
            node = { key, item, button, video: videoElement, caption, picture, speaking };
            tileNodes.set(key, node);
        }

        return node;
    };

    // The person's own camera as the others see it (ownLoungePicture()): a tile of its own, first, never a button and
    // never one of the runtime's tiles - without it "No cameras in the lounge yet" read as if theirs did not work
    let selfTile = null;
    const selfNode = (picture) => {
        if (picture === null) {
            if (selfTile !== null) {
                selfTile.video.srcObject = null;
                selfTile.track = null;
            }

            return null;
        }

        if (selfTile === null) {
            const doc = element.ownerDocument;
            const item = doc.createElement('li');
            item.className = 'compete-lounge__tile is-self';
            const frame = doc.createElement('div');
            frame.className = 'compete-lounge__tile-button';
            const videoElement = doc.createElement('video');
            videoElement.className = 'compete-lounge__tile-video';
            videoElement.muted = true;
            videoElement.autoplay = true;
            videoElement.playsInline = true;
            videoElement.setAttribute('playsinline', '');
            const caption = doc.createElement('span');
            caption.className = 'compete-lounge__tile-name';
            frame.append(videoElement, caption);
            item.append(frame);
            selfTile = { key: 'self', item, video: videoElement, caption, track: null };
        }

        if (selfTile.track !== picture.track) {
            selfTile.track = picture.track;
            const Stream = element.ownerDocument.defaultView?.MediaStream ?? globalThis.MediaStream;
            selfTile.video.srcObject = typeof Stream === 'function' ? new Stream([picture.track]) : null;
            selfTile.video.play?.()?.catch?.(() => {});
        }

        selfTile.video.className = picture.mirrored === true ? 'compete-lounge__tile-video is-mirrored' : 'compete-lounge__tile-video';
        selfTile.caption.textContent = context.t('lounge_tile_you');

        return selfTile;
    };

    const drawTiles = (inside) => {
        const stale = camerasAreStale();
        const available = inside && !stale ? (context.video?.()?.loungeCameras?.() ?? []) : [];
        const personOf = (id) => people?.personById?.(id) ?? null;
        const wall = tileSources(answer, 'wall', available, context.participantId ?? null, personOf);

        // No Puzzle wall to show: its view goes (and whoever looked at it is back on Everyone)
        if (tab === 'wall' && (!Array.isArray(answer?.wall) || answer.wall.length === 0)) {
            tab = 'everyone';
        }

        // Nobody's table is seen yet: no views to choose from (the tabs are hidden) - a host's camera in the lounge still shows
        if (ownCamera() === 'waits') {
            tab = 'everyone';
        }

        // F3: at a table the room is the table's - its cameras, the server's list for this viewer there
        const atTable = tableOfVideo();
        // "Hide this person" (this device) hides their tile too
        const sources = (atTable !== null
            ? tableSources(answer, available, personOf)
            : (tab === 'wall' ? wall : tileSources(answer, tab, available, context.participantId ?? null, personOf)))
            .filter((source) => source.kind !== 'participant' || !hidden.has(source.id));

        // A camera the server lists whose person `people` does not name yet: asked for (the chat's way) - its tile shows
        // meanwhile (by its video id), the name comes with that read
        if (inside && people !== null && typeof people.missedId === 'function' && typeof people.state === 'function' && people.state() !== 'loading') {
            [...(answer?.lounge?.cameras ?? []), ...(Array.isArray(answer?.wall) ? answer.wall : [])]
                .map((ref) => (typeof ref?.id === 'string' ? ref.id.toLowerCase() : null))
                .filter((id) => id !== null && id !== String(context.participantId ?? '').toLowerCase() && people.personById?.(id) === null)
                .forEach((id) => people.missedId(id));
        }
        const size = wide() ? PAGE_TILES_WIDE : PAGE_TILES_NARROW;
        const shown = pageOf(sources, page, size);
        page = shown.page;

        if (spotlight !== null && !sources.some((source) => source.kind === spotlight.kind && source.id === spotlight.id)) {
            spotlight = null;
        }

        // The Speaker view puts its first one in the spotlight unless one is picked
        const lead = spotlight ?? (tab === 'speaker' && shown.items.length > 0 ? { kind: shown.items[0].kind, id: shown.items[0].id } : null);
        const card = puzzleCard(lastState);
        const ownRound = lastState?.round?.id ?? null;
        const videoStatus = context.video?.()?.loungeStatus?.() ?? null;
        const withoutPicture = new Set(videoStatus?.withoutPicture ?? []);
        const nodes = [];
        const tiles = [];
        // Their own camera, first - in Everyone and at a table (the views their camera is in)
        const self = selfNode(inside && !stale && ownCamera() !== 'waits' && (tab === 'everyone' || atTable !== null) ? (context.video?.()?.ownLoungePicture?.() ?? null) : null);

        if (self !== null) {
            nodes.push(self);
        }

        for (const source of shown.items) {
            const node = tileNode(source);
            const high = lead !== null && lead.kind === source.kind && lead.id === source.id;
            const flag = flagOf(source.country);
            // Their picture did not come, tried again (compete_video_runtime.js watchPictures()): the name alone, in the middle
            node.item.className = `compete-lounge__tile${high ? ' is-spotlight' : ''}${withoutPicture.has(source.identity) ? ' is-without-picture' : ''}`;
            node.button.setAttribute('aria-pressed', high ? 'true' : 'false');
            node.caption.textContent = flag === '' ? source.name : `${flag} ${source.name}`;
            node.button.setAttribute('aria-label', source.name);
            // Their round's puzzle, only when it is the viewer's own round and the viewer's page shows its picture
            const pictureUrl = source.round !== null && source.round === ownRound && card?.kind === 'puzzle' ? card.imageUrl : null;
            node.picture.hidden = pictureUrl === null;

            if (pictureUrl !== null && node.picture.getAttribute('src') !== pictureUrl) {
                node.picture.setAttribute('src', pictureUrl);
            }

            node.speaking.hidden = !source.speaking;
            node.speaking.textContent = source.speaking ? context.t('lounge_tile_speaking') : '';
            nodes.push(node);
            tiles.push({ key: node.key, identity: source.identity, element: node.video, high });
        }

        // Only a changed order touches the grid (a <video> taken out of the page pauses)
        const order = nodes.map((node) => node.key).join('|');

        if (order !== tilesOrder) {
            tilesOrder = order;
            parts.grid.replaceChildren(...nodes.map((node) => node.item));
            nodes.forEach((node) => node.video.play?.()?.catch?.(() => {}));
        }

        // Elements of sources gone: forgotten
        const keys = new Set(nodes.map((node) => node.key));

        for (const key of [...tileNodes.keys()]) {
            if (!keys.has(key)) {
                tileNodes.delete(key);
            }
        }

        const same = tiles.length === shownTiles.length && tiles.every((tile, index) => tile.key === shownTiles[index].key && tile.high === shownTiles[index].high && tile.identity === shownTiles[index].identity);
        shownTiles = same ? shownTiles : tiles;

        parts.cameras.hidden = !inside;
        parts.tabButtons.get('wall').hidden = !Array.isArray(answer?.wall) || answer.wall.length === 0;

        for (const [name, button] of parts.tabButtons) {
            button.setAttribute('aria-pressed', name === tab ? 'true' : 'false');
        }

        parts.away.hidden = !inside || tiles.length === 0 || videoStatus?.picturesAway !== true;
        parts.empty.hidden = !inside || sources.length > 0 || self !== null;
        parts.empty.textContent = sources.length > 0 ? '' : (stale ? context.t('lounge_offline') : emptyTilesText(tab));
        parts.pager.hidden = shown.pages < 2;
        parts.pageText.textContent = context.t('lounge_page', { page: shown.page + 1, pages: shown.pages });
        parts.previous.disabled = shown.page === 0;
        parts.next.disabled = shown.page >= shown.pages - 1;
    };

    const sendLine = async () => {
        const value = parts.text.value.trim();

        if (value === '' || busy || ownVoiceView().state === 'off') {
            return;
        }

        busy = true;
        parts.refusal.textContent = '';
        const read = await context.api.loungeSend({ id: uuidv7(), text: value });
        busy = false;
        const data = read?.kind === 'ok' ? read.data : null;

        if (data?.done === true) {
            parts.text.value = '';
            drawCounter();
            chatReader?.signal();
        } else {
            parts.refusal.textContent = data === null
                ? context.t('lounge_offline')
                : (refusalText(data.refused));

            // Not in any more (taken out, banned, closed, solving again): the venue knows why - the Send box goes
            if (['taken_out', 'closed', 'still_solving'].includes(data?.refused)) {
                askVenue();
            }
        }

        talkAfterBusy();
    };

    // "Block" asks first, in the line itself (the id of the line asking, null = none)
    let confirmingBlock = null;

    const block = async (line) => {
        confirmingBlock = null;
        const read = await context.api.loungeBlock({ id: line.id, csrfToken: blockToken ?? '' });
        const data = read?.kind === 'ok' ? read.data : null;

        if (data?.done === true) {
            // Their lines go at once; their name, voice, hand and camera with the next read of people and the venue
            for (const [id, message] of messages) {
                if (message.from === line.from) {
                    messages.delete(id);
                }
            }

            parts.refusal.textContent = `${context.t('lounge_blocked')} ${context.t('lounge_block_undo')}`;
            people?.changed?.();
            askVenue();
        } else {
            parts.refusal.textContent = data === null ? context.t('lounge_offline') : refusalText(data.refused);
        }

        chatReader?.signal();
        draw();
    };

    const lineAction = async (kind, line) => {
        if (kind === 'hide') {
            hidden.add(line.from);
            saveHidden(storage, hidden);
            draw();

            return;
        }

        if (kind === 'block') {
            confirmingBlock = line.id;
            draw();

            return;
        }

        const read = kind === 'delete' ? await context.api.loungeDelete({ id: line.id }) : await context.api.loungeReport({ id: line.id });
        const data = read?.kind === 'ok' ? read.data : null;

        if (data?.done === true && kind === 'delete') {
            messages.delete(line.id);
        }

        if (data?.done === true) {
            parts.refusal.textContent = kind === 'report'
                ? (data.already === true ? context.t('lounge_already_reported') : context.t('lounge_reported'))
                : '';
        } else {
            parts.refusal.textContent = data === null ? context.t('lounge_offline') : refusalText(data.refused);
        }

        chatReader?.signal();
        draw();
    };

    // Which actions a line offers: one's own Delete; somebody else's Report, Block (the link's own signed-in player, a
    // writer with an account) and "Hide this person" (this device - the only one for a guest's line)
    const actionsOf = (line) => {
        if (line.host) {
            return [];
        }

        if (line.own) {
            return ['delete'];
        }

        return blockToken !== null && line.account ? ['report', 'block', 'hide'] : ['report', 'hide'];
    };

    const lineElement = (line) => {
        const doc = element.ownerDocument;
        const item = doc.createElement('li');
        item.className = `compete-lounge__line-item${line.own ? ' is-own' : ''}${line.host ? ' is-host' : ''}`;
        const who = doc.createElement('strong');
        who.className = 'compete-lounge__who';
        who.textContent = line.host ? context.t('lounge_host') : (line.own ? context.t('lounge_you') : line.name);
        const words = doc.createElement('span');
        words.className = 'compete-lounge__words';
        // Typed text: never HTML
        words.textContent = line.text;
        item.append(who, doc.createTextNode(' '), words);

        if (confirmingBlock === line.id) {
            const ask = doc.createElement('span');
            ask.className = 'compete-lounge__block-ask d-block small mt-1';
            ask.setAttribute('role', 'group');
            const question = doc.createElement('span');
            question.textContent = context.t('lounge_block_confirm', { name: line.name });
            const yes = doc.createElement('button');
            yes.type = 'button';
            yes.className = 'btn btn-outline-danger btn-sm ms-2 compete-lounge__block-yes';
            yes.textContent = context.t('lounge_block_yes');
            yes.addEventListener('click', () => block(line));
            const no = doc.createElement('button');
            no.type = 'button';
            no.className = 'btn btn-link btn-sm compete-lounge__block-no';
            no.textContent = context.t('lounge_block_cancel');
            no.addEventListener('click', () => {
                confirmingBlock = null;
                draw();
            });
            ask.append(question, yes, no);
            item.append(ask);

            return item;
        }

        for (const kind of actionsOf(line)) {
            const button = doc.createElement('button');
            button.type = 'button';
            button.className = `btn btn-link btn-sm p-0 ms-2 compete-lounge__${kind}`;
            button.textContent = actionText(kind);
            button.addEventListener('click', () => lineAction(kind, line));
            item.append(button);
        }

        return item;
    };

    const draw = () => {
        if (element === null || parts === null) {
            return;
        }

        const lounge = answer?.lounge ?? null;
        const view = ownVoiceView();
        const video = videoState();
        const down = video !== 'ok';
        // The browser refused the microphone (or it could not be published): nobody hears this page, whatever the
        // server says - the line is the failure with Try again alone, the button never looks on
        const micRefused = video === 'mic_refused';
        const standing = onStage();
        listenToVoices();

        let line = '';

        if (failing && answer === null) {
            line = context.t('lounge_offline');
        } else if (lounge === null) {
            line = answer === null ? context.t('lounge_loading') : '';
        } else if (view.state === 'off') {
            line = refusalText(view.reason);
        } else if (view.state === 'chat_only') {
            line = answer.me.roundVideo === true ? context.t('lounge_chat_only_here') : context.t('lounge_chat_only');
        } else if (standing) {
            // Their microphone is the stage's now: one short line instead of the lounge's own buttons
            line = context.t('lounge_on_stage');
        } else if (view.state === 'speaking' && micRefused) {
            // Said by the video line (lounge_video_mic_refused) with Try again
            line = '';
        } else if (view.state === 'speaking' && micHeld()) {
            line = context.t('lounge_mic_held');
        } else if (view.state === 'speaking') {
            line = context.t('lounge_speaking');
        } else if (view.state === 'in_line') {
            line = context.tc('lounge_in_line', view.place);
        } else if (view.state === 'forced') {
            line = context.t('lounge_hands_only');
        } else if (lounge.voices.length >= VOICES_COUNTED_FROM) {
            // "0 of 12 microphones open" meant nothing to anybody while it was low - said only once it matters
            line = context.tc('lounge_voices', lounge.voices.length, { max: lounge.maxVoices });
        }

        parts.line.textContent = said !== '' ? `${line} ${said}` : line;
        // A closed lounge is not a box that says "nothing here" on the lobby: the card waits hidden until it opens. Its
        // chat ends with it (the server refuses every line) - but a chat box open when it closed stays, with the lines
        // read and the calm line why there is no Send box, until the person closes it
        parts.card.hidden = lounge === null || (view.state === 'off' && view.reason === 'closed' && parts.box.open !== true);
        // Why this person may not be in now (closed, taken_out = also a ban, still_solving), '' while the lounge lets them
        // in - the result window's "Go to the lounge" reads it (result_panel.js openLounge())
        parts.card.setAttribute('data-lounge-out', view.state === 'off' ? String(view.reason ?? 'off') : '');
        const inside = lounge !== null && lounge.open === true && view.state !== 'off' && view.state !== 'chat_only';
        parts.voice.hidden = !inside;
        parts.openChat.hidden = lounge === null || view.state === 'off';
        const micOn = view.state === 'speaking' && !micHeld() && !micRefused;
        const micIcon = element.ownerDocument.createElement('i');
        micIcon.className = `bi ${micOn ? 'bi-mic-fill' : 'bi-mic-mute'} me-1`;
        micIcon.setAttribute('aria-hidden', 'true');
        const micWords = element.ownerDocument.createElement('span');
        micWords.textContent = micOn ? context.t('lounge_mic_stop') : context.t('lounge_mic');
        parts.mic.replaceChildren(micIcon, micWords);
        parts.mic.className = `btn ${micOn ? 'btn-primary' : 'btn-outline-primary'} btn-sm compete-lounge__mic`;
        parts.mic.setAttribute('aria-pressed', micOn ? 'true' : 'false');
        parts.mic.disabled = busy || down;
        parts.mic.hidden = view.state === 'forced' || view.state === 'in_line';
        parts.hand.textContent = view.state === 'in_line' ? context.t('lounge_hand_down') : context.t('lounge_hand');
        parts.hand.disabled = busy || down;
        parts.hand.hidden = view.state === 'speaking';
        parts.hearSwitch.textContent = hear ? context.t('lounge_hear_off') : context.t('lounge_hear_on');
        parts.hearSwitch.setAttribute('aria-pressed', hear ? 'true' : 'false');
        parts.videoLine.textContent = down ? videoText(video) : '';
        parts.retry.hidden = video !== 'down' && video !== 'mic_refused';
        parts.openChat.textContent = context.t('lounge_open_chat');

        const chat = chatView(messages, {
            person: (id) => people?.personById?.(id) ?? null,
            self: context.participantId ?? null,
            hidden,
        });
        parts.list.replaceChildren(...chat.lines.map(lineElement));

        if (chat.lines.length === 0) {
            const empty = element.ownerDocument.createElement('li');
            empty.className = 'compete-lounge__empty small';
            empty.textContent = context.t('lounge_chat_empty');
            parts.list.append(empty);
        }

        const closed = lounge?.chat === 'closed';
        parts.text.disabled = closed;
        parts.send.disabled = closed;
        parts.text.placeholder = closed ? context.t('lounge_refused_chat_closed') : '';
        drawCounter();

        // The venue read says they may not be in any more (taken out, banned, the lounge closed): the server would
        // refuse every line - no Send box, the lines already read stay, one calm line says why (the box may be open)
        const out = view.state === 'off';
        parts.text.hidden = out;
        parts.counter.hidden = out;
        parts.send.hidden = out;
        parts.outside.hidden = !out;
        parts.outside.textContent = out ? refusalText(view.reason) : '';

        if (people !== null && typeof people.missedId === 'function' && typeof people.state === 'function' && people.state() !== 'loading') {
            chat.unknownIds.forEach((id) => people.missedId(id));
        }

        // F2: the camera - a calm line instead of the button after a host's stop; nothing of it without video (chat only)
        const camera = ownCamera();
        // Only the device that holds the camera in the hall has the control (a phone that only has the clock, not
        // entered: no button, on or off - the server refuses it: `not_camera_device`)
        const holdsCamera = context.video?.()?.loungeStatus?.()?.canShowCamera === true;
        parts.camera.hidden = !['on', 'off'].includes(camera) || !holdsCamera;
        parts.camera.textContent = cameraSendsHere() ? context.t('lounge_camera_off') : context.t('lounge_camera_on');
        parts.camera.setAttribute('aria-pressed', cameraSendsHere() ? 'true' : 'false');
        parts.camera.disabled = busy || down;
        parts.cameraNote.textContent = cameraNoteText(camera);

        // F3: the tables - shown to whoever may be in the lounge (a table without video is a chat); at a table the hall's
        // microphone, hand and camera views step aside: the table has its own microphone, its room is the video's
        const tablesShown = view.state !== 'off' && lounge !== null && lounge.open === true;

        if (tables !== null) {
            const status = context.video?.()?.loungeStatus?.() ?? {};
            // Tapped and on its way: the table's room is not joined yet, but this device has a part in it. The walk of
            // 2026-12-20 said "No video now" through every move (the room joined is `inHall`): not joined yet is no video down
            const movingToTable = tableOfVideo() !== null && status.inHall !== true && status.videoRole === true;
            tables.update(tablesShown ? answer : null, {
                // No video (the server away, none on this device), chat only, or the round's camera goes out (Get ready):
                // the table is a chat
                down: video === 'down' || video === 'none' || (video === 'away' && !movingToTable)
                    || view.state === 'chat_only' || status.roundCamera === true,
                // A host in the table's room: "A moderator is here" also before the venue read says so
                moderatorHere: (status.tableModerators ?? 0) > 0,
                moving: movingToTable,
                micRefused,
            });
            tables.element.hidden = !tablesShown;
        }

        const atTable = inside && tableOfVideo() !== null;
        // "Join the talk" in the result window (result_panel.js) is offered only while the Microphone button would open it
        // Standing on the stage: never "Join the talk" either - it would open the lounge's microphone behind the stage's Mute
        parts.card.setAttribute(TALK_ATTRIBUTE, talkReady() && !standing ? '1' : '');
        parts.mic.hidden = parts.mic.hidden || atTable || standing;
        parts.hand.hidden = parts.hand.hidden || atTable || standing;
        parts.camera.hidden = parts.camera.hidden || standing;
        parts.cameraNote.hidden = standing && camera !== 'waits';
        // A simple timer's Camera line (A4): only while the button it answers is there
        talkingAsk = talkingAsk && !parts.camera.hidden && !cameraSendsHere();
        parts.cameraAsk.hidden = !talkingAsk;
        parts.cameraAskYes.disabled = busy || down;
        parts.camera.hidden = parts.camera.hidden || talkingAsk;
        parts.tabs.hidden = atTable || camera === 'waits';
        drawTalking();
        confirmCameras();
        drawTiles(inside && !down);

        syncVideo();

        if (!micRefused) {
            // The refusal is over (Try again, the held microphone's tap): a new one gives the place back again
            refusedVoiceClosed = false;
            refusedStopFailedAt = null;
        } else if (refusedVoiceToClose()) {
            // After this draw (voice requests draw too); a request on its way: talkAfterBusy() asks again
            Promise.resolve().then(() => closeRefusedVoice());
        }
    };

    // The server holds the voice open (a place of MAX_OPEN, listed to everybody) while this page has no microphone to
    // publish (the hall's: a table's microphone is the page's own): the place goes back
    const refusedVoiceToClose = () => parts !== null
        && !refusedVoiceClosed
        && videoState() === 'mic_refused'
        && ownVoiceView().state === 'speaking'
        && tableOfVideo() === null
        && (refusedStopFailedAt === null || refusedStopFailedAt !== answerAsOfMs);

    // One `stop` per refusal, never a loop: handled once the server answered `done`; while another request is on its way
    // it waits (talkAfterBusy()), a failed one is sent again with a newer venue answer
    const closeRefusedVoice = async () => {
        if (busy || !refusedVoiceToClose()) {
            return;
        }

        busy = true;
        voiceGivenBackAtMs = now();
        reopenOwed = true;
        draw();
        const read = await context.api.loungeVoice({ action: 'stop' });
        busy = false;

        if (parts === null) {
            return;
        }

        const done = read?.kind === 'ok' && read.data?.done !== false;
        refusedVoiceClosed = done;
        refusedStopFailedAt = done ? null : answerAsOfMs;
        // Answered: only an answer read from now on knows it; not through: the voice is still open
        voiceGivenBackAtMs = done ? now() : null;
        reopenOwed = done;
        askVenue();
        draw();
        talkAfterBusy();
    };

    // "Try again" after a refused microphone (the runtime forgot the refusal): the voice this page gave back - its stop
    // answered, or still on its way: then right after it (talkAfterBusy()) - is asked for again by the Microphone
    // button's own rule, free = `open`, also while the cached answer still says "speaking"; Hands only or a line: the
    // person raises a hand. A voice still open on the server needs nothing: the runtime asks the browser again
    const micRetried = () => {
        if (!retryWanted || parts === null) {
            return;
        }

        if (busy) {
            draw();

            return;
        }

        retryWanted = false;
        const owed = reopenOwed;
        reopenOwed = false;

        if (owed && talkReady()) {
            voice('open');

            return;
        }

        draw();
    };

    // The person's voice by the answer - unless this page gave it back after that answer was read (closeRefusedVoice())
    const ownVoiceView = () => {
        const view = voiceView(answer);

        if (view.state === 'speaking' && voiceGivenBackAtMs !== null && (answerAsOfMs === null || answerAsOfMs <= voiceGivenBackAtMs)) {
            return { state: answer?.lounge?.handsForced ? 'forced' : 'free' };
        }

        return view;
    };

    // Nothing is sure to tell this page that a camera lapsed (its page silent for long) or that its own one did: while any
    // camera may be shown here, or its own camera or microphone is on, the answer is read again now and then
    const checkAnswer = () => {
        const shows = ownCamera() === 'on' || ownVoiceView().state === 'speaking'
            || (answer?.lounge?.cameras ?? []).length > 0 || (answer?.wall ?? []).length > 0;

        if (shows && wantedSinceMs === null && answerAsOfMs !== null && now() - answerAsOfMs >= checkAfterMs) {
            askVenue();
        }
    };

    // A listed camera that came since the answer waits for a newer one (one read, spread; CONFIRM_AFTER_MS later, so that
    // it is never an answer from before it) - the tick looks again
    const confirmCameras = () => {
        const waiting = answer === null ? [] : (context?.video?.()?.camerasWaiting?.() ?? []);

        if (waiting.length > 0 && confirming.ask(waiting, Math.max(lastWantedAtMs ?? -Infinity, readStartedAtMs ?? -Infinity)).due) {
            askVenue();
        }
    };

    const refreshTiles = () => {
        if (element === null || parts === null) {
            return;
        }

        const view = ownVoiceView();
        const lounge = answer?.lounge ?? null;
        const before = shownTiles;
        confirmCameras();
        drawTiles(lounge !== null && lounge.open === true && view.state !== 'off' && view.state !== 'chat_only' && videoState() === 'ok');

        // The video hears of it only when the tiles changed, or the answer became too old to trust
        if (shownTiles !== before || (camerasAreStale() && !toldStale) || (voicesAreStale() && !toldSilent)) {
            syncVideo();
        }
    };

    const takeChat = (read) => {
        if (read === null || typeof read !== 'object' || !Array.isArray(read.messages)) {
            return false;
        }

        for (const message of read.messages) {
            if (typeof message?.id === 'string' && Number.isInteger(message.seq) && typeof message.text === 'string') {
                messages.set(message.id, {
                    id: message.id,
                    from: typeof message.from === 'string' ? message.from.toLowerCase() : null,
                    host: message.host === true,
                    // The writer has an account: "Block" may be offered (never who it is)
                    account: message.account === true,
                    text: message.text,
                    seq: message.seq,
                });
            }
        }

        (Array.isArray(read.deleted) ? read.deleted : []).forEach((id) => messages.delete(id));
        const seqs = [...messages.values()].map((message) => message.seq);
        last = seqs.length > 0 ? Math.max(...seqs) : (Number.isInteger(read.last) ? read.last : last);

        // At most the last 200 lines are kept on the page
        if (messages.size > 200) {
            const kept = [...messages.values()].sort((a, b) => b.seq - a.seq).slice(0, 200);
            messages = new Map(kept.map((message) => [message.id, message]));
        }

        if (read.more === true) {
            chatReader?.signal();
        }

        return true;
    };

    // The answer changes by the clock alone at `changesAtMs` (the lounge opens, a scheduled start comes near): read then -
    // through the reader's signal(), spread like a signal from the server, whatever the live stream does
    const armChangeRead = () => {
        if (changeTimer !== null) {
            tileTimers.clear(changeTimer);
            changeTimer = null;
        }

        const delay = changeReadDelayMs(answer, serverNow());

        if (delay === null) {
            return;
        }

        changeTimer = tileTimers.set(() => {
            changeTimer = null;
            askVenue();
        }, delay);
    };

    const start = () => {
        listenToPeople();
        venueReader = new PacedReader({
            load: async () => {
                const startedAtMs = now();
                readStartedAtMs = startedAtMs;
                // A read that hangs counts like one that fails
                wantedSinceMs ??= startedAtMs;
                const read = await context.api.venue();

                // Anything else is a failed read: tried again
                return read?.kind === 'ok' && read.data !== null && typeof read.data === 'object' && 'lounge' in read.data ? { data: read.data, startedAtMs } : null;
            },
            onAnswer: (got) => {
                const read = got?.data ?? null;

                if (read !== null && typeof read === 'object' && 'lounge' in read) {
                    const before = voiceView(answer);
                    answer = read;
                    answerAsOfMs = got.startedAtMs;
                    camerasAsOfMs = got.startedAtMs - (Number.isFinite(read.ageMs) && read.ageMs >= 0 ? read.ageMs : ANSWER_AGE_MAX_MS);
                    checkAfterMs = CHECK_MS + random() * CHECK_SPREAD_MS;
                    failing = false;
                    // Asked for again after this read began: a newer one is still wanted
                    wantedSinceMs = lastWantedAtMs !== null && lastWantedAtMs > got.startedAtMs ? lastWantedAtMs : null;

                    if (awayFor !== null && got.startedAtMs >= awayFor.atMs) {
                        awayFor = null;
                    }

                    // Let back in ("Only take out" ended, a ban lifted): the room the server took them out of is joined
                    // again - no reload (a link already in the room ignores it)
                    if (before.state === 'off' && before.reason === 'taken_out' && voiceView(answer).state !== 'off') {
                        context.video?.()?.retryVideo?.();
                    }

                    cameraAsItWas();
                    armChangeRead();
                } else {
                    failing = true;
                }

                draw();
            },
            streamLive: streamIsLive,
            withoutStreamMs: CAMERAS_WITHOUT_STREAM_MS,
            withoutStreamSpreadMs: CAMERAS_WITHOUT_STREAM_SPREAD_MS,
            ...readerOptions,
        });
        chatReader = new PacedReader({
            load: async () => {
                const read = await context.api.lounge({ after: last });

                return read?.kind === 'ok' ? read.data : null;
            },
            onAnswer: (read) => {
                takeChat(read);
                draw();
            },
            streamLive: () => context.streamLive?.() === true,
            ...readerOptions,
        });
        venueReader.start();
        chatReader.start();
        // The room's cameras come and go without a venue read (a camera published a moment after the signal)
        // (only the tiles - the chat list is never redrawn under a finger)
        const tick = () => {
            // Never later than the moment the answer is not trusted any more
            const trustedForMs = camerasTrustedUntilMs() - now();
            tilesTimer = tileTimers.set(() => {
                // The stream went silent: nothing else would ask before the reader's next look at it
                if (answer !== null && wantedSinceMs === null && camerasAreStale()) {
                    venueReader?.ask(0);
                }

                checkAnswer();
                refreshTiles();
                tick();
            }, trustedForMs > 0 ? Math.min(TILES_REFRESH_MS, trustedForMs) : TILES_REFRESH_MS);
        };
        tick();
    };

    const stop = () => {
        venueReader?.stop();
        chatReader?.stop();
        venueReader = null;
        chatReader = null;
        offPeople?.();
        offPeople = null;
        offStage?.();
        offStage = null;
        stageWatched = null;
        offVoices?.();
        offVoices = null;
        voicesWatched = null;
        talkers = [];
        talkingNow = [];
        talkingSize?.disconnect();
        talkingSize = null;
        people = null;

        if (tilesTimer !== null) {
            tileTimers.clear(tilesTimer);
            tilesTimer = null;
        }

        if (changeTimer !== null) {
            tileTimers.clear(changeTimer);
            changeTimer = null;
        }
    };

    return {
        name: 'lounge',
        screens: [...SCREENS],
        applies: loungeApplies,

        mount(mountElement, panelContext) {
            element = mountElement;
            blockToken = mountElement?.dataset?.competeLoungeBlockToken || null;
            context = panelContext;
            hear = settingOn(storage, 'hearTalk');
            hidden = loadHidden(storage);
            parts = build();
            start();

            if (typeof globalThis.ResizeObserver === 'function') {
                talkingSize = new globalThis.ResizeObserver(() => fitTalking());
                talkingSize.observe(parts.talking);
            }

            draw();
        },

        update(state, view) {
            const key = accessKey(state, view?.screen);

            // A Done, an undo, the round's end: who gets in may have changed - read the venue again (spread, paced)
            if (lastAccessKey !== null && key !== lastAccessKey) {
                askVenue();
            }

            lastAccessKey = key;
            lastState = state ?? null;
            settingUp = SETTING_UP.includes(view?.screen);
            draw();
        },

        resumed({ sinceMs = null, atOnce = false } = {}) {
            if (sinceMs !== null) {
                awayFor = awayGap(awayFor, sinceMs, now());
            }

            venueWanted();
            venueReader?.resume({ atOnce });
            chatReader?.resume();
            tables?.resumed();
            // Away for long: the cameras go now, not with the next tick
            refreshTiles();
        },

        received(data) {
            if (data?.type === VENUE_SIGNAL) {
                askVenue();
            } else if (data?.type === CHAT_SIGNAL) {
                chatReader?.signal();
            } else if (data?.type === TABLE_CHAT_SIGNAL) {
                tables?.received(data);
            }
        },

        unmount() {
            // Out of the lounge's sound: the microphone closes, nobody is played
            syncVideo(true);
            stop();
            tables?.stop();
            tables = null;

            if (parts?.box?.open) {
                parts.box.close();
            }

            element?.replaceChildren();
            element = null;
            context = null;
            parts = null;
            blockToken = null;
            confirmingBlock = null;
            lastAccessKey = null;
            answer = null;
            answerAsOfMs = null;
            camerasAsOfMs = null;
            failing = false;
            wantedSinceMs = null;
            lastWantedAtMs = null;
            readStartedAtMs = null;
            toldStale = false;
            toldSilent = false;
            awayFor = null;
            messages = new Map();
            last = null;
            said = '';
            busy = false;
            talkWanted = false;
            refusedVoiceClosed = false;
            refusedStopFailedAt = null;
            voiceGivenBackAtMs = null;
            retryWanted = false;
            reopenOwed = false;
            tab = 'everyone';
            page = 0;
            spotlight = null;
            tileNodes = new Map();
            selfNode(null);
            selfTile = null;
            shownTiles = [];
            tilesOrder = '';
            autoCameraAsked = false;
            autoCameraRefused = false;
            cameraLine = '';
            lastState = null;
        },
    };
}

register(createLoungePanel());
