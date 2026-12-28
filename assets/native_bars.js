/**
 * The app's bars go with a sheet - for one window so far, the result (docs/features/mobile-apps/native-chrome.md "The bars and an
 * open window", "Together with the sheet"). Page and app share one movement, so the page says each step of it through the bridge
 * component `bars`:
 *
 * - `prepare` {cover}: at the tap. The app gives the page the room under its bars and answers {top, bottom}, how much it gave (px)
 * - `play` {to, ms, curve}: the dark goes to 1 or back to 0, with the first frame that moves
 * - `set` {dark}: a finger pulls the sheet, once per frame
 * - `done`: the last window is gone, the bars take their room back
 *
 * No answer within ANSWER_MS: this one window opens as before, with bright bars and the strips under them (BARS_STAY), never half
 * of each. All of it only where the server says so (`html.native-cover`), and never on the pages of online events.
 */
import { hasNativeBridgeComponent, sendToNative } from './native_bridge.js';
import { APP_COVERS_BARS, BARS_AWAY, BARS_STAY, COVER_CHANGED, coverOf } from './native_cover.js';
import { DIM_AS_BEFORE } from './native_window_dim.js';
import { PHONE, SLIDE_MS, isStill } from './sheet_pull.js';

const COMPONENT = 'bars';
export const ANSWER_MS = 100;
// As long as the dim comes (`sheet-dim`, _sheet.scss)
const COMES_MS = 200;
// The app takes the room back a moment after `done`; without a word of it nothing is held any longer
const ROOM_BACK_MS = 300;
// More than any bottom bar is high
const LONGER_BY = '200px';
const SHARED = '#dynamic-modal-container';
// Windows and their dims have the whole screen
const OVER_THE_PAGE = '.modal, .modal-backdrop, .offcanvas, dialog, [popover], .players-card-layer, .bottom-edge';

export class NativeBars {
    constructor(win = window, send = (event, data, answer) => sendToNative(COMPONENT, event, data, answer)) {
        this.win = win;
        this.doc = win.document;
        this.send = send;
        // idle | asked | away | late
        this.state = 'idle';
        this.turn = 0;
        // Opens once the app has answered
        this.next = null;
        this.sheet = null;
        this.leaving = false;
        // Tapped while the sheet before it still goes
        this.wanted = false;
        this.room = { top: 0, bottom: 0 };
        // Null: not looked for yet
        this.docked = null;
        this.search = null;
        this.held = [];
        this.pulled = false;
        this.frame = null;
        this.say = null;
        this.pull = new win.MutationObserver(() => this.follow());

        this.doc.addEventListener('show.bs.modal', this.comes);
        this.doc.addEventListener('hide.bs.modal', this.goes);
        this.doc.addEventListener('hidden.bs.modal', this.gone);
        // No copy of the page with something held in it
        this.doc.addEventListener('turbo:before-cache', () => this.end());
        win.addEventListener('resize', this.hold);
    }

    /** Whether the app has made room or is about to: `overlay` must not take it back meanwhile */
    get holds() {
        return this.state === 'asked' || this.state === 'away';
    }

    /** The page is higher than it is by itself, or about to be: by the room under the bars, until the app has it back */
    get hasBorrowedRoom() {
        return this.state === 'asked' || this.room.top + this.room.bottom > 0;
    }

    /** A result was tapped */
    ask() {
        const root = this.doc.documentElement;

        if (this.leaving) {
            this.wanted = true;
        }

        // Over another window the bars are what that one made them
        if (this.state !== 'idle' || !root.classList.contains(APP_COVERS_BARS) || root.classList.contains(DIM_AS_BEFORE)
            || !this.win.matchMedia(PHONE).matches || coverOf(this.doc) !== null) {
            return;
        }

        this.letGo();
        this.state = 'asked';
        this.height = root.clientHeight;
        // At its end the page would be too short for the room under the bottom bar: it would drop by the bar's height, and stay there
        root.style.paddingBottom = LONGER_BY;
        const turn = ++this.turn;
        this.send('prepare', { cover: 'card' }, (answer) => turn === this.turn && this.answered(answer));
        this.timer = this.win.setTimeout(() => this.late(), ANSWER_MS);
        // After the message has left: on a long page it takes a phone some frames
        this.docked = null;
        this.search = this.win.setTimeout(this.findDocked, 0);
    }

