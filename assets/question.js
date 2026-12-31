/**
 * The site's own question before something is done, in place of the browser's OK / Cancel box
 * (templates/_question.html.twig, DESIGN.md "The Question Rule"). On the web only: the apps keep the system's box, and the iOS app
 * finds its red verb by the exact text of `confirm()` (ios/MySpeedPuzzling/FrameGuard.swift ConfirmHints). The Android app is told
 * the verb from here, just before the box opens: the page stands still while it is open (QuestionButton.kt).
 *
 * A form (or the button pressed) carries `data-turbo-confirm` = the question, `data-native-confirm-button` = the verb and
 * `data-native-confirm-style="destructive"` where something is gone afterwards - the same attributes the iOS app reads.
 * `data-question-no-words`: what the other button says where "Cancel" could be read as the thing itself ("Keep it").
 * Without the verb the browser's box asks as before, so does a page without the dialog in it.
 * - A form Turbo sends: nothing more, Turbo asks here (installQuestion).
 * - A form with Turbo off: also `onsubmit` with window.askFirst(event), see previously_owned/_delete.html.twig.
 * - A button a script listens to: also `onclick` with window.askFirstOnClick(event), see RoundTableManager.html.twig.
 * - A script: `await ask(question, { yes, danger, opener })`. `leaving`: "yes" leaves with something unfinished, so the answer that
 *   stays is the main button and the other one has red words, as in "Leave without saving?" (_leave_question.html.twig).
 *   `until`: an AbortSignal, the question closes as "no" when there is nothing left to ask.
 *
 * After "yes" to a form the question stays, its verb busy, until the answer is there: a second press has nothing to hit.
 * A lost connection is said in the question, and the verb sends the form once more.
 */

import { hideRing, showRing } from './button_ring.js';
import { giveFocus } from './give_focus.js';
import { hasNativeBridgeComponent, sendToNative } from './native_bridge.js';
import { whenPageIsReplaced } from './page_replaced.js';
import { markTapped } from './tapped.js';

// The bridge component of an app that takes the verb for its box
const APP_BUTTON = 'question-button';

// The second click of a double click: never an answer to a question that opened under it, nor a press on what lies under
// one that has just closed
export const DOUBLE_CLICK_MS = 350;

// No answer for this long: the question can be closed, the form is still on its way
export const SLOW_MS = 10000;

let current = null;
// The form being sent again by us, the button being pressed again - its question is answered
let sure = null;

const isApp = () => window.isNativeApp === true;

/** The question is the title, what comes after it the text. The last "?" - a name in the question
 * may hold one too; Japanese goes on without a space, after either of its two question marks */
export function splitQuestion(message) {
    const mark = [...message.matchAll(/[\u3000-\uffff]\?|\?(?=\s|$|[\u3000-\uffff])|？/g)].pop();
    const end = mark === undefined ? message.length : mark.index + mark[0].length;

    return { title: message.slice(0, end).trim(), text: message.slice(end).trim() };
}

/**
 * @param {string} message
 * @param {{yes?: string|null, no?: string|null, danger?: boolean, leaving?: boolean, until?: AbortSignal|null, opener?: Element|null, form?: HTMLFormElement|null, submitter?: Element|null}} options
 *        `form`: what is sent after "yes" - the question waits for its answer
 * @returns {Promise<boolean>}
 */
export function ask(message, { yes = null, no = null, danger = false, leaving = false, until = null, opener = null, form = null, submitter = null } = {}) {
    const box = isApp() || !yes ? null : document.getElementById('question');

    if (typeof box?.showModal !== 'function') {
        return yes && hasNativeBridgeComponent(APP_BUTTON)
            ? tellTheApp(message, yes).then(() => until?.aborted !== true && window.confirm(message))
            : Promise.resolve(window.confirm(message));
    }

    if (current !== null) {
        return Promise.resolve(false);
    }

    return new Promise((resolve) => {
        current = new Question(box, { message, yes, no, danger: danger || leaving, leaving, until, opener: opener ?? document.activeElement, form, submitter, resolve });
    });
}

