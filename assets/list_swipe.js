/**
 * A swipe on the open list under a field never moves the page behind it (docs/design-system/forms.md "On a phone the list goes down to the
 * keyboard"). A list that scrolls keeps it by its style (`overscroll-behavior`, _tom-select.scss); where every row is in sight browsers do
 * not ask that style, so the finger is stopped here. For the website and the apps alike.
 */
import { listsFillTheScreen } from './list_end.js';

// Grey rows on their way are cut off, not scrolled; the words over them scroll with large letters (_waiting-rows.scss)
const scrolls = (list, touched) => [list, touched.closest('.ts-waiting__late')]
    .some((part) => part !== null && part.scrollHeight > part.clientHeight && getComputedStyle(part).overflowY !== 'hidden');

export function installListSwipe() {
    // null: the finger is none of ours
    let from = null;

    const start = ({ touches }) => {
        from = touches.length === 1 ? { x: touches[0].clientX, y: touches[0].clientY } : null;
    };

    const move = (event) => {
        const { currentTarget: list, target, touches } = event;

        // Two fingers zoom, and a zoomed page is moved with one
        if (from === null || touches.length !== 1 || !listsFillTheScreen() || (window.visualViewport?.scale ?? 1) > 1.01 || scrolls(list, target)) {
            from = null;

            return;
        }

        // Sideways: the swipe back
        if (Math.abs(touches[0].clientX - from.x) > Math.abs(touches[0].clientY - from.y)) {
            from = null;

            return;
        }

        // From the first move on: a few pixels later the browser has begun to scroll. A tap and a held finger are none of this
        if (event.cancelable) {
            event.preventDefault();
        }
    };

    // On the lists alone, never on the page: it would wait for us at every swipe. They have to be there before the finger comes
    document.addEventListener('focusin', ({ target }) => {
        const list = target instanceof Element ? target.closest('.ts-wrapper')?.querySelector('.ts-dropdown-content') : null;

        list?.addEventListener('touchstart', start, { passive: true });
        list?.addEventListener('touchmove', move, { passive: false });
    });
}
