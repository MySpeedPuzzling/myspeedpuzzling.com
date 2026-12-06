import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */

// The polite live region leaderboard_window_controller.js announces revealed rows in - one per page
const LIVE_REGION_ID = 'leaderboard-window-live';

/**
 * A full Times board (templates/components/LadderTable.html.twig): "Show more" and the gap row bring only their new rows
 * (LadderRowsController, Turbo Stream).
 *  - One reveal at a time: while an answer is on its way the board's other reveal buttons are disabled and any further
 *    submit of them is stopped, so a slower answer can never ask again for rows another one already brought.
 *  - Focus: the tapped button takes it when the tap starts (iOS gives a tapped button no focus). Turbo puts focus
 *    back on whatever had it before a stream render when that has an id - a row revealed by the tap before would win
 *    over the first new row the answer focuses (_window_announcer.html.twig); a button has no id.
 *  - Nothing to reveal (204 - the board changed since the page loaded) or no answer: focus goes back to the tapped button
 *    (Turbo disables it while the request runs, which drops the focus) and, for the 204, the live region says so.
 *  - A board that changed since the page loaded can send a row that is already on screen (somebody new above shifted
 *    the positions by one) - its copy is dropped before the rows go in, so no row shows twice and no id is doubled.
 */
export default class extends Controller {
    static values = {
        nothingMore: String,
    };

    connect() {
        this.board = this.element.closest('[data-live-name-value="LadderTable"]') ?? this.element.parentElement;
        this.inFlight = false;
        this.onSubmit = (event) => this.oneAtATime(event);
        this.onSubmitEnd = (event) => this.finished(event);
        this.onBeforeStreamRender = (event) => this.dropRowsOnScreen(event);
        // Capture: before Turbo's own submit listener, which leaves a prevented submit alone
        this.board?.addEventListener('submit', this.onSubmit, true);
        document.addEventListener('turbo:submit-end', this.onSubmitEnd);
        document.addEventListener('turbo:before-stream-render', this.onBeforeStreamRender);
    }

    disconnect() {
        this.board?.removeEventListener('submit', this.onSubmit, true);
        document.removeEventListener('turbo:submit-end', this.onSubmitEnd);
        document.removeEventListener('turbo:before-stream-render', this.onBeforeStreamRender);
    }

    isRevealForm(form) {
        return form instanceof HTMLFormElement && form.hasAttribute('data-turbo-stream') && this.board?.contains(form);
    }

    revealButtons() {
        return [...(this.board?.querySelectorAll('form[data-turbo-stream] button') ?? [])];
    }

    // On the submit itself, before Turbo sees it: a second tap in the same moment (before the request even starts) is
    // stopped too
    oneAtATime(event) {
        const form = event.target;

        if (!this.isRevealForm(form)) {
            return;
        }

        if (this.inFlight) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }

        this.inFlight = true;
        const tapped = event.submitter ?? form.querySelector('button');
        this.tapped = tapped;

        tapped?.focus({ preventScroll: true });

        this.revealButtons().forEach((button) => {
            if (button === tapped) {
                // Kept focusable (a disabled button loses focus): looks and announces disabled, a second submit is stopped above
                button.setAttribute('aria-disabled', 'true');
                button.classList.add('disabled');
            } else {
                button.disabled = true;
            }
        });
    }

    finished(event) {
        const form = event.target;

        if (!this.isRevealForm(form)) {
            return;
        }

        this.inFlight = false;

        // The answer replaced the buttons it changed; whatever is still on screen works again
        this.revealButtons().forEach((button) => {
            button.disabled = false;
            button.removeAttribute('aria-disabled');
            button.classList.remove('disabled');
        });

        // Nothing came (204), or no answer: Turbo disabled the tapped button meanwhile, which took the focus - give it back
        // to the button while it is still there (an answer with rows focuses the first new row itself)
        const nothingCame = event.detail?.fetchResponse?.statusCode === 204 || event.detail?.success === false;

        if (nothingCame && this.tapped?.isConnected) {
            this.tapped.focus({ preventScroll: true });
        }

        this.tapped = null;

        if (event.detail?.fetchResponse?.statusCode === 204) {
            this.announce(this.nothingMoreValue);
        }
    }

    announce(text) {
        if (!text) {
            return;
        }

        let region = document.getElementById(LIVE_REGION_ID);

        if (!region) {
            region = document.createElement('div');
            region.id = LIVE_REGION_ID;
            region.className = 'visually-hidden';
            region.setAttribute('role', 'status');
            region.setAttribute('aria-live', 'polite');
            document.body.appendChild(region);
        }

        region.textContent = '';
        setTimeout(() => {
            region.textContent = text;
        }, 100);
    }

    dropRowsOnScreen(event) {
        const stream = event.target;
        const action = stream.getAttribute('action');

        if (!['before', 'after', 'append'].includes(action)) {
            return;
        }

        const target = document.getElementById(stream.getAttribute('target') || '');

        if (!target || !this.element.contains(target)) {
            return;
        }

        const template = stream.querySelector('template');

        if (!template) {
            return;
        }

        template.content.querySelectorAll('tr[id]').forEach((row) => {
            if (document.getElementById(row.id)) {
                row.remove();
            }
        });
    }
}
