import { Controller } from '@hotwired/stimulus';
import { markTapped } from '../tapped.js';

/**
 * One question before something goes (templates/organizer/_confirm_dialog.html.twig, once per page). A form or the
 * submit button pressed carries `data-mng-confirm` (the question), `-text` (what goes and what stays), `-yes` (the
 * button) and `data-mng-confirm-danger`; the submit waits for the answer. `-when` (a selector the form or button has to match
 * at that moment) asks only for a choice that takes something away. Without JavaScript it submits at once - what must never go
 * at one press is a <details> with its form in it, whose <summary> carries the same attributes and the action
 * `click->organizer-confirm#instead`: the question instead of the opened form. Its button may send a form elsewhere (`form="…"`).
 */
export default class extends Controller {
    static targets = ['dialog', 'title', 'text', 'yes'];

    connect() {
        this.onSubmit = event => this.ask(event);
        this.element.addEventListener('submit', this.onSubmit, true);
    }

    disconnect() {
        this.element.removeEventListener('submit', this.onSubmit, true);
        this.dialogTarget.close();
    }

    ask(event) {
        const submitter = event.submitter;
        const source = [submitter, event.target].find(element => element?.dataset.mngConfirm);

        if (!source || (source.dataset.mngConfirmWhen && !source.matches(source.dataset.mngConfirmWhen)) || typeof this.dialogTarget.showModal !== 'function') {
            return;
        }

        if (this.answered === source) {
            this.answered = null;

            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        this.open(source, event.target, submitter);
    }

    instead(event) {
        const submitter = event.currentTarget.parentElement.querySelector('[type="submit"]');

        event.preventDefault();
        this.open(event.currentTarget, submitter.form, submitter);
    }

    open(source, form, submitter) {
        this.form = form;
        this.submitter = submitter;
        this.source = source;
        this.titleTarget.textContent = source.dataset.mngConfirm;
        this.textTarget.textContent = source.dataset.mngConfirmText ?? '';
        this.yesTarget.textContent = source.dataset.mngConfirmYes ?? submitter?.textContent.trim() ?? '';
        this.yesTarget.classList.toggle('btn-delete', 'mngConfirmDanger' in source.dataset);
        this.yesTarget.classList.toggle('btn-primary', !('mngConfirmDanger' in source.dataset));
        markTapped(this.dialogTarget);
        this.dialogTarget.showModal();
    }

    yes() {
        this.dialogTarget.close();
        this.answered = this.source;
        this.form.requestSubmit(this.submitter);
        // Stopped on the way (a field the browser refuses): the next press asks again
        this.answered = null;
    }

    no() {
        this.dialogTarget.close();
    }

    // Asked from a ⋯ menu that has closed meanwhile: the keyboard goes back to the menu's button (Escape too)
    closed() {
        if (this.source?.checkVisibility?.() === false) {
            (this.source.closest('.mng-menu') ?? this.source.closest('details'))?.querySelector('summary')?.focus({ preventScroll: true });
        }
    }

    // A tap beside the dialog
    backdrop(event) {
        if (event.target === this.dialogTarget) {
            this.no();
        }
    }
}
