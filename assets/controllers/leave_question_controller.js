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

// Every guard of the page: one with several forms leaves with one question
const guards = new Set();

/**
 * "Leave without saving?" for a form over something already saved, on its page or in the shared window
 * (templates/_leave_question.html.twig, docs/design-system/windows.md "Leaving with something not saved"). Edit profile asks
 * the same by its own script (profile_form_controller.js).
 *
 * - Changed = the form would send something else than when it was first touched; what the date picker and the lists fill in
 *   before that is no change. A form that came back refused holds what was typed, so it always counts.
 * - Asked at: a link (also one that only puts something else into the frame the form stands in), the browser's Back, the form's window closing in any way, the apps' own Back. A reload and the closing
 *   of the tab: the browser's own box.
 * - Not asked while a form of the page is on its way (this one, or Delete, which has a question of its own).
 * - A guard round more than its form says which one it is for (`form`, its id): the others in it save at once (the photos of
 *   "Your copy"). What is typed in one of those and not saved counts by `data-leave-question-saved`, the words as they are saved.
 * - A page whose parts have a Save each marks these forms `data-saves-part`: the Save of another part loads the page anew, so
 *   it asks first, in words of its own (the target `partQuestion`).
 * - "Keep editing", Back or a tap beside it: everything stays. "Discard" does what the tap would have done.
 */
export default class extends Controller {
    static targets = ['question', 'partQuestion'];
    static values = { refused: Boolean, form: String };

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

        TOUCHES.forEach((name) => listen(this.element, name, () => { this.before ??= this.values(); }, true));
        // A finger or a key on the form: it is still the page on the screen, a "Discard" led nowhere. Never by what a script
        // changes: the next page may be coming in, and in the apps its Back would be held
        ['pointerdown', 'keydown'].forEach((name) => listen(this.element, name, () => { this.discarded = false; }, true));
        ['input', 'change'].forEach((name) => listen(this.element, name, () => this.holdNativeBack()));
        // People and photos come and go by buttons
        listen(this.element, 'click', () => setTimeout(() => this.holdNativeBack()));
        listen(this.element, 'result-photos:changed', () => this.holdNativeBack(), true);

        guards.add(this);
        // Before Turbo and everybody else who sends
        listen(document, 'submit', (event) => this.askBeforeOtherPart(event), true);
        listen(document, 'turbo:submit-start', (event) => this.sent(event));
        listen(document, 'turbo:submit-end', (event) => this.answered(event));
        listen(this.element, 'submit', (event) => this.sentWithoutTurbo(event));

        listen(document, 'turbo:before-visit', (event) => this.askBeforeVisit(event));
        listen(document, 'click', (event) => this.askBeforePlainLink(event));
        listen(document, 'click', (event) => this.askBeforeFrameLink(event));
        // Before the window's own script hears it (dynamic_modal_controller.js)
        listen(document, 'hide.bs.modal', (event) => this.askBeforeClosing(event), true);
        // The same for a window that is a <dialog>: its × and the apps' Back say `msp:close-dialog`. Escape is taken before
        // the browser hears it: it closes at the second one in a row, whatever `cancel` says
        listen(window, 'keydown', (event) => this.askAtEscape(event), true);
        ['cancel', 'msp:close-dialog'].forEach((name) => listen(document, name, (event) => this.askBeforeClosingDialog(event), true));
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
        guards.delete(this);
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
            && (this.refusedValue || (this.before !== null && this.before !== this.values()) || this.hasWordsNotSaved());
    }

    // With the fields that stand elsewhere and belong to the form by their `form` attribute
    values() {
        const form = this.formValue === '' ? null : document.getElementById(this.formValue);

        return form ? valuesOf(form, form.elements) : valuesOf(this.element);
    }

    hasWordsNotSaved() {
        return [...this.element.querySelectorAll('[data-leave-question-saved]')].some((field) => field.value !== field.dataset.leaveQuestionSaved);
    }

    isIts(form) {
        return this.formValue === '' ? this.element.contains(form) : form.id === this.formValue;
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
        this.sending = detail?.success === true && (this.isIts(target) || detail.fetchResponse?.redirected === true);
        this.holdNativeBack();
    }

    sentWithoutTurbo(event) {
        if (!event.defaultPrevented && event.target.closest('[data-turbo]')?.dataset.turbo === 'false') {
            this.sending = true;
        }
    }

    askBeforeOtherPart(event) {
        const { target: form, submitter } = event;

        if (event.defaultPrevented || !form.hasAttribute('data-saves-part') || this.element.contains(form) || !this.hasPartQuestionTarget || !this.isUnsaved()) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        this.ask(() => onceGone(this.asking, () => form.requestSubmit(submitter)), { words: this.partQuestionTarget, leavesPage: false });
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

    // "Cancel" that brings the result back into the window, or the comment into its place: no visit, so Turbo asks nobody
    askBeforeFrameLink(event) {
        const link = event.target.closest?.('a[href]');

        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
            || link.closest('[data-turbo]')?.dataset.turbo === 'false' || link.target || link.hasAttribute('download')
            || !frameOf(link)?.contains(this.element) || !this.isUnsaved()) {
            return;
        }

        event.preventDefault();
        this.ask(() => onceGone(this.asking, () => link.click()), { leavesPage: false });
    }

    // Its ×, Cancel, Escape, a tap beside it, Back in the apps
    askBeforeClosing(event) {
        const shared = event.target;

        if (event.defaultPrevented || !shared.contains(this.element) || !this.isUnsaved()) {
            return;
        }

        event.preventDefault();
        this.ask(() => Modal.getInstance(shared)?.hide(), { leavesPage: false });
    }

    askBeforeClosingDialog(event) {
        const dialog = event.target;

        // A list of files that was closed says `cancel` too
        if (dialog.tagName !== 'DIALOG' || event.defaultPrevented || !dialog.contains(this.element) || !this.isUnsaved()) {
            return;
        }

        event.preventDefault();
        this.askToClose(dialog);
    }

    askAtEscape(event) {
        const dialog = this.element.closest('dialog[open]');

        if (event.key !== 'Escape' || event.defaultPrevented || dialog === null || !this.isUnsaved()) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        this.askToClose(dialog);
    }

    // With the question open they close that
    askToClose(dialog) {
        if (this.asking) {
            Modal.getInstance(this.asking)?.hide();

            return;
        }

        this.ask(() => dialog.close(), { leavesPage: false });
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

    ask(leave, { words = this.questionTarget, leavesPage = true } = {}) {
        this.leave = leave;
        this.leavesPage = leavesPage;

        // Escape is heard twice in a window
        if (this.asking) {
            return;
        }

        const question = words.content.firstElementChild.cloneNode(true);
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
        (this.leavesPage ? [...guards] : [this]).forEach((guard) => guard.letGo());
        Modal.getInstance(this.asking)?.hide();
        leave?.();
    }

    letGo() {
        this.discarded = true;
        this.holdNativeBack();
    }
}

// The frame a link fills, null for one that leads to another page
function frameOf(link) {
    const around = link.closest('turbo-frame');
    const name = link.dataset.turboFrame ?? around?.getAttribute('target') ?? '_self';

    return name === '_self' ? around : document.getElementById(name);
}

function isPlaceOnThisPage(address) {
    const to = new URL(address, window.location.href);

    return to.hash !== '' && to.pathname === window.location.pathname && to.search === window.location.search;
}
