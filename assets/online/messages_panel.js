/**
 * Messages between a puzzler and the hosts on the compete page (docs/features/online-competitions/venue-parts.md §2
 * "Message the hosts", "A host's message") - a panel on the seam (panels.js).
 *
 * **To the hosts**: a quiet "Message the hosts" link under the board opens a sheet: "I'm done - my time is <the round's
 * time at the tap>" (only while the round's clock runs), "I have a problem", or a text of at most MAX_TEXT characters.
 * Also there: somebody who checked in, whose round runs and whose partner no host has confirmed yet ("I have a problem" or a
 * text). The moment is the tap of the link, on the synchronised clock (`claimedMs`); the server keeps its own arrival beside it.
 * It works from any device that opened the personal link - no video, no entry, also after a takeover. Sent through an
 * outbox in localStorage (per participant, the id made at the tap): a lost connection keeps it, a resend is one message
 * (the server is idempotent per id). It never makes a result - a host decides in the control room.
 *
 * The sheet is a non-modal `<dialog>`: Android's system Back closes it first (native_overlay_controller.js closes
 * `dialog[open]`), the typed text stays for the next opening. Opening it brings it into view with its first choice
 * focused (it sits under the board, below the fold on a phone).
 *
 * **From the hosts**: their message to everybody in the round covers the top of the screen, with a sound, until OK - OK
 * answers every message up to the newest one shown. The newest shows in full, the earlier ones waiting behind "+N more";
 * the texts scroll inside a bounded box, so Finished below stays free. OK is kept per device (`OK_KEY`), so a reload shows only what was
 * not answered yet. **Only what is news to this device alerts**: a message that arrived at most FRESH_MS before the
 * device first read this link's messages (`SINCE_KEY`, the server's clock of that answer), or after it. Older ones - the
 * round's last three a device opened mid-round gets with its first read - are only in "read again", as seen. The last
 * HISTORY can be read again. A device that films while another device of the entry has the sound (compete_flow.js
 * devicePlan()) shows it quietly. The messages carry no name of anybody; their order is the server's (`seq`, the
 * order they were committed in).
 *
 * **In the lobby** (`waiting`) the hosts' newest message stays readable in a line above the rest - after its OK too.
 *
 * **Between two rounds** (README §5.4 "After a round"): while the page stays with a round that is over, what the hosts of the
 * next one say (the state's `nextRound`) is shown as well - its name beside it - and somebody who writes to the hosts after it
 * answers that round (the sheet says so). Each round numbers its messages itself, so each has its own cursor (`nextAfter`).
 *
 * **When it reads** `GET …/messages?after=<id>` (compete_api.js messages()): at once when it mounts; on the data-free
 * signal `online.message` of the round's stopwatch topic after a random 0-2 s; never closer than 3 s; every 20 s without
 * a live stream (paced_reader.js, like the board); a failed read again after 3, 6, 12… ≤ 20 s, also with a stream; again
 * when the page is back (resumed(): shown again, online again - the outbox goes then too). `more` = another page right
 * after.
 */
import { register } from './panels.js';
import { deriveView, formatClock, readClock } from './round_state.js';
import { DEVICE_KEY, devicePlan, loadDeviceMode } from './compete_flow.js';
import { PacedReader } from './paced_reader.js';
import { deviceStorage } from './round_settings.js';
import { Beeps } from './beeps.js';
import { uuidv7 } from '../uuid_v7.js';
import { scrollBehavior } from '../reduced_motion.js';

