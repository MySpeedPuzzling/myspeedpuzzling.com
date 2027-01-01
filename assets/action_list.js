/**
 * The list behind ⋯ (DESIGN.md "The List Rule", templates/action_list/): a Bootstrap dropdown whose menu has the class
 * `action-list`. On a computer and a tablet it opens beside its button, that is Bootstrap and CSS alone. On a phone the same
 * `<ul>` comes from the bottom over the whole width, its name and a × on top and the page dimmed behind it.
 *
 * It never leaves its place in the page: it is a `popover` for as long as it is open, which the browser paints above
 * everything, an open window too. So its forms, frames, Live actions and streams work as ever. A browser without popovers
 * keeps the small list beside the button.
 *
 * - Whoever listens to a click around the list (row_link_controller.js) hears only presses on its lines.
 * - A tap beside it lands on the shade, never on what lies under it.
 * - The focus moves into the list and comes back to the button.
 * - A line that opens a window: the page stays dimmed until the window dims it (list_dim.js).
 * - A line that opens a page, in the iPhone app: the list is gone at once and the page waits for that. The app shows its picture of
 *   this page on the way back, and in it the list still went down.
 * - A long list where one thing is chosen opens with that line in sight; opened by a key it starts at its first line, which has the focus.
 */
import { afterClosing } from './after_closing.js';
import { isOffTheTop } from './dropdown_after_redraw.js';
import { ignoreSecondClick } from './question.js';
import { giveFocus } from './give_focus.js';
import { dropKeptDim, keepDim } from './list_dim.js';
import { isInApp, visitsWaitUntilDrawn } from './native_way_out.js';
import { fillRowMenu } from './row_menu.js';
import { openNativeList } from './native_action_list.js';
import { hasNativeBridgeComponent } from './native_bridge.js';
import { isPageAsBefore } from './sheet_pull.js';

const PHONE = '(max-width: 575.98px)';
const LINK_BUTTON = 'a[role="button"][data-bs-toggle="dropdown"]';
const LINE = 'a, button, input, select, textarea, label';
// As long as the list takes to go down (_action-list.scss)
export const CLOSING_MS = 200;

let bootstrapDropdown = null;
let open = null;
// The last thing touched was a key: the focus goes to the first line, not to the list itself - Safari would draw a tapped
// list's first line as chosen
let byKey = false;

/** @param {typeof import('bootstrap').Dropdown} Dropdown */
export function installActionLists(Dropdown) {
    bootstrapDropdown = Dropdown;
    const phone = window.matchMedia(PHONE);

    // Before it opens: Bootstrap measures it and the arrows walk over its lines
    document.addEventListener('show.bs.dropdown', (event) => {
        const menu = event.target.parentElement?.querySelector(':scope > .action-list');

        if (menu && !fillRowMenu(menu)) {
            event.preventDefault();

            // Its button is a link there: the puzzle's page has every one of these lines
            if (event.target.href) {
                window.location.assign(event.target.href);
            }

            return;
        }

        // In the apps the phone's own menu or sheet, then nothing opens here. In a wide window only where the app says so: the
        // iPad's from 1.6.0. An older one there and an Android tablet keep the list beside the button
        if (menu && (phone.matches || hasNativeBridgeComponent('action-list-wide')) && openNativeList(event.target, menu)) {
            event.preventDefault();
        }
    });
    document.addEventListener('shown.bs.dropdown', (event) => {
        const menu = event.target.parentElement?.querySelector(':scope > .action-list');

        if (menu) {
            open?.end();
            open = new ActionList(event.target, menu, phone.matches && typeof menu.showPopover === 'function');
        }
    });
    document.addEventListener('hide.bs.dropdown', (event) => open?.toggle === event.target && open.leave());
    document.addEventListener('hidden.bs.dropdown', (event) => open?.toggle === event.target && open.left());
    window.addEventListener('pointerdown', () => { byKey = false; }, true);
    window.addEventListener('keydown', () => { byKey = true; }, true);
    // A ⋯ that is a link where there is no JavaScript is a button here: Space presses it, a finger held on it opens no menu for links
    document.addEventListener('keydown', (event) => {
        if (event.key === ' ' && event.target.matches?.(LINK_BUTTON)) {
            event.preventDefault();
            event.target.click();
        }
    });
    document.addEventListener('contextmenu', (event) => {
        if (event.pointerType === 'touch' && event.target.closest?.(LINK_BUTTON)) {
            event.preventDefault();
        }
    });
    phone.addEventListener('change', () => open?.hide());
    // The copy Turbo keeps for Back has no open list in it
    document.addEventListener('turbo:before-cache', () => {
        open?.hide();
        open?.end();
        dropKeptDim();
    });
}

