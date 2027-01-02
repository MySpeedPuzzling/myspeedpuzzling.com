/**
 * The stage on the compete page (docs/features/online-competitions/venue-parts.md §3) - a panel on the seam (panels.js):
 * what the hosts show the whole event day - a host speaking, a slide, a shared screen, the results, a break.
 *
 * - **What it reads**: `GET /api/compete/{token}/stage` (src/Controller/Compete/ApiStageController.php, the URL on its
 *   mount element `data-compete-stage-url`): the same answer for everybody of the day, ids only. At once on mount, on the
 *   data-free signal `online.stage` (spread, ≥ 3 s apart - paced_reader.js), every 20 s without a live stream, POLL_MS after
 *   the last answer anyway, again in resumed(), and at the answer's `changesAtMs` - the moment the last host counts as
 *   gone, which nobody is left to signal. **At once when the server took this page's own Done or its undo** (saved():
 *   the stage waits for the Done there) and when the person's finish or result changed (update()).
 * - **What it shows** = stageLayout() (stage_layout.js, pure): the main part (a camera or the shared screen as a tile of
 *   the page's video, a slide `<img>`, the results, the break) and the smaller cameras. The hosts' names come from
 *   `people` (context.people()) - a host the viewer blocked has neither name nor picture, the voice stays.
 * - **Video** = the page's hall (compete_video_page.js stage()): the cameras and the screen of the layout, `live` = on
 *   air: only then its hosts are heard (host_voices.js), before the first answer nobody. Video down (no hall, the server unreachable): slides, results and
 *   messages go on, with "Video can't be reached. Slides and messages still work."
 * - **Where**: before the start, after Done, after the round, without an entry (SCREENS) - never while solving, never on
 *   a device that only films (context.device().look === 'camera').
 * - **Live** (venue-parts.md §3 "As built: Live"): the hosts' cameras, the puzzle cameras of the answer's `wall` (ids -
 *   their video ids from `people`, which gives one only to a viewer who may watch them) and the live results with the
 *   newest finish marked. LIVE_PUZZLES_PHONE puzzle cameras on a phone, LIVE_PUZZLES_COMPUTER from WIDE_QUERY on; the page's
 *   video receives exactly those, at the small layer, in the panel's own puzzle box. A board signal reads the stage (the
 *   wall: who finished leaves it) and the board again, paced like every signal; so does the round's clock changing
 *   (the round ended: nobody solves), and so does a time limit running out (one read END_READ_AFTER_MS after
 *   `round.endsAtMs` - nothing in the state changes then). No poll of its own. A device that only films asks for none.
 * - **People on the stage** (venue-parts.md §3 "As built: A - Stage"): a host's invitation is a window of its own above
 *   the result's (`.compete-stage-prompt`), telling the truth from the server - "Everyone watching sees and hears you ·
 *   23 watching" (`me.audience`). Standing there, this page hands the runtime `standing` (as of the read that said so):
 *   the camera device goes out for the stage with the Lounge closed too. The answer's `voices` are the only stage
 *   voices the page plays.
 * - Typed text (names) is set as textContent only. No DOM at import; reading and timers are injected
 *   (tests/online-stage-harness.mjs).
 */

import { register } from './panels.js';
import { PacedReader } from './paced_reader.js';
import { initialsOf, LIVE_PUZZLES_COMPUTER, LIVE_PUZZLES_PHONE, stageLayout } from './stage_layout.js';
import { callView } from './stage_call.js';
import { createHeardRow } from './stage_heard.js';
import { drawStageResults, newestRow, stageResults } from './stage_results.js';
import { standingOnStage } from './stage_public_room.js';

export const SCREENS = Object.freeze(['waiting', 'finished', 'timeup', 'after', 'not_entered']);
export const STAGE_MESSAGE = 'online.stage';
export const URL_ATTRIBUTE = 'data-compete-stage-url';
export const POLL_MS = 30_000;
// Read this long after `changesAtMs`: the server's answer is kept 1 s
export const CHANGE_READ_AFTER_MS = 1200;
// Live: the wall is read this long after a time limit ended the round (the server's clock says ended by then)
export const END_READ_AFTER_MS = 1000;
// From here on the Live scene has room for LIVE_PUZZLES_COMPUTER puzzle cameras (the lounge's computer breakpoint)
export const WIDE_QUERY = '(min-width: 768px)';
// Two hosts ↔ one speaker: the card keeps its height this long (a camera back within it = nothing moved), then eases
export const HEIGHT_HOLD_MS = 4000;

function wideByDefault() {
    try {
        return globalThis.matchMedia?.(WIDE_QUERY)?.matches === true;
    } catch (e) {
        return false;
    }
}

/**
 * What of the page's state says the round's clock changed (it ended, a Reset): the Live scene's wall changes with it
 */
export function clockKey(state) {
    const round = state?.round ?? null;

    return JSON.stringify([round?.id ?? null, round?.stopwatchStatus ?? round?.status ?? null, round?.startedAtMs ?? null, round?.stoppedAtMs ?? null]);
}

/**
 * In how long the page reads again for the answer's `changesAtMs` - null: nothing to wait for, or no clock yet
 */
export function changeReadDelayMs(stage, serverNowMs) {
    if (!Number.isFinite(stage?.changesAtMs) || !Number.isFinite(serverNowMs)) {
        return null;
    }

    return Math.max(0, stage.changesAtMs - serverNowMs) + CHANGE_READ_AFTER_MS;
}

/**
 * The moment a time limit ends the round by itself - nothing changes in the state then (the clock was not stopped), so
 * the Live scene's wall would stay until the next read: null without a limit, once stopped, or long past
 */
export function roundEndsAtMs(state, serverNowMs) {
    const round = state?.round ?? null;
    const endsAtMs = round?.endsAtMs;

    if (!Number.isFinite(endsAtMs) || Number.isFinite(round?.stoppedAtMs) || !Number.isFinite(serverNowMs) || endsAtMs + END_READ_AFTER_MS <= serverNowMs) {
        return null;
    }

    return endsAtMs;
}