export const MESSAGE_SIGNAL = 'online.message';
export const OK_KEY = 'msp:compete:messages-ok:';
export const SINCE_KEY = 'msp:compete:messages-since:';
// A host's message this long before the device's first read still alerts: "Restart in 2 minutes" sent just before a
// puzzler opened the link is news to them, the round's start an hour ago is not
export const FRESH_MS = 120_000;
export const OUTBOX_KEY = 'msp:compete:messages-outbox:';
export const MAX_TEXT = 300;
export const HISTORY = 3;
export const KEPT_OK = 50;
export const OUTBOX_MAX = 10;
export const RETRY_MS = 15_000;
// The lobby: the hosts' newest message stays there to be read (venue-parts.md §2 "Get ready")
export const LAST_SCREEN = 'waiting';
// The link to the hosts: while the round is on or just over, and on a device that lost Done (taken over, second screen)
export const LINK_SCREENS = Object.freeze(['running', 'finished', 'timeup', 'after', 'taken_over', 'second_screen']);
// The screens of a standing finish (not undone, not continued) - the sheet offers no "I'm done" there
export const FINISHED_SCREENS = Object.freeze(['finished', 'after']);
// ... and the one of somebody who checked in and whose partner no host has confirmed, once their round runs without them
// (`round.awaits`, venue-parts.md §9) - without "I'm done": they have not started
const AWAITING_SCREEN = 'not_entered';
// A timer set further ahead than about 24 days fires at once
const LONGEST_TIMER_MS = 3_600_000;
// A host's message reaches every screen with a link that still works
export const SCREENS = Object.freeze([
    'welcome',
    'checklist',
    'practice',
    'waiting',
    'countdown',
    'running',
    'finished',
    'timeup',
    'after',
    'no_round',
    'not_entered',
    'taken_over',
    'second_screen',
]);
const KINDS = ['done', 'problem', 'text'];
// The server says the message will never be taken - dropped from the outbox, the puzzler told
const REFUSALS_SHOWN = ['empty', 'too_long', 'not_in_round', 'too_many_in_round', 'invalid', 'taken'];

function readJson(storage, key) {
    try {
        const raw = storage?.getItem(key) ?? null;

        return raw === null ? null : JSON.parse(raw);
    } catch (e) {
        return null;
    }
}

function writeJson(storage, key, value) {
    try {
        storage?.setItem(key, JSON.stringify(value));
    } catch (e) {
        // A full or private storage - kept for this page only
    }
}

/**
 * The host messages this device answered with OK (the newest KEPT_OK)
 */
export function loadOk(storage, participantId) {
    const ids = readJson(storage, OK_KEY + participantId);

    return new Set(Array.isArray(ids) ? ids.filter((id) => typeof id === 'string') : []);
}

export function saveOk(storage, participantId, ids) {
    writeJson(storage, OK_KEY + participantId, [...ids].slice(-KEPT_OK));
}

/**
 * When this device first read the link's messages (the server's clock), null before its first read
 */
export function loadSince(storage, participantId) {
    const since = readJson(storage, SINCE_KEY + participantId);

    return Number.isFinite(since) ? since : null;
}

export function saveSince(storage, participantId, sinceMs) {
    writeJson(storage, SINCE_KEY + participantId, sinceMs);
}

/**
 * The messages to the hosts not sent yet, oldest first
 */
export function loadOutbox(storage, participantId) {
    const items = readJson(storage, OUTBOX_KEY + participantId);

    return Array.isArray(items) ? items.filter((item) => typeof item?.id === 'string' && KINDS.includes(item.kind)) : [];
}

export function saveOutbox(storage, participantId, items) {
    writeJson(storage, OUTBOX_KEY + participantId, items.slice(-OUTBOX_MAX));
}

/**
 * Whether this device plays the sound of a host's message: a device that only films while another device of the entry
 * has the sound stays quiet (the same rule as the round's sounds - compete_flow.js devicePlan())
 */
export function deviceHasSound(storage, participantId, state) {
    let deviceId = null;

    try {
        deviceId = storage?.getItem(DEVICE_KEY) ?? null;
    } catch (e) {
        deviceId = null;
    }

    if (deviceId === null || participantId === null) {
        return true;
    }

    try {
        return devicePlan({ mode: loadDeviceMode(storage, participantId), state, deviceId }).sound !== false;
    } catch (e) {
        return true;
    }
}

