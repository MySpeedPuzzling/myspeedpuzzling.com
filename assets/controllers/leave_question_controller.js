/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { askBeforeBack } from '../back_question.js';
import { valuesOf } from '../form_set_aside.js';
import { giveFocus } from '../give_focus.js';
import { disposeBootstrapInstance } from '../left_page_release.js';
import { ignoreSecondClick } from '../question.js';
import { onceGone } from '../question_gone.js';
import { isPageAsBefore } from '../sheet_pull.js';

const TOUCHES = ['pointerdown', 'keydown', 'focusin', 'dragenter'];

/**
 * "Leave without saving?" for a form over something already saved, on its page or in the shared window
 * (templates/_leave_question.html.twig, docs/design-system/windows.md "Leaving with something not saved"). Edit profile asks
 * the same by its own script (profile_form_controller.js).
 *
 * - Changed = the form would send something else than when it was first touched; what the date picker and the lists fill in
 *   before that is no change. A form that came back refused holds what was typed, so it always counts.
 * - Asked at: a link, the browser's Back, the form's window closing in any way, the apps' own Back. A reload and the closing
 *   of the tab: the browser's own box.
 * - Not asked while a form of the page is on its way (this one, or Delete, which has a question of its own).
 * - "Keep editing", Back or a tap beside it: everything stays. "Discard" does what the tap would have done.
 */
export default class extends Controller {
    static targets = ['question'];
    static values = { refused: Boolean };

    connect() {
        this.before = null;
        this.sending = false;
        this.discarded = false;
        this.steppingBackIn = false;
        this.asking = null;
        this.leave = null;
        this.listeners = new AbortController();
        const { signal } = this.listeners;
        const listen = (target, name, listener, capture = false) => target.addEventListener(name, listener, { signal, capture });

        TOUCHES.forEach((name) => listen(this.element, name, () => { this.before ??= valuesOf(this.element); }, true));
        // A finger or a key on the form: it is still the page on the screen, a "Discard" led nowhere. Never by what a script
        // changes: the next page may be coming in, and in the apps its Back would be held
        ['pointerdown', 'keydown'].forEach((name) => listen(this.element, name, () => { this.discarded = false; }, true));
        ['input', 'change'].forEach((name) => listen(this.element, name, () => this.holdNativeBack()));
        // People and photos come and go by buttons
        listen(this.element, 'click', () => setTimeout(() => this.holdNativeBack()));
        listen(this.element, 'result-photos:changed', () => this.holdNativeBack(), true);

        listen(document, 'turbo:submit-start', (event) => this.sent(event));
        listen(document, 'turbo:submit-end', (event) => this.answered(event));
        listen(this.element, 'submit', (event) => this.sentWithoutTurbo(event));

        listen(document, 'turbo:before-visit', (event) => this.askBeforeVisit(event));
        listen(document, 'click', (event) => this.askBeforePlainLink(event));
        // Before the window's own script hears it (dynamic_modal_controller.js)
        listen(document, 'hide.bs.modal', (event) => this.askBeforeClosing(event), true);
        listen(window, 'beforeunload', (event) => {
            if (this.isUnsaved()) {
                event.preventDefault();
                event.returnValue = '';
            }
        });
        // In the apps Back belongs to the shell
        this.stopAskingBack = window.isNativeApp ? null : askBeforeBack((event) => this.askBeforeBack(event));
        this.holdNativeBack();
    }

    disconnect() {
        this.listeners.abort();
        this.stopAskingBack?.();
        const question = this.asking;
        this.asking = null;

        if (question?.isConnected) {
            Modal.getInstance(question)?.hide();
        } else if (question) {
            disposeBootstrapInstance(Modal.getInstance(question));
        }
    }

    isUnsaved() {
        return !this.sending && !this.discarded && this.element.isConnected && !isPageAsBefore()
            && (this.refusedValue || (this.before !== null && this.before !== valuesOf(this.element)));
    }

    // The apps hold their own Back only while this says so (native_leave_guard_controller.js), on a page of its own
    holdNativeBack() {
        this.element.setAttribute('data-native-leave-guard-held-value', String(this.isUnsaved()));
    }

