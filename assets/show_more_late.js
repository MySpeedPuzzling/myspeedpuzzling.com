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

        const { slowText = '', againText = '' } = doc.getElementById('toast-container')?.dataset ?? {};
        const button = ring.closest('button, a');

        if (button === null || slowText === '') {
            return;
        }

        const again = pressed !== null && button.closest('.show-more')?.contains(pressed) ? pressed : button;
        let isAskedAgain = false;
        const words = doc.createElement('p');
        words.className = 'ls-words show-more-late';
        words.append(slowText);

        const tryAgain = doc.createElement('button');
        tryAgain.type = 'button';
        tryAgain.className = 'ls-again';
        tryAgain.textContent = againText;
        tryAgain.addEventListener('click', () => {
            isAskedAgain = true;

            if (!askLiveAgain(button)) {
                button.dispatchEvent(new CustomEvent('show-more:again', { bubbles: true }));
            }
        });
        words.append(tryAgain);
        button.after(words);
        announce(slowText);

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

            if (isAskedAgain && again.isConnected) {
                // Whoever let the question go is done with it first: a task later
                setTimeout(() => {
                    again.focus({ preventScroll: true });
                    again.click();
                });
            }
        });
        observer.observe(doc.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'data-bringing'] });
    });
}
