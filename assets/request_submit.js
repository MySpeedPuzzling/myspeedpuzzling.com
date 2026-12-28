// form.requestSubmit() for a browser that has none (Safari before 16): saving, filters, messages and the sign-in code call it.
// Where the browser has it nothing happens here. The first import of app.js, so nothing on the page hears a click before it.
//
// The browser does the work itself, by a press of the button: its check of the fields and its messages, a real submit event,
// the button's name, value and formaction. What a real requestSubmit() does not do stays hidden: no script hears a click (a
// question asked on it would be asked again), and without a button the event says so.

const BUTTONS = { button: ['submit'], input: ['submit', 'image'] };

const COPIED = ['formaction', 'formenctype', 'formmethod', 'formnovalidate', 'formtarget'];

const isSubmitButton = (element) => (BUTTONS[element?.localName] ?? []).includes(element.type);

export function addRequestSubmit(win) {
    const prototype = win.HTMLFormElement.prototype;

    if (typeof prototype.requestSubmit === 'function') {
        return false;
    }

    let asked = null;

    // Stopping the event does not stop what the press does
    win.addEventListener('click', (event) => {
        if (asked !== null && event.target === asked.button) {
            event.stopImmediatePropagation();
        }
    }, true);

    // Safari before 15.4 does not say which button it was at all
    win.addEventListener('submit', (event) => {
        if (asked !== null && event.target === asked.form) {
            Object.defineProperty(event, 'submitter', { value: asked.submitter, configurable: true, enumerable: true });
        }
    }, true);

    Object.defineProperty(prototype, 'requestSubmit', {
        configurable: true,
        enumerable: true,
        writable: true,
        value: function requestSubmit(submitter = null) {
            if (submitter !== null && !isSubmitButton(submitter)) {
                throw new win.TypeError('The submitter is not a submit button');
            }

            if (submitter !== null && submitter.form !== this) {
                throw new win.DOMException('The submitter is not a button of this form', 'NotFoundError');
            }

            // A press of a button that is switched off does nothing; the real function sends the form without its name
            const own = submitter === null || submitter.matches(':disabled');
            const button = own ? win.document.createElement('button') : submitter;
            const before = asked;

            if (own) {
                button.type = 'submit';
                button.hidden = true;
                COPIED.filter((name) => submitter?.hasAttribute(name)).forEach((name) => button.setAttribute(name, submitter.getAttribute(name)));
                this.appendChild(button);
            }

            asked = { form: this, button, submitter };

            try {
                button.click();
            } finally {
                asked = before;

                if (own) {
                    button.remove();
                }
            }
        },
    });

    return true;
}

if (typeof window !== 'undefined') {
    addRequestSubmit(window);
}