    sent({ target }) {
        if (target.getAttribute('method')?.toLowerCase() === 'post') {
            this.sending = true;
            this.holdNativeBack();
        }
    }

    // Saved: nothing to ask any more. Another form (Delete) was only in the way, unless it leads to another page
    answered({ target, detail }) {
        this.sending = detail?.success === true && (this.element.contains(target) || detail.fetchResponse?.redirected === true);
        this.holdNativeBack();
    }

    sentWithoutTurbo(event) {
        if (!event.defaultPrevented && event.target.closest('[data-turbo]')?.dataset.turbo === 'false') {
            this.sending = true;
        }
    }

    askBeforeVisit(event) {
        const to = event.detail.url;

        if (event.defaultPrevented || !this.isUnsaved() || isPlaceOnThisPage(to)) {
            return;
        }

        event.preventDefault();
        this.ask(() => onceGone(this.asking, () => window.Turbo.visit(to)));
    }

    // A link Turbo leaves alone: only the browser's own box would ask
    askBeforePlainLink(event) {
        const link = event.target.closest?.('a[href]');

        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
            || link.closest('[data-turbo]')?.dataset.turbo !== 'false' || !['', '_self'].includes(link.target) || link.hasAttribute('download')
            || link.origin !== window.location.origin || isPlaceOnThisPage(link.href) || !this.isUnsaved()) {
            return;
        }

        event.preventDefault();
        // The apps open it as a visit anyway; one of Turbo's waits until their Back is free (native_way_out.js)
        this.ask(() => (window.isNativeApp ? onceGone(this.asking, () => window.Turbo.visit(link.href)) : window.location.assign(link.href)));
    }

    // Its ×, Cancel, Escape, a tap beside it, Back in the apps
    askBeforeClosing(event) {
        const shared = event.target;

        if (event.defaultPrevented || !shared.contains(this.element) || !this.isUnsaved()) {
            return;
        }

        event.preventDefault();
        this.ask(() => Modal.getInstance(shared)?.hide());
    }

    // The address has changed already: it comes back first, Turbo never hears of it
    askBeforeBack(event) {
        if (this.steppingBackIn) {
            this.steppingBackIn = false;
            event.stopImmediatePropagation();

            return;
        }

        const here = window.Turbo?.session?.history?.currentIndex;
        const there = event.state?.turbo?.restorationIndex;

        // The same one: an entry of an open window
        if (!Number.isInteger(here) || !Number.isInteger(there) || here === there || !this.isUnsaved()) {
            return;
        }

        event.stopImmediatePropagation();
        this.steppingBackIn = true;
        window.history.go(here - there);
        this.ask(() => window.history.go(there - here));
    }

    // The shell waits for the answer and goes back itself
    askBeforeNativeBack({ detail }) {
        this.ask(() => detail.leave());
    }

    ask(leave) {
        this.leave = leave;

        // Escape is heard twice in a window
        if (this.asking) {
            return;
        }

        const question = this.questionTarget.content.firstElementChild.cloneNode(true);
        const opener = document.activeElement;
        this.asking = question;

        question.querySelector('[data-leave-question-keep]').addEventListener('click', () => Modal.getInstance(question)?.hide());
        question.querySelector('[data-leave-question-discard]').addEventListener('click', () => this.discard());
        question.addEventListener('hidden.bs.modal', () => {
            disposeBootstrapInstance(Modal.getInstance(question));
            question.remove();

            if (this.asking === question) {
                this.asking = null;
                this.leave = null;
                opener?.isConnected && opener !== document.body && giveFocus(opener);
            }
        });

        // Inside the form's window, which it dims (_question.scss); the last one in the page is the first that Back closes
        (this.element.closest('.modal') ?? document.body).append(question);
        ignoreSecondClick();
        Modal.getOrCreateInstance(question).show();
    }

    discard() {
        const { leave } = this;
        this.leave = null;
        this.discarded = true;
        this.holdNativeBack();
        Modal.getInstance(this.asking)?.hide();
        leave?.();
    }
}

function isPlaceOnThisPage(address) {
    const to = new URL(address, window.location.href);

    return to.hash !== '' && to.pathname === window.location.pathname && to.search === window.location.search;
}