class Question {
    constructor(box, { message, yes, no, danger, leaving, until, opener, form, submitter, resolve }) {
        this.box = box;
        this.opener = opener;
        this.form = form;
        this.submitter = submitter;
        this.resolve = resolve;
        this.noWords = no;
        this.busy = false;
        this.listeners = new AbortController();
        // Leaving: the two change places
        const places = leaving ? { yes: 'no', no: 'yes' } : {};
        this.part = (name) => box.querySelector(`[data-question-${places[name] ?? name}]`);
        this.cancelWords = box.querySelector('[data-question-no]').dataset;

        const { title, text } = splitQuestion(message);
        this.part('title').textContent = title;
        this.part('text').textContent = text;
        this.part('text').hidden = text === '';
        this.part('failed').hidden = true;
        this.part('yes').textContent = yes;
        const look = (name, classes) => ['btn-delete', 'btn-primary', 'btn-outline-secondary', 'question-no']
            .forEach((known) => this.part(name).classList.toggle(known, classes.includes(known)));
        look('yes', [danger ? 'btn-delete' : 'btn-primary']);
        look('no', leaving ? ['btn-primary'] : ['btn-outline-secondary', 'question-no']);
        this.wait(false);

        const { signal } = this.listeners;
        until?.addEventListener('abort', () => this.end(), { signal });
        box.addEventListener('click', (event) => this.click(event), { signal });
        box.addEventListener('cancel', (event) => {
            event.preventDefault();
            this.no();
        }, { signal });
        // Closed by the browser itself (a phone's Back, a second close request). The event comes a moment after the closing:
        // the last question's must not end this one
        box.addEventListener('close', () => box.open || this.end(), { signal });
        // Escape is for the question alone: the window under it listens on the document (dynamic_modal_controller.js).
        // The browser's own closing (`cancel`) does not need the event to travel. While the form is on its way not even
        // that: a browser closes at the second Escape whatever `cancel` says
        window.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                event.stopPropagation();

                if (this.busy) {
                    event.preventDefault();
                }
            }
        }, { signal, capture: true });
        // The second press of a double click does not take the focus from the button either
        box.addEventListener('mousedown', (event) => this.isJustOpened() && event.preventDefault(), { signal });
        // The page goes, or comes back from the browser's memory after the form was sent. `before-cache`: in the copy Turbo
        // keeps for Back an open dialog would come back with nobody listening
        document.addEventListener('turbo:before-cache', () => this.end(), { signal });
        whenPageIsReplaced(document, () => this.end(), { signal });
        window.addEventListener('pageshow', (event) => event.persisted && this.end(), { signal });

        this.openedAt = Date.now();
        markTapped(box);
        box.showModal();
        // Enter answers a harmless question, never one after which something is gone
        this.part(danger ? 'no' : 'yes').focus({ preventScroll: true });
    }

    isJustOpened() {
        return Date.now() - this.openedAt < DOUBLE_CLICK_MS;
    }

    click(event) {
        const on = (name) => this.part(name).contains(event.target);

        // Only when it takes long: Cancel says Close by then (wait)
        if (this.busy) {
            if (on('no') && !this.part('no').disabled) {
                this.end();
            }

            return;
        }

        const pressed = event.detail > 0;

        if (pressed && this.isJustOpened()) {
            return;
        }

        // Beside the card: the dialog itself
        if (!on('yes') && !on('no') && event.target !== this.box) {
            return;
        }

        if (pressed) {
            ignoreSecondClick();
        }

        if (on('yes')) {
            this.yes();
        } else {
            this.no();
        }
    }

    no() {
        if (!this.busy) {
            this.end();
        }
    }

    yes() {
        if (this.form === null) {
            this.end(true);

            return;
        }

        // The page changed under the question: nothing left to send
        if (!this.form.isConnected) {
            this.end();

            return;
        }

        this.wait(true);

        if (this.resolve !== null) {
            const { signal } = this.listeners;
            // An answer, whatever it says: closed before Turbo draws it. A message that comes with it would move into the open
            // question (toast_controller.js) and go away with it
            this.form.addEventListener('turbo:before-fetch-response', (event) => event.target === this.form && this.end(), { signal });
            this.form.addEventListener('turbo:submit-end', (event) => this.sent(event), { signal });
            this.resolve(true);
            this.resolve = null;

            return;
        }

        sendAgain(this.form, this.submitter);
    }

    sent(event) {
        if (event.detail?.error === undefined) {
            this.end();

            return;
        }

        this.wait(false);
        this.part('failed').hidden = false;
        // Shows that this one is next, after a tap too
        this.box.removeAttribute('data-tapped');
        this.part('yes').focus({ preventScroll: true });
    }

    /** The form is on its way: nothing here can take it back, so nothing here can be pressed */
    wait(busy) {
        this.busy = busy;
        clearTimeout(this.slow);
        this.box.toggleAttribute('data-busy', busy);
        this.box.setAttribute('aria-busy', String(busy));
        this.part('yes').disabled = busy;
        this.part('no').disabled = busy;
        this.part('no').textContent = this.noWords ?? this.cancelWords.questionNo;

        if (busy) {
            // Online events' pages stay as they are until March 2027 (docs/TODO.md)
            showRing(this.part('yes'), { inMiddle: document.body.classList.contains('links-as-before') });
            this.part('failed').hidden = true;
            this.slow = setTimeout(() => {
                this.part('no').textContent = this.cancelWords.questionClose;
                this.part('no').disabled = false;
            }, SLOW_MS);
        } else {
            hideRing(this.part('yes'));
        }
    }

    end(answer = false) {
        if (current !== this) {
            return;
        }

        current = null;
        clearTimeout(this.slow);
        hideRing(this.part('yes'));
        this.listeners.abort();

        if (this.box.open) {
            this.box.close();
        }

        backTo(this.opener);
        this.resolve?.(answer);
    }
}

