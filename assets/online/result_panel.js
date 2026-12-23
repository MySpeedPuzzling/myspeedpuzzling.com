/**
 * The window after Done (docs/features/online-competitions/venue-parts.md §2 "Window after Done", "As built: screens") -
 * the `result` panel on the seam. It opens by itself the moment Done is tapped: full screen on a phone, a wide panel on
 * a computer. In this order:
 *
 * 1. the time, "Place 3 so far" (the live board's own row - board_panel.js boardShare, never a read of its own; no line
 *    while Live results are off), the undo with its seconds, then "Final" or "Waiting for the organiser". All of it is the
 *    page's own word (context.result(): compete_controller.js paintFinish() - finishCaption(), waitsForHost(),
 *    personDecision(), the finish of whichever device incl. one made offline), never a rule of its own. The undo is the
 *    page's (context.undo() - undoFinish(), with its guard against the Finished tap's own click);
 *    After the round, under the result and where it goes (the `profile` panel): "Next: Pairs" with its button - the `next_round` panel's own element, lent as the
 *    others (next_round_panel.js): the window may stand open over the page when the round ends;
 * 2. the photo row - part B, not built;
 * 3. the time-lapse: the `timelapse_video` panel's own element ("Being made" → the video), lent to the window while it is
 *    open;
 * 4. live results, the full list: the `board` panel's own element, lent the same way - one reader, one drawing;
 * 5. at the bottom the way on: "Go to the lounge" while the lounge lets this person in, and above it **"Join the talk"** while
 *    one tap may open their microphone there - the lounge card's own word (`data-lounge-talk`, lounge_panel.js talkReady():
 *    the Microphone button shown, enabled and off), never while a tap could still be the Finished one (the page's undo
 *    guard, OPEN_GUARD_MS). The tap unlocks the page's sound (context.unlockSound() - iOS plays nothing without a tap),
 *    asks the lounge for the microphone (TALK_EVENT on its card: the server's answer, then the browser's - refused = the
 *    lounge's usual line) and goes to the lounge like "Go to the lounge".
 *
 * The lent elements go back where they stood when the window closes (a marker keeps their place); the host keeps showing
 * and hiding them as ever. Closed: "My result" under the screen opens it again (on the screen after Done and after the
 * round). The pieces question at time-up and "Keep puzzling" stay as they are - the window is not on `timeup`, and on a
 * phone "Keep puzzling" is under it, there once the window is closed.
 *
 * **Platforms**: a non-modal `<dialog>` (the hosts' notice stays above it; on a computer the page beside it stays usable): Android's
 * system Back closes it first (native_overlay_controller.js closes `dialog[open]`); in the iOS app the back swipe and
 * Back close it too instead of leaving the round (the `leave-guard` bridge component, held only while it is open - the
 * mount element's `data-compete-result-guard`); Escape on a keyboard. A control that just appeared under the finger
 * that tapped Finished takes no tap for OPEN_GUARD_MS.
 *
 * **The studio goes first**: while the guest is on air the window closes and "My result" is not offered; an invitation or
 * "Go back to the studio" closes it once, then the person may open it over them (context.studio()).
 *
 * No DOM at import; the timers are injected (tests/online-round-screens-harness.mjs).
 */

import { register } from './panels.js';
import { boardShare, ownPlace } from './board_panel.js';
import { clockText, UNDO_GUARD_MS } from './compete_flow.js';
import { scrollBehavior } from '../reduced_motion.js';

