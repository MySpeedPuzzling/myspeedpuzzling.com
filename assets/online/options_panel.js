/**
 * "More options" on Get ready, "Change my settings" in the lobby (docs/features/online-competitions/venue-parts.md §2
 * "As built: Get ready", 2026-12-21) - the `options` panel on the seam. Get ready and the lobby keep one big button and
 * one quiet link: everything a first-timer does not need waits in this sheet.
 *
 * - **What it holds**: the other parts' own elements, lent while the panel is mounted (a comment marker keeps each one's
 *   place; given back on unmount or when the screen no longer has it) - never a copy, so whoever draws them goes on as
 *   ever: "While I puzzle" (settings_panel.js - the switches stay round_settings.js's), "Add my result to my profile"
 *   (profile_panel.js), "Make my time-lapse" (timelapse_panel.js), how to set up and who sees the camera (Get ready's
 *   `[data-compete-options-item]`), the practice (the lobby's; Get ready's stays a quiet link beside "More options"), and
 *   the second device (`.compete-devices`, compete_controller.js paints it wherever it stands).
 * - **It decides nothing by device**: a device that only films gets no switches because the settings panel draws none
 *   there (compete_flow.js deviceLook() through context.device()), not because of this sheet.
 * - **Platforms**: a bottom sheet on a phone (a grab handle, swipe down to close, the ✕), a panel in the middle on a
 *   computer. A non-modal `<dialog>` with a backdrop like the result window (result_panel.js): Android's system Back closes
 *   it first (native_overlay_controller.js hears its `toggle` and closes `dialog[open]`), in the iOS app the back swipe
 *   and Back close it instead of leaving the round (the `leave-guard` bridge component while open - the mount element's
 *   `data-compete-options-guard`), Escape on a keyboard. The countdown or the practice coming closes it (unmount).
 *
 * No DOM at import; the clock is injected (tests/online-round-screens-harness.mjs).
 */

import { register } from './panels.js';

export const SCREENS = Object.freeze(['checklist', 'waiting']);
// The parts lent into the sheet, in the sheet's order: [key, selector, screens it is taken on]
export const LENT = Object.freeze([
    ['settings', '[data-compete-panel="settings"]', SCREENS],
    ['profile', '[data-compete-panel="profile"]', SCREENS],
    ['timelapse', '[data-compete-panel="timelapse"]', SCREENS],
    ['items', '[data-compete-screen="checklist"] [data-compete-options-item]', ['checklist']],
    ['practice', '[data-compete-screen="waiting"] > .compete-practice-entry', ['waiting']],
    ['devices', '.compete-devices', SCREENS],
]);
// Get ready's practice link stands beside "More options", in the link's row
export const BESIDE = '[data-compete-screen="checklist"] > .compete-practice-entry';
export const GUARD_ATTRIBUTE = 'data-compete-options-guard';
// Swipe down to close (achievement_sheet_controller.js's feel): this far, or a flick this fast once it moved a little
export const SWIPE_CLOSE_PX = 96;
export const FLICK_PX_PER_MS = 0.6;
export const FLICK_MIN_PX = 24;

