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
 *   never closer than 3 s, every 20 s without a live stream (paced_reader.js); again in resumed().
 * - **The server decides who is heard**: "Microphone" asks (`open`) - the answer is a place or a hand in line; the page
 *   publishes its microphone only while the venue answer lists it (CompeteVideoPage lounge({speak})), and plays only the
 *   voices the server lists (`heard` → the session's setVoices()), only while "Hear the talk" is on (round_settings.js
 *   `hearTalk`, the one key of the device: in the lounge on unless the device said off - its toggle writes the same key;
 *   while solving lounge_talk_panel.js plays them by the switch, off by default). A host's Mute takes the voice off the list: the microphone closes at the next read.
 * - **Video down** (video_reach.js: the page's video says it cannot reach the server, or there is no video): the
 *   microphone and the talk say "Video can't be reached" with Try again; the chat works on.
 * - **The chat** is a non-modal `<dialog>` (Android's Back closes `dialog[open]` first): lines as textContent only, at
 *   most MAX_TEXT characters with a counter, Delete on one's own, Report and "Hide this person" (this device only,
 *   HIDDEN_KEY) on the others'. A refusal says why; `too_soon` keeps the text. Once the venue read refuses the person
 *   (taken out, banned, the lounge closed) the Send box goes: the lines read so far stay, one calm line says why.
 *
 * No DOM at import; storage and the reader's timers are injected (tests/online-lounge-panel-harness.mjs).
 */
import { register } from './panels.js';
import { PacedReader } from './paced_reader.js';
import { uuidv7 } from '../uuid_v7.js';
import { hearTheTalk, saveSetting } from './round_settings.js';

export const VENUE_SIGNAL = 'online.venue';
export const CHAT_SIGNAL = 'online.lounge';
export const HIDDEN_KEY = 'msp:compete:lounge-hidden';
export const MAX_TEXT = 500;
export const SCREENS = Object.freeze(['waiting', 'finished', 'timeup', 'after', 'not_entered']);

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

export function createLoungePanel({ storage = globalThis.localStorage ?? null, readerOptions = {}, now = () => Date.now() } = {}) {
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
    let answer = null;
    // When the read behind `answer` started (now()) - the video publishes the microphone only for a read after its join
    let answerAsOfMs = null;
    let failing = false;
    let messages = new Map();
    let last = null;
    let hear = true;
    let hidden = new Set();
    let said = '';
    let busy = false;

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
    const videoText = (state) => {
        switch (state) {
            case 'down': return context.t('lounge_video_down');
            case 'mic_refused': return context.t('lounge_video_mic_refused');
            case 'away': return context.t('lounge_video_away');
            default: return context.t('lounge_video_none');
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
        const title = make('h2', 'compete-lounge__title', context.t('lounge_title'));
        const line = make('p', 'compete-lounge__line');
        line.setAttribute('role', 'status');

        const voice = make('div', 'compete-lounge__voice');
        const mic = make('button', 'btn btn-primary btn-sm compete-lounge__mic');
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
            context.video?.()?.retryVideo?.();
            context.video?.()?.retryLoungeMicrophone?.();
        });
        voice.append(mic, hand, hearSwitch, videoLine, retry);

        const openChat = make('button', 'btn btn-outline-primary btn-sm compete-lounge__open');
        openChat.type = 'button';
        openChat.addEventListener('click', () => {
            if (!box.open) {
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
        close.addEventListener('click', () => box.close());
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

        card.append(title, line, voice, openChat, box);
        element.replaceChildren(card);

        return { card, line, voice, mic, hand, hearSwitch, videoLine, retry, openChat, box, list, text, counter, send, refusal, outside };
    };

    const drawCounter = () => {
        const left = MAX_TEXT - parts.text.value.length;
        parts.counter.textContent = context.tc('lounge_chars_left', left);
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

    // The video follows the server's answer: who may be heard, whether this page plays them, whether this person speaks
    const syncVideo = (leaving = false) => {
        const video = context?.video?.() ?? null;

        if (video === null || typeof video.lounge !== 'function') {
            return;
        }

        const lounge = answer?.lounge ?? null;
        const view = voiceView(answer);
        const inside = !leaving && lounge !== null && lounge.open === true && view.state !== 'off' && view.state !== 'chat_only';
        video.lounge({
            voices: Array.isArray(lounge?.heard) ? lounge.heard : null,
            hear: inside && hear,
            speak: inside && view.state === 'speaking',
            // A rejoined hall publishes nothing on an answer from before it (compete_video_runtime.js speaksNow())
            speakAsOfMs: answerAsOfMs,
            onHallJoined: leaving ? null : () => venueReader?.signal(),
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

        venueReader?.signal();
        draw();
    };

    const micPressed = () => voice(voiceView(answer).state === 'speaking' ? 'stop' : 'open');
    const handPressed = () => voice(voiceView(answer).state === 'in_line' ? 'stop' : 'hand');

    const sendLine = async () => {
        const value = parts.text.value.trim();

        if (value === '' || busy || voiceView(answer).state === 'off') {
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
                venueReader?.signal();
            }
        }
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
            venueReader?.signal();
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
        const view = voiceView(answer);
        const video = videoState();
        const down = video !== 'ok';

        let line = '';

        if (failing && answer === null) {
            line = context.t('lounge_offline');
        } else if (lounge === null) {
            line = answer === null ? context.t('lounge_loading') : '';
        } else if (view.state === 'off') {
            line = refusalText(view.reason);
        } else if (view.state === 'chat_only') {
            line = context.t('lounge_chat_only');
        } else if (view.state === 'speaking') {
            line = context.t('lounge_speaking');
        } else if (view.state === 'in_line') {
            line = context.tc('lounge_in_line', view.place);
        } else if (view.state === 'forced') {
            line = context.t('lounge_hands_only');
        } else {
            line = context.tc('lounge_voices', lounge.voices.length, { max: lounge.maxVoices });
        }

        parts.line.textContent = said !== '' ? `${line} ${said}` : line;
        parts.card.hidden = lounge === null;

        const inside = lounge !== null && lounge.open === true && view.state !== 'off' && view.state !== 'chat_only';
        parts.voice.hidden = !inside;
        parts.openChat.hidden = lounge === null || view.state === 'off';
        parts.mic.textContent = view.state === 'speaking' ? context.t('lounge_mic_stop') : context.t('lounge_mic');
        parts.mic.setAttribute('aria-pressed', view.state === 'speaking' ? 'true' : 'false');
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

        syncVideo();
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

    const start = () => {
        listenToPeople();
        venueReader = new PacedReader({
            load: async () => {
                const startedAtMs = now();
                const read = await context.api.venue();

                return read?.kind === 'ok' && read.data !== null && typeof read.data === 'object' ? { data: read.data, startedAtMs } : null;
            },
            onAnswer: (got) => {
                const read = got?.data ?? null;

                if (read !== null && typeof read === 'object' && 'lounge' in read) {
                    const before = voiceView(answer);
                    answer = read;
                    answerAsOfMs = got.startedAtMs;
                    failing = false;

                    // Let back in ("Only take out" ended, a ban lifted): the room the server took them out of is joined
                    // again - no reload (a link already in the room ignores it)
                    if (before.state === 'off' && before.reason === 'taken_out' && voiceView(answer).state !== 'off') {
                        context.video?.()?.retryVideo?.();
                    }
                } else {
                    failing = true;
                }

                draw();
            },
            streamLive: () => context.streamLive?.() === true,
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
    };

    const stop = () => {
        venueReader?.stop();
        chatReader?.stop();
        venueReader = null;
        chatReader = null;
        offPeople?.();
        offPeople = null;
        people = null;
    };

    return {
        name: 'lounge',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            blockToken = mountElement?.dataset?.competeLoungeBlockToken || null;
            context = panelContext;
            hear = hearTheTalk(storage, { inLounge: true });
            hidden = loadHidden(storage);
            parts = build();
            start();
            draw();
        },

        update(state, view) {
            const key = accessKey(state, view?.screen);

            // A Done, an undo, the round's end: who gets in may have changed - read the venue again (spread, paced)
            if (lastAccessKey !== null && key !== lastAccessKey) {
                venueReader?.signal();
            }

            lastAccessKey = key;
            draw();
        },

        resumed() {
            venueReader?.resume();
            chatReader?.resume();
        },

        received(data) {
            if (data?.type === VENUE_SIGNAL) {
                venueReader?.signal();
            } else if (data?.type === CHAT_SIGNAL) {
                chatReader?.signal();
            }
        },

        unmount() {
            // Out of the lounge's sound: the microphone closes, nobody is played
            syncVideo(true);
            stop();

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
            failing = false;
            messages = new Map();
            last = null;
            said = '';
            busy = false;
        },
    };
}

register(createLoungePanel());