export const SCREENS = Object.freeze(['finished', 'after']);
// The mount elements the window holds while it is open, in its order (templates/compete/_panels.html.twig)
export const LENT = Object.freeze(['profile', 'next_round', 'timelapse_video', 'board']);
// The page's line that must be read now, the window's first while it is open - under it nobody would see it
// (templates/compete/_video_banners.html.twig "Your connection to the studio was lost")
export const TOP_LINE = 'data-compete-top-line';
export const TICK_MS = 250;
// A control that appeared under the finger that tapped Finished takes no tap for this long - the page's one guard
// (compete_flow.js UNDO_GUARD_MS: the phone's click of the Finished tap itself)
export const OPEN_GUARD_MS = UNDO_GUARD_MS;
export const GUARD_ATTRIBUTE = 'data-compete-result-guard';
// "Join the talk" (part F): the lounge card says whether one tap may open the microphone now, and the window asks for it
// with this event on the card - the same two names as lounge_panel.js TALK_ATTRIBUTE / TALK_EVENT (not imported: that is a
// chunk of its own; tests/online-round-screens-harness.mjs pins them equal)
export const TALK_ATTRIBUTE = 'data-lounge-talk';
export const TALK_EVENT = 'compete-lounge:talk';
// The foot's buttons: "Go to the lounge" is the one way on while it stands alone, the second one under "Join the talk"
const JOIN_CLASSES = 'btn btn-primary btn-lg w-100';
const TO_LOUNGE_CLASSES = Object.freeze({ alone: 'btn btn-primary btn-lg w-100', second: 'btn btn-outline-primary btn-lg w-100' });

/**
 * Whether the lounge card offers "Join the talk" now (lounge_panel.js talkReady(): the Microphone button's own rule)
 */
export function talkOffered(card) {
    return card?.getAttribute?.(TALK_ATTRIBUTE) === '1';
}

/**
 * What the status line says under the time: `final`, `waiting` (for the organiser - late, no pictures, or a round the
 * organiser reviews), `saved`, or null while the undo runs. Read from the page's caption (compete_flow.js finishCaption()).
 *
 * @param {{caption: string, forPictures?: boolean, afterRemoval?: boolean, pictures?: boolean}|null} result   context.result()
 * @returns {{status: 'final'|'waiting'|'saved'|null, detail: string|null}}
 */
export function resultStatus(result) {
    switch (result?.caption) {
        case 'decided':
            return { status: 'final', detail: 'decided' };
        case 'recorded':
            return { status: 'final', detail: null };
        case 'waiting':
            return { status: 'waiting', detail: result.afterRemoval === true ? 'removal' : (result.forPictures === true ? 'pictures' : 'late') };
        case 'verifying':
            return { status: 'waiting', detail: 'verifying' };
        case 'saved':
            return { status: 'saved', detail: result.pictures === true ? 'saved_pictures' : 'saved' };
        default:
            return { status: null, detail: null };
    }
}

/**
 * Whether there is a result to show in the window: a time (the page's own finish or a person's decision)
 */
export function hasResult(result) {
    return result !== null && typeof result === 'object' && Number.isFinite(result.seconds);
}

