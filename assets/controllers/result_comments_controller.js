import { Controller } from '@hotwired/stimulus';

/**
 * The comment thread of a result (docs/features/home-feed/phase-4-comments.md "The thread on the result detail"): the
 * composer grows to 5 lines, counts from 900 characters, Ctrl/Cmd+Enter posts (Enter is a new line), one request at a
 * time; Reply sets the "Replying to …" chip and focuses the field in the same tap (so the keyboard comes up); an arrival
 * with ?focus=comments / ?comment=<id> scrolls to the thread / the comment and tints it 1.5 s (none under reduced
 * motion). Posting is a plain Turbo form submit - the stream answer re-renders the whole thread.
 */
const COUNTER_FROM = 900;
const MAX_LINES = 5;

export default class extends Controller {
    static targets = ['form', 'field', 'submit', 'counter', 'parent', 'replying', 'replyingName'];

    static values = {
        focus: String,
        time: String,
    };

    connect() {
        if (this.hasFieldTarget) {
            this.grow();
            this.update();
            this.restoreReplying();
        }

        if (this.focusValue !== '') {
            const focus = this.focusValue;
            // Once: a morph of the thread after posting must never scroll again
            this.focusValue = '';
            requestAnimationFrame(() => this.scrollToFocus(focus));
        }
    }

    scrollToFocus(focus) {
        const target = focus === 'comments' ? this.element : this.element.querySelector(`#comment-${CSS.escape(focus)}`);

        if (target === null) {
            return;
        }

        target.scrollIntoView({ block: focus === 'comments' ? 'start' : 'center', behavior: 'auto' });

        if (focus !== 'comments') {
            target.classList.add('is-focused');
            setTimeout(() => target.classList.remove('is-focused'), 1600);
        }
    }

    input() {
        this.grow();
        this.update();
    }

    // The in-place edit form's field: grows like the composer's
    growEdit(event) {
        this.grow(event.currentTarget);
    }

    // A refused reply comes back with its parent kept: the chip names the comment's author again (from its Reply button)
    restoreReplying() {
        if (!this.hasParentTarget || this.parentTarget.value === '' || !this.hasReplyingNameTarget || this.replyingNameTarget.textContent.trim() !== '') {
            return;
        }

        const button = this.element.querySelector(`.rc-reply[data-parent="${CSS.escape(this.parentTarget.value)}"]`);

        if (button === null) {
            // The comment is gone: a plain comment instead of a reply to nothing
            this.parentTarget.value = '';
            this.replyingTarget.classList.add('d-none');

            return;
        }

        const template = this.replyingNameTarget.dataset.template || '__NAME__';
        this.replyingNameTarget.textContent = template.replace('__NAME__', button.dataset.name || '');
        this.replyingTarget.classList.remove('d-none');
    }

    keydown(event) {
        if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
            event.preventDefault();

            if (this.hasSubmitTarget && this.submitTarget.disabled === false) {
                this.formTarget.requestSubmit();
            }
        }
    }

    reply(event) {
        const button = event.currentTarget;

        if (!this.hasFieldTarget) {
            return;
        }

        this.parentTarget.value = button.dataset.parent || '';
        const template = this.replyingNameTarget.dataset.template || '__NAME__';
        this.replyingNameTarget.textContent = template.replace('__NAME__', button.dataset.name || '');
        this.replyingTarget.classList.remove('d-none');
        // Inside the same tap: WKWebView raises the keyboard only during a user gesture
        this.fieldTarget.focus({ preventScroll: false });
    }

    cancelReply() {
        if (!this.hasParentTarget) {
            return;
        }

        this.parentTarget.value = '';
        this.replyingTarget.classList.add('d-none');
        this.replyingNameTarget.textContent = '';
        this.fieldTarget.focus();
    }

    submitStart() {
        if (this.hasSubmitTarget) {
            this.submitTarget.disabled = true;
        }
    }

    submitEnd(event) {
        // A failed request keeps the text; a stream answer replaces the composer anyway
        if (this.hasSubmitTarget && event.detail && event.detail.success === false) {
            this.update();
        }
    }

    grow(field = this.fieldTarget) {
        const style = getComputedStyle(field);
        const lineHeight = parseFloat(style.lineHeight) || 20;
        const extra = parseFloat(style.paddingTop) + parseFloat(style.paddingBottom) + parseFloat(style.borderTopWidth) + parseFloat(style.borderBottomWidth);
        field.style.height = 'auto';
        field.style.height = `${Math.min(field.scrollHeight + parseFloat(style.borderTopWidth) + parseFloat(style.borderBottomWidth), lineHeight * MAX_LINES + extra)}px`;
    }

    update() {
        const length = this.fieldTarget.value.trim().length;

        if (this.hasSubmitTarget) {
            this.submitTarget.disabled = length === 0;
        }

        if (this.hasCounterTarget) {
            const max = parseInt(this.fieldTarget.getAttribute('maxlength') || '1000', 10);
            this.counterTarget.textContent = this.fieldTarget.value.length >= COUNTER_FROM ? `${this.fieldTarget.value.length} / ${max}` : '';
        }
    }
}