/**
 * What of the page's state decides whether this person may see the stage (StageAccess: solving or not)
 */
export function accessKey(state) {
    const entry = state?.entry ?? null;

    return JSON.stringify([state?.round?.id ?? null, entry?.finish?.eventId ?? null, entry?.taps ?? null, entry?.review ?? null, entry?.confirmedMomentMs ?? null, entry?.decidedByPerson ?? null, entry?.reportedPieces ?? null]);
}

/**
 * The person's own place on the stage (§3 "People on the stage"), from the stage's answer: `asked` = a host's invitation
 * waits for "Join" / "Not now" (`me.invite`, not one this page already said "Not now" to), `on` = the server shows them
 * on the stage (`stage.guests`), else null.
 */
export function guestPlace(read, participantId, dismissed = new Set()) {
    const id = String(participantId ?? '').toLowerCase();
    const guests = Array.isArray(read?.stage?.guests) ? read.stage.guests : [];

    if (id !== '' && guests.includes(id)) {
        return { kind: 'on' };
    }

    const invite = typeof read?.me?.invite === 'string' && read.me.invite !== '' ? read.me.invite : null;

    return invite !== null && !dismissed.has(invite) ? { kind: 'asked', inviteId: invite } : null;
}

/** `POST …/stage/answer` - `{ok: true, status, cameraWasOn}` or `{ok: false, error}` */
export async function answerStage(url, inviteId, answer, { fetch: request = (...args) => globalThis.fetch(...args) } = {}) {
    if (typeof url !== 'string' || url === '') {
        return { ok: false, error: 'no_url' };
    }

    try {
        const response = await request(`${url}/answer`, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ inviteId: inviteId ?? '', answer }),
            credentials: 'omit',
            cache: 'no-store',
        });
        const data = await response.json().catch(() => null);

        return response.ok ? { ok: true, status: data?.stage?.status ?? null, cameraWasOn: data?.stage?.cameraWasOn === true } : { ok: false, error: data?.error ?? 'failed' };
    } catch (e) {
        return { ok: false, error: 'offline' };
    }
}