export function createOptionsPanel({ now = () => Date.now() } = {}) {
    let element = null;
    let context = null;
    let parts = null;
    let screen = null;
    // Lent nodes: node → {marker, key}
    let lent = new Map();
    let keyListening = false;
    let drag = null;

    const make = (tag, className) => {
        const node = element.ownerDocument.createElement(tag);
        node.className = className;

        return node;
    };

    const isOpen = () => parts?.dialog?.open === true || parts?.dialog?.hasAttribute?.('open') === true;

    const build = () => {
        const row = make('div', 'compete-options');
        const beside = make('div', 'compete-options__beside');
        const openButton = make('button', 'btn btn-link btn-sm compete-options__open');
        openButton.type = 'button';
        openButton.setAttribute('aria-haspopup', 'dialog');
        openButton.addEventListener('click', () => openSheet());
        row.append(beside, openButton);

        const backdrop = make('div', 'compete-sheet-backdrop');
        backdrop.hidden = true;
        backdrop.addEventListener('click', () => closeSheet());

        const dialog = make('dialog', 'compete-sheet');
        dialog.setAttribute('aria-labelledby', 'compete-sheet-title');
        dialog.addEventListener('close', () => {
            if (parts?.dialog === dialog) {
                closed();
            }
        });

        const grab = make('div', 'compete-sheet__grab');
        grab.setAttribute('aria-hidden', 'true');
        const head = make('div', 'compete-sheet__head');
        const title = make('h2', 'compete-sheet__title');
        title.id = 'compete-sheet-title';
        title.tabIndex = -1;
        const close = make('button', 'btn btn-link compete-sheet__close');
        close.type = 'button';
        close.textContent = '✕';
        close.setAttribute('aria-label', context.t('options_close'));
        close.addEventListener('click', () => closeSheet());
        head.append(title, close);

        const body = make('div', 'compete-sheet__body');
        const slots = new Map(LENT.map(([key]) => {
            const slot = make('div', `compete-sheet__slot compete-sheet__slot--${key}`);
            body.append(slot);

            return [key, slot];
        }));
        dialog.append(grab, head, body);

        // Swipe down on the handle or the head - the body scrolls as ever
        for (const handle of [grab, head]) {
            handle.addEventListener('pointerdown', (event) => dragStart(event));
        }

        const nodes = [row, backdrop, dialog];
        let guard = null;

        // The iOS app: its back swipe and Back close the sheet instead of leaving the round (native_leave_guard_controller.js)
        if (element.getAttribute?.(GUARD_ATTRIBUTE) === '1') {
            guard = make('div', 'compete-sheet__guard');
            guard.hidden = true;
            guard.setAttribute('data-controller', 'native-leave-guard');
            guard.setAttribute('data-native-leave-guard-held-value', 'false');
            guard.addEventListener('native-leave-guard:back', () => closeSheet());
            nodes.push(guard);
        }

        element.replaceChildren(...nodes);

        return { row, beside, openButton, backdrop, dialog, title, close, body, slots, guard };
    };

    // ---- lending

    const scope = () => element.closest?.('.compete') ?? element.ownerDocument;

    const lendOne = (node, key, target) => {
        if (node === null || node === element || lent.has(node) || node.contains(element)) {
            return;
        }

        const marker = element.ownerDocument.createComment(`compete-options ${key}`);
        node.parentNode?.insertBefore(marker, node);
        target.append(node);
        lent.set(node, { marker, key });
    };

    const giveBackOne = (node) => {
        const { marker } = lent.get(node);

        if (marker.parentNode !== null) {
            marker.parentNode.insertBefore(node, marker);
            marker.remove();
        }

        lent.delete(node);
    };

    const screensOf = (key) => (key === 'beside' ? ['checklist'] : (LENT.find(([one]) => one === key)?.[2] ?? []));

    // What this screen lends: what it no longer has goes home, then what it has and is not here yet comes (in the
    // sheet's order) - a steady screen moves nothing
    const lendFor = (shown) => {
        for (const [node, { key }] of [...lent]) {
            if (!screensOf(key).includes(shown)) {
                giveBackOne(node);
            }
        }

        const root = scope();

        for (const [key, selector, screens] of LENT) {
            if (screens.includes(shown)) {
                for (const node of root.querySelectorAll(selector)) {
                    lendOne(node, key, parts.slots.get(key));
                }
            }
        }

        if (shown === 'checklist') {
            lendOne(root.querySelector(BESIDE), 'beside', parts.beside);
        }
    };

    const giveBackAll = () => {
        for (const node of [...lent.keys()]) {
            giveBackOne(node);
        }
    };

    // ---- opening and closing

    const onKey = (event) => {
        if (event.key !== 'Escape' || event.defaultPrevented || !isOpen()) {
            return;
        }

        const open = [...element.ownerDocument.querySelectorAll('dialog[open]')];

        if (open[open.length - 1] !== parts.dialog) {
            return;
        }

        event.preventDefault();
        closeSheet();
    };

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

    const toggled = () => {
        // What is open over the page is reported on `toggle` (native_overlay_controller.js) - an older WebView has no
        // toggle event of the dialog's own
        parts.dialog.dispatchEvent?.(new (element.ownerDocument.defaultView?.Event ?? Event)('toggle'));
    };

    // The page behind an open sheet is `inert` (a non-modal dialog lets Tab reach it): every element beside the sheet's
    // path up to <body>, but its backdrop (a tap there closes it) and what stands above the sheet - a host's message
    // (its OK) and the page's own short notices stay live, also when they come while it is open. Only what this sheet
    // made inert is let go again
    const ABOVE_THE_SHEET = '[role="alertdialog"], .compete-banner--notice';
    // Where such a thing is drawn, maybe only after the sheet opened: never inert as a whole, only its other children
    const DRAWS_ABOVE_THE_SHEET = '[data-compete-panel="messages"], .compete-banners';
    let madeInert = [];

    const quiet = (node) => {
        if (node === parts.backdrop || node.inert || node.matches?.(ABOVE_THE_SHEET)) {
            return;
        }

        if (node.matches?.(DRAWS_ABOVE_THE_SHEET) || node.querySelector?.(`${ABOVE_THE_SHEET}, ${DRAWS_ABOVE_THE_SHEET}`)) {
            [...node.children].forEach(quiet);

            return;
        }

        node.inert = true;
        madeInert.push(node);
    };

    const quietPage = (on) => {
        for (const node of madeInert) {
            node.inert = false;
        }

        madeInert = [];

        if (!on || parts === null) {
            return;
        }

        const body = element.ownerDocument.body;

        for (let node = parts.dialog; node !== null && node !== body && node.parentElement !== null; node = node.parentElement) {
            for (const sibling of node.parentElement.children) {
                if (sibling !== node && !sibling.contains(parts.dialog)) {
                    quiet(sibling);
                }
            }
        }
    };

    const openSheet = () => {
        if (parts === null || isOpen()) {
            return;
        }

        if (typeof parts.dialog.show === 'function') {
            parts.dialog.show();
        } else {
            parts.dialog.setAttribute('open', '');
        }

        parts.dialog.style.transform = '';
        parts.backdrop.hidden = false;
        parts.openButton.setAttribute('aria-expanded', 'true');
        toggled();
        hold(true);
        listenForEscape(true);
        quietPage(true);

        try {
            parts.title.focus({ preventScroll: true });
        } catch (e) {
            // Only where it shows
        }
    };

    const closeSheet = () => {
        if (parts === null || !isOpen()) {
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

        drag = null;
        parts.dialog.classList.remove('is-dragging');
        parts.dialog.style.transform = '';
        parts.backdrop.hidden = true;
        parts.openButton.setAttribute('aria-expanded', 'false');
        hold(false);
        listenForEscape(false);
        quietPage(false);
        stopDragListening();

        if (element?.contains(element.ownerDocument.activeElement) || element?.ownerDocument.activeElement === element.ownerDocument.body) {
            try {
                parts.openButton.focus({ preventScroll: true });
            } catch (e) {
                // Only where it shows
            }
        }
    };

    // ---- swipe down

    const dragStart = (event) => {
        const win = element.ownerDocument.defaultView;

        // A computer's panel in the middle has no handle to pull (compete.scss)
        if (!isOpen() || (event.button ?? 0) !== 0 || event.target?.closest?.('button') || win?.matchMedia?.('(min-width: 62rem)')?.matches === true) {
            return;
        }

        drag = { id: event.pointerId, y: event.clientY, at: now(), dy: 0 };
        parts.dialog.classList.add('is-dragging');
        win?.addEventListener('pointermove', dragMove);
        win?.addEventListener('pointerup', dragEnd);
        win?.addEventListener('pointercancel', dragEnd);
    };

    const dragMove = (event) => {
        if (drag === null || event.pointerId !== drag.id || parts === null) {
            return;
        }

        drag.dy = Math.max(0, event.clientY - drag.y);
        parts.dialog.style.transform = drag.dy > 0 ? `translateY(${drag.dy}px)` : '';
    };

    const stopDragListening = () => {
        const win = element?.ownerDocument?.defaultView ?? null;
        win?.removeEventListener('pointermove', dragMove);
        win?.removeEventListener('pointerup', dragEnd);
        win?.removeEventListener('pointercancel', dragEnd);
    };

    const dragEnd = (event) => {
        stopDragListening();

        if (drag === null || parts === null) {
            drag = null;

            return;
        }

        const { dy, at } = drag;
        drag = null;
        parts.dialog.classList.remove('is-dragging');
        const speed = dy / Math.max(1, now() - at);

        if (event.type !== 'pointercancel' && (dy >= SWIPE_CLOSE_PX || (dy >= FLICK_MIN_PX && speed >= FLICK_PX_PER_MS))) {
            closeSheet();
        } else {
            parts.dialog.style.transform = '';
        }
    };

    const draw = () => {
        if (parts === null) {
            return;
        }

        const label = screen === 'waiting' ? context.t('options_change') : context.t('options_more');
        parts.openButton.textContent = label;
        parts.title.textContent = label;
    };

    return {
        name: 'options',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            parts = build();
        },

        update(state, { screen: shown }) {
            if (element === null) {
                return;
            }

            if (shown !== screen) {
                screen = shown;
                closeSheet();
            }

            // Every look: a part that came after the mount (the time-lapse once offered) joins the sheet
            lendFor(screen);
            draw();
        },

        unmount() {
            closeSheet();
            // A drag still in progress, a page still inert - whatever closing left
            stopDragListening();
            quietPage(false);
            giveBackAll();
            listenForEscape(false);
            element?.replaceChildren();
            element = null;
            context = null;
            parts = null;
            screen = null;
            drag = null;
        },
    };
}

export default register(createOptionsPanel());