export function createResultPanel({
    timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) },
    now = () => Date.now(),
    share = boardShare,
} = {}) {
    let element = null;
    let context = null;
    let parts = null;
    let screen = null;
    let ticker = null;
    let openedAt = -Infinity;
    // Lent elements: name → {node, marker}
    let lent = new Map();
    let drawn = null;
    let opener = null;
    // Done was tapped: open as soon as the page has its result (the page paints it in the same frame, the window does
    // not count on it)
    let wantsOpen = false;
    // What of the studio the page showed at the last look (context.studio())
    let studioSeen = null;
    // "Go to the lounge": the lounge's card to bring into view once the window has closed
    let toLoungeAfterClose = null;
    // When "Join the talk" last came into view: it takes the place "Go to the lounge" had, so a tap aimed at that one must
    // not open a microphone - no tap for OPEN_GUARD_MS after it appeared
    let talkShownAt = -Infinity;

    const make = (tag, className) => {
        const node = element.ownerDocument.createElement(tag);
        node.className = className;

        return node;
    };

    // A button that takes no tap right after the window appeared under the finger that tapped Finished
    const button = (className, onClick) => {
        const node = make('button', className);
        node.type = 'button';
        node.addEventListener('click', (event) => {
            if (now() - openedAt < OPEN_GUARD_MS) {
                event?.preventDefault?.();

                return;
            }

            onClick();
        });

        return node;
    };

    const isOpen = () => parts?.dialog?.open === true || parts?.dialog?.hasAttribute?.('open') === true;

    const build = () => {
        const entry = make('div', 'compete-result-entry');
        const openButton = make('button', 'btn btn-outline-primary compete-result-entry__open');
        openButton.type = 'button';
        openButton.textContent = context.t('result_open');
        openButton.addEventListener('click', () => {
            opener = openButton;
            // Opened by a tap of its own: that click is done, nothing to guard against
            openWindow({ byItself: false });
        });
        entry.append(openButton);

        const backdrop = make('div', 'compete-window-backdrop');
        backdrop.hidden = true;
        backdrop.addEventListener('click', () => {
            if (now() - openedAt >= OPEN_GUARD_MS) {
                closeWindow();
            }
        });

        const dialog = make('dialog', 'compete-window');
        dialog.setAttribute('aria-labelledby', 'compete-window-title');
        // Closed by Back, Escape or the browser - the lent elements go home. Only this window's own close: a late event
        // of a window that went (unmounted, mounted again) never touches the new one
        dialog.addEventListener('close', () => {
            if (parts?.dialog === dialog) {
                closed();
            }
        });

        const head = make('div', 'compete-window__head');
        const title = make('h2', 'compete-window__title');
        title.id = 'compete-window-title';
        title.tabIndex = -1;
        title.textContent = context.t('result_title');
        // A ✕ in the corner (the word "Close" read as the main way on; the way on is the button at the bottom)
        const close = button('btn btn-link compete-window__close', () => closeWindow());
        close.textContent = '✕';
        close.setAttribute('aria-label', context.t('result_close'));
        head.append(title, close);

        const result = make('section', 'compete-window__result');
        const time = make('div', 'compete-window__time compete-mono');
        time.setAttribute('role', 'timer');
        const place = make('p', 'compete-window__place');
        const action = make('div', 'compete-window__action');
        const undo = button('btn btn-outline-danger btn-lg compete-window__undo', () => {
            context?.undo?.();
            draw();
        });
        const status = make('p', 'compete-window__status');
        status.setAttribute('role', 'status');
        const headline = make('strong', 'compete-window__headline');
        const detail = make('span', 'compete-window__detail');
        status.append(headline, detail);
        action.append(undo, status);
        result.append(time, place, action);

        const slots = new Map(LENT.map((name) => {
            const slot = make('div', `compete-window__slot compete-window__slot--${name}`);

            return [name, slot];
        }));

        // The way on after a result: the lounge, while there is one to go to (2026-12-21) - and, while one tap may open the
        // microphone there, "Join the talk" above it (part F, 2026-12-23)
        const foot = make('div', 'compete-window__foot');
        foot.hidden = true;
        const joinTalk = button(`${JOIN_CLASSES} compete-window__join-talk`, () => joinTheTalk());
        joinTalk.hidden = true;
        const micIcon = make('i', 'bi bi-mic-fill me-2');
        micIcon.setAttribute('aria-hidden', 'true');
        const joinWords = make('span', '');
        joinWords.textContent = context.t('result_join_talk');
        joinTalk.append(micIcon, joinWords);
        const toLounge = button(`${TO_LOUNGE_CLASSES.alone} compete-window__to-lounge`, () => goToLounge());
        toLounge.textContent = context.t('result_to_lounge');
        foot.append(joinTalk, toLounge);

        const top = make('div', 'compete-window__top');
        dialog.append(head, top, result, ...slots.values(), foot);

        const nodes = [entry, backdrop, dialog];
        let guard = null;

        // The iOS app: its back swipe and Back close the window instead of leaving the round (native_leave_guard_controller.js)
        if (element.getAttribute?.(GUARD_ATTRIBUTE) === '1') {
            guard = make('div', 'compete-window__guard');
            guard.hidden = true;
            guard.setAttribute('data-controller', 'native-leave-guard');
            guard.setAttribute('data-native-leave-guard-held-value', 'false');
            guard.addEventListener('native-leave-guard:back', () => closeWindow());
            nodes.push(guard);
        }

        element.replaceChildren(...nodes);

        return { entry, openButton, backdrop, dialog, title, time, place, undo, status, headline, detail, top, slots, guard, foot, joinTalk, toLounge };
    };

    // ---- lending the board's and the time-lapse's own elements

    const lend = () => {
        const scope = element.parentElement ?? element.ownerDocument;
        const borrowed = [
            ...LENT.map((name) => [name, scope?.querySelector?.(`[data-compete-panel="${name}"]`) ?? null, parts.slots.get(name)]),
            [TOP_LINE, element.ownerDocument.querySelector?.(`[${TOP_LINE}]`) ?? null, parts.top],
        ];

        for (const [name, node, slot] of borrowed) {
            if (lent.has(name)) {
                continue;
            }

            if (node === null || node === element) {
                continue;
            }

            const marker = element.ownerDocument.createComment(`compete-panel ${name}`);
            node.parentNode?.insertBefore(marker, node);
            slot.append(node);
            lent.set(name, { node, marker });
        }
    };

    const giveBack = () => {
        for (const { node, marker } of lent.values()) {
            if (marker.parentNode !== null) {
                marker.parentNode.insertBefore(node, marker);
                marker.remove();
            }
        }

        lent = new Map();
    };

    // ---- opening and closing

    // Escape wherever the focus is (a non-modal dialog hears no key from outside it) - only while this window is the
    // topmost open dialog of the page
    const onKey = (event) => {
        if (event.key !== 'Escape' || event.defaultPrevented || !isOpen()) {
            return;
        }

        const open = [...element.ownerDocument.querySelectorAll('dialog[open]')];

        if (open[open.length - 1] !== parts.dialog) {
            return;
        }

        event.preventDefault();
        closeWindow();
    };
    let keyListening = false;

    const listenForEscape = (on) => {
        const doc = element?.ownerDocument ?? null;

        if (doc === null || on === keyListening) {
            return;
        }

        keyListening = on;

        if (on) {
            doc.addEventListener('keydown', onKey);
        } else {
            doc.removeEventListener('keydown', onKey);
        }
    };

    const hold = (held) => {
        parts?.guard?.setAttribute('data-native-leave-guard-held-value', held ? 'true' : 'false');
    };

    const openWindow = ({ byItself = true } = {}) => {
        if (parts === null || isOpen() || !hasResult(context.result?.() ?? null)) {
            return;
        }

        const studio = context.studio?.() ?? null;

        // Never over the studio's controls; over its invitation only when the person opens it
        if (studio === 'on' || (studio !== null && byItself)) {
            return;
        }

        wantsOpen = false;
        openedAt = byItself ? now() : -Infinity;
        lend();

        if (typeof parts.dialog.show === 'function') {
            parts.dialog.show();
        } else {
            parts.dialog.setAttribute('open', '');
        }

        drawn = null;
        draw();

        // What is open over the page is reported on `toggle` (native_overlay_controller.js) - an older WebView has no
        // toggle event of the dialog's own
        parts.dialog.dispatchEvent?.(new (element.ownerDocument.defaultView?.Event ?? Event)('toggle'));
        parts.backdrop.hidden = false;
        parts.entry.hidden = true;
        hold(true);
        listenForEscape(true);

        try {
            parts.title.focus({ preventScroll: true });
        } catch (e) {
            // Only where it shows
        }
    };

    const closeWindow = () => {
        if (parts === null) {
            return;
        }

        if (typeof parts.dialog.close === 'function' && parts.dialog.open === true) {
            // Fires `close` → closed()
            parts.dialog.close();
        } else {
            parts.dialog.removeAttribute?.('open');
            closed();
        }
    };

    const closed = () => {
        if (parts === null) {
            return;
        }

        giveBack();
        parts.backdrop.hidden = true;
        hold(false);
        listenForEscape(false);
        drawn = null;
        draw();

        try {
            (opener ?? parts.openButton).focus?.({ preventScroll: true });
        } catch (e) {
            // Only where it shows
        }

        opener = null;
        scrollToLounge();
    };

    // ---- drawing

    const draw = () => {
        if (element === null || parts === null) {
            return;
        }

        const result = context.result?.() ?? null;
        const open = isOpen();
        parts.entry.hidden = open || !hasResult(result) || studioSeen === 'on';

        // A host removed it, or said pieces or "did not start": the screen under the window says so
        if (open && !hasResult(result) && SCREENS.includes(screen)) {
            closeWindow();

            return;
        }

        if (!open || !hasResult(result)) {
            return;
        }

        const undoSeconds = Math.ceil(Math.max(0, result.undoLeftMs ?? 0) / 1000);
        // The page's guard against the Finished tap's own click (compete_flow.js undoGuardLeftMs()): shown, not swallowed
        const guarded = (result.undoGuardLeftMs ?? 0) > 0;
        const mine = ownPlace(share.latest(), context.participantId ?? null);
        const { status, detail } = resultStatus(result);
        const lounge = openLounge();
        parts.foot.hidden = lounge === null;
        // "Join the talk": only while the lounge says one tap opens the microphone, never while a tap could still be the
        // Finished one (the page's undo guard, the window's own just after it opened by itself)
        const talk = lounge !== null && talkOffered(lounge) && !guarded && now() - openedAt >= OPEN_GUARD_MS;
        if (talk && parts.joinTalk.hidden) {
            talkShownAt = now();
        }

        parts.joinTalk.hidden = !talk;
        // ... shown disabled meanwhile, never a tap that silently does nothing (as the undo)
        parts.joinTalk.disabled = talk && now() - talkShownAt < OPEN_GUARD_MS;
        parts.toLounge.className = `${talk ? TO_LOUNGE_CLASSES.second : TO_LOUNGE_CLASSES.alone} compete-window__to-lounge`;
        const key = JSON.stringify([result.seconds, result.limitMs ?? null, undoSeconds, guarded, status, detail, mine?.place ?? null, mine?.running ?? null]);

        if (key === drawn) {
            return;
        }

        drawn = key;
        parts.time.textContent = clockText(result.seconds * 1000, { limitMs: result.limitMs ?? null });

        if (mine?.place === null || mine === null) {
            parts.place.textContent = '';
        } else {
            parts.place.textContent = mine.running ? context.t('result_place_so_far', { place: mine.place }) : context.t('result_place', { place: mine.place });
        }

        parts.undo.hidden = undoSeconds <= 0;
        parts.undo.disabled = guarded;
        parts.undo.textContent = context.t('undo', { seconds: undoSeconds });
        parts.status.hidden = undoSeconds > 0 || status === null;
        parts.headline.textContent = status === 'final' ? context.t('result_final') : (status === 'waiting' ? context.t('result_waiting') : '');
        parts.headline.hidden = status !== 'final' && status !== 'waiting';
        parts.detail.textContent = detailText(detail);
        parts.detail.hidden = parts.detail.textContent === '';
    };

    // The lounge's card on the page, only while the lounge panel shows it and this person may be in it now: never for
    // somebody taken out or banned, nor while it is closed (lounge_panel.js `data-lounge-out`)
    const openLounge = () => {
        const scope = element.parentElement ?? element.ownerDocument;
        const panel = scope?.querySelector?.('[data-compete-panel="lounge"]') ?? null;
        const card = panel?.querySelector?.('.compete-lounge') ?? null;

        if (panel === null || panel.hidden === true || card === null || card.hidden === true) {
            return null;
        }

        return (card.getAttribute?.('data-lounge-out') ?? '') === '' ? card : null;
    };

    // Scrolled to once the window has closed (closed()): only then are the lent parts back above the lounge - the
    // dialog's `close` event comes after close() returns
    const goToLounge = () => {
        toLoungeAfterClose = openLounge();
        closeWindow();
    };

    // "Join the talk": the lounge and its microphone in one tap - inside this tap the page's sound is unlocked (iOS plays
    // nothing without one) and the lounge asked to open the microphone by its own rule (lounge_panel.js joinTalk(): the
    // server's answer, then the browser's microphone - refused there = the lounge's usual line). Asked again here: a tap
    // between two ticks must not pass the guard nor a lounge that changed its mind
    const joinTheTalk = () => {
        const result = context?.result?.() ?? null;

        if (!hasResult(result) || (result.undoGuardLeftMs ?? 0) > 0 || parts.joinTalk.hidden || now() - talkShownAt < OPEN_GUARD_MS) {
            return;
        }

        const card = openLounge();

        if (card !== null && talkOffered(card)) {
            try {
                context.unlockSound?.();
            } catch (e) {
                // The next tap tries again
            }

            const View = element.ownerDocument.defaultView;
            card.dispatchEvent?.(new (View?.CustomEvent ?? CustomEvent)(TALK_EVENT));
        }

        goToLounge();
    };

    const scrollToLounge = () => {
        const card = toLoungeAfterClose;
        toLoungeAfterClose = null;

        try {
            card?.scrollIntoView?.({ behavior: scrollBehavior(), block: 'start' });
        } catch (e) {
            // Only where it shows
        }
    };

    const detailText = (detail) => {
        switch (detail) {
            case 'decided':
                return context.t('result_decided');
            case 'pictures':
                return context.t('result_waiting_pictures');
            case 'late':
                return context.t('result_waiting_late');
            case 'removal':
                return context.t('result_waiting_removal');
            case 'verifying':
                return context.t('result_verifying');
            case 'saved':
                return context.t('result_saved');
            case 'saved_pictures':
                return context.t('result_saved_pictures');
            default:
                return '';
        }
    };

    const tick = () => {
        ticker = null;

        if (element === null) {
            return;
        }

        const studio = context.studio?.() ?? null;

        // The studio came on screen: out of its way - and the window does not open by itself later
        if (studio !== null) {
            wantsOpen = false;

            if (isOpen() && (studio === 'on' || studioSeen === null)) {
                studioSeen = studio;
                closeWindow();
            }
        }

        studioSeen = studio;

        if (wantsOpen && screen === 'finished') {
            openWindow();
        }

        draw();
        ticker = timers.set(tick, TICK_MS);
    };

    return {
        name: 'result',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            screen = null;
            drawn = null;
            wantsOpen = false;
            parts = build();
            tick();
        },

        update(state, { screen: shown }) {
            const before = screen;
            screen = shown;

            // Done was tapped (or the page came back on its screen): the window opens by itself
            if (shown === 'finished' && before !== 'finished') {
                wantsOpen = true;
                openWindow();
            } else if (shown !== 'finished') {
                wantsOpen = false;
            }

            draw();
        },

        unmount() {
            timers.clear(ticker);
            ticker = null;

            if (parts !== null) {
                if (isOpen()) {
                    parts.dialog.close?.();
                    parts.dialog.removeAttribute?.('open');
                }

                giveBack();
                hold(false);
            }

            listenForEscape(false);
            element?.replaceChildren();
            element = null;
            context = null;
            parts = null;
            screen = null;
            drawn = null;
            opener = null;
            openedAt = -Infinity;
            talkShownAt = -Infinity;
            wantsOpen = false;
        },
    };
}

export default register(createResultPanel());
