import { say } from './floating_message.js';
import { giveFocus } from './give_focus.js';
import { announce } from './live_region.js';
import { wordsWithAgain } from './show_more_late.js';

const SAYS_LOST = 'turbo-frame[data-says-lost]';

/**
 * A frame whose content is another one after a choice or a letter typed (a part of a league, a search): when its answer does not
 * come, or is an error page, "This did not load. Try again" stands in it - never "Content missing", never what belongs to the
 * choice before. Only frames with `data-says-lost` take part. Its value is a selector of the one child that stays above the words,
 * the choice itself; the frame says `frame-lost` with the address asked for, so that its script can mark what was chosen.
 *
 * The next rows of a list are frame_more.js's, a place that is empty at first loading_place_controller.js's.
 */
export function installFrameLost(doc = document) {
    /** Frames where the last thing sent was a form that changes something: what is there stays */
    const changing = new WeakSet();

    doc.addEventListener('turbo:before-fetch-request', ({ target, detail }) => {
        const frame = frameThatSaysLost(target);

        if (frame !== null) {
            changing[isQuestion(detail.fetchOptions) ? 'delete' : 'add'](frame);
        }
    });

    // No connection. A form that changes something says it itself (sending.js)
    doc.addEventListener('turbo:fetch-request-error', ({ target }) => {
        const frame = frameThatSaysLost(target);

        if (frame !== null && !changing.has(frame)) {
            lost(frame);
        }
    });

    // Before Turbo looks into it: of an answer that is no page, or an empty one, it says nothing at all
    doc.addEventListener('turbo:before-fetch-response', (event) => {
        const frame = frameThatSaysLost(event.target);
        const { fetchResponse } = event.detail;

        if (frame !== null && !changing.has(frame) && !(fetchResponse.succeeded && fetchResponse.isHTML)) {
            event.preventDefault();
            lost(frame);
        }
    });

    // A page without this frame
    doc.addEventListener('turbo:frame-missing', (event) => {
        const frame = frameThatSaysLost(event.target);

        if (frame === null) {
            return;
        }

        event.preventDefault();

        if (changing.has(frame)) {
            say(wordsOf(doc).lostAction ?? '', 'error');
        } else {
            lost(frame);
        }
    });

    // On the document: a copy of the page kept for Back has the words, and its button works
    doc.addEventListener('click', ({ target }) => {
        const words = target.closest?.('.ls-again')?.parentElement ?? null;
        const frame = words?.parentElement ?? null;

        if (frame?.matches(SAYS_LOST) && !frame.hasAttribute('busy')) {
            const form = formOf(frame);
            form === null ? frame.reload() : form.requestSubmit();
        }
    });

    // The pressed "Try again" goes with the words
    doc.addEventListener('turbo:before-frame-render', ({ target: frame }) => {
        if (frame.matches(SAYS_LOST) && formOf(frame) !== null && linesOf(frame).some((words) => words.contains(doc.activeElement))) {
            frame.addEventListener('turbo:frame-render', () => {
                frame.setAttribute('tabindex', '-1');
                giveFocus(frame);
            }, { once: true });
        }
    });
}

/**
 * The frame a link, a form or the frame itself asks for, when it says itself that nothing came
 *
 * @returns {Element|null}
 */
export function frameThatSaysLost(element) {
    const doc = element.ownerDocument ?? element;

    // The pages of online events, until after 28 February 2027 (docs/TODO.md)
    if (!['turbo-frame', 'form'].includes(element.localName) || doc.body.classList.contains('links-as-before')) {
        return null;
    }

    const frame = element.localName === 'form'
        ? doc.getElementById(element.dataset.turboFrame ?? '') ?? element.closest('turbo-frame')
        : element;

    return frame?.matches(SAYS_LOST) ? frame : null;
}

/** Is it a list that is asked for, not something changed? */
export const isQuestion = ({ method }) => String(method).toUpperCase() === 'GET';

function lost(frame) {
    const doc = frame.ownerDocument;
    const text = wordsOf(doc).lostView ?? '';
    const kept = frame.dataset.saysLost === '' ? null : frame.querySelector(`:scope > ${frame.dataset.saysLost}`);
    frame.dispatchEvent(new CustomEvent('frame-lost', { bubbles: true, detail: { url: frame.getAttribute('src') } }));

    // Asked again in vain: the line stays as it is, with the focus on its button
    if (linesOf(frame).length === 0) {
        [...frame.childNodes].filter((node) => node !== kept).forEach((node) => node.remove());
        frame.append(wordsWithAgain(doc, text));
    }

    announce(text);
}

const linesOf = (frame) => [...frame.children].filter((child) => child.matches('.ls-words'));

const wordsOf = (doc) => doc.getElementById('toast-container')?.dataset ?? {};

/** The search whose answers come into it. What is typed by now is asked, not what was typed then */
const formOf = (frame) => frame.ownerDocument.querySelector(`form[method="get"][data-turbo-frame="${frame.id}"]`);
