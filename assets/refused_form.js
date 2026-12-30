// A form that comes back refused shows its topmost mistake, everywhere and by itself (docs/design-system/forms.md): the field
// with its name and the sentence, or the sentence about the whole form. No form has to ask for it. What is shown and how
// stands in first_wrong_field.js; here is only when.
//
// - It wakes up with the answer to a sent form: 422, or a window that came back with a marked field (a window may answer 200).
//   A page that is only opened, Back, a check while somebody types (a Live Component asks without a form) never does it.
// - The page is moved before the refused form is painted. The focus is given once.
// - Then the mistake keeps its place while the page is finished: the pickers above it are built, a picture comes in. Whoever
//   touches or scrolls the page ends that.
// - A refused form without a visible mistake moves nothing: the page stays at its top, where Turbo puts it.
// - A sentence that stood on the page before the form was sent ("Your profile is private") is none of its mistakes.
// - A form the browser sends itself (data-turbo="false") has no such answer to hear: there the line at the end of a refused
//   form (form/_end.html.twig) says it. One without that line stays at the top of its page (docs/TODO.md).
// - An organiser's page and the steps of the wizard know their own way (organizer_landing_controller.js, wizard_step_controller.js).
// - The pages of online events, the results desk and the participants sheet stay as they are until after 28 February 2027
//   (docs/TODO.md).

import { isTouchFirst } from './datepicker_locale.js';
import { hasMistake, showTopmostMistake } from './first_wrong_field.js';
import { PAGES_AS_BEFORE } from './native_window_dim.js';

const ABOUT_THE_FORM = '.alert-danger, [role="alert"]';
const OWN_WAY = '[data-controller~="organizer-landing"] [data-organizer-refused], [data-controller~="wizard-step"]';
const WINDOW = '.modal, dialog';
const BY_A_PERSON = ['touchstart', 'pointerdown', 'wheel', 'keydown'];
/** From the answer to the last part of it on the page */
const WAITS_MS = 10 * 1000;

/** How long a page may take to be finished, pictures with it */
const HELD_MS = 3 * 1000;

const wordsOf = (element) => element.textContent.replace(/\s+/g, ' ').trim();

