/**
 * The practice in four steps with dots (docs/features/online-competitions/venue-parts.md §2 "Practice", "As built:
 * screens") - a panel on the seam, under the practice screen (templates/compete/_screen_practice.html.twig: the yellow
 * bar "Nothing is saved. Round 1 starts in 12 minutes" + "End the practice", the 3-2-1, the clock, Finished).
 *
 * 1. 3-2-1 and the clock runs; 2. two robots finish and appear in the practice's own live results; 3. Done, then "I
 * tapped by mistake" for 10 seconds; 4. the lounge: raise a hand, the microphone on with a level bar on this device
 * only - then "You are ready". Which step is on is compete_flow.js practiceStep(); the robots' list is
 * practiceBoard() drawn like the real board (board_panel.js boardView(), drawBoardRow()).
 *
 * **It runs in the browser only**: no event, no medium, no read, no outbox, presence or state - the context's
 * practice() / undoPractice() / endPractice() change the page's practice object and nothing else, the microphone's level
 * never leaves the device (mic_level.js). The robots exist in this panel only. When the real countdown starts the
 * practice closes by itself (compete_flow.js practiceEndsNow()): the screen goes, this panel unmounts and closes the
 * microphone.
 *
 * No DOM at import; the timers and the microphone are injected (tests/online-round-screens-harness.mjs).
 */

import { register } from './panels.js';
import { PRACTICE_ROBOTS, PRACTICE_SELF, PRACTICE_STEPS, practiceBoard, practiceStep, practiceUndoLeftMs, undoGuardLeftMs } from './compete_flow.js';
import { boardView, drawBoardRow } from './board_panel.js';
import { openMicLevel } from './mic_level.js';

export const TICK_MS = 250;
// The practice's live results keep the height of this many rows - nothing moves when a robot comes in
export const ROWS_SHOWN = PRACTICE_ROBOTS.length + 1;

