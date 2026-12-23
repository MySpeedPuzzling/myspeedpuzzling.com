import { Controller } from '@hotwired/stimulus';
import { haptic } from '../haptics.js';

const TIME_FORM_OR_MODAL = '#modal-frame, form[data-controller~="first-try-check"]';

/* stimulusFetch: 'lazy' */
/**
 * Small native-feel helpers of the apps (docs/features/mobile-apps/polish.md "Night 2026-12-04"), rendered at the end
 * of base.html.twig for app user agents only - never on the web, never on a page with the add-result form
 * (NativePathConfiguration::TIME_FORM_ROUTES). The time form also opens as a modal (edit-time_modal.html.twig in
 * `#modal-frame`) over pages that have this controller: every handler ignores events from inside `#modal-frame` and from
 * the time form itself (`form[data-controller~="first-try-check"]`, _solving_time_form.html.twig) - its typing and its
 * submit path stay exactly as they are. Every listener is passive and wrapped: nothing here may block a tap, a submit
 * or a page.
 *
 * - Pull-to-refresh: once a form on the page is touched, `<body data-native-prevent-pull-to-refresh>` - Hotwire
 *   Android skips its pull for touches inside that attribute (Hotwire iOS 1.3.1 does not read it; there the path
 *   configuration's list is the lever). Turbo swaps the body on the next visit, so the next page starts clean.
 * - Haptics (shells advertising `haptic`, value `haptics`): selection when a switch flips, an error tap when a form comes
 *   back 422, success when a chat message is sent, and `data-native-haptic="success|light|selection|warning"` on a tapped
 *   link or button (favourite, wish list) or on a form (after its successful submit).
 */
export default class extends Controller {
    static values = { haptics: Boolean };

    connect() {
        this._onInput = (event) => this._safely(event, () => this._markDirty(event.target));
        this._onChange = (event) => this._safely(event, () => {
            this._markDirty(event.target);
            this._switchFlipped(event.target);
        });
        this._onClick = (event) => this._safely(event, () => this._tapped(event.target));
        this._onSubmitEnd = (event) => this._safely(event, () => this._submitted(event));

        document.addEventListener('input', this._onInput, { capture: true, passive: true });
        document.addEventListener('change', this._onChange, { capture: true, passive: true });

        if (this.hapticsValue) {
            document.addEventListener('click', this._onClick, { capture: true, passive: true });
            document.addEventListener('turbo:submit-end', this._onSubmitEnd, { passive: true });
        }
    }

    disconnect() {
        document.removeEventListener('input', this._onInput, { capture: true });
        document.removeEventListener('change', this._onChange, { capture: true });
        document.removeEventListener('click', this._onClick, { capture: true });
        document.removeEventListener('turbo:submit-end', this._onSubmitEnd);
    }

    // Never anything for a modal over the page (it may be the edit-time form) or for the add / edit-time form itself
    _safely(event, callback) {
        try {
            const target = event.target;

            if (!(target instanceof Element) || target.closest(TIME_FORM_OR_MODAL) !== null) {
                return;
            }

            callback();
        } catch {
            // Fail open: a missing haptic or attribute is never worth an error on the page
        }
    }

    // What the player typed, picked or ticked: a POST form, or a text field outside any form (live components).
    // Search and filter fields (GET forms) lose nothing on a refresh.
    _markDirty(target) {
        if (!(target instanceof Element) || document.body.hasAttribute('data-native-prevent-pull-to-refresh')) {
            return;
        }

        const form = target.closest('form');
        const typed = target.matches('textarea, [contenteditable], input:not([type]), input[type="text"], input[type="email"], input[type="number"], input[type="url"], input[type="tel"], input[type="password"]');

        if ((form !== null && form.method === 'post') || (form === null && typed)) {
            document.body.setAttribute('data-native-prevent-pull-to-refresh', '');
        }
    }

    _switchFlipped(target) {
        if (this.hapticsValue && target instanceof Element && target.matches('.form-switch .form-check-input, .field-choice--switch .form-check-input, .btn-check')) {
            haptic('selection');
        }
    }

    _tapped(target) {
        const element = target instanceof Element ? target.closest('a[data-native-haptic], button[data-native-haptic]') : null;

        if (element !== null) {
            haptic(element.dataset.nativeHaptic || 'light');
        }
    }

    _submitted(event) {
        const form = event.target;
        const detail = event.detail ?? {};

        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        if (detail.success === false && detail.fetchResponse?.statusCode === 422) {
            haptic('error');

            return;
        }

        if (detail.success !== true) {
            return;
        }

        if (form.dataset.nativeHaptic) {
            haptic(form.dataset.nativeHaptic);
        } else if (form.querySelector('.conversation-input') !== null) {
            // The chat composer (messaging/conversation_detail.html.twig): a sent message
            haptic('success');
        }
    }
}