/** What a tapped line opens: 'window', 'page', or null for everything else (a question, a frame, a script of its own) */
export function opens(line) {
    const sent = line?.matches('button[type="submit"], button:not([type])') ? line.form : null;

    if (!line || line.dataset.turboConfirm !== undefined || sent?.dataset.turboConfirm !== undefined) {
        return null;
    }

    const around = line.closest('turbo-frame');
    const frame = line.dataset.turboFrame ?? sent?.dataset.turboFrame ?? around?.getAttribute('target') ?? around?.id ?? '_top';

    if (line.dataset.bsToggle === 'modal' || (frame === 'modal-frame' && (sent !== null || line.matches('a[href]')))) {
        return 'window';
    }

    return frame === '_top' && line.matches('a[href]:not([href^="#"], [target="_blank"], [download], [data-bs-toggle])') ? 'page' : null;
}

class ActionList {
    constructor(toggle, menu, fromBottom) {
        this.toggle = toggle;
        this.menu = menu;
        this.shade = null;
        this.head = null;
        this.edge = null;
        this.tap = null;
        this.listeners = new AbortController();

        menu.addEventListener('click', (event) => this.click(event), { signal: this.listeners.signal });

        if (fromBottom) {
            this.rise();
        }

        menu.tabIndex = -1;
        giveFocus((byKey && lines(menu)[0]) || menu);

        // The pages of online events stay as they are until March 2027 (docs/TODO.md)
        if (!byKey && !document.body.classList.contains('links-as-before')) {
            this.showChosen();
        }
    }

    // Only the list's own scrollTop: scrollIntoView() would move the page too
    showChosen() {
        const chosen = this.menu.querySelector('.dropdown-item[aria-current]');

        if (chosen === null || this.menu.scrollHeight <= this.menu.clientHeight) {
            return;
        }

        // Beside its button it may reach below the window, where its own scrolling brings no line into sight. Measured from the
        // button: Bootstrap puts the list in its place only after this
        if (this.head === null) {
            const under = window.innerHeight - this.toggle.getBoundingClientRect().bottom - 12;

            if (under < this.menu.offsetHeight) {
                this.menu.style.maxHeight = `${Math.max(200, under)}px`;
            }
        }

        const { top } = this.menu.getBoundingClientRect();
        const head = this.head?.offsetHeight ?? 0;
        const room = this.menu.clientHeight - head;
        const line = chosen.getBoundingClientRect();

        // In the middle, so its neighbours are there too; the browser stops at both ends of the list
        if (line.top < top + head || line.bottom > top + head + room) {
            this.menu.scrollTop += line.top - top - head - (room - line.height) / 2;
        }
    }

