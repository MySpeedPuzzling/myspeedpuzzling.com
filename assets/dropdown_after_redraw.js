// A dropdown's button that stayed while the page was redrawn around it. A Live component's answer, a morph or a Turbo stream keeps
// what has an id: a button with one moves into the new wrapper, and the list beside it is a new node. Bootstrap 5.2 looks for the list
// once, when it makes the instance (`_menu`, `_parent`), and opens the old one from then on, which is in no page any more: the
// button said "open" and nothing opened, until the page was loaded again ("First tries" on, then the order of a player's results,
// reported 2027-01-01).
//
// - A press or a key that could open a list: an instance that holds an old one is closed and let go first, so the same press opens the new.
// - A list that is open while the page is redrawn: closed right then, with everything that belongs to it (action_list.js hears
//   `hidden.bs.dropdown`, the apps' Back too), and the focus that went with it comes back to the button.
//
// Invisible, so the pages of online events have it too.

import { giveFocus } from './give_focus.js';

const TOGGLE = '[data-bs-toggle="dropdown"]';

/** @param {typeof import('bootstrap').Dropdown} Dropdown */
export function installDropdownAfterRedraw(Dropdown) {
    const refresh = (toggle) => {
        const instance = toggle ? Dropdown.getInstance(toggle) : null;

        if (instance && isLeftBehind(instance, toggle)) {
            letGo(instance, toggle);
        }
    };

    // On the window, so before Bootstrap, which listens on the document
    window.addEventListener('click', ({ target }) => refresh(target.closest?.(TOGGLE)), true);
    window.addEventListener('keydown', ({ target }) => refresh(target.closest?.(TOGGLE)), true);

    let redraws = null;
    let openToggle = null;
    const stop = () => {
        redraws?.disconnect();
        redraws = null;
        openToggle = null;
    };

    document.addEventListener('shown.bs.dropdown', ({ target }) => {
        stop();
        openToggle = target;
        redraws = new MutationObserver(() => {
            const instance = Dropdown.getInstance(target);

            // The button went too: nothing to say it to, and nobody waits for it
            if (!instance || !target.isConnected) {
                stop();
            } else if (isLeftBehind(instance, target) || isOffTheTop(instance._menu)) {
                const lostFocus = document.activeElement === null || document.activeElement === document.body;
                stop();
                letGo(instance, target);

                if (lostFocus) {
                    giveFocus(target);
                }
            }
        });
        redraws.observe(document.body, { childList: true, subtree: true });
    });
    document.addEventListener('hidden.bs.dropdown', ({ target }) => target === openToggle && stop());
}

function isLeftBehind({ _menu, _parent }, toggle) {
    return !_menu?.isConnected || _parent !== toggle.parentNode;
}

/** A phone's list that was moved is the same node, but the browser took it off the top of the page: it would stand between the rows */
export function isOffTheTop(menu) {
    return menu.hasAttribute('popover') && window.CSS?.supports?.('selector(:popover-open)') === true && !menu.matches(':popover-open');
}

function letGo(instance, toggle) {
    // Says `hide` and `hidden` like any closing, so whoever listens lets go too
    instance.hide();
    instance.dispose();
    toggle.classList.remove('show');
    toggle.setAttribute('aria-expanded', 'false');
}