export function installRefusedForms(win = window) {
    const doc = win.document;
    // What a refusal said once: it stands there already when the same form is refused again
    const said = new Set();
    // The frame a form asked for. The button may name another one than the form
    const frames = new WeakMap();
    let refused = null;
    let next = null;

    const page = () => doc.querySelector('main') ?? doc.body;
    const now = () => (refused !== null && Date.now() < refused.until && doc.querySelector(PAGES_AS_BEFORE) === null ? refused : null);

    const show = (root, withFocus) => {
        const answer = now();

        if (answer === null || !root.isConnected || (root === page() && root.querySelector(OWN_WAY) !== null) || (answer.onlyFields && !hasMistake(root))) {
            return;
        }

        const about = [...root.querySelectorAll(ABOUT_THE_FORM)].filter((sentence) => {
            const words = wordsOf(sentence);

            return words !== '' && (said.has(words) || !answer.before.has(words));
        });
        about.forEach((sentence) => said.add(wordsOf(sentence)));

        const before = win.scrollY;
        const place = showTopmostMistake(root, { about, focus: withFocus ? (isTouchFirst(win) ? 'place' : 'field') : null });

        if (place !== null && win.scrollY !== before) {
            hold(place);
        }
    };

    // Not left to the browser: Safari 27 holds on to a line only while what is above it grows, not while it shrinks
    let letGo = () => {};
    const hold = (place) => {
        letGo();

        const root = doc.documentElement;
        const { top } = place.getBoundingClientRect();
        const until = Date.now() + HELD_MS;
        let frame = null;
        const look = () => {
            if (!place.isConnected || Date.now() > until) {
                letGo();

                return;
            }

            const moved = place.getBoundingClientRect().top - top;

            if (Math.abs(moved) >= 1) {
                // To a position, not by a distance: WebKit on iOS 26 moves twice with scrollBy
                win.scrollTo({ top: win.scrollY + moved, left: 0, behavior: 'instant' });
            }

            frame = win.requestAnimationFrame(look);
        };

        letGo = () => {
            letGo = () => {};
            win.cancelAnimationFrame(frame);
            root.style.overflowAnchor = '';
            BY_A_PERSON.forEach((name) => win.removeEventListener(name, stop, true));
        };
        const stop = () => letGo();
        root.style.overflowAnchor = 'none';
        BY_A_PERSON.forEach((name) => win.addEventListener(name, stop, { capture: true, passive: true }));
        frame = win.requestAnimationFrame(look);
    };

    // Somebody goes on to another page, which is only opened
    doc.addEventListener('turbo:visit', () => {
        refused = null;
        letGo();
    });

    // The page moves with the first frame that shows the form. The focus comes with the next one: Turbo gives the one from before back
    const showSoon = (part) => {
        win.cancelAnimationFrame(next);
        next = win.requestAnimationFrame(() => {
            show(part(), false);
            next = win.requestAnimationFrame(() => {
                show(part(), true);
                refused = null;
            });
        });
    };

    doc.addEventListener('turbo:before-fetch-request', ({ target, detail }) => {
        frames.set(target, detail.fetchOptions?.headers?.['Turbo-Frame'] ?? null);
    });

    // Before anything of the answer is on the page
    doc.addEventListener('turbo:before-fetch-response', ({ target: form, detail }) => {
        if (!(form instanceof win.HTMLFormElement)) {
            return;
        }

        const { statusCode, redirected, contentType } = detail.fetchResponse;
        const isRefused = statusCode === 422;
        const frame = frames.get(form) ?? null;
        const isWindow = frame !== null && doc.getElementById(frame)?.closest(WINDOW) != null;

        refused = null;

        if (isRefused || (statusCode === 200 && !redirected && form.method === 'post' && isWindow)) {
            refused = {
                onlyFields: !isRefused,
                before: new Set([...doc.querySelectorAll(ABOUT_THE_FORM)].map(wordsOf)),
                frame,
                inside: form.closest(WINDOW) ?? form.closest('turbo-frame'),
                isStream: String(contentType ?? '').startsWith('text/vnd.turbo-stream.html'),
                until: Date.now() + WAITS_MS,
            };
        }
    });

    // The whole page. Turbo scrolls it to its top right after this event, still before the next frame
    doc.addEventListener('turbo:render', () => {
        if (now() !== null) {
            showSoon(page);
        }
    });

    // A frame, mostly the one of a window: the window scrolls, never the page under it
    const partOf = (frame) => frame.closest(WINDOW) ?? frame;
    const isItsFrame = (frame) => frame.id !== '' && now()?.frame === frame.id;

    doc.addEventListener('turbo:before-frame-render', ({ target: frame, detail }) => {
        if (isItsFrame(frame)) {
            const { render } = detail;
            detail.render = (current, sent) => {
                render(current, sent);
                win.queueMicrotask(() => show(partOf(frame), false));
            };
        }
    });
    // Before the window looks for the focus (dynamic_modal_controller.js, turbo:frame-load): one that has it is left alone
    doc.addEventListener('turbo:frame-render', ({ target: frame }) => isItsFrame(frame) && show(partOf(frame), true));
    doc.addEventListener('turbo:frame-load', ({ target: frame }) => {
        if (isItsFrame(frame)) {
            show(partOf(frame), false);
            refused = null;
        }
    });

    // Parts of the page: after the last of them
    doc.addEventListener('turbo:before-stream-render', ({ detail }) => {
        if (!now()?.isStream) {
            return;
        }

        const { render } = detail;
        detail.render = async (stream) => {
            await render(stream);
            showSoon(() => (now()?.inside?.isConnected ? refused.inside : page()));
        };
    });

    // The answer to a form the browser sent itself is the first page of a new document
    doc.addEventListener('turbo:load', () => {
        const [entry] = win.performance?.getEntriesByType?.('navigation') ?? [];

        if (entry?.type === 'navigate' && doc.querySelector('main .form-end-wrong') !== null) {
            refused = { onlyFields: false, before: new Set(), frame: null, inside: null, isStream: false, until: Date.now() + WAITS_MS };
            show(page(), true);
            refused = null;
        }
    }, { once: true });
}