    rise() {
        const { signal } = this.listeners;

        this.head = headOf(this.menu);
        this.menu.prepend(this.head);

        // Beside the list in the page: a row that is replaced takes both with it
        this.shade = document.createElement('div');
        this.shade.className = 'action-list-shade';
        this.shade.popover = 'manual';
        this.shade.addEventListener('pointerdown', (event) => event.preventDefault(), { signal });
        this.shade.addEventListener('mousedown', (event) => event.preventDefault(), { signal });
        this.shade.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();

            if (event.detail > 0) {
                ignoreSecondClick();
            }

            this.hide();
        });
        this.menu.after(this.shade);
        this.shade.showPopover();

        this.menu.popover = 'manual';
        this.menu.showPopover();
        this.menu.scrollTop = 0;
        this.menu.toggleAttribute('data-scrolls', this.menu.scrollHeight > this.menu.clientHeight);

        // Safari takes the colour behind its bar from what lies above everything there, and that is the list: the page's own strip
        // is under it. Only where the page has one, so not on the pages of online events; the apps say it another way
        // (native_window_strips.js)
        this.edge = document.documentElement.classList.contains('native-app') ? null : document.querySelector('body > .bottom-edge')?.cloneNode() ?? null;

        if (this.edge !== null) {
            this.menu.append(this.edge);
        }
    }

    click(event) {
        if (event.target.closest('[data-list-close-button]')) {
            event.stopPropagation();
            this.hide();
        } else if (event.target.closest(LINE) === null || !this.menu.contains(event.target.closest(LINE))) {
            // The name, a gap, a line that is off: nothing happens, in the list or around it
            event.stopPropagation();
        } else {
            this.tap = event;
        }
    }

    hide() {
        bootstrapDropdown.getInstance(this.toggle)?.hide();
    }

    leave() {
        this.hadFocus = this.menu.contains(document.activeElement);
    }

    left() {
        if (this.hadFocus) {
            giveFocus(this.toggle);
        }

        // Beside its button, or a redraw of the page took it away: nothing goes down
        if (this.shade === null || !this.menu.isConnected || isOffTheTop(this.menu)) {
            this.end();

            return;
        }

        // Somebody on the way up here may have stopped the tap
        const next = this.tap === null || this.tap.defaultPrevented || isPageAsBefore() ? null : opens(this.tap.target.closest(LINE));

        if (next === 'page' && isInApp()) {
            this.end();
            visitsWaitUntilDrawn();

            return;
        }

        this.menu.setAttribute('data-closing', '');

        if (next === 'window' && keepDim(this.shade, CLOSING_MS)) {
            this.shade = null;
        } else {
            this.shade.setAttribute('data-closing', '');
        }

        this.stopClosing = afterClosing(() => this.end(), CLOSING_MS);
    }

    end() {
        this.stopClosing?.();
        this.listeners.abort();
        this.head?.remove();
        this.edge?.remove();
        this.shade?.remove();
        // Without the attribute it is a dropdown menu again, closed
        this.menu.removeAttribute('popover');
        this.menu.removeAttribute('data-closing');
        this.menu.removeAttribute('data-scrolls');
        this.menu.removeAttribute('tabindex');
        this.menu.style.maxHeight = '';

        if (open === this) {
            open = null;
        }
    }
}

// The bar of ticked rows has lines for phones only
const lines = (menu) => [...menu.querySelectorAll('.dropdown-item:not(.disabled, :disabled)')].filter((line) => line.getClientRects().length > 0);

function headOf({ dataset }) {
    const head = document.createElement('li');
    head.className = 'action-list-head';

    const picture = pictureOf(dataset);

    if (picture !== null) {
        head.append(picture);
    }

    const words = document.createElement('div');
    words.className = 'action-list-name';
    words.append(element('b', dataset.listTitle));

    if (dataset.listNote) {
        words.append(element('small', dataset.listNote));
    }

    const close = element('button', '');
    close.type = 'button';
    close.className = 'btn-close';
    close.setAttribute('aria-label', dataset.listClose);
    close.setAttribute('data-list-close-button', '');
    head.append(words, close);

    return head;
}

function pictureOf({ listPicture, listPictureFrom }) {
    const found = listPictureFrom ? document.querySelector(listPictureFrom)?.cloneNode(true) : null;

    if (!listPicture && !found) {
        return null;
    }

    const box = document.createElement('span');
    box.className = 'action-list-picture';
    box.setAttribute('aria-hidden', 'true');

    if (found) {
        box.append(found);
    } else {
        const image = document.createElement('img');
        image.alt = '';
        image.src = listPicture;
        box.append(image);
    }

    return box;
}

function element(name, text) {
    const made = document.createElement(name);
    made.textContent = text;

    return made;
}
