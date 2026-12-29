/**
 * The website's menu on a phone, behind the ☰ of the header (templates/phone_bar/_menu.html.twig, docs/design-system/phone-bar.md
 * "The menu"): opens and closes the <dialog>. Wider than a phone, and on a page without the bar, the ☰ keeps its old list.
 *
 * Back closes it: while it is open it has an entry of its own in the history, with what Turbo wrote into the page's entry. Nobody
 * else hears of the way there and back (back_question.js listens before Turbo does; those that ask about something unsaved see the same place).
 *
 * A tapped line: first the menu closes and its entry goes, then the tap happens once more. So everything on the page meets an ordinary
 * link: the question about something unsaved, the shared window with "Send feedback", Back from the next page.
 */
import { hearBackForTheMenu } from './back_question.js';
import { giveFocus } from './give_focus.js';
import { whenPageIsReplaced } from './page_replaced.js';
import { PHONE } from './sheet_pull.js';

// A browser that never says that it went back must not swallow the tap
export const BACK_MS = 500;

/** Whether the finger may scroll `panel` by `way` px (down the page is less than 0), or would move the page behind it */
export function scrolls(panel, way) {
    return way > 0 ? panel.scrollTop > 0 : panel.scrollTop + panel.clientHeight < panel.scrollHeight - 1;
}

export function installPhoneMenu(win = window) {
    const doc = win.document;
    const phone = win.matchMedia(PHONE);
    // The entry of the open menu, `place` = the page's under it; `going` = on the way out of it, then what waits for that
    let entry = false;
    let place = null;
    let going = null;

    const menu = () => doc.getElementById('phone-menu');
    const button = () => doc.querySelector('.has-phone-bar .navbar-toggler');
    const placeOf = (state) => state?.turbo?.restorationIdentifier ?? null;

    const enter = () => {
        const { phoneMenu, ...page } = win.history.state ?? {};

        // Left behind by forget()
        if (phoneMenu) {
            win.history.replaceState(page, '', win.location.href);
        }

        entry = true;
        place = placeOf(page);
        win.history.pushState({ ...page, phoneMenu: true }, '', win.location.href);
    };

    const arrived = () => {
        const { then, timer } = going;
        going = null;
        win.clearTimeout(timer);

        // Open again before the browser was back
        if (menu()?.open) {
            enter();
        }

        then?.();
    };

    const leave = (then = null) => {
        if (going !== null) {
            going.then ??= then;
        } else if (entry) {
            entry = false;
            going = { then, timer: win.setTimeout(arrived, BACK_MS) };
            win.history.back();
        } else {
            then?.();
        }
    };

    const open = () => {
        const dialog = menu();

        if (dialog.open) {
            return;
        }

        dialog.showModal();
        dialog.firstElementChild.scrollTop = 0;
        button()?.setAttribute('aria-expanded', 'true');

        if (going === null && !entry) {
            enter();
        }
    };

    const close = (then = null) => {
        const dialog = menu();

        if (dialog?.open) {
            dialog.close();
        }

        button()?.setAttribute('aria-expanded', 'false');
        giveFocus(button());

        leave(then);
    };

    // The page goes: its entry stays behind, the next page has one of its own
    const forget = () => {
        if (menu()?.open) {
            menu().close();
            button()?.setAttribute('aria-expanded', 'false');
        }

        entry = false;
    };

    win.addEventListener('click', (event) => {
        const target = event.target instanceof win.Element ? event.target : null;
        const dialog = menu();

        // Before Bootstrap opens the old list
        if (target?.closest('.has-phone-bar .navbar-toggler') && phone.matches && typeof dialog?.showModal === 'function') {
            event.preventDefault();
            event.stopPropagation();
            open();

            return;
        }

        if (!dialog?.open || !dialog.contains(target)) {
            return;
        }

        if (target === dialog || target.closest('[data-phone-menu-close]')) {
            close();

            return;
        }

        const link = target.closest('a[href]');

        // A tab of its own takes nobody away from the page
        if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || link.target === '_blank') {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        close(() => link.click());
    }, true);

    // Escape, and whatever else a browser closes it with
    doc.addEventListener('cancel', (event) => {
        if (event.target === menu()) {
            event.preventDefault();
            close();
        }
    }, true);
    // Escape is for the menu alone, nothing under it hears it (dynamic_modal_controller.js)
    win.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && menu()?.open) {
            event.preventDefault();
            event.stopImmediatePropagation();
            close();
        }
    }, true);
    doc.addEventListener('close', (event) => {
        if (event.target === menu() && !event.target.open && entry) {
            close();
        }
    }, true);

    hearBackForTheMenu((event) => {
        // Out of the menu, by our own way or by the browser's Back. Somebody who jumped further back is Turbo's
        if (going !== null || entry) {
            const isOurs = placeOf(event.state) === place && event.state?.phoneMenu !== true;
            entry = false;

            if (isOurs) {
                event.stopImmediatePropagation();
            }

            if (going !== null) {
                arrived();
            } else {
                close();
            }

            return;
        }

        // Forward, into the menu once more
        if (event.state?.phoneMenu === true && placeOf(event.state) === (win.Turbo?.session?.history?.restorationIdentifier ?? null)) {
            event.stopImmediatePropagation();
            entry = true;
            place = placeOf(event.state);

            if (phone.matches && menu() !== null) {
                open();
            } else {
                leave();
            }
        }
    });

    // The page behind holds still: `overscroll-behavior` alone does not hold it where the menu has nothing to scroll (iOS 26)
    let from = null;
    doc.addEventListener('touchstart', ({ target, touches }) => {
        from = touches.length === 1 && menu()?.open && menu().contains(target) ? touches[0].clientY : null;
    }, { passive: true });
    doc.addEventListener('touchmove', (event) => {
        if (from === null || event.touches.length !== 1 || !event.cancelable) {
            return;
        }

        const panel = menu().firstElementChild;

        if (!panel.contains(event.target) || !scrolls(panel, event.touches[0].clientY - from)) {
            event.preventDefault();
        }
    }, { passive: false });

    // Turned on its side: the header of before stands there
    phone.addEventListener?.('change', () => phone.matches || !menu()?.open || close());
    doc.addEventListener('turbo:before-cache', forget);
    whenPageIsReplaced(doc, forget);
    win.addEventListener('pageshow', (event) => event.persisted && forget());
}
