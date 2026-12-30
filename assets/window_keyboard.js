/**
 * A browser's keyboard over a window (docs/features/mobile-apps/keyboard.md "Windows in a phone's browser"). Safari and
 * Chrome lay it over the page: the layout viewport keeps its height, so the end of a tall window - Save - stayed under
 * the keyboard, and the window could not be scrolled further. While the keyboard is up <html> says how much of the
 * layout viewport's end is covered, _window.scss adds that much room; a list from the bottom with a field in it
 * (action_list.js) stands on the keyboard. The iPhone app has rules of its own (native_keyboard_fields_controller.js), the
 * Android app's WebView shrinks by itself.
 */
import { boxWithRoom, KEYBOARD_UP, sheetDelta } from './native_keyboard_keep.js';

const ROOM = '--window-keyboard-room';
const OPEN = '.modal.show, dialog.modal[open], .action-list[popover]';

/** What the keyboard covers at the end of the layout viewport: less once the browser has moved its view up, 0 without one */
export function coveredByKeyboard(viewport, layoutHeight) {
    // Zoomed in: the visual viewport is smaller for another reason
    if (viewport.scale > 1.01 || layoutHeight - viewport.height < KEYBOARD_UP) {
        return 0;
    }

    return Math.max(0, Math.round(layoutHeight - viewport.offsetTop - viewport.height));
}

export function installWindowKeyboard() {
    const viewport = window.visualViewport;

    if (!viewport || window.isNativeApp === true) {
        return;
    }

    const root = document.documentElement;

    const update = () => {
        const room = document.querySelector(OPEN) === null ? 0 : coveredByKeyboard(viewport, window.innerHeight);

        if (room === Number.parseInt(root.style.getPropertyValue(ROOM) || '0', 10)) {
            return;
        }

        if (room === 0) {
            root.style.removeProperty(ROOM);

            return;
        }

        root.style.setProperty(ROOM, `${room}px`);

        // Only the body scrolls and has just become lower: the field stays in sight
        const field = document.activeElement;
        const body = field?.closest('.modal-dialog-scrollable .modal-body, .action-list[popover]');

        if (body) {
            body.scrollTop += sheetDelta(boxWithRoom(field), body.getBoundingClientRect());
        }
    };

    viewport.addEventListener('resize', update);
    viewport.addEventListener('scroll', update);
    document.addEventListener('hidden.bs.modal', update);
    document.addEventListener('close', update, true); // a <dialog>, its event does not bubble
}
