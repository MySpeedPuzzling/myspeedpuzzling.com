import { keepsPlaceUntilNow } from './scroll_anchoring.js';
import { pressAgain, wordsUnder } from './show_more_late.js';

// "Show 50 more" and the quiet lines that bring the rest ("Show earlier comments")
const MORE = '.show-more a[data-turbo-frame], a[data-brings-more]';

/**
 * A link that brings the next rows of a list into a frame, one script for all of them (docs/design-system/buttons.md "While it works").
 * Turbo says nothing while it asks and writes "Content missing" over the list when the answer is an error page. Here
 * - the ring of the end of a list turns (_show_more.html.twig); a quiet line gets a small one behind its last word. Either way the
 *   words come after ten seconds (show_more_late.js), and "Try again" there drops the question first,
 * - a second tap asks nothing,
 * - no connection or an error page: "This did not load. Try again" under the link, and what was there stays.
 * Without it, or without scripts at all, it is a link to the page with those rows.
 */
export function installFrameMore(doc = document) {
    /** frame → {button, stop} */
    const going = new Map();
    let tapped = null;

    // The shared pages of online events, until after 28 February 2027 (docs/TODO.md)
    const isLeftAlone = () => doc.body.classList.contains('links-as-before');

    doc.addEventListener('click', (event) => {
        const link = event.target.closest?.(MORE) ?? null;
        const isPlain = event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;
        tapped = link !== null && isPlain && !isLeftAlone() ? link : null;

        if (tapped !== null && going.has(doc.getElementById(tapped.dataset.turboFrame))) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    const start = (frame, link) => {
        // "Show all" beside the button turns the button's ring
        const button = link.closest('.show-more')?.querySelector('.show-more-button') ?? link;
        const ring = button.querySelector('[data-show-more-wheel]') ?? button.appendChild(newRing(doc));
        button.parentElement.querySelectorAll('.show-more-late').forEach((words) => words.remove());
        ring.classList.remove('d-none');
        // Only at the end of a list. Earlier comments come above what somebody may be reading by then: there the browser's hold keeps it
        const letGo = link.closest('.show-more') === null ? () => {} : keepsPlaceUntilNow();
        going.set(frame, {
            link,
            button,
            stop: () => {
                letGo();
                ring.matches('.show-more-behind') ? ring.remove() : ring.classList.add('d-none');
            },
        });
    };

    const end = (frame) => {
        const asked = going.get(frame);
        going.delete(frame);
        asked?.stop();

        return asked;
    };

    doc.addEventListener('turbo:before-fetch-request', ({ target: frame }) => {
        // Another question for the same frame (a filter) ends the first one
        end(frame);

        if (tapped !== null && frame.id !== '' && frame.id === tapped.dataset.turboFrame) {
            start(frame, tapped);
        }

        tapped = null;
    });

    doc.addEventListener('turbo:frame-render', ({ target: frame }) => end(frame));
    // The page was left while the rows were on their way
    doc.addEventListener('turbo:render', () => [...going.keys()].filter((frame) => !frame.isConnected).forEach(end));

    const failed = (event) => {
        const asked = end(event.target);

        if (asked === undefined) {
            return;
        }

        // Never "Content missing" in the place of the list
        if (event.type === 'turbo:frame-missing') {
            event.preventDefault();
        }

        if (asked.link.isConnected) {
            wordsUnder(asked.button, doc.getElementById('toast-container')?.dataset.lostView ?? '', (tap) => pressAgain(asked.link, tap));
        }
    };
    // Before a window around the list hears it: what was dealt with inside does not close it (dynamic_modal_controller.js)
    doc.addEventListener('turbo:frame-missing', failed, true);
    doc.addEventListener('turbo:fetch-request-error', failed, true);
    // An answer that is no page at all: Turbo leaves the frame as it is and tells nobody
    doc.addEventListener('turbo:before-fetch-response', (event) => {
        if (!event.detail?.fetchResponse?.isHTML) {
            failed(event);
        }
    }, true);

    // "Try again" after ten seconds: without an address the frame drops its request. The button is pressed again a task later
    doc.addEventListener('show-more:again', ({ target: button }) => {
        [...going].filter(([, asked]) => asked.button === button).forEach(([frame]) => {
            frame.removeAttribute('src');
            end(frame);
        });
    });
}

function newRing(doc) {
    const ring = doc.createElement('span');
    ring.className = 'btn-ring show-more-behind';
    ring.setAttribute('aria-hidden', 'true');

    return ring;
}
