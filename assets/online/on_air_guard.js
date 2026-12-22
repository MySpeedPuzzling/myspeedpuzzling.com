import { askBeforeBack } from '../back_question.js';

/**
 * A host on air never drops off by a click (docs/features/online-competitions/venue-parts.md §3 "As built: the host
 * stays on air"). While `isOnAir()` - the stage's camera or microphone published, the control room's call open - every
 * way off the page asks first, with the page's own question (`ask()` → Promise<boolean>, true = leave):
 *
 * - a link (a Turbo visit, `turbo:before-visit`) - a jump within the page (`#…`) is no visit;
 * - a form that would replace the page (`submit`, outside a frame) - Turbo sends its own after every other listener;
 * - Back and Forward on the web (`popstate`, back_question.js - Turbo would load the other page in full: app.js);
 * - in the apps a link with `target="_blank"` to our own site (the shells open it in the same web view, no
 *   `turbo:before-visit` ever comes) and the apps' own Back (bridge `leave-guard`, `nativeGuard`: held while on air);
 * - closing the tab, a reload, an address typed: the browser's own question (`beforeunload` - never a side effect in it,
 *   the shells ask it for their Me tab, native_unsaved_work.js).
 *
 * "Leave" calls `onLeave()` (the host asked to go: off air at once, nothing remembered) and then goes where the click
 * was going. On the web, while on air, the links in `newTabLinks` open in a new tab instead (`target="_blank"` while on
 * air only, given back after): the page's own tools never take the host off air. In the apps a new tab is a new screen
 * in the same web view, so there they keep the question.
 *
 * A Leave that does not take the page away (a form sent offline - `turbo:submit-end` with an error -, a visit Turbo
 * cancelled: still here LEAVE_WAIT_MS later) leaves the page where it was: the guard holds again and `onStay()` tells
 * the page. Rejoin / "Go back on air" call `rearm()`.
 *
 * No fetch; two timers (the Leave's wait, the Back's return), their lengths injectable: `win` comes in
 * (tests/online-on-air-guard-harness.mjs runs it with the real Turbo).
 */

const SELF = 'data-on-air-own-target';
// The step back to this page after a Back arrives within a frame or two; after this long it is not coming
export const RETURN_WAIT_MS = 1_000;
// A page still here this long after its Leave is staying: a visit renders or loads in far less
export const LEAVE_WAIT_MS = 15_000;

