import { askLiveAgain } from './live_lost_request.js';
import { announce } from './live_region.js';

/**
 * "This takes longer than usual. Try again" under a button of a long list ("Show more", "139 more", a gap of a leaderboard) after ten
 * seconds. The ring in the button keeps the time (`show-more-late`, _show-more.scss): whatever shows and hides it - a Live
 * component, a list's own script - needs nothing for this. "Try again" lets the question go and presses the button once more:
 * a Live component gives its request up (live_lost_request.js), a script hears `show-more:again` and stops its own.
 */
export function installShowMoreLate(doc = document) {
    // "Show all" beside the button: what was pressed is pressed again
    let pressed = null;

    doc.addEventListener('click', ({ target }) => {
        pressed = target.closest?.('button, a') ?? null;
    }, true);

    doc.addEventListener('animationend', ({ animationName, pseudoElement = '', target: ring }) => {
        if (animationName !== 'show-more-late') {
            return;
        }

        const { slowText = '' } = doc.getElementById('toast-container')?.dataset ?? {};
        const button = ring.closest('button, a');

        if (button === null || slowText === '') {
            return;
        }

        const again = pressed !== null && button.closest('.show-more')?.contains(pressed) ? pressed : button;
        let askedAgain = null;
        const words = wordsUnder(button, slowText, (tap) => {
            askedAgain = tap;

            if (!askLiveAgain(button)) {
                button.dispatchEvent(new CustomEvent('show-more:again', { bubbles: true }));
            }
        });

        // The ring goes when the answer is there, or when it was given up. What is seen counts, not the class: one puzzle's times show
        // it by an attribute (times_board_controller.js), and in their gap the stylesheet alone draws it (_times.scss)
        const turns = pseudoElement === ''
            ? () => ring.isConnected && doc.defaultView.getComputedStyle(ring).display !== 'none'
            : () => button.isConnected && button.hasAttribute('data-bringing');
        const observer = new MutationObserver(() => {
            if (turns()) {
                return;
            }

            observer.disconnect();
            words.remove();

            if (askedAgain !== null && again.isConnected) {
                // Whoever let the question go is done with it first: a task later
                setTimeout(() => pressAgain(again, askedAgain));
            }
        });
        observer.observe(doc.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'data-bringing'] });
    });
}

/**
 * A sentence and "Try again" on a line of their own under the button, said to a screen reader too
 *
 * @returns {HTMLElement} the line; whoever asked for it takes it away
 */
export function wordsUnder(button, text, onAgain) {
    const words = wordsWithAgain(button.ownerDocument, text, onAgain);
    words.classList.add('show-more-late');
    button.after(words);
    announce(text);

    // At the end of a window or of the screen the line would stand under the edge. Who scrolled on meanwhile is left where they are
    if (isSeen(button)) {
        words.scrollIntoView({ block: 'nearest' });
    }

    return words;
}

/**
 * The same line, for who puts it in place of a list. With `show-more-late` the apps' kept copies lose it (native_page_cache.js):
 * for a line whose button would do nothing there
 */
export function wordsWithAgain(doc, text, onAgain = null) {
    const words = doc.createElement('p');
    words.className = 'ls-words';
    words.append(text);

    const tryAgain = doc.createElement('button');
    tryAgain.type = 'button';
    tryAgain.className = 'ls-again';
    tryAgain.textContent = doc.getElementById('toast-container')?.dataset.againText ?? '';
    onAgain && tryAgain.addEventListener('click', onAgain);
    words.append(tryAgain);

    return words;
}

/**
 * The way "Try again" was pressed goes with it: a press by a script alone counts as one by a key, and the first new row would get the
 * frame that is there for the keyboard (new_rows.js)
 */
export function pressAgain(button, tap) {
    const { MouseEvent } = button.ownerDocument.defaultView;
    button.focus({ preventScroll: true });
    button.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, composed: true, detail: tap.detail }));
}

function isSeen(button) {
    const { left, top, width, height } = button.getBoundingClientRect();

    return button.contains(button.ownerDocument.elementFromPoint?.(left + width / 2, top + height / 2) ?? null);
}