export function createPracticePanel({
    timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) },
    mic = (options) => openMicLevel({ ...options, durationMs: null }),
} = {}) {
    let element = null;
    let context = null;
    let parts = null;
    let ticker = null;
    let startedAtMs = null;
    let hand = false;
    let micHandle = null;
    let measured = false;
    let micNote = '';
    let drawn = null;
    let pageListeners = null;

    const make = (tag, className) => {
        const node = element.ownerDocument.createElement(tag);
        node.className = className;

        return node;
    };

    const button = (className, onClick) => {
        const node = make('button', className);
        node.type = 'button';
        node.addEventListener('click', onClick);

        return node;
    };

    const now = () => context?.clock?.serverNow?.() ?? Date.now();
    const practice = () => (typeof context?.practice === 'function' ? context.practice() : null);

    const robotName = (id) => {
        if (id === PRACTICE_ROBOTS[0].id) {
            return context.t('practice_robot_1');
        }

        return id === PRACTICE_ROBOTS[1].id ? context.t('practice_robot_2') : null;
    };

    const stepText = (step) => {
        switch (step) {
            case 1:
                return context.t('practice_step_1');
            case 2:
                return context.t('practice_step_2');
            case 3:
                return context.t('practice_step_3');
            default:
                return context.t('practice_step_4');
        }
    };

    const build = () => {
        const box = make('section', 'compete-practice-steps');
        const dots = make('ol', 'compete-practice-dots');

        for (let index = 1; index <= PRACTICE_STEPS; index++) {
            const dot = make('li', 'compete-practice-dots__dot');
            dot.setAttribute('aria-hidden', 'true');
            dots.append(dot);
        }

        const step = make('p', 'compete-practice-step');
        step.setAttribute('role', 'status');
        const undoBox = make('div', 'compete-practice-undo');
        const undo = button('btn btn-outline-danger compete-practice-undo__button', () => {
            context?.undoPractice?.();
            draw();
        });
        undoBox.append(undo);

        const board = make('div', 'compete-board compete-practice-board');
        const title = make('h2', 'compete-board__title');
        title.textContent = context.t('board_title');
        const rows = make('ol', 'compete-board__rows compete-practice-board__rows');
        rows.style.setProperty('--compete-practice-rows', String(ROWS_SHOWN));
        board.append(title, rows);

        const lounge = make('div', 'compete-practice-lounge');
        const loungeTitle = make('h3', 'compete-practice-lounge__title');
        loungeTitle.textContent = context.t('practice_lounge_title');
        const handButton = button('btn btn-outline-primary compete-practice-lounge__hand', () => {
            hand = !hand;
            draw();
        });
        const handNote = make('p', 'compete-practice-lounge__note');
        const micButton = button('btn btn-outline-primary compete-practice-lounge__mic', () => (micHandle === null ? micOn() : micOff()));
        const level = make('div', 'compete-level');
        level.setAttribute('aria-hidden', 'true');
        const bar = make('span', 'compete-level__bar');
        level.append(bar);
        const micLine = make('p', 'compete-practice-lounge__note');
        micLine.setAttribute('role', 'status');
        const ready = button('btn btn-primary btn-lg compete-practice-lounge__ready', () => {
            micOff();
            context?.endPractice?.();
        });
        ready.textContent = context.t('practice_ready');
        lounge.append(loungeTitle, handButton, handNote, micButton, level, micLine, ready);

        box.append(dots, step, undoBox, board, lounge);
        element.replaceChildren(box);

        return { dots, step, undoBox, undo, rows, lounge, handButton, handNote, micButton, level, bar, micLine };
    };

    const micOn = () => {
        if (micHandle !== null) {
            return;
        }

        micNote = context.t('practice_mic_note');
        measured = false;

        if (parts !== null) {
            parts.bar.style.width = '0%';
        }

        const handle = mic({
            onLevel: (value) => {
                if (parts !== null) {
                    parts.bar.style.width = `${Math.round(Math.max(0, Math.min(1, value)) * 100)}%`;

                    if (!measured) {
                        measured = true;
                        drawn = null;
                        draw();
                    }
                }
            },
            onEnd: (how) => {
                micHandle = null;
                micNote = how === 'denied' ? (context?.t('practice_mic_denied') ?? '') : (how === 'failed' ? (context?.t('practice_mic_failed') ?? '') : '');
                drawn = null;
                draw();
            },
        });
        // It may have ended already (no getUserMedia at all): its onEnd ran before this line - never keep a dead handle
        micHandle = handle?.isOpen?.() === false ? null : handle;
        drawn = null;
        draw();
    };

    // The page hidden or left: the microphone closes, a tap opens it again
    const pageGone = (event) => {
        if (micHandle === null || (event?.type === 'visibilitychange' && element?.ownerDocument?.visibilityState !== 'hidden')) {
            return;
        }

        micOff();
        micNote = '';
        drawn = null;
        draw();
    };

    const micOff = () => {
        micHandle?.stop();
        micHandle = null;
    };

    // A new practice ("Practice again"): its own lounge, the microphone closed
    const startedAnew = (current) => {
        const at = current?.startedAtMs ?? null;

        if (at === startedAtMs) {
            return;
        }

        startedAtMs = at;
        hand = false;
        micNote = '';
        micOff();
        drawn = null;
    };

    const draw = () => {
        if (element === null || parts === null) {
            return;
        }

        const current = practice();
        startedAnew(current);
        const serverNow = now();
        const step = practiceStep(current, serverNow) ?? 1;
        const undoSeconds = current === null ? 0 : Math.ceil(practiceUndoLeftMs(current, serverNow) / 1000);
        // The real undo's guard (UNDO_GUARD_MS): visibly not yet usable, never a tap that does nothing
        const guarded = current !== null && undoGuardLeftMs({ momentMs: current.finishMs ?? null }, serverNow) > 0;
        const view = boardView(practiceBoard(current, serverNow), {
            person: (id) => {
                const name = robotName(id);

                return name === null ? null : { name };
            },
            self: PRACTICE_SELF,
            full: true,
        });
        const key = JSON.stringify([step, undoSeconds, guarded, view.rows.map((row) => [row.key, row.place, row.seconds]), hand, micHandle !== null, micNote]);

        if (key === drawn) {
            return;
        }

        drawn = key;

        [...parts.dots.children].forEach((dot, index) => {
            dot.classList.toggle('is-done', index + 1 < step);
            dot.classList.toggle('is-current', index + 1 === step);
        });
        parts.dots.setAttribute('aria-label', context.t('practice_steps_label', { step, count: PRACTICE_STEPS }));
        parts.step.textContent = stepText(step);

        // The undo keeps its place (a box of fixed height) - only the button in it comes and goes
        parts.undo.hidden = undoSeconds <= 0;
        parts.undo.disabled = guarded;
        parts.undo.textContent = context.t('undo', { seconds: undoSeconds });

        parts.rows.replaceChildren(...view.rows.map((row) => drawBoardRow(element.ownerDocument, row, context)));

        parts.lounge.hidden = step < PRACTICE_STEPS;
        parts.handButton.textContent = hand ? context.t('practice_lower_hand') : context.t('practice_raise_hand');
        parts.handButton.setAttribute('aria-pressed', hand ? 'true' : 'false');
        parts.handNote.textContent = hand ? context.t('practice_hand_up') : '';
        parts.handNote.hidden = !hand;
        parts.micButton.textContent = micHandle === null ? context.t('practice_mic_on') : context.t('practice_mic_off');
        parts.micButton.setAttribute('aria-pressed', micHandle === null ? 'false' : 'true');
        parts.level.hidden = micHandle === null || !measured;
        parts.micLine.textContent = micNote;
        parts.micLine.hidden = micNote === '';
    };

    const tick = () => {
        ticker = null;

        if (element === null) {
            return;
        }

        draw();
        ticker = timers.set(tick, TICK_MS);
    };

    return {
        name: 'practice',
        screens: ['practice'],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            startedAtMs = null;
            drawn = null;
            parts = build();
            const doc = element.ownerDocument;
            const win = doc.defaultView ?? null;
            doc.addEventListener?.('visibilitychange', pageGone);
            win?.addEventListener?.('pagehide', pageGone);
            pageListeners = { doc, win };
            tick();
        },

        update() {
            draw();
        },

        unmount() {
            timers.clear(ticker);
            ticker = null;
            micOff();
            pageListeners?.doc?.removeEventListener?.('visibilitychange', pageGone);
            pageListeners?.win?.removeEventListener?.('pagehide', pageGone);
            pageListeners = null;
            element?.replaceChildren();
            element = null;
            context = null;
            parts = null;
            startedAtMs = null;
            hand = false;
            micNote = '';
            drawn = null;
        },
    };
}

export default register(createPracticePanel());
