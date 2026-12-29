/**
 * A sheet from the bottom that a finger pulls down to close it - one for all sheets, with the limits and the spring the player
 * card has had from the start (docs/design-system/windows.md "The sheet in the apps").
 *
 * The content scrolls as ever; the sheet follows only a finger that moves down while the content is at its top, or one that
 * started on the handle or on what stays on top (GRIP), which hold it wherever the content is. What scrolls sideways or is
 * dragged itself keeps its finger (keepsItsFinger()).
 *
 * This never closes anything itself: `close()` does, and answers false when the sheet stays - then it goes back up.
 */
import { horizontalScrollerOf } from './native_horizontal_scroll.js';

// A pull this far (px), or a flick this fast (px/ms) after at least FLICK_MIN px, closes it, counted as the sheet is seen to
// move. The finger moves SLOP px down before it takes the sheet with it
export const CLOSE_DISTANCE = 96;
export const FLICK_VELOCITY = 0.6;
export const FLICK_MIN = 24;
// How far back (ms) before the finger lifts its speed is looked for. The last step alone is often only a part of a frame, too
// short a way for its time: a steady 1 px/ms measured 0.4 there
const FLICK_MS = 100;
export const SLOP = 8;
// As long as a sheet goes down or springs back ($sheet-leaves, _sheet.scss)
export const SLIDE_MS = 180;
// Wider than this a window is no sheet (_sheet.scss)
export const PHONE = '(max-width: 575.98px)';

const GRIP = '.sheet-handle, [data-sheet-grip]';
// Moved by a finger itself; `data-sheet-still` for whatever this cannot see
const DRAGGED = 'input[type="range"], canvas, [draggable="true"], [data-sheet-still]';
// Its own layer inside the sheet's markup: a question, the list behind ⋯
const LIES_ABOVE = '.modal, dialog, [popover]';

export const isStill = (win = window) => win.matchMedia('(prefers-reduced-motion: reduce)').matches;

/**
 * Whether the finger flicked the sheet away: fast enough from any of its last places until it lifted, for it gets faster on
 * the way. One that rests before it lifts is none, nor is one on its way back up.
 *
 * @param {Array<[number, number]>} way where the finger was and when: [px, ms] of every move
 * @param {number} lifted ms
 */
export function isFlick(way, lifted) {
    const last = way.length - 1;

    if (last < 1 || way[last][0] < way[last - 1][0]) {
        return false;
    }

    // The last step always: a page that hangs hears of the finger too seldom
    return way.slice(0, last).some(([y, time], step) => (step === last - 1 || time >= lifted - FLICK_MS)
        && lifted > time && (way[last][0] - y) / (lifted - time) > FLICK_VELOCITY);
}

/** Whether the finger that starts here belongs to something inside the sheet */
export function keepsItsFinger(target, sheet, scroller, win = window) {
    const sideways = horizontalScrollerOf(target, win);

    // `overflow-y: auto` alone makes `overflow-x` auto too: the sheet and its scroller are no strips
    if (sideways !== null && sideways !== sheet && sideways !== scroller && sheet.contains(sideways)) {
        return true;
    }

    for (let element = target; element !== null && element !== sheet; element = element.parentElement) {
        if (element.matches(`${DRAGGED}, ${LIES_ABOVE}`) || (element === win.document.activeElement && element.matches('input, textarea, [contenteditable]'))) {
            return true;
        }

        const style = win.getComputedStyle(element);

        if (['none', 'pan-x'].includes(style.touchAction) || (element !== scroller && element.scrollTop > 0 && ['auto', 'scroll'].includes(style.overflowY))) {
            return true;
        }
    }

    return false;
}

/** The pages of online events: their windows and the player card come and go as before until March 2027 (docs/TODO.md) */
export const isPageAsBefore = (doc = document) => doc.body.classList.contains('links-as-before');

export class SheetPull {
    /**
     * @param {HTMLElement} sheet what moves
     * @param {object} options
     * @param {() => (boolean|void)} options.close closes it, from where it is; false when it stays
     * @param {() => HTMLElement} [options.scroller] what scrolls its content, the sheet itself without one
     * @param {() => boolean} [options.active] whether it is a sheet right now
     */
    constructor(sheet, { close, scroller = () => sheet, active = () => true, win = window }) {
        this.sheet = sheet;
        this.close = close;
        this.scroller = scroller;
        this.active = active;
        this.win = win;
        this.drag = null;
        this.timer = null;

        sheet.addEventListener('touchstart', this.start, { passive: true });
        sheet.addEventListener('touchmove', this.move, { passive: false });
        sheet.addEventListener('touchend', this.end);
        sheet.addEventListener('touchcancel', this.reset);
    }

