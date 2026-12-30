// A window over one of the iPhone app's own sheets (sign-in, sign-up): a finger that moves down on the window's head or on
// the dimmed page around it pulled the app's sheet away, with the window, the page and everything typed in it. The finger
// stays in the page now: a pull moves only what lies on top, never the sheet under it
// (docs/features/mobile-apps/polish.md "A pull on a window over the app's own sheet").
//
// Only where nothing scrolls under the finger. A window's text scrolls by itself, and at its end
// `overscroll-behavior: contain` keeps the finger. Whatever took the finger already (a sheet of ours that is pulled down, a
// tile that is sorted) did so deeper in the page and is left alone: this listens last and stops nothing.
import { horizontalScrollerOf } from './native_horizontal_scroll.js';
import { isSwipeBack } from './sheet_pull.js';

const FIELD = 'input, textarea, select, [contenteditable]';
const PRESSED = 'button, a[href], label, summary, [role="button"]';
// A finger that slips this far (px) while it taps still taps, as everywhere on the phone
const TAP_SLIPS = 10;

const scrollsDown = (element, win) => element.scrollHeight > element.clientHeight
    && ['auto', 'scroll'].includes(win.getComputedStyle(element).overflowY);

/** Whether nothing between the finger and the window (the window too) would scroll up or down */
export function nothingScrolls(target, modal, win = window) {
    for (let element = target; element !== null; element = element.parentElement) {
        if (scrollsDown(element, win)) {
            return false;
        }

        if (element === modal) {
            break;
        }
    }

    return true;
}

export function installNativeWindowPull(win = window) {
    const listening = new WeakSet();

    win.document.addEventListener('show.bs.modal', ({ target: modal }) => {
        // The online events' own pages stay as they are for now
        if (listening.has(modal) || win.document.body.classList.contains('links-as-before')) {
            return;
        }

        listening.add(modal);
        listen(modal, win);
    });
}

function listen(modal, win) {
    // null: the finger is none of ours
    let finger = null;

    modal.addEventListener('touchstart', ({ touches, target }) => {
        finger = touches.length === 1 && target instanceof win.Element && target.closest(FIELD) === null && nothingScrolls(target, modal, win)
            ? { x: touches[0].clientX, y: touches[0].clientY, far: 0, held: false, pressed: target.closest(PRESSED) ?? target }
            : null;
    }, { passive: true });

    modal.addEventListener('touchmove', (event) => {
        if (finger === null || event.touches.length !== 1) {
            finger = null;

            return;
        }

        const [{ clientX, clientY }] = event.touches;
        const [across, along] = [Math.abs(clientX - finger.x), Math.abs(clientY - finger.y)];

        // Sideways on a strip: it scrolls
        if (!finger.held && across > along && horizontalScrollerOf(event.target, win) !== null) {
            finger = null;

            return;
        }

        // The swipe back closes the window: the app has to see it
        if (isSwipeBack(finger, event.touches[0], win)) {
            return;
        }

        // From the first move on: a few pixels later the phone has given the finger to its sheet
        if (event.cancelable) {
            event.preventDefault();
            finger.held = true;
            finger.far = Math.max(finger.far, Math.hypot(across, along));
        }
    }, { passive: false });

    // A held finger makes no click any more. One that only slipped a little still taps what it began on, if it ends there.
    // Prevented first: never a second click from the browser
    modal.addEventListener('touchend', (event) => {
        const lifted = finger;
        finger = null;

        if (lifted === null || !lifted.held || lifted.far > TAP_SLIPS || event.defaultPrevented || !event.cancelable) {
            return;
        }

        event.preventDefault();

        const [{ clientX, clientY }] = event.changedTouches;

        if (lifted.pressed.contains(win.document.elementFromPoint(clientX, clientY))) {
            lifted.pressed.click?.();
        }
    }, { passive: false });

    modal.addEventListener('touchcancel', () => {
        finger = null;
    }, { passive: true });
}