export async function readStage(url, { fetch: request = (...args) => globalThis.fetch(...args) } = {}) {
    if (typeof url !== 'string' || url === '') {
        return null;
    }

    try {
        const response = await request(url, { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin' });

        if (!response.ok) {
            return null;
        }

        const data = await response.json();

        return data !== null && typeof data === 'object' && 'stage' in data ? data : null;
    } catch (e) {
        return null;
    }
}

export function createStagePanel({ fetch: request, readerOptions = {}, timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) }, wide = wideByDefault, now = null } = {}) {
    // The page's clock, the one the video's join is told by (Date.now() - compete_video_runtime.js), or the harness's
    const clockNow = () => {
        try {
            return (now ?? readerOptions.now ?? Date.now)();
        } catch (e) {
            return Date.now();
        }
    };
    // When the read behind each answer started (the answer object → ms)
    const readStartedAtMs = new WeakMap();
    let context = null;
    let element = null;
    let parts = null;
    let reader = null;
    let poll = null;
    let change = null;
    // Live: one read at the moment a time limit ends the round (roundEndsAtMs()), for that moment only
    let ending = null;
    let heightRelease = null;
    let endsAt = null;
    let refused = null;
    let access = null;
    let clock = null;
    let stage = null;
    let wall = [];
    let board = null;
    // The Live scene's newest finish: the result rows met since the first board (who → in which board)
    let seenRows = null;
    let boards = 0;
    let boardAsked = false;
    // The Stage shows as a call now (stage_call.js): its results beside it, read like the results scene's
    let callShown = false;
    let offPeople = null;
    let people = null;
    let shown = false;
    // People on the stage: the last answer as a whole (me.invite), invitations said "Not now" to on this page, whether
    // this page turned the lounge camera on for the stage, an answer on its way
    let lastRead = null;
    const dismissed = new Set();
    let cameraForStage = false;
    // The invitation this page joined, until a read of after the Join comes (it lists them, or it no longer offers it)
    let joinedInvite = null;
    let answering = false;
    // Mute / Unmute of a guest on the stage on its way (microphone())
    let micBusy = false;
    // The invitation's window is being closed by this page (its `close` event is then no "Not now")
    let closingPrompt = false;
    // Whose voice is loud, told by the page's video (watchVoices()) - the page it was asked of
    let offVoices = null;
    let voicesWatched = null;

    const make = (tag, className = '') => {
        const node = element.ownerDocument.createElement(tag);

        if (className !== '') {
            node.className = className;
        }

        return node;
    };

    const t = (key, params = {}) => {
        try {
            return context?.t?.(key, params) ?? key;
        } catch (e) {
            return key;
        }
    };

    const tc = (key, count) => {
        try {
            return context?.tc?.(key, count) ?? String(count);
        } catch (e) {
            return String(count);
        }
    };

    const video = () => {
        try {
            return context?.video?.() ?? null;
        } catch (e) {
            return null;
        }
    };

    /**
     * Whether standing on the stage from this page would put them on air: the page's video gives this device the camera
     * role (compete_video_page.js canStand() = hallPlan()'s plan, synchronous - no flash while the hall joins), or this is
     * the Done device of a pair whose filming device goes out for it. Unknown (no video page yet) counts as yes: the
     * server refuses a join that nobody could see (StageGuestRules `camera_not_ready`).
     */
    const canGoOnAirHere = () => {
        try {
            if (context?.device?.()?.look === 'controls') {
                return true;
            }

            return context?.video?.()?.canStand?.() !== false;
        } catch (e) {
            return true;
        }
    };

    const filmingOnly = () => {
        try {
            return context?.device?.()?.look === 'camera';
        } catch (e) {
            return false;
        }
    };

    /**
     * Two hosts ↔ one speaker (a host turning the camera off, a third joining): the card keeps the height it had, so the
     * lobby under it does not jump; HEIGHT_HOLD_MS later it eases to its own (min-height transition, _compete-stage.scss)
     */
    const holdHeight = () => {
        const height = parts?.card?.getBoundingClientRect?.().height ?? 0;

        if (!(height > 0) || parts.card.style === undefined) {
            return;
        }

        parts.card.style.minHeight = `${Math.round(height)}px`;
        timers.clear(heightRelease);
        heightRelease = timers.set(() => {
            heightRelease = null;

            if (parts?.card?.style !== undefined) {
                parts.card.style.minHeight = '0px';
            }
        }, HEIGHT_HOLD_MS);
    };

    const build = () => {
        const card = make('section', 'compete-live-stage');
        card.setAttribute('aria-label', t('stage_title'));
        const main = make('div', 'compete-live-stage__main');
        const tiles = make('div', 'compete-live-stage__tiles');
        const caption = make('p', 'compete-live-stage__caption');
        const line = make('p', 'compete-live-stage__line');
        line.setAttribute('role', 'status');
        line.hidden = true;
        // "Watch the stage here" on a phone without a part in the video (draw())
        const watch = make('div', 'compete-live-stage__watch');
        watch.hidden = true;
        // The guests who are heard and not seen: their names under the picture (stage_heard.js)
        const heard = createHeardRow(element.ownerDocument, { block: 'compete-live-stage', muted: t('stage_muted') });
        card.append(main, tiles, heard.element, caption, line, watch);

        // The person's own place on the stage - outside the card: an invitation comes while the stage is off air too
        const guest = make('div', 'compete-live-stage__guest');
        guest.setAttribute('role', 'status');
        guest.hidden = true;
        const guestWords = make('p', 'compete-live-stage__guest-words');
        const guestActions = make('div', 'compete-live-stage__guest-actions');
        guest.append(guestWords, guestActions);

        // The invitation (§4.1 "The prompt tells the truth"): its own window, above the result's (non-modal like it - the
        // hosts' notice stays above both; Android's Back closes `dialog[open]` first, native_overlay_controller.js). An
        // iPhone's bottom sheet, Android's dialog, the web's card - _compete-stage.scss
        const prompt = make('dialog', 'compete-stage-prompt');
        prompt.setAttribute('aria-labelledby', 'compete-stage-prompt-title');
        const promptTitle = make('p', 'compete-stage-prompt__title');
        promptTitle.id = 'compete-stage-prompt-title';
        const promptTruth = make('p', 'compete-stage-prompt__truth');
        const promptActions = make('div', 'compete-stage-prompt__actions');
        prompt.append(promptTitle, promptTruth, promptActions);
        // Closed by the person - Escape (`cancel`), Android's Back (native_overlay_controller.js calls close()): "Not now",
        // which frees the place. Never left closed with the invitation still held and no way to Join
        const declineOnClose = () => {
            const inviteId = parts?.promptInvite ?? null;

            if (inviteId !== null && !answering) {
                answer(inviteId, 'decline');
            }
        };
        prompt.addEventListener('cancel', (event) => {
            event.preventDefault();
            declineOnClose();
        });
        prompt.addEventListener('close', () => {
            if (closingPrompt) {
                closingPrompt = false;

                return;
            }

            declineOnClose();
        });
        element.replaceChildren(card, guest, prompt);

        // The page's video puts the stage's tiles here (compete_video_page.js stage()) - one box, moved, never rebuilt
        const videoBox = make('div', 'compete-live-stage__video');
        // The Live scene: the hosts' box, the puzzle cameras' own box and the results - built once, only the results redrawn
        const live = make('div', 'compete-live-stage__live');
        const puzzleBox = make('div', 'compete-live-stage__puzzles');
        puzzleBox.setAttribute('aria-label', t('stage_live_puzzles'));
        const liveResults = make('section', 'compete-live-stage__live-results');
        // A guest standing in the call alone: their own page draws nobody (never their own camera) - it says so instead
        const alone = make('p', 'compete-live-stage__words compete-live-stage__alone');
        alone.textContent = t('stage_only_you');
        alone.hidden = true;

        return { card, main, tiles, heard, caption, line, watch, videoBox, live, puzzleBox, liveResults, alone, mainKey: null, resultsKey: null, guest, guestWords, guestActions, guestKey: null, prompt, promptTitle, promptTruth, promptActions, promptInvite: null };
    };

    const button = (label, className, onClick) => {
        const node = make('button', `btn btn-sm ${className}`);
        node.type = 'button';
        node.textContent = label;
        node.addEventListener('click', onClick);

        return node;
    };

    // The lounge's own camera switch (F2) - the server decides, on this page's camera device only
    const camera = async (action) => {
        try {
            await context?.api?.loungeCamera?.({ action, deviceId: context?.device?.()?.id ?? null });
        } catch (e) {
            // The next read tells
        }
    };

    const answer = async (inviteId, kind) => {
        if (answering) {
            return;
        }

        answering = true;
        drawGuest();
        const result = await answerStage(url(), inviteId, kind, request === undefined ? {} : { fetch: request });
        answering = false;

        if (kind === 'decline' || !result.ok) {
            dismissed.add(inviteId);
        }

        if (result.ok && kind === 'join') {
            // Seen and heard: the microphone opens by the lounge's answer, the camera is asked for here - unless it was on
            // before the Join: then it is theirs and stays when they leave (the server keeps the same rule, StageGuestLeaves)
            cameraForStage = result.cameraWasOn !== true;
            joinedInvite = inviteId;

            if (cameraForStage) {
                camera('on');
            }
        } else if (kind === 'leave') {
            if (cameraForStage) {
                camera('off');
            }

            cameraForStage = false;
            joinedInvite = null;
        }

        if (!result.ok && kind === 'join') {
            context?.notify?.(t('stage_answer_failed'));
        }

        reader?.readAtOnce();
        drawGuest();
    };

    // What the invitation promises; `heardOnly` = nobody sees their table yet (ApiStageController `me.cameraWaits`)
    const truthText = (audience, heardOnly) => {
        if (audience === 0) {
            return heardOnly ? t('stage_truth_heard_alone') : t('stage_truth_alone');
        }

        const watching = tc('stage_watching', audience);

        return heardOnly ? t('stage_truth_heard', { watching }) : t('stage_truth', { watching });
    };

    // The line of whoever stands on the stage
    const standingText = (muted, heardOnly) => {
        if (heardOnly) {
            return muted ? t('stage_on_stage_heard_muted') : t('stage_on_stage_heard');
        }

        return muted ? t('stage_on_stage_muted') : t('stage_on_stage');
    };

    const drawGuest = () => {
        if (parts === null) {
            return;
        }

        const place = filmingOnly() ? null : guestPlace(lastRead, context?.participantId ?? null, dismissed);
        // Standing on the stage = publishing to the spectators' meeting too (stage_public_room.js, PR S)
        standingOnStage(guestPlace(lastRead, context?.participantId ?? null, dismissed)?.kind === 'on');

        // A read that still offers the invitation this page joined was made before the Join: it says nothing yet
        const beforeJoin = place?.kind === 'asked' && place.inviteId === joinedInvite;

        if (place?.kind === 'on' || (place?.kind === 'asked' && !beforeJoin)) {
            joinedInvite = null;
        }

        // Off the stage by any way (a host's Thank you, solving, a mute): the camera the stage turned on goes off
        if (place?.kind !== 'on' && cameraForStage && !answering && !beforeJoin) {
            cameraForStage = false;
            camera('off');
        }

        const audience = Number.isFinite(lastRead?.me?.audience) ? Math.max(0, Math.round(lastRead.me.audience)) : null;
        const onAir = canGoOnAirHere();
        const muted = lastRead?.me?.muted === true;
        // Their round is without the box picture and not over: they are heard, nobody sees their table yet
        const heardOnly = lastRead?.me?.cameraWaits === true;
        const key = JSON.stringify([place?.kind ?? null, place?.inviteId ?? null, answering, audience, onAir, muted, micBusy, heardOnly]);

        if (key === parts.guestKey) {
            return;
        }

        parts.guestKey = key;
        // The truth, from the server (§4.1): everybody watching sees and hears them - and how many that is now
        // Nobody else reads the stage yet (the hosts are not counted): the truth without "0 watching"
        const truth = audience === null ? '' : truthText(audience, heardOnly);

        if (place?.kind === 'asked') {
            parts.promptInvite = place.inviteId;
            parts.promptTitle.textContent = t('stage_invited');
            // This device can't go on air (never "I'm ready" here - compete_video.js hallPlan()): never "everyone sees
            // you", no Join - the line says why, "Not now" frees the place (the server refuses the join too,
            // StageGuestRules `camera_not_ready`)
            parts.promptTruth.textContent = onAir ? truth : t('stage_camera_not_ready');
            parts.promptTruth.hidden = parts.promptTruth.textContent === '';
            const later = button(t('stage_not_now'), 'btn-outline-secondary', () => answer(place.inviteId, 'decline'));
            later.disabled = answering;

            if (onAir) {
                const join = button(t('stage_join'), 'btn-primary', () => answer(place.inviteId, 'join'));
                join.disabled = answering;
                parts.promptActions.replaceChildren(join, later);
            } else {
                parts.promptActions.replaceChildren(later);
            }
            openPrompt();
        } else {
            parts.promptInvite = null;
            closePrompt();
        }

        // The inline line: only while they stand on the stage (an invitation is the window above)
        parts.guest.hidden = place?.kind !== 'on';
        parts.guest.dataset.place = place?.kind === 'on' ? 'on' : '';

        if (place?.kind !== 'on') {
            parts.guestWords.textContent = '';
            parts.guestActions.replaceChildren();

            return;
        }

        // Their own microphone off keeps them on the stage (StageGuests): the truth says nobody hears them
        const words = standingText(muted, heardOnly);
        parts.guestWords.textContent = audience === null || audience === 0 ? words : `${words} · ${tc('stage_watching', audience)}`;
        const mic = button('', muted ? 'btn-primary' : 'btn-outline-secondary', () => microphone(muted ? 'open' : 'stop'));
        const micIcon = make('i', `bi ${muted ? 'bi-mic-mute-fill' : 'bi-mic-fill'} me-1`);
        micIcon.setAttribute('aria-hidden', 'true');
        const micWords = make('span', '');
        micWords.textContent = muted ? t('stage_unmute') : t('stage_mute');
        mic.append(micIcon, micWords);
        mic.setAttribute('aria-pressed', muted ? 'true' : 'false');
        mic.disabled = answering || micBusy;
        const leave = button(t('stage_leave'), 'btn-outline-danger', () => answer('', 'leave'));
        leave.disabled = answering;
        parts.guestActions.replaceChildren(mic, leave);
    };

    // Mute / Unmute on the stage: the lounge's own voice (StopSpeaking / AskToSpeak - a guest standing there opens it at
    // once, the lounge closed too); off keeps them on the stage, never "Leave the stage"
    const microphone = async (action) => {
        if (micBusy) {
            return;
        }

        micBusy = true;
        drawGuest();
        let read = null;

        try {
            read = await context?.api?.loungeVoice?.({ action });
        } catch (e) {
            read = null;
        }

        micBusy = false;

        if (read?.kind !== 'ok' || read.data?.done !== true) {
            context?.notify?.(t('stage_mic_failed'));
        }

        reader?.readAtOnce();
        drawGuest();
    };

    // The invitation's window: shown over whatever is open (the result's window too - its own z-index above it)
    const openPrompt = () => {
        const prompt = parts?.prompt;

        if (!prompt || prompt.open === true) {
            return;
        }

        // The last open window of the page, so Android's Back (the last `dialog[open]`) answers it first - inside `.compete`,
        // whose colours it takes
        const root = element?.closest?.('.compete') ?? null;

        if (root !== null && root.lastElementChild !== prompt) {
            root.append(prompt);
        }

        try {
            prompt.show();
        } catch (e) {
            prompt.setAttribute('open', '');
        }
    };

    const closePrompt = () => {
        const prompt = parts?.prompt;

        if (!prompt || (prompt.open !== true && (prompt.getAttribute?.('open') ?? null) === null)) {
            return;
        }

        // Our own close (answered, gone, unmounted) is no "Not now": the `close` event comes after, as a task of its own -
        // its listener takes the mark back
        closingPrompt = true;

        try {
            prompt.close();
        } catch (e) {
            closingPrompt = false;
            prompt.removeAttribute('open');
        }
    };

    // The speaker's name once: the pill names them, so their own tile's corner label goes (`is-named-above`,
    // _compete-stage.scss) - again whenever the page's video puts tiles into the box (a MutationObserver on it alone).
    // Whose tile it is = its `data-tile` (`{identity}:{what}`, compete_video_runtime.js), the identity being the
    // speaker's video reference - never a name (two hosts may share one)
    let tilesWatch = null;

    const markNamedAbove = () => {
        if (parts === null) {
            return;
        }

        const ref = parts.caption.hidden ? null : stage?.speaker?.video;
        // Their camera only - a screen they share keeps its own corner label and its place before every camera
        const cameraKey = typeof ref === 'string' && ref !== '' ? `${ref}:stage-camera` : null;

        for (const label of parts.videoBox.querySelectorAll('.compete-video-tile-name')) {
            const tile = label.parentNode;
            const named = cameraKey !== null && tile?.getAttribute?.('data-tile') === cameraKey;

            if (label.classList.contains('is-named-above') !== named) {
                label.classList.toggle('is-named-above', named);
            }

            // Their camera first, under the pill: the stage's camera order does it (compete_video_runtime.js
            // orderStageTiles() - the speaker leads `videos.cameras`); `is-speaking` is the voice's ring (markSpeaking())
        }

        // A guest's own microphone off (the answer's `muted` - their hall ids): "Muted" on their camera's tile
        const muted = new Set(Array.isArray(lastRead?.muted) ? lastRead.muted.filter((id) => typeof id === 'string') : []);

        for (const tile of parts.videoBox.querySelectorAll('[data-tile]')) {
            const key = tile.getAttribute('data-tile') ?? '';
            const wanted = key.endsWith(':stage-camera') && muted.has(key.slice(0, -':stage-camera'.length));
            const mark = tile.querySelector(':scope > .compete-live-stage__muted');

            if (wanted && mark === null) {
                const badge = make('span', 'compete-live-stage__muted');
                const icon = make('i', 'bi bi-mic-mute-fill me-1');
                icon.setAttribute('aria-hidden', 'true');
                const words = make('span', '');
                words.textContent = t('stage_muted');
                badge.append(icon, words);
                tile.append(badge);
            } else if (!wanted && mark !== null) {
                mark.remove();
            }
        }
    };

    const watchTiles = (on) => {
        tilesWatch?.disconnect();
        tilesWatch = null;
        const Observer = element?.ownerDocument?.defaultView?.MutationObserver ?? null;

        if (on && parts !== null && typeof Observer === 'function') {
            tilesWatch = new Observer(() => markNamedAbove());
            tilesWatch.observe(parts.videoBox, { childList: true, subtree: true });
        }
    };

    // The video page may come later than the panel: asked at every draw, until it is there
    const watchVoices = (page) => {
        if (page === voicesWatched) {
            return;
        }

        offVoices?.();
        voicesWatched = page;
        offVoices = page?.onVoices?.(({ stage: loud }) => parts?.heard.mark(loud)) ?? null;
    };

    // Under the cameras of a call or the Live scene (its results stand below or beside), else under the picture
    const drawHeard = (layout, ownVideo) => {
        const inScene = ['live', 'call'].includes(layout.main?.kind);
        const row = parts.heard.element;

        if (inScene && row.parentNode !== parts.live) {
            parts.live.append(row);
        } else if (!inScene && row.parentNode !== parts.card) {
            parts.tiles.after(row);
        }

        const muted = new Set(Array.isArray(lastRead?.muted) ? lastRead.muted : []);
        parts.heard.update((layout.heard ?? []).filter(({ video }) => video !== ownVideo).map(({ id, video }) => {
            const person = id === null ? null : (people?.personById?.(id) ?? null);

            if (person === null && id !== null && people?.state?.() === 'ready') {
                people.missedId?.(id);
            }

            return { video, name: person?.name ?? '', muted: muted.has(video) };
        }));
        // The scene's grid gives the row a place of its own only while it says something (_compete-stage.scss)
        parts.live.dataset.heard = row.hidden ? '' : '1';
    };

    const hostName = (ref) => {
        if (ref === null || typeof ref !== 'object' || ref.hidden === true || typeof ref.video !== 'string') {
            return '';
        }

        return people?.host?.(ref.video)?.name ?? '';
    };

    const draw = () => {
        if (element === null || parts === null) {
            return;
        }

        const page = video();
        watchVoices(page);
        const status = page?.loungeStatus?.() ?? null;
        const isLive = stage?.scene === 'live';
        const videoState = status === null ? null : {
            inHall: status.inHall === true,
            unreachable: status.unreachable === true,
            // No part in the video here (a pair's phone that only follows): it never joins, so nothing is down
            noPart: status.videoRole === false,
            // Live only: whose camera the hall has now - a puzzle camera that is not there takes no place in the grid
            ...(isLive ? { cameras: hallCameras(page) } : {}),
        };
        const drawn = stageLayout({
            stage,
            video: videoState,
            // `people` gives a video id only to a viewer who may watch that person - nobody else's picture is asked for
            wall: isLive ? wall.map((ref) => ({ kind: ref.kind, video: people?.personById?.(ref.id)?.video ?? null })) : [],
            puzzleSlots: safeWide() ? LIVE_PUZZLES_COMPUTER : LIVE_PUZZLES_PHONE,
        });
        // Somebody stands on the Stage: everybody on it as equal tiles of one call, the live results beside (stage_call.js);
        // nobody on it: the event's logo and "The stage is empty" (§4.1)
        // A guest's own phones: the others only - their own camera is not drawn (they see "You're on the stage"); keyed by the
        // person, so a second device of theirs leaves that tile out too
        const ownId = String(context?.participantId ?? '').toLowerCase();
        const ownVideo = ownId === '' ? null : ((Array.isArray(stage?.spotlight) ? stage.spotlight : []).find((ref) => ref?.kind === 'participant' && String(ref.id).toLowerCase() === ownId)?.video ?? null);
        const layout = callView(drawn, { without: ownVideo }) ?? (drawn.empty === true ? { ...drawn, show: true, main: { kind: 'empty' } } : drawn);
        const isCall = layout.main?.kind === 'call';
        callShown = isCall;
        // A device that only films shows no stage: nothing of the wall is asked for there either
        const puzzles = filmingOnly() ? [] : layout.puzzles.map((tile) => tile.video);

        // The page's video receives what the layout shows - and whose voices are heard, even when nothing shows; standing on
        // the stage, this device goes out for it (as of the read that said so). Two paired devices: the filming one shows no
        // stage and receives none of it, but it holds the camera role - it is the one that publishes camera and microphone
        // for the stage (the runtime's standsNow()); the other one shows the guest line
        const standing = guestPlace(lastRead, context?.participantId ?? null)?.kind === 'on';

        try {
            page?.stage?.({
                cameras: filmingOnly() ? [] : layout.videos.cameras,
                screen: filmingOnly() ? null : layout.videos.screen,
                // A draft's stage is seen by its team only, its hosts are heard by every link (`stage: null` with `live`)
                live: stage?.live === true || (stage === null && lastRead?.live === true),
                // ...so nothing of this panel offers it: the hosts' row does (hosts_voice.js). Not while the server still
                // counts them as solving (`refused`), which a published event says for a moment after Done too
                unseen: stage === null && lastRead?.live === true && (lastRead.refused ?? null) === null,
                container: parts.videoBox,
                puzzles,
                puzzleContainer: puzzles.length > 0 ? parts.puzzleBox : null,
                voices: Array.isArray(lastRead?.voices) ? lastRead.voices : null,
                standing,
                standingAsOfMs: standing ? (readStartedAtMs.get(lastRead) ?? null) : null,
                // Their own microphone off: the camera alone goes out (the runtime's speaksNow())
                muted: standing && lastRead?.me?.muted === true,
            });
        } catch (e) {
            // The video never breaks the stage
        }

        const wasShown = !parts.card.hidden;
        const wasPair = parts.card.dataset.main === 'pair';
        shown = layout.show && !filmingOnly();
        // Two hosts as equals: the box holds both tiles (side by side, stacked on an upright phone - _compete-stage.scss)
        const pair = layout.main?.kind === 'pair';

        if (shown && wasShown && pair !== wasPair) {
            holdHeight();
        }

        parts.card.hidden = !shown;
        parts.card.dataset.scene = layout.scene ?? '';
        parts.card.dataset.main = layout.main?.kind === 'video' && layout.main.screen === true ? 'screen' : (pair ? 'pair' : (isCall ? 'call' : ''));

        if (!shown) {
            return;
        }

        // By what the rows say: a name that arrives after the board, a corrected time
        const results = layout.main?.kind === 'results' ? stageResults(board, (id) => people?.personById?.(id) ?? null) : null;
        // Never "the hosts are speaking" for a guest standing there alone (their picture can't be shown here)
        const guestsOnly = (stage?.speaker ?? null) === null && (stage?.spotlight ?? []).some((ref) => ref?.kind === 'participant');
        // ...and never "Someone" for the reader: their own page leaves their tile out, so standing there alone it says so
        const onlyMe = guestsOnly && ownId !== '' && (stage?.spotlight ?? []).filter((ref) => ref?.kind === 'participant').every((ref) => String(ref.id).toLowerCase() === ownId);
        const mainKey = JSON.stringify([guestsOnly, onlyMe, layout.main?.kind, layout.main?.video ?? layout.main?.slide?.id ?? layout.main?.hosts?.map((host) => host.video) ?? null, layout.scene, results, layout.main?.kind === 'person' ? hostName(stage?.speaker ?? null) : null]);

        if (mainKey !== parts.mainKey) {
            parts.mainKey = mainKey;
            parts.resultsKey = null;
            const kind = layout.main?.kind ?? 'logo';

            if (kind === 'live' || kind === 'call') {
                // One structure for the whole scene: the hosts' box and the puzzle box stay (their videos keep playing)
                if (parts.videoBox.parentNode !== parts.live || parts.puzzleBox.parentNode !== parts.live || parts.alone.parentNode !== parts.live) {
                    parts.live.replaceChildren(parts.alone, parts.videoBox, parts.puzzleBox, parts.liveResults);
                }

                if (parts.live.parentNode !== parts.main) {
                    parts.main.replaceChildren(parts.live);
                }
            } else if (kind === 'video' || kind === 'pair') {
                parts.main.replaceChildren(parts.videoBox);
            } else if (kind === 'person') {
                // The speaker's camera is off, or their page comes back: their initials - never a frozen picture
                const box = make('div', 'compete-live-stage__person');
                const initials = make('span', 'compete-live-stage__initials');
                initials.setAttribute('aria-hidden', 'true');
                initials.textContent = initialsOf(hostName(stage?.speaker ?? null));

                if (initials.textContent === '') {
                    initials.classList.add('is-unnamed');
                }

                box.append(initials);
                parts.main.replaceChildren(box);
            } else if (kind === 'slide') {
                const img = make('img', 'compete-live-stage__slide');
                img.src = layout.main.slide.url;
                img.alt = t('stage_slide');
                img.decoding = 'async';

                if (layout.main.slide.width > 0 && layout.main.slide.height > 0) {
                    img.width = layout.main.slide.width;
                    img.height = layout.main.slide.height;
                }

                parts.main.replaceChildren(img);
            } else if (kind === 'results') {
                const title = make('h2', 'compete-live-stage__title');
                title.textContent = t('stage_results');
                parts.main.replaceChildren(title, drawStageResults(element.ownerDocument, results, { block: 'compete-live-stage', empty: t('stage_no_results'), extraTime: t('stage_extra_time') }));
            } else {
                const box = make('div', 'compete-live-stage__card');

                if (layout.logo !== null) {
                    const logo = make('img', 'compete-live-stage__logo');
                    logo.src = layout.logo;
                    logo.alt = '';
                    box.append(logo);
                }

                const words = make('p', 'compete-live-stage__words');
                words.textContent = kind === 'break' ? t('stage_break') : (kind === 'empty' ? t('stage_empty') : (onlyMe ? t('stage_only_you') : (guestsOnly ? t('stage_people_on') : t('stage_on_air'))));
                box.append(words);
                parts.main.replaceChildren(box);
            }
        }

        if (layout.main?.kind === 'live' || isCall) {
            drawLive(layout, onlyMe);
        } else {
            parts.videoBox.hidden = false;
        }

        drawHeard(layout, ownVideo);

        // The small cameras stand in the video box too (the page's video puts its tiles there) - only the box moves
        if (layout.main?.kind === 'live' || isCall) {
            parts.tiles.replaceChildren();
        } else if (layout.main?.kind !== 'video' && layout.tiles.length > 0) {
            if (parts.videoBox.parentNode !== parts.tiles) {
                parts.tiles.replaceChildren(parts.videoBox);
            }
        } else if (layout.main?.kind !== 'video') {
            parts.tiles.replaceChildren();
        }

        // The pair: both names stand on their tiles - one name under them would say one of the two is "the" host
        const speaker = pair ? '' : hostName(stage?.speaker ?? null);
        parts.caption.textContent = speaker === '' ? '' : speaker;
        parts.caption.hidden = speaker === '';
        markNamedAbove();
        const away = layout.line === null && layout.main?.kind === 'person' && layout.main.away === true;
        parts.line.hidden = layout.line === null && !away;
        parts.line.textContent = layout.line !== null ? t('stage_video_down') : (away ? t('stage_host_away') : '');

        // A pair's phone that only follows the one that competes (no part in the video): the stage there by one tap
        // (§4.1) - never by itself; the hall as a screen for the stage alone (compete_video_page.js watchStage())
        const watchOffered = videoState?.noPart === true && stage?.live === true && (() => {
            try {
                return page?.stageWatchOffered?.() === true;
            } catch (e) {
                return false;
            }
        })();
        parts.watch.hidden = !watchOffered;

        if (watchOffered && parts.watch.children.length === 0) {
            const words = make('p', 'compete-live-stage__watch-words');
            words.textContent = t('stage_watch_here_line');
            const watch = button(t('stage_watch_here'), 'btn-primary', () => {
                try {
                    video()?.watchStage?.(true);
                } catch (e) {
                    // The next draw offers it again
                }
            });
            parts.watch.replaceChildren(words, watch);
        }

        // A simple timer's own phone in the lobby (A4) watches with the same tap - its line about a partner's phone is not
        // theirs: the Stage's own words above say what is on
        const watchWords = watchOffered ? (parts.watch.children[0] ?? null) : null;

        if (watchWords !== null) {
            watchWords.hidden = (() => {
                try {
                    return page?.stageWatchInLobby?.() === true;
                } catch (e) {
                    return false;
                }
            })();
        }

        // The results scene (and Live, and the call beside its results) reads the board once it shows
        if ((layout.scene === 'results' || layout.scene === 'live' || isCall) && !boardAsked) {
            boardAsked = true;
            readBoard();
        }
    };

    const hallCameras = (page) => {
        try {
            const list = page?.loungeCameras?.();

            return Array.isArray(list) ? list.map((entry) => entry?.identity).filter((identity) => typeof identity === 'string') : undefined;
        } catch (e) {
            return undefined;
        }
    };

    const safeWide = () => {
        try {
            return wide() === true;
        } catch (e) {
            return false;
        }
    };

    // The Live scene and the call: the boxes say what they hold (the page's CSS lays them out), the results under or beside them
    const drawLive = (layout, onlyMe = false) => {
        const cameras = layout.main?.kind === 'call' ? layout.main.people.length : layout.tiles.length;
        parts.live.dataset.hosts = String(cameras);
        parts.live.dataset.puzzles = String(layout.puzzles.length);
        parts.videoBox.hidden = cameras === 0;
        parts.alone.hidden = !(onlyMe && layout.main?.kind === 'call' && cameras === 0);
        parts.puzzleBox.hidden = layout.puzzles.length === 0;

        const rows = stageResults(board, (id) => people?.personById?.(id) ?? null);
        const newest = newestRow(rows, seenRows);
        const key = JSON.stringify([rows, newest]);

        if (key === parts.resultsKey) {
            return;
        }

        parts.resultsKey = key;
        const title = make('h2', 'compete-live-stage__title');
        title.textContent = t('stage_results');
        parts.liveResults.replaceChildren(title, drawStageResults(element.ownerDocument, rows, { block: 'compete-live-stage', empty: t('stage_no_results'), newest, extraTime: t('stage_extra_time') }));
    };

    // Which rows this page met in which board - the first board's are nobody's news
    const meetRows = () => {
        boards += 1;
        seenRows ??= new Map();

        for (const row of stageResults(board, (id) => people?.personById?.(id) ?? null)) {
            if (!seenRows.has(row.who)) {
                seenRows.set(row.who, boards === 1 ? 0 : boards);
            }
        }
    };

    const readBoard = async () => {
        try {
            const read = await context?.api?.board?.();

            if (read?.kind === 'ok') {
                board = read.data;
                meetRows();
            }
        } catch (e) {
            // The last answer stays
        }

        parts && (parts.mainKey = null);
        draw();
    };

    const serverNow = () => {
        try {
            return context?.clock?.serverNow?.() ?? null;
        } catch (e) {
            return null;
        }
    };

    // One timer after each answer: POLL_MS, or sooner at the moment the answer says it changes by itself
    const arm = () => {
        timers.clear(poll);
        timers.clear(change);
        const wait = changeReadDelayMs(stage ?? lastRead, serverNow());
        poll = timers.set(() => reader?.signal(), POLL_MS);
        change = wait === null || wait >= POLL_MS ? null : timers.set(() => reader?.signal(), wait);
    };

    const url = () => element?.getAttribute?.(URL_ATTRIBUTE) ?? null;

    return {
        name: 'stage',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            stage = null;
            lastRead = null;
            cameraForStage = false;
            joinedInvite = null;
            answering = false;
            refused = null;
            access = null;
            clock = null;
            endsAt = null;
            wall = [];
            board = null;
            seenRows = null;
            boards = 0;
            boardAsked = false;
            callShown = false;
            parts = build();
            parts.card.hidden = true;
            watchTiles(true);
            people = typeof context.people === 'function' ? context.people() : null;
            offPeople = people?.onChange?.(() => draw()) ?? null;
            reader = new PacedReader({
                load: async () => {
                    // When the read started: the video goes out for the stage only by a read after its join (standsNow())
                    const startedAtMs = clockNow();
                    const read = await readStage(url(), request === undefined ? {} : { fetch: request });

                    if (read !== null) {
                        readStartedAtMs.set(read, startedAtMs);
                    }

                    return read;
                },
                onAnswer: (read) => {
                    if (read !== null) {
                        stage = read.stage ?? null;
                        refused = typeof read.refused === 'string' ? read.refused : null;
                        // The Live scene's puzzle cameras - each answer says them anew, none with a refusal or another scene
                        wall = stage?.scene === 'live' && refused === null && Array.isArray(read.wall)
                            ? read.wall.filter((ref) => ref?.kind === 'participant' && typeof ref.id === 'string').map((ref) => ({ kind: 'participant', id: ref.id.toLowerCase() }))
                            : [];
                        lastRead = read;
                        drawGuest();
                    }

                    // Before drawing: whatever happens there, the page asks again
                    arm();

                    if (read !== null) {
                        if (stage?.scene !== 'results' && stage?.scene !== 'live' && !callShown) {
                            boardAsked = false;
                        }

                        draw();
                    }
                },
                streamLive: () => context?.streamLive?.() === true,
                ...readerOptions,
            });
            reader.start();
        },

        // The screen or the device changed (another device took the camera) - and the video's own state
        update(state) {
            const key = accessKey(state);

            // A finish, its undo or a result arrived with the state (another device, the host): may the person see it now?
            if (access !== null && key !== access) {
                reader?.readAtOnce();
            }

            access = key;

            // Live: the round's clock changed (it ended - nobody solves now): its wall, paced like a signal
            const nextClock = clockKey(state);

            if (clock !== null && nextClock !== clock && stage?.scene === 'live') {
                reader?.signal();
            }

            clock = nextClock;

            // ... and a time limit ends it with no change in the state: one read just after that moment
            const nextEnd = roundEndsAtMs(state, serverNow());

            if (nextEnd !== endsAt) {
                const now = serverNow();
                // An update seen past the end before the timer fired (a late timer, a throttled tab) still reads
                const endPassed = ending !== null && nextEnd === null && endsAt !== null && Number.isFinite(now) && endsAt + END_READ_AFTER_MS <= now;
                timers.clear(ending);
                ending = null;
                endsAt = nextEnd;

                if (endPassed && stage?.scene === 'live') {
                    reader?.signal();
                }

                if (nextEnd !== null && Number.isFinite(now)) {
                    ending = timers.set(() => {
                        ending = null;

                        if (stage?.scene === 'live') {
                            reader?.signal();
                        }
                    }, Math.max(0, nextEnd - now) + END_READ_AFTER_MS);
                }
            }

            draw();
        },

        saved() {
            reader?.readAtOnce();
        },

        received(data) {
            if (data?.type === STAGE_MESSAGE) {
                reader?.signal();
            } else if (data?.type === 'online.board' && (stage?.scene === 'results' || stage?.scene === 'live' || callShown)) {
                boardAsked = false;
                reader?.signal();
            } else if (data?.type === 'online.board' && refused === 'still_solving') {
                // The board moved: it may be this person's own result
                reader?.signal();
            }
        },

        resumed() {
            reader?.resume();
        },

        unmount() {
            reader?.stop();
            reader = null;
            timers.clear(poll);
            timers.clear(change);
            timers.clear(ending);
            timers.clear(heightRelease);
            poll = null;
            change = null;
            ending = null;
            heightRelease = null;
            endsAt = null;
            offPeople?.();
            offPeople = null;
            watchTiles(false);
            offVoices?.();
            offVoices = null;
            voicesWatched = null;
            // The panel's end ends the standing too: at the round's countdown/start (SCREENS), the guest's own puzzle
            // camera must never keep mirroring into the spectators' meeting (stage_public_room.js)
            standingOnStage(false);

            try {
                video()?.stage?.({});
                // "Watch the stage here" ends with the stage: the phone leaves the hall again
                video()?.watchStage?.(false);
            } catch (e) {
                // Gone already
            }

            // The invitation's window goes with the panel (never left open over the next screen) - also from the end of
            // `.compete`, where it stands while open
            closePrompt();
            parts?.prompt?.remove?.();
            element?.replaceChildren();
            element = null;
            parts = null;
            context = null;
            people = null;
            stage = null;
            wall = [];
            board = null;
            seenRows = null;
        },

        /** For the harness: whether the stage shows now */
        isShown() {
            return shown;
        },
    };
}

register(createStagePanel());