    start = (event) => {
        this.drag = null;

        if (event.touches.length !== 1 || !this.active() || !(event.target instanceof this.win.Element)) {
            return;
        }

        const grip = event.target.closest(GRIP) !== null;

        if (!grip && keepsItsFinger(event.target, this.sheet, this.scroller(), this.win)) {
            return;
        }

        const [{ clientX, clientY, identifier }] = event.touches;
        this.drag = { finger: identifier, startX: clientX, startY: clientY, y: 0, way: [[clientY, event.timeStamp]], moving: false, grip };
    };

    move = (event) => {
        const drag = this.drag;

        if (drag === null || event.touches.length !== 1) {
            return;
        }

        const y = event.touches[0].clientY;

        if (!drag.moving) {
            const pull = y - drag.startY;

            // Up, sideways, or the content is not at its top: an ordinary scroll
            if (pull < 0 || (!drag.grip && this.scroller().scrollTop > 0) || Math.abs(event.touches[0].clientX - drag.startX) > Math.max(pull, SLOP)) {
                this.drag = null;
                return;
            }

            if (pull < SLOP) {
                drag.way.push([y, event.timeStamp]);

                // The content under it is not at its top: it would start to scroll and not let go any more
                if (drag.grip && event.cancelable) {
                    event.preventDefault();
                }

                return;
            }

            drag.moving = true;

            if (isPageAsBefore(this.win.document)) {
                drag.startY = y;
                drag.way = [];
            } else {
                // The sheet goes to the finger at once: a page that hung hears of a whole flick in a single move
                drag.startY += SLOP;
            }

            clearTimeout(this.timer);
            this.sheet.style.transition = 'none';
        }

        event.preventDefault();
        drag.y = Math.max(0, y - drag.startY);
        drag.way.push([y, event.timeStamp]);
        this.sheet.style.transform = `translateY(${drag.y}px)`;
    };

    end = (event) => {
        const drag = this.drag;
        this.drag = null;

        if (drag === null || !drag.moving) {
            return;
        }

        const { y, flicked } = this.lifted(drag, event);
        const closes = y > CLOSE_DISTANCE || (y > FLICK_MIN && flicked);

        if (closes && this.close() !== false) {
            // It goes down from here by its own style of a closed sheet
            this.reset();
            return;
        }

        this.sheet.style.transition = isStill(this.win) ? 'none' : `transform ${SLIDE_MS}ms ease-out`;
        this.sheet.style.transform = '';
        this.timer = setTimeout(this.reset, SLIDE_MS);
    };

    /**
     * Where the finger lifted counts too, further down or back up: a busy page misses its last moves. The sheet itself does not
     * go there, it leaves or springs back from where it is seen
     */
    lifted({ finger, startY, y, way }, { changedTouches, timeStamp }) {
        const last = way[way.length - 1]?.[0];
        const at = Array.from(changedTouches ?? []).find(({ identifier }) => identifier === finger)?.clientY ?? last;

        // The same place is no step of its own: the real last one always counts in isFlick()
        if (at === last || isPageAsBefore(this.win.document)) {
            return { y, flicked: isFlick(way, timeStamp) };
        }

        return {
            y: Math.max(0, at - startY),
            flicked: at > last && (isFlick(way, timeStamp) || isFlick([...way, [at, timeStamp]], timeStamp)),
        };
    }

    reset = () => {
        clearTimeout(this.timer);
        this.timer = null;
        this.drag = null;
        this.sheet.style.transition = '';
        this.sheet.style.transform = '';
    };
}

/** The strip with the handle, a button named "Close" - only in the apps (base.html.twig); null on the website */
export function sheetHandle(doc = document) {
    return doc.getElementById('sheet-handle')?.content.firstElementChild.cloneNode(true) ?? null;
}

/**
 * The content that took the place of the grey shapes is lower or higher than they were: the sheet goes to its height in one
 * movement
 */
export function settleHeight(sheet, before, win = window) {
    const after = sheet.offsetHeight;

    if (after !== before && win.matchMedia(PHONE).matches && !isStill(win)) {
        sheet.animate([{ height: `${before}px` }, { height: `${after}px` }], { duration: SLIDE_MS, easing: 'ease-out' });
    }
}

/**
 * Whether a window from this address will be a sheet: a result, whose address the handle's template has. Not on the pages of
 * online events (isPageAsBefore())
 */
export function bringsASheet(url, doc = document) {
    const result = doc.getElementById('sheet-handle')?.dataset.result;

    if (!url || !result || isPageAsBefore(doc)) {
        return false;
    }

    // The template's has an id of zeros in it
    const path = (address) => new URL(address, doc.baseURI).pathname.replace(/[^/]+$/, '');

    return path(url) === path(result);
}