/**
 * The host messages known after an answer: in the server's order (each answer continues where the last one ended -
 * `seq`, never re-sorted by arrival or id), each once, the newest HISTORY × 4 kept
 */
export function mergeMessages(known, incoming) {
    const merged = [...known];
    const ids = new Set(known.map((message) => message.id));

    for (const message of Array.isArray(incoming) ? incoming : []) {
        if (typeof message?.id === 'string' && typeof message.text === 'string' && !ids.has(message.id)) {
            ids.add(message.id);
            merged.push({ id: message.id, text: message.text, atMs: Number.isFinite(message.atMs) ? message.atMs : 0 });
        }
    }

    return merged.slice(-HISTORY * 4);
}

/**
 * Whether a host message is news to this device: it arrived after - or at most FRESH_MS before - the device's first read
 */
export function isNews(message, sinceMs) {
    return sinceMs === null || message.atMs >= sinceMs - FRESH_MS;
}

/**
 * What the top of the screen shows: the host messages news to this device and not answered with OK, oldest first (at
 * most HISTORY)
 */
export function unanswered(messages, okIds, sinceMs = null) {
    return messages.filter((message) => !okIds.has(message.id) && isNews(message, sinceMs)).slice(-HISTORY);
}

/**
 * The ids OK answers: every message up to the newest one shown - also the older ones the top had no room for
 */
export function answeredByOk(messages, okIds, sinceMs = null) {
    const shown = unanswered(messages, okIds, sinceMs);

    if (shown.length === 0) {
        return [];
    }

    const newest = messages.findIndex((message) => message.id === shown[shown.length - 1].id);

    return messages.slice(0, newest + 1).map((message) => message.id);
}

/**
 * The round's time at a tap: the clock's elapsed time while it runs, else null (no "my time is" then)
 */
export function timeAtTap(state, serverNowMs) {
    try {
        const view = deriveView(state, serverNowMs);

        return view.screen === 'running' ? view.elapsedMs : null;
    } catch (e) {
        return null;
    }
}

/**
 * The panel itself - created per mount
 */
