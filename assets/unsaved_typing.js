// Forms with something typed, ticked or picked that was not sent yet - while there are any, a page the browser brings back
// whole (its back/forward cache) is not loaded again (pwa_lifecycle_controller.js): the reload threw away what people
// wrote before they looked something up on another site.
//
// Sending a form counts as saving it; Turbo saying it failed takes that back, and so does an answer with mistakes to
// correct. A form that only asks for another list (method GET: search, filters) holds nothing to lose. A text field
// outside a form counts by itself.

const TEXT = 'textarea, [contenteditable], input:not([type]), input[type=text], input[type=email], input[type=number], input[type=url], input[type=tel]';
// An answer to a sent form that says what to correct: what it holds is still not saved
// (a step of a wizard says so itself: "Is it one of these?" marks no field)
const TO_CORRECT = 'form[method=post i] .is-invalid, form[method=post i][data-wizard-step-refused-value="true"]';

export class UnsavedTyping {
    constructor(doc = document) {
        this.doc = doc;
        this.places = new Set();
        this.listeners = {
            input: ({ target }) => this.touched(target),
            change: ({ target }) => this.touched(target),
            submit: ({ target }) => this.places.delete(target),
            reset: ({ target }) => this.places.delete(target),
            'turbo:submit-end': ({ target, detail }) => detail?.success === false && this.touched(target),
        };
    }

    start() {
        Object.entries(this.listeners).forEach(([name, listener]) => this.doc.addEventListener(name, listener, true));
    }

    stop() {
        Object.entries(this.listeners).forEach(([name, listener]) => this.doc.removeEventListener(name, listener, true));
        this.places.clear();
    }

    touched(target) {
        const form = target?.closest?.('form') ?? null;

        if (form !== null) {
            // The attribute: `form.method` says "get" too for a form that a script sends
            form.getAttribute('method')?.toLowerCase() !== 'get' && this.places.add(form);
        } else if (target?.matches?.(TEXT)) {
            this.places.add(target);
        }
    }

    /** A form that left the page (a closed window) has nothing to lose any more */
    get any() {
        return [...this.places].some((place) => place.isConnected) || this.doc.querySelector(TO_CORRECT) !== null;
    }
}