    /** True: open now. False: `open` is called as soon as the app has answered, or has not */
    ready(open) {
        if (this.state !== 'asked') {
            return true;
        }

        this.next = open;

        return false;
    }

    /** What was tapped brings no window after all */
    drop() {
        this.wanted = false;
        this.next = null;

        if (this.sheet === null) {
            this.end();
        }
    }

    answered({ top = 0, bottom = 0 } = {}) {
        if (this.state !== 'asked') {
            return;
        }

        this.win.clearTimeout(this.timer);
        this.state = 'away';
        this.room = { top: Number(top) || 0, bottom: Number(bottom) || 0 };
        const root = this.doc.documentElement;
        root.style.setProperty('--bars-top', `${this.room.top}px`);
        root.classList.add(BARS_AWAY);
        this.hold();
        this.go();
    }

    late() {
        this.state = 'late';
        this.doc.documentElement.classList.add(BARS_STAY);
        // It stays longer: a late answer still gives the room for a moment
        this.forget();
        // An answer that is still on its way is undone by it
        this.send('done', {});
        this.go();
    }

    go() {
        const open = this.next;
        this.next = null;
        open?.();
    }

    comes = ({ target, defaultPrevented }) => {
        if (defaultPrevented || !target.matches(SHARED) || !['away', 'late'].includes(this.state)) {
            return;
        }

        this.sheet = target;
        this.leaving = false;
        this.wanted = false;

        if (this.state === 'away') {
            this.pull.observe(this.content(), { attributes: true, attributeFilter: ['style'] });
            // In the frame the sheet starts with, and the dim with it (_sheet.scss)
            const starts = () => (target.classList.contains('show') ? this.play(1, COMES_MS, 'linear') : this.nextFrame(starts));
            this.nextFrame(starts);
        }
    };

    goes = ({ target, defaultPrevented }) => {
        if (defaultPrevented || target !== this.sheet) {
            return;
        }

        // Under a window that stays the page stays dark
        const over = [...this.doc.querySelectorAll('.modal.show')].find((window) => window !== target);

        if (over) {
            this.sheet = over;
            return;
        }

        this.leaving = true;

        if (this.state === 'away') {
            // Out of the finger's hand: it goes on from where it is, by its own style (_sheet.scss)
            this.dimStyle('', '');
            this.pulled = false;
            this.nextFrame(() => this.play(0, SLIDE_MS, 'linear'));
        }
    };

    gone = ({ target }) => {
        if (target !== this.sheet || !this.leaving) {
            return;
        }

        this.leaving = false;
        this.sheet = null;
        this.pull.disconnect();

        if (!this.wanted) {
            this.end();
        }
    };

    /** The sheet follows a finger (sheet_pull.js), the dark goes with it */
    follow() {
        const content = this.content();
        const pulled = /translateY\(([\d.]+)px\)/.exec(content?.style.transform ?? '')?.[1];

        if (pulled !== undefined) {
            const dark = Math.max(0, 1 - Number(pulled) / content.offsetHeight);
            this.pulled = true;
            this.dimStyle('none', String(dark));
            this.nextFrame(() => this.send('set', { dark: Math.round(dark * 1000) / 1000 }));
        } else if (this.pulled) {
            this.pulled = false;

            // Let go too early: back up, together
            if (this.sheet?.classList.contains('show')) {
                this.dimStyle(isStill(this.win) ? 'none' : `opacity ${SLIDE_MS}ms ease-out`, '');
                this.nextFrame(() => this.play(1, SLIDE_MS, 'ease-out'));
            }
        }
    }

    play(to, ms, curve) {
        this.send('play', { to, ms: isStill(this.win) ? 0 : ms, curve });
    }

    // Only the last word of a frame
    nextFrame(say) {
        this.win.cancelAnimationFrame(this.frame);
        this.say = () => {
            this.say = null;
            say();
        };
        this.frame = this.win.requestAnimationFrame(this.say);
    }