export class OnAirGuard {
    constructor({ win = window, isOnAir, ask, onLeave = () => {}, onStay = () => {}, native = win.isNativeApp === true, nativeGuard = null, newTabLinks = null, leaveWaitMs = LEAVE_WAIT_MS, returnWaitMs = RETURN_WAIT_MS }) {
        this.win = win;
        this.leaveWaitMs = leaveWaitMs;
        this.returnWaitMs = returnWaitMs;
        this.stopped = false;
        this.leaveTimer = undefined;
        this.returnTimer = undefined;
        this.isOnAir = isOnAir;
        this.ask = ask;
        this.onLeave = onLeave;
        this.onStay = onStay;
        this.native = native;
        this.nativeGuard = nativeGuard;
        this.newTabLinks = newTabLinks;
        // The host said "Leave": nothing asks again on the way out
        this.leaving = false;
        this.asking = false;
        this.index = win.history.state?.turbo?.restorationIndex ?? null;
        this.returning = false;
        const doc = win.document;

        this.onBeforeVisit = (event) => {
            if (event.defaultPrevented || !this.holds() || this.samePage(event.detail?.url)) {
                return;
            }

            event.preventDefault();
            const url = event.detail.url;
            this.question(() => this.win.Turbo?.visit(url));
        };
        this.onSubmit = (event) => {
            const form = event.target;

            if (event.defaultPrevented || !this.holds() || form?.closest?.('turbo-frame') || (event.submitter ?? form)?.closest?.('[data-turbo-frame]')) {
                return;
            }

            event.preventDefault();
            const submitter = event.submitter ?? null;
            this.question(() => (typeof form.requestSubmit === 'function' ? form.requestSubmit(submitter ?? undefined) : form.submit()));
        };
        this.onClick = (event) => {
            const link = event.target?.closest?.('a[href]');

            if (!this.native || link === null || link === undefined || event.defaultPrevented || link.getAttribute('target') !== '_blank' || !this.holds()) {
                return;
            }

            const to = new URL(link.href, this.win.location.href);

            if (to.origin !== this.win.location.origin) {
                return;
            }

            event.preventDefault();
            event.stopImmediatePropagation();
            this.question(() => this.win.Turbo?.visit(to.href));
        };
        this.onBeforeUnload = (event) => {
            if (this.holds()) {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        // The Leave's form never went (offline: no answer at all) - the page is still here, so is what it publishes. A
        // failed visit is Turbo's full load of the address (the page goes); a refused form (422) is rendered (it goes)
        this.onSubmitEnd = (event) => {
            if (this.leaving && event.detail?.success !== true && event.detail?.error !== undefined && !event.target?.closest?.('turbo-frame')) {
                this.stayed();
            }
        };
        this.onNativeBack = (event) => {
            const leave = event.detail?.leave;

            if (!this.holds()) {
                leave?.();

                return;
            }

            this.question(() => leave?.());
        };

        doc.addEventListener('turbo:before-visit', this.onBeforeVisit);
        doc.addEventListener('submit', this.onSubmit);
        doc.addEventListener('click', this.onClick, true);
        doc.addEventListener('turbo:submit-end', this.onSubmitEnd);
        win.addEventListener('beforeunload', this.onBeforeUnload);
        this.stopAskingBack = native ? () => {} : askBeforeBack((event) => this.popped(event));
        nativeGuard?.addEventListener('native-leave-guard:back', this.onNativeBack);
        this.sync();
    }

    stop() {
        const doc = this.win.document;
        doc.removeEventListener('turbo:before-visit', this.onBeforeVisit);
        doc.removeEventListener('submit', this.onSubmit);
        doc.removeEventListener('click', this.onClick, true);
        doc.removeEventListener('turbo:submit-end', this.onSubmitEnd);
        this.win.removeEventListener('beforeunload', this.onBeforeUnload);
        this.win.clearTimeout(this.returnTimer);
        this.win.clearTimeout(this.leaveTimer);
        this.stopped = true;
        this.stopAskingBack();
        this.nativeGuard?.removeEventListener('native-leave-guard:back', this.onNativeBack);
        this.nativeGuard?.setAttribute('data-native-leave-guard-held-value', 'false');
        this.giveLinksBack();
    }

    holds() {
        return !this.leaving && this.isOnAir() === true;
    }

    /**
     * After every change of what is on air: the apps' Back held or not, the tools' links in a new tab or not
     */
    sync() {
        const holds = this.holds();
        this.nativeGuard?.setAttribute('data-native-leave-guard-held-value', holds ? 'true' : 'false');

        if (this.native || this.newTabLinks === null) {
            return;
        }

        if (!holds) {
            this.giveLinksBack();

            return;
        }

        for (const link of this.win.document.querySelectorAll(this.newTabLinks)) {
            // A link to this very page (the open tab, a jump) never opens a second one: a second stage page would take
            // the host's place in the room
            if (link.hasAttribute(SELF) || link.getAttribute('aria-current') === 'page' || this.samePage(link.href) || this.thisPage(link.href)) {
                continue;
            }

            link.setAttribute(SELF, link.getAttribute('target') ?? '');
            // `_blank` implies noopener in every browser we support - the link's own `rel` stays untouched
            link.setAttribute('target', '_blank');
        }
    }

    giveLinksBack() {
        for (const link of this.win.document.querySelectorAll(`[${SELF}]`)) {
            const own = link.getAttribute(SELF);
            link.removeAttribute(SELF);

            if (own === '') {
                link.removeAttribute('target');
            } else {
                link.setAttribute('target', own);
            }
        }
    }

    /** The host's own question; Leave = `go()` after onLeave(). A second way out while it is open waits for its answer */
    question(go) {
        if (this.asking) {
            return;
        }

        this.asking = true;
        Promise.resolve()
            .then(() => this.ask())
            .then((leave) => {
                this.asking = false;

                if (leave === true) {
                    this.leave();
                    go();
                }
            }, () => {
                this.asking = false;
            });
    }

    /**
     * On air again after a Leave that did not take the page away (its visit failed; Rejoin; "Go back on air"): every way
     * off asks again
     */
    rearm() {
        this.win.clearTimeout(this.leaveTimer);
        this.leaving = false;
        this.sync();
    }

    /** The Leave did not take the page away: it holds again, and the page knows (back on the stage) */
    stayed() {
        if (this.stopped || !this.leaving) {
            return;
        }

        this.rearm();

        if (this.isOnAir() === true) {
            try {
                this.onStay();
            } catch (e) {
                // The guard holds again either way
            }
        }
    }

    /** The host asked to go (the question's Leave, the bar's Leave): nothing holds any more */
    leave() {
        this.leaving = true;
        this.sync();
        // Still here long after the Leave (a visit Turbo cancelled, a form whose answer never came): a page that went
        // took this timer with it (stop(), or the document itself)
        this.win.clearTimeout(this.leaveTimer);
        this.leaveTimer = this.win.setTimeout(() => this.stayed(), this.leaveWaitMs);

        try {
            this.onLeave();
        } catch (e) {
            // Leaving goes on
        }
    }

    /** The address of this page itself (with or without a jump) */
    thisPage(url) {
        const to = new URL(String(url), this.win.location.href);

        return to.origin === this.win.location.origin && to.pathname === this.win.location.pathname && to.search === this.win.location.search;
    }

    /** Only a jump within the page ("#online-messages") */
    samePage(url) {
        if (typeof url !== 'string' && !(url instanceof this.win.URL)) {
            return false;
        }

        const to = new URL(String(url), this.win.location.href);

        return to.hash !== '' && to.pathname === this.win.location.pathname && to.search === this.win.location.search;
    }

    // The address has changed already when this is heard: back to this page first, then the question
    popped(event) {
        if (this.returning) {
            this.returning = false;
            this.win.clearTimeout(this.returnTimer);
            event.stopImmediatePropagation();

            return;
        }

        const index = event.state?.turbo?.restorationIndex;

        if (!this.holds() || this.index === null || index === undefined || index === this.index) {
            return;
        }

        event.stopImmediatePropagation();
        this.returning = true;
        // A return that never comes (the browser refused the step) must not swallow the host's next real Back
        this.win.clearTimeout(this.returnTimer);
        this.returnTimer = this.win.setTimeout(() => {
            this.returning = false;
        }, this.returnWaitMs);
        const away = index - this.index;
        this.win.history.go(-away);
        this.question(() => this.win.history.go(away));
    }
}