export function createMessagesPanel({ storage = deviceStorage(), readerOptions = {}, beeps = null, newId = () => uuidv7(), timers = null } = {}) {
    const clock = timers ?? { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) };
    let element = null;
    let context = null;
    let reader = null;
    let parts = null;
    let state = null;
    let screen = null;
    let roundId = null;
    let cursor = null;
    // One more with every round change - an answer to a read of the round before is left alone
    let generation = 0;
    let messages = [];
    let mine = [];
    // The round that is next for a page that stays with one that is over: {id, name, cursor, messages, mine} - null else
    let next = null;
    // The server answers about that round already, the page did not go on yet (compete_controller.js waitsToGoOn())
    let servedNext = false;
    let okIds = new Set();
    // When this device first read the link's messages (SINCE_KEY) - null until the first answer
    let sinceMs = null;
    let announced = new Set();
    let outbox = [];
    let sending = false;
    let retryTimer = null;
    // The link comes at the round's start by itself (AWAITING_SCREEN) - the state does not change then
    let startTimer = null;
    let sheet = null;
    // The text typed into a sheet Back closed - the next sheet starts with it
    let draft = '';
    // The sheet drawn into the box now - drawn anew only when another one opens, never under the puzzler's finger
    let drawnSheet = null;
    let historyOpen = false;
    // The earlier messages of the notice shown too ("+N more" tapped) - until OK
    let noticeExpanded = false;
    // What the notice shows now (expanded or not + the ids) - drawn anew only when it changes
    let drawnNotice = null;
    // The newest message drawn in the lobby's line (its id) - drawn anew only when it changes
    let drawnLast = null;
    let note = '';
    let sound = null;
    let unlockListener = null;
    let participantId = null;
    let store = storage;

    const make = (tag, className) => {
        const node = element.ownerDocument.createElement(tag);
        node.className = className;

        return node;
    };

    const button = (className, text, onClick) => {
        const node = make('button', className);
        node.type = 'button';
        node.textContent = text;
        node.addEventListener('click', onClick);

        return node;
    };

    // ---- the messages of the round on the page and of the next one

    // Each round's in its own order, between the two by their moment
    const shownMessages = () => {
        const merged = [];
        const [own, others] = [[...messages], [...(next?.messages ?? [])]];

        while (own.length > 0 || others.length > 0) {
            merged.push(others.length === 0 || (own.length > 0 && own[0].atMs <= others[0].atMs) ? own.shift() : others.shift());
        }

        return merged;
    };

    const isOfNext = (message) => next !== null && next.messages.includes(message);

    const textOf = (message) => (isOfNext(message) ? `${next.name}: ${message.text}` : message.text);

    const ownMessages = () => [...mine, ...(next?.mine ?? [])].sort((a, b) => (b.receivedMs ?? 0) - (a.receivedMs ?? 0));

    // The hosts spoke last about the next round: what is written now answers that
    const answersNext = () => {
        const last = shownMessages().pop();

        return last !== undefined && isOfNext(last);
    };

    const build = () => {
        const notice = make('section', 'compete-messages__notice');
        notice.setAttribute('role', 'alertdialog');
        notice.setAttribute('aria-live', 'assertive');
        notice.hidden = true;
        const bar = make('div', 'compete-messages__bar');
        // A non-modal <dialog>: Android's system Back closes it (native_overlay_controller.js), the text stays
        const box = make('dialog', 'compete-messages__box');
        box.addEventListener('close', () => {
            // Closed by Back (or the browser) while a sheet was meant to be open - not the close draw() made itself
            if (sheet !== null && !box.open) {
                draft = sheet.text;
                sheet = null;
                draw();
            }
        });
        const status = make('p', 'compete-messages__status');
        status.setAttribute('role', 'status');
        const history = make('div', 'compete-messages__history');
        history.hidden = true;
        // The lobby's "the hosts' last message" (venue-parts.md §2 "Get ready")
        const last = make('p', 'compete-messages__last');
        last.hidden = true;
        element.replaceChildren(notice, bar, status, box, history, last);

        return { last, notice, bar, status, box, history };
    };

    // ---- reading the host messages

    const startReading = () => {
        reader = new PacedReader({
            load: async () => {
                const asked = { cursor, nextCursor: next?.cursor ?? null, servedNext, generation };
                const read = await context.api.messages?.(servedNext
                    ? { after: asked.nextCursor }
                    : { after: asked.cursor, ...(next === null ? {} : { nextAfter: asked.nextCursor }) });

                return read?.kind === 'ok' ? { data: read.data, asked } : null;
            },
            onAnswer: (read) => received(read),
            streamLive: () => context.streamLive?.() === true,
            ...readerOptions,
        });
        reader.start();
    };

    const received = (read) => {
        if (read === null || read.data === null || typeof read.data !== 'object') {
            return;
        }

        const { data, asked } = read;

        // Asked before the page moved to another round (update() started over), or with a cursor an answer meanwhile
        // moved: the next read is the one that counts
        if (asked.generation !== generation || asked.cursor !== cursor || asked.nextCursor !== (next?.cursor ?? null)) {
            return;
        }

        const answered = typeof data.roundId === 'string' ? data.roundId.toLowerCase() : null;

        // The server is at the next round, the page not yet: asked again as that round is read
        if ((next !== null && answered === next.id) !== asked.servedNext) {
            servedNext = !asked.servedNext;
            reader?.signal();

            return;
        }

        // The device's first read: what arrived before it (and FRESH_MS more) is no news here
        if (sinceMs === null) {
            const atMs = [data, data.next].flatMap((one) => (Array.isArray(one?.messages) ? one.messages : [])).map((message) => (Number.isFinite(message?.atMs) ? message.atMs : 0));
            sinceMs = Number.isFinite(data.serverNowMs) ? data.serverNowMs : Math.max(0, ...atMs);
            saveSince(store, participantId, sinceMs);
        }

        const lastOf = (one) => (Array.isArray(one.messages) && typeof one.messages[one.messages.length - 1]?.id === 'string' ? one.messages[one.messages.length - 1].id : null);

        if (!servedNext) {
            messages = mergeMessages(messages, data.messages);
            mine = Array.isArray(data.mine) ? data.mine : mine;
            cursor = lastOf(data) ?? cursor;
        }

        const ofNext = servedNext ? data : data.next ?? null;

        if (next !== null && ofNext !== null && String(ofNext.roundId ?? '').toLowerCase() === next.id) {
            next.messages = mergeMessages(next.messages, ofNext.messages);
            next.mine = Array.isArray(ofNext.mine) ? ofNext.mine : next.mine;
            next.cursor = lastOf(ofNext) ?? next.cursor;
        }

        if (data.more === true || data.next?.more === true) {
            reader?.signal();
        }

        announce();
        draw();
    };

    // A message shown for the first time on this page: the sound, on the device that has it
    const announce = () => {
        const fresh = unanswered(shownMessages(), okIds, sinceMs).filter((message) => !announced.has(message.id));

        if (fresh.length === 0) {
            return;
        }

        fresh.forEach((message) => announced.add(message.id));

        if (context.preview !== true && deviceHasSound(store, participantId, state)) {
            try {
                (sound ??= new Beeps()).notice();
            } catch (e) {
                // No sound - the screen carries it
            }
        }
    };

    const ok = () => {
        noticeExpanded = false;
        answeredByOk(shownMessages(), okIds, sinceMs).forEach((id) => okIds.add(id));
        saveOk(store, participantId, okIds);
        draw();
    };

    // ---- sending to the hosts

    const serverNow = () => context.clock?.serverNow?.() ?? Date.now();

    const hasLink = () => LINK_SCREENS.includes(screen)
        || (screen === AWAITING_SCREEN && state?.round?.awaits === 'to_confirm' && timeAtTap(state, serverNow()) !== null);

    const drawAtTheStart = () => {
        clock.clear(startTimer);
        startTimer = null;
        const waitsMs = screen === AWAITING_SCREEN && state?.round?.awaits === 'to_confirm' ? (readClock(state)?.startedAtMs ?? 0) - serverNow() : 0;

        if (waitsMs > 0) {
            startTimer = clock.set(() => {
                drawAtTheStart();
                draw();
            }, Math.min(waitsMs, LONGEST_TIMER_MS));
        }
    };

    const openSheet = () => {
        const claimedMs = Math.round(serverNow());
        const toNext = answersNext();
        // A standing finish of the page's own (the finished/after screen with its result - context.result()): no "I'm
        // done - my time is …", it invited a second, confusing time report (2026-12-21). After an undo or "Keep puzzling"
        // the page is back on `running` and the chip with its time is as before - the screen decides, never the result
        // alone (it may still be the one painted before the undo)
        const finished = FINISHED_SCREENS.includes(screen) && Number.isFinite(context.result?.()?.seconds);
        // One sheet at a time: the lounge's chat goes (its typed text stays in it)
        for (const chat of element?.ownerDocument?.querySelectorAll?.('dialog.compete-lounge__box[open]') ?? []) {
            chat.close();
        }
        sheet = {
            claimedMs,
            elapsedMs: screen === AWAITING_SCREEN || finished ? null : timeAtTap(state, claimedMs),
            roundId: toNext ? next.id : roundId,
            about: toNext ? next.name : null,
            text: draft,
        };
        note = '';
        draw();
    };

    const closeSheet = () => {
        sheet = null;
        draft = '';
        draw();
    };

    const send = (kind, text = null) => {
        if (sheet === null || context.preview === true) {
            return;
        }

        const item = { id: newId(), roundId: sheet.roundId, kind, text: kind === 'text' ? String(text ?? '').trim().slice(0, MAX_TEXT) : null, claimedMs: sheet.claimedMs };

        if (kind === 'text' && item.text === '') {
            return;
        }

        outbox.push(item);
        saveOutbox(store, participantId, outbox);
        sheet = null;
        draft = '';
        note = context.t('messages_sending');
        draw();
        flush();
    };

    const scheduleRetry = () => {
        clock.clear(retryTimer);
        retryTimer = outbox.length === 0 || element === null ? null : clock.set(() => {
            retryTimer = null;
            flush();
        }, RETRY_MS);
    };

    const flush = async () => {
        if (sending || element === null || outbox.length === 0) {
            return;
        }

        sending = true;

        while (outbox.length > 0 && element !== null) {
            const item = outbox[0];
            let answer = null;

            try {
                answer = await context.api.sendMessage?.(item);
            } catch (e) {
                answer = null;
            }

            if (element === null) {
                break;
            }

            const data = answer?.kind === 'ok' ? answer.data : null;

            if (data === null || data.refused === 'too_many_now') {
                note = data === null ? context.t('messages_waiting') : context.t('messages_refused_too_many');
                break;
            }

            outbox.shift();
            saveOutbox(store, participantId, outbox);
            note = data.sent === true ? context.t('messages_sent') : (REFUSALS_SHOWN.includes(data.refused) ? context.t('messages_refused') : '');

            if (data.sent === true) {
                reader?.signal();
            }
        }

        sending = false;
        scheduleRetry();
        draw();
    };

    // ---- drawing

    const drawNotice = () => {
        const shown = unanswered(shownMessages(), okIds, sinceMs);
        parts.notice.hidden = shown.length === 0;

        if (shown.length === 0) {
            noticeExpanded = false;
            drawnNotice = null;
            parts.notice.replaceChildren();

            return;
        }

        // Drawn anew only when what it shows changed - never under a finger scrolling its texts
        const key = `${noticeExpanded ? 'all' : 'newest'}:${shown.map((message) => message.id).join(',')}`;

        if (key === drawnNotice) {
            return;
        }

        drawnNotice = key;

        const title = make('h2', 'compete-messages__notice-title');
        const newest = shown[shown.length - 1];
        title.textContent = isOfNext(newest) ? `${context.t('messages_notice_title')} · ${next.name}` : context.t('messages_notice_title');
        // The newest in full, the earlier ones behind "+N more" (newest first, like "read again") - the notice stays low
        // enough to leave Finished free (its texts scroll inside a bounded box, compete.scss)
        const list = make('div', 'compete-messages__notice-texts');
        (noticeExpanded ? [...shown].reverse() : shown.slice(-1)).forEach((message) => {
            const line = make('p', 'compete-messages__notice-text');
            line.textContent = message === newest ? message.text : textOf(message);
            list.append(line);
        });
        const actions = make('div', 'compete-messages__notice-actions');
        const earlier = shown.length - 1;

        if (!noticeExpanded && earlier > 0) {
            actions.append(button('btn btn-link btn-sm compete-messages__more', context.tc('messages_more', earlier), () => {
                noticeExpanded = true;
                draw();
            }));
        }

        actions.append(button('btn btn-light compete-messages__ok', context.t('messages_ok'), ok));
        parts.notice.replaceChildren(title, list, actions);
    };

    const drawBar = () => {
        const nodes = [];

        if (hasLink() && context.preview !== true && sheet === null) {
            nodes.push(button('btn btn-link btn-sm compete-messages__link', context.t('messages_link'), openSheet));
        }

        if (shownMessages().length > 0) {
            const count = Math.min(shownMessages().length, HISTORY);
            nodes.push(button('btn btn-link btn-sm compete-messages__link', context.tc('messages_history', count), () => {
                historyOpen = !historyOpen;
                draw();
            }));
        }

        parts.bar.replaceChildren(...nodes);
    };

    // The sheet opens under the board, often below the fold on a phone: brought into view (centred - the host's notice
    // covers the top) with its first choice focused, never the text field (that would raise the keyboard)
    const reveal = (box, first) => {
        try {
            first?.focus?.({ preventScroll: true });
            box.scrollIntoView?.({ behavior: scrollBehavior(), block: 'center' });
        } catch (e) {
            // Only where it shows
        }
    };

    const drawSheet = () => {
        const box = parts.box;

        if (sheet === null) {
            drawnSheet = null;

            if (box.open) {
                box.close();
            }

            box.replaceChildren();

            return;
        }

        const opening = !box.open;

        if (opening) {
            box.show();
            // What is open over the page is reported on `toggle` (native_overlay_controller.js) - a WebView older than
            // the dialog's own toggle event gets this one
            box.dispatchEvent?.(new Event('toggle'));
        }

        if (drawnSheet === sheet) {
            return;
        }

        drawnSheet = sheet;

        const title = make('h2', 'compete-messages__title');
        title.textContent = sheet.about === null ? context.t('messages_title') : `${context.t('messages_title')} · ${sheet.about}`;
        const nodes = [title];

        if (sheet.elapsedMs !== null) {
            nodes.push(button('btn btn-primary compete-messages__choice', context.t('messages_done', { time: formatClock(sheet.elapsedMs) }), () => send('done')));
        }

        nodes.push(button('btn btn-outline-secondary compete-messages__choice', context.t('messages_problem'), () => send('problem')));

        const label = make('label', 'compete-messages__label');
        label.textContent = context.t('messages_text_label');
        const field = make('textarea', 'form-control compete-messages__text');
        field.setAttribute('maxlength', String(MAX_TEXT));
        field.setAttribute('rows', '3');
        field.value = sheet.text;
        const left = make('span', 'compete-messages__left');
        const showLeft = () => {
            const count = MAX_TEXT - String(field.value ?? '').length;
            left.textContent = context.tc('messages_chars_left', count);
        };
        field.addEventListener('input', () => {
            sheet.text = String(field.value ?? '');
            showLeft();
        });
        showLeft();
        label.append(field);

        const actions = make('div', 'compete-messages__actions');
        actions.append(
            button('btn btn-primary btn-sm', context.t('messages_send'), () => send('text', field.value)),
            button('btn btn-link btn-sm', context.t('messages_cancel'), closeSheet),
            left,
        );
        nodes.push(label, actions);
        parts.box.replaceChildren(...nodes);

        if (opening) {
            reveal(box, nodes.find((node) => node.tagName?.toLowerCase() === 'button') ?? null);
        }
    };

    const drawStatus = () => {
        // The newest of the own messages (the answer lists them newest first)
        const last = ownMessages()[0] ?? null;
        let line = note;

        if (outbox.length === 0 && last !== null && note !== context.t('messages_refused')) {
            line = last.handled === true ? context.t('messages_handled') : (last.read === true ? context.t('messages_seen') : context.t('messages_sent'));
        }

        parts.status.textContent = line;
        parts.status.hidden = line === '';
    };

    const drawHistory = () => {
        parts.history.hidden = !historyOpen || shownMessages().length === 0;

        if (parts.history.hidden) {
            parts.history.replaceChildren();

            return;
        }

        const title = make('h3', 'compete-messages__history-title');
        title.textContent = context.t('messages_history_title');
        const list = make('ul', 'compete-messages__history-list');
        shownMessages().slice(-HISTORY).reverse().forEach((message) => {
            const item = make('li', 'compete-messages__history-item');
            item.textContent = textOf(message);
            list.append(item);
        });
        parts.history.replaceChildren(title, list);
    };

    // The lobby (`waiting`): the hosts' newest message stays readable there after its OK - the round's instructions
    const drawLast = () => {
        const newest = screen === LAST_SCREEN && messages.length > 0 ? messages[messages.length - 1] : null;
        const key = newest === null ? null : newest.id;

        if (key === drawnLast) {
            return;
        }

        drawnLast = key;
        parts.last.hidden = newest === null;

        if (newest === null) {
            parts.last.replaceChildren();

            return;
        }

        const title = make('strong', 'compete-messages__last-title');
        title.textContent = context.t('messages_notice_title');
        const text = make('span', 'compete-messages__last-text');
        text.textContent = newest.text;
        parts.last.replaceChildren(title, text);
    };

    const draw = () => {
        if (element === null || parts === null) {
            return;
        }

        drawLast();
        drawNotice();
        drawBar();
        drawSheet();
        drawStatus();
        drawHistory();
    };

    return {
        name: 'messages',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            participantId = typeof context.participantId === 'string' ? context.participantId : null;
            // An organiser's preview keeps nothing on the device
            store = context.preview === true ? null : storage;
            okIds = loadOk(store, participantId);
            sinceMs = loadSince(store, participantId);
            outbox = loadOutbox(store, participantId);
            sound = beeps;
            parts = build();

            // The sound may only start after a tap on the page (iOS) - any tap unlocks it
            const doc = element.ownerDocument;
            unlockListener = () => {
                try {
                    (sound ??= new Beeps()).unlock();
                } catch (e) {
                    // No sound
                }
            };
            doc.addEventListener?.('pointerdown', unlockListener, { capture: true, passive: true });

            startReading();
            draw();
            flush();
        },

        update(nextState, { screen: shown }) {
            state = nextState;
            const round = nextState?.round ?? null;
            const nextRoundId = typeof round?.id === 'string' ? round.id.toLowerCase() : null;

            // Another round: its own messages, read from the start (the first round the page learns is the one the
            // read of mount() asked the server about - the link's round)
            if (nextRoundId !== roundId) {
                const hadRound = roundId !== null;
                roundId = nextRoundId;

                if (hadRound) {
                    generation += 1;
                    // The page went on: what the hosts of this round said while it stayed is there already
                    const known = next !== null && next.id === roundId ? next : null;
                    cursor = known?.cursor ?? null;
                    messages = known?.messages ?? [];
                    mine = known?.mine ?? [];
                    next = null;
                    servedNext = false;
                    reader?.signal();
                }
            }

            const ahead = nextState?.nextRound ?? null;
            const aheadId = typeof ahead?.id === 'string' ? ahead.id.toLowerCase() : null;

            if (aheadId !== (next?.id ?? null)) {
                generation += 1;
                next = aheadId === null ? null : { id: aheadId, name: String(ahead.name ?? ''), cursor: null, messages: [], mine: [] };
                servedNext = false;
                reader?.signal();
            }

            if (shown !== screen) {
                screen = shown;

                if (!hasLink()) {
                    sheet = null;
                }
            }

            drawAtTheStart();
            draw();
        },

        // The page is back (shown again, online again - panels.js resumed()): the messages sent meanwhile are read
        // (spread), what waits in the outbox goes now
        resumed() {
            reader?.resume();
            flush();
        },

        received(data) {
            if (data?.type === MESSAGE_SIGNAL && reader !== null && (roundId === null || [roundId, next?.id].includes(String(data.roundId ?? '').toLowerCase()))) {
                reader.signal();
            }
        },

        unmount() {
            reader?.stop();
            reader = null;
            clock.clear(retryTimer);
            retryTimer = null;
            clock.clear(startTimer);
            startTimer = null;
            element?.ownerDocument?.removeEventListener?.('pointerdown', unlockListener, { capture: true });
            unlockListener = null;
            element?.replaceChildren();
            element = null;
            context = null;
            parts = null;
            state = null;
            screen = null;
            roundId = null;
            cursor = null;
            messages = [];
            mine = [];
            next = null;
            servedNext = false;
            announced = new Set();
            sheet = null;
            draft = '';
            drawnSheet = null;
            sinceMs = null;
            historyOpen = false;
            noticeExpanded = false;
            drawnNotice = null;
            drawnLast = null;
            note = '';
            sending = false;
        },
    };
}

register(createMessagesPanel());