    /** Everything as it was. The app does the same by itself with a new page, an error and another tab */
    end() {
        if (this.state === 'idle') {
            return;
        }

        const told = this.state !== 'late';
        this.win.clearTimeout(this.timer);
        // Without motion a window is gone before the next frame comes
        this.say?.();
        this.say = null;
        this.win.cancelAnimationFrame(this.frame);
        this.pull.disconnect();
        this.turn++;
        this.state = 'idle';
        this.next = null;
        this.sheet = null;
        this.leaving = false;
        this.wanted = false;
        this.pulled = false;
        this.timer = this.win.setTimeout(this.letGo, ROOM_BACK_MS);

        if (told) {
            this.send('done', {});
        }

        const root = this.doc.documentElement;
        root.classList.remove(BARS_AWAY, BARS_STAY);
        root.style.removeProperty('--bars-top');
        // `overlay` says "nothing open" after it
        this.doc.dispatchEvent(new this.win.CustomEvent(COVER_CHANGED));
    }

    content() {
        return this.sheet?.querySelector(':scope > .modal-dialog > .modal-content') ?? null;
    }

    dimStyle(transition, opacity) {
        const dim = [...this.doc.querySelectorAll('body > .modal-backdrop')].pop();

        if (dim) {
            dim.style.transition = transition;
            dim.style.opacity = opacity;
        }
    }

    /**
     * What stays at an edge while the page scrolls would jump under the bars with the room the page gets there. It is held where
     * it was, from the frame in which the page has the room to the one in which it is taken back
     */
    hold = () => {
        const { top, bottom } = this.room;
        const hasRoom = this.state !== 'late' && top + bottom > 0 && this.doc.documentElement.clientHeight >= this.height + (top + bottom) / 2;

        if (!hasRoom) {
            this.release();
            return;
        }

        if (this.held.length > 0) {
            return;
        }

        if (this.docked === null) {
            this.findDocked();
        }

        this.held = this.docked.filter(({ element }) => element.isConnected).map(({ element, property, value }) => {
            const before = element.style[property];
            element.style[property] = value(top, bottom);

            return () => { element.style[property] = before; };
        });
    };

    release() {
        this.held.forEach((undo) => undo());
        this.held = [];
    }

    letGo = () => {
        this.forget();
        this.doc.documentElement.style.paddingBottom = '';
    };

    forget() {
        this.win.clearTimeout(this.timer);
        this.win.clearTimeout(this.search);
        this.release();
        this.docked = [];
        this.room = { top: 0, bottom: 0 };
    }

    findDocked = () => {
        this.win.clearTimeout(this.search);
        const height = this.doc.documentElement.clientHeight;
        const docked = [];

        this.doc.body.querySelectorAll('*').forEach((element) => {
            const style = this.win.getComputedStyle(element);

            if (!['fixed', 'sticky'].includes(style.position) || element.closest(OVER_THE_PAGE) !== null) {
                return;
            }

            if (style.position === 'sticky') {
                // By its own words, so it is right wherever the page is scrolled to
                if (!this.scrollsInside(element)) {
                    [['top', 0], ['bottom', 1]].filter(([edge]) => style[edge].endsWith('px')).forEach(([edge, side]) => {
                        const at = parseFloat(style[edge]);
                        docked.push({ element, property: edge, value: (...room) => `${at + room[side]}px` });
                    });
                }

                return;
            }

            const box = element.getBoundingClientRect();

            if (box.height > 0 && box.height < height) {
                const isAtTheTop = box.top + box.height / 2 < height / 2;
                docked.push({ element, property: 'translate', value: (top, bottom) => `0 ${isAtTheTop ? top : -bottom}px` });
            }
        });

        this.docked = docked;
    };

    scrollsInside(element) {
        for (let box = element.parentElement; box !== null && box !== this.doc.body; box = box.parentElement) {
            if (!['visible', 'clip', ''].includes(this.win.getComputedStyle(box).overflowY)) {
                return true;
            }
        }

        return false;
    }
}

let bars = null;

/** One for the document: Turbo changes the pages in it */
export function nativeBars() {
    bars ??= new NativeBars();

    return bars;
}

/** Null on the website and in an app that has none: nothing is made there */
export const nativeBarsIfAny = () => (bars !== null || hasNativeBridgeComponent(COMPONENT) ? nativeBars() : null);
