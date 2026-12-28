import { Controller } from '@hotwired/stimulus';

/**
 * The comment thread of a result (docs/features/home-feed/phase-4-comments.md "The thread on the result detail"): the
 * composer grows to 5 lines, counts from 900 characters, Ctrl/Cmd+Enter posts (Enter is a new line), one request at a
 * time; Reply sets the "Replying to …" chip and focuses the field in the same tap (so the keyboard comes up); an arrival
 * with ?focus=comments / ?comment=<id> scrolls to the thread / the comment and tints it 1.5 s (none under reduced
 * motion). Posting is a plain Turbo form submit - the stream answer re-renders the whole thread.
 *
 * The seen beacon ("Unread mark"): while the server says the thread holds comments new to the viewer (`seenUrl` set),
 * the thread is watched; once it has been in view for a second it POSTs once, and on the 204 every "N new" of this
 * result on the page goes (`.rc-entry-unread-<time>` - the feed card under the site modal too) and the entries' names
 * lose their unread part. A thread rendered without new comments (a stream answer after writing) clears them as well.
 */
const COUNTER_FROM = 900;
const MAX_LINES = 5;
const SEEN_AFTER_MS = 1000;

export function clearUnread(timeId, root = document) {
    if (!timeId) {
        return;
    }

    root.querySelectorAll(`.rc-entry-unread-${CSS.escape(timeId)}`).forEach((slot) => {
        slot.textContent = '';
        const entry = slot.closest('[data-rc-label]');

        if (entry !== null) {
            entry.setAttribute('aria-label', entry.dataset.rcLabel);
            entry.setAttribute('title', entry.dataset.rcLabel);
        }
    });
}

export default class extends Controller {
    static targets = ['form', 'field', 'submit', 'counter', 'parent', 'replying', 'replyingName'];

    static values = {
        focus: String,
        time: String,
        seenUrl: String,
        token: String,
    };

    initialize() {
        // A tap on Post keeps the field focused (the spec: focus stays in the composer after posting). Without it the
        // tap moved the focus off the field, and on a phone the keyboard closed under the posted comment (device walk
        // 2026-12-12); the stream's morph keeps the same field, emptied. The click still posts. The iOS app too since
        // 2026-12-19: its keyboard controller brings the pushed-down composer back above the accessory bar
        // (keyboard.md "After Post")
        this.keepFieldFocus = (event) => {
            if (this.hasFieldTarget && document.activeElement === this.fieldTarget) {
                event.preventDefault();
            }
        };
    }

    submitTargetConnected(button) {
        button.addEventListener('mousedown', this.keepFieldFocus);
    }

    submitTargetDisconnected(button) {
        button.removeEventListener('mousedown', this.keepFieldFocus);
    }

    disconnect() {
        this.stopWatching();
    }

    seenUrlValueChanged(url) {
        this.stopWatching();

        if (url === '') {
            // Nothing new to the viewer in this thread: whatever the page still says is stale
            clearUnread(this.timeValue);

            return;
        }

        if (typeof IntersectionObserver === 'undefined') {
            return;
        }

        // Threshold 0: a tall thread never reaches a high ratio on a phone
        this.observer = new IntersectionObserver((entries) => {
            const visible = entries.some((entry) => entry.isIntersecting);

            if (visible && this.seenTimer === undefined) {
                this.seenTimer = window.setTimeout(() => this.sendSeen(), SEEN_AFTER_MS);
            } else if (!visible && this.seenTimer !== undefined) {
                window.clearTimeout(this.seenTimer);
                this.seenTimer = undefined;
            }
        });
        this.observer.observe(this.element);
    }

    stopWatching() {
        this.observer?.disconnect();
        this.observer = undefined;

        if (this.seenTimer !== undefined) {
            window.clearTimeout(this.seenTimer);
            this.seenTimer = undefined;
        }
    }

    async sendSeen() {
        const url = this.seenUrlValue;
        const timeId = this.timeValue;
        this.stopWatching();

        if (url === '') {
            return;
        }

        if (document.visibilityState === 'hidden') {
            // A tab in the background has not read anything: watch again once it is back
            document.addEventListener('visibilitychange', () => {
                if (this.element.isConnected) {
                    this.seenUrlValueChanged(this.seenUrlValue);
                }
            }, { once: true });

            return;
        }

        const data = new FormData();
        data.append('_token', this.tokenValue);

        try {
            const response = await fetch(url, { method: 'POST', body: data, credentials: 'same-origin' });

            if (response.ok) {
                clearUnread(timeId);

                // Once: a copy of this page kept for Back (the apps) must never send it again - also when the modal
                // closed while the answer was on its way (the attribute is written on the element either way)
                if (this.timeValue === timeId) {
                    this.seenUrlValue = '';
                }
            }
        } catch {
            // Stays unread - the next visit tries again
        }
    }

    connect() {
        // Connected again (a morph, a restored page): watch again if the change callback did not
        if (this.seenUrlValue !== '' && this.observer === undefined) {
            this.seenUrlValueChanged(this.seenUrlValue);
        }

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

        if (focus === 'comments') {
            this.readyToWrite();
        } else {
            target.classList.add('is-focused');
            setTimeout(() => target.classList.remove('is-focused'), 1600);
        }
    }

    // Arrived by a comment bubble: with a mouse the cursor is in the field already. Never on touch - the keyboard would
    // cover the thread before it was read. The view stays where the thread put it
    readyToWrite() {
        if (!this.hasFieldTarget || !window.matchMedia?.('(hover: hover) and (pointer: fine)').matches) {
            return;
        }

        const field = this.fieldTarget;
        const focus = () => field.isConnected && field.focus({ preventScroll: true });
        focus();
        // Bootstrap takes the focus to the modal itself once it has faded in
        field.closest('.modal')?.addEventListener('shown.bs.modal', focus, { once: true });
    }

    input() {
        this.grow();
        this.update();
    }

    // Words kept from before (kept_words_controller.js), with the comment they answer
    wordsBack() {
        this.input();
        this.restoreReplying();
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
        this.fieldTarget.dispatchEvent(new CustomEvent('kept-words:changed'));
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
        this.fieldTarget.dispatchEvent(new CustomEvent('kept-words:changed'));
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

        // Posted with the field still focused (keepFieldFocus): the new comment lands above the composer and pushes it
        // down - keep it in view once the stream is in (a page whose viewport shrinks with the keyboard - Android; the
        // iOS app's keyboard controller looks after it there, native_keyboard_fields_controller.js)
        // Never in the iOS app: there the layout viewport runs on under the keyboard, so `nearest` scrolled the composer
        // down under the accessory bar, against the keyboard controller (device re-walk 2026-12-12)
        const iosKeeps = document.querySelector('[data-native-keyboard-fields-keep-value="true"]') !== null;
        if (!iosKeeps && event.detail && event.detail.success && this.hasFieldTarget && this.hasFormTarget && document.activeElement === this.fieldTarget) {
            [50, 300].forEach((delay) => setTimeout(() => {
                if (this.formTarget.isConnected && document.activeElement === this.fieldTarget) {
                    this.formTarget.scrollIntoView({ block: 'nearest', behavior: 'instant' });
                }
            }, delay));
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