/** The focus goes back to what asked - from a menu that has closed meanwhile, to the button that opens it */
function backTo(opener) {
    if (!(opener instanceof Element) || !opener.isConnected || opener === document.body) {
        return;
    }

    const menu = opener.closest('.dropdown-menu');
    const target = isVisible(opener)
        ? opener
        : menu?.parentElement?.querySelector('[data-bs-toggle="dropdown"]') ?? opener.closest('details')?.querySelector('summary');

    giveFocus(target);
}

function isVisible(element) {
    return typeof element.checkVisibility !== 'function' || element.checkVisibility();
}

export function ignoreSecondClick() {
    const since = Date.now();
    const ignore = (event) => {
        if (event.detail > 0 && Date.now() - since < DOUBLE_CLICK_MS) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    };

    window.addEventListener('click', ignore, true);
    setTimeout(() => window.removeEventListener('click', ignore, true), DOUBLE_CLICK_MS);
}

function sendAgain(form, submitter) {
    sure = form;

    try {
        form.requestSubmit(submitter?.isConnected ? submitter : undefined);
    } finally {
        // Turbo and askFirst() ask while the submit event runs
        sure = null;
    }
}

function askForForm(message, form, submitter) {
    const said = (name) => submitter?.getAttribute(name) ?? form.getAttribute(name);

    return ask(message, {
        yes: said('data-native-confirm-button'),
        no: said('data-question-no-words'),
        danger: said('data-native-confirm-style') === 'destructive',
        opener: submitter,
        form,
        submitter,
    });
}

/** Turbo's question (`Turbo.config.forms.confirm`) */
export function confirmForTurbo(message, form, submitter) {
    return sure === form ? Promise.resolve(true) : askForForm(message, form, submitter);
}

/** `onsubmit` of a form Turbo does not send: false until the question is answered, then the form is sent again */
export function askFirst(event) {
    const form = event.target;
    const submitter = event.submitter ?? null;
    const message = submitter?.getAttribute('data-turbo-confirm') ?? form.getAttribute('data-turbo-confirm');

    // Sent by Turbo after all (a page whose Turbo is off on the web only): it asks by itself
    if (sure === form || message === null || form.closest('[data-turbo]')?.dataset.turbo !== 'false') {
        return true;
    }

    // The system's box, asked at once: the answer is the return value
    if (isApp()) {
        return window.confirm(message);
    }

    askForForm(message, form, submitter).then((yes) => {
        if (yes) {
            sendAgain(form, submitter);
        }
    });

    return false;
}

/** `onclick` of a button a script listens to (a Live Component's action): the press goes no further, and comes again after "yes" */
export function askFirstOnClick(event) {
    const button = event.currentTarget;

    if (sure === button) {
        return;
    }

    event.stopImmediatePropagation();
    ask(button.getAttribute('data-turbo-confirm'), {
        yes: button.getAttribute('data-native-confirm-button'),
        no: button.getAttribute('data-question-no-words'),
        danger: button.getAttribute('data-native-confirm-style') === 'destructive',
        opener: button,
    }).then((yes) => {
        if (!yes || !button.isConnected) {
            return;
        }

        sure = button;

        try {
            button.click();
        } finally {
            sure = null;
        }
    });
}

/** Without an answer from the app its box says OK, as before: never a reason not to ask */
function tellTheApp(question, button) {
    return sendToNative(APP_BUTTON, 'asks', { question, button }).catch(() => false);
}

// Turbo asks by itself in the apps, right after the tap: the verb goes first
function tellTheAppOnTap() {
    // Here before the first tap: a file still on its way would come after the question
    import('@hotwired/hotwire-native-bridge').catch(() => {});
    document.addEventListener('click', (event) => {
        const tapped = event.target instanceof Element ? event.target : null;
        // A button can stand outside its form (`form="…"`)
        const asks = tapped?.closest('[data-turbo-confirm]') ?? tapped?.closest('button, input')?.form?.closest('[data-turbo-confirm]');
        const button = asks?.getAttribute('data-native-confirm-button');

        if (button) {
            tellTheApp(asks.getAttribute('data-turbo-confirm'), button);
        }
    }, { capture: true, passive: true });
}

export function installQuestion(Turbo) {
    window.askFirst = askFirst;
    window.askFirstOnClick = askFirstOnClick;

    if (!isApp()) {
        Turbo.config.forms.confirm = confirmForTurbo;
    } else if (hasNativeBridgeComponent(APP_BUTTON)) {
        tellTheAppOnTap();
    }
}
