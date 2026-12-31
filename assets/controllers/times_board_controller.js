import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';
import { RING_AFTER_MS } from '../button_ring.js';
import { announce, readyToSay } from '../live_region.js';
import { keepsPlaceOnce } from '../scroll_anchoring.js';

/* stimulusFetch: 'lazy' */

// native_page_refresh.js REFRESH_HOLD (not imported: that module is the apps' own bundle part)
const HOLD = 'data-msp-refresh-hold';
// How long a tap waits for a background re-render of the board at most
const RENDER_WAIT_MS = 10000;
const STREAM = 'text/vnd.turbo-stream.html';
// As Turbo asks for it
const STREAM_ACCEPT = `${STREAM}, text/html, application/xhtml+xml`;
const ADDING = ['before', 'after', 'append'];

/**
 * A full Times board (templates/components/LadderTable.html.twig) and one puzzle's times (PuzzleTimes.html.twig): "Show more" and
 * the gap row bring only their new rows (LadderRowsController, PuzzleTimesRowsController, Turbo Stream).
 *  - One reveal at a time: while an answer is on its way the board's other reveal buttons are disabled and any further
 *    submit of them is stopped, so a slower answer can never ask again for rows another one already brought.
 *  - Focus: the tapped button takes it when the tap starts (iOS gives a tapped button no focus). Turbo puts focus
 *    back on whatever had it before a stream render when that has an id - a row revealed by the tap before would win
 *    over the first new row the answer focuses (_window_announcer.html.twig); a button has no id.
 *  - Nothing to reveal (204 - the board changed since the page loaded) or no answer: focus goes back to the tapped button
 *    (Turbo disables it while the request runs, which drops the focus) and, for the 204, the live region says so.
 *  - A board that changed since the page loaded can send a row that is already on screen (somebody new above shifted
 *    the positions by one) - its copy is dropped before the rows go in, so no row shows twice and no id is doubled.
 *
 * One puzzle's times stand in a component that draws them anew: another tab, filter or chart. The Live library keeps whatever
 * did not come from it, so the rows a tap brought would stay between those of the new list - the box around the list
 * (`data-times-board-box`) is emptied right before such a render, in the same moment, and filled by it (emptyBox()); an answer still
 * on its way is given up. Which list it is says the mark its ids end with (PuzzleTimes::getListMark()). The same list drawn again (a tap
 * on the tab that is open) leaves the box as it is, with the rows and the answer on its way.
 *
 * In that box this script fetches the rows and puts all of an answer in at once. In Chrome a changed class, a disabled button or
 * an element that comes or goes styles the whole page anew (`:has()` rules on `body`): Turbo's way was six times that for a tap,
 * more than drawing the list anew. So waiting is told by attributes no such rule looks at (_times.scss), and the page changes once.
 * An answer that is not the rows (an error, a redirect, no connection) is asked for again by Turbo, which knows what to do with it.
 *
 * In the apps the full board is a class B page (docs/features/mobile-apps/native-chrome.md "Times boards as B"): Back
 * shows the copy Turbo kept and native_page_refresh.js refreshes it in place. The rows a reveal brings are this script's,
 * not the board's Live render - a re-render would put the first window back (on Back the revealed rows gone, when shown
 * again the gap row back between them). So from the first reveal on, the board holds a hidden mark
 * `<span hidden data-msp-refresh-hold="1">` (a child of the component's root, outside the table and every part a stream
 * replaces): the refresh never re-renders a board holding it, a copy keeps it. It is put in when the reveal is sent, so
 * a refresh whose GET is running sees it right before its re-render; a first reveal that brought no rows (204, a failed
 * request, or one cut off by leaving the page before its answer - Turbo cancels it) takes it away again, so the copy kept
 * for Back holds the first window only and is refreshed. A tap while the refresh re-renders the board
 * (`data-msp-quiet-render`, or the library's `aria-busy` on the root) waits for that render once, then is sent from the
 * form it left. A copy with buttons left disabled shows them ready again. The web is untouched.
 */
export default class extends Controller {
    static values = {
        nothingMore: String,
    };

    connect() {
        this.board = this.element.closest('[data-live-name-value="LadderTable"], [data-live-name-value="PuzzleTimes"]') ?? this.element.parentElement;
        this.box = this.element.closest('[data-times-board-box]');
        this.brought = false;
        this.watchRenders();
        this.inFlight = false;
        this.markedNow = false;
        this.waiting = null;
        this.waited = false;
        if (window.isNativeApp) {
            this.ready();
        }
        this.onSubmit = (event) => this.oneAtATime(event);
        this.onSubmitEnd = (event) => this.finished(event);
        this.onBeforeStreamRender = (event) => this.dropRowsOnScreen(event);
        // Capture: before Turbo's own submit listener, which leaves a prevented submit alone
        this.board?.addEventListener('submit', this.onSubmit, true);
        // The copy kept for Back holds no button that waits
        this.letGo = () => this.giveUp();
        document.addEventListener('turbo:before-cache', this.letGo);
        // "Try again" (show_more_late.js): this one is let go, then the button is pressed again
        this.board?.addEventListener('show-more:again', this.letGo);
        document.addEventListener('turbo:submit-end', this.onSubmitEnd);
        document.addEventListener('turbo:before-stream-render', this.onBeforeStreamRender);
    }

    disconnect() {
        this.waiting?.();
        this.giveUp();
        document.removeEventListener('turbo:before-cache', this.letGo);
        this.component?.off('render:started', this.onRender);
        this.component?.off('render:finished', this.onRendered);
        this.component = null;
        this.board?.removeEventListener('submit', this.onSubmit, true);
        this.board?.removeEventListener('show-more:again', this.letGo);
        document.removeEventListener('turbo:submit-end', this.onSubmitEnd);
        document.removeEventListener('turbo:before-stream-render', this.onBeforeStreamRender);
    }

    async watchRenders() {
        if (this.box === null) {
            return;
        }

        // It gives up after a moment: without the library nothing draws the list anew either
        const component = await getComponent(this.board).catch(() => null);

        if (component === null || !this.element.isConnected || this.component) {
            return;
        }

        this.onRender = (html) => {
            if (!this.brought && !this.inFlight) {
                return;
            }

            if (html.includes(`id="${this.element.tBodies[0].id}"`)) {
                this.box.setAttribute('data-live-ignore', '');
                return;
            }

            this.giveUp();
            this.emptyBox();
        };
        this.onRendered = () => this.box.removeAttribute('data-live-ignore');
        this.component = component;
        component.on('render:started', this.onRender);
        component.on('render:finished', this.onRendered);
    }

    // For the rows of another list. The Live library books every element a script puts in, and strikes out only what is itself taken
    // out of a parent still in the page: emptied in one piece, the rows of each list left would stay in memory. So the table and
    // the line for what is said stay, empty, and the render fills them - with this controller, which starts anew
    emptyBox() {
        const said = this.box.querySelector('[id^="puzzle-times-said-"]');

        this.element.tBodies[0].replaceChildren();
        said?.replaceChildren();
        [...this.box.children].filter((part) => part !== said && !part.contains(this.element)).forEach((part) => part.remove());

        this.brought = false;
        this.inFlight = false;
        this.markedNow = false;
        this.tapped = null;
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
        this.busy(tapped);

        if (window.isNativeApp) {
            // The apps: a background re-render of the board would drop rows brought meanwhile - sent once it is done
            if (!this.waited && this.rendering()) {
                event.preventDefault();
                event.stopImmediatePropagation();
                this.afterRender(form, tapped);
                return;
            }

            this.hold();
        }

        // One puzzle's times: not Turbo's, unless it has to say what went wrong
        if (this.box !== null && !this.turboAsks) {
            event.preventDefault();
            event.stopImmediatePropagation();
            this.fetchRows(form, tapped);
        }
    }

    async fetchRows(form, tapped) {
        const url = new URL(form.action);
        new FormData(form).forEach((value, name) => url.searchParams.append(name, value));

        if (tapped?.name) {
            url.searchParams.append(tapped.name, tapped.value);
        }

        const request = new AbortController();
        this.request = request;
        let answer = null;

        try {
            const response = await fetch(url, { headers: { Accept: STREAM_ACCEPT }, credentials: 'same-origin', signal: request.signal });

            if (response.status === 204) {
                answer = '';
            } else if (response.ok && !response.redirected && response.headers.get('Content-Type')?.startsWith(STREAM)) {
                answer = await response.text();
            }
        } catch {
            // No connection, or given up: seen below
        }

        if (request !== this.request) {
            return;
        }

        this.request = null;

        if (answer) {
            this.putIn(answer);
            this.end();
            return;
        }

        if (answer === '') {
            this.end({ nothingCame: true, says: true });
            return;
        }

        this.unhold();
        this.inFlight = false;
        this.ready();

        if (form.isConnected) {
            this.turboAsks = true;

            try {
                form.requestSubmit(tapped?.isConnected ? tapped : null);
            } finally {
                this.turboAsks = false;
            }
        }
    }

    // The page is left, or another list comes: nothing waits for the answer any more
    giveUp() {
        if (!this.request) {
            return;
        }

        const request = this.request;
        this.request = null;
        request.abort();
        this.unhold();
        this.inFlight = false;
        this.tapped = null;
        this.ready();
    }

    // The Turbo Stream actions of an answer, in one go. The focus is let go first: taken away with its button it would have
    // the page measured between two of them
    putIn(answer) {
        const holder = document.createElement('template');
        holder.innerHTML = answer;
        this.brought = true;
        // Before the page is measured
        keepsPlaceOnce();

        if (this.board.contains(document.activeElement)) {
            document.activeElement.blur();
        }

        // What came is said right after: its place on the page is made now, not as a change of its own
        readyToSay();

        holder.content.querySelectorAll('turbo-stream').forEach((stream) => {
            const target = document.getElementById(stream.getAttribute('target'));

            if (target === null) {
                return;
            }

            const action = stream.getAttribute('action');
            const came = document.importNode(stream.querySelector('template')?.content ?? document.createDocumentFragment(), true);

            if (ADDING.includes(action)) {
                this.dropDoubles(came);
            }

            ({
                before: () => target.before(came),
                after: () => target.after(came),
                append: () => target.append(came),
                replace: () => target.replaceWith(came),
                update: () => target.replaceChildren(came),
                remove: () => target.remove(),
            })[action]?.();
        });
    }

    busy(tapped) {
        if (this.box !== null) {
            this.revealButtons().forEach((button) => button.setAttribute('aria-disabled', 'true'));

            // "Show more" has a wheel of its own, a button of the gap row turns the ring of button_ring.js once it takes longer than
            // a blink - drawn by the stylesheet: an element put in styles the page anew
            if (tapped?.querySelector('[data-show-more-wheel]')) {
                tapped.setAttribute('data-bringing', 'wheel');
            } else if (tapped) {
                this.ringTimer = setTimeout(() => {
                    tapped.setAttribute('data-bringing', tapped.querySelector('.lb-reveal-icon') ? 'icon' : 'words');
                    tapped.setAttribute('aria-busy', 'true');
                    announce(document.getElementById('toast-container')?.dataset.workingText ?? '');
                }, RING_AFTER_MS);
            }

            return;
        }

        this.revealButtons().forEach((button) => {
            if (button === tapped) {
                // Kept focusable (a disabled button loses focus): looks and announces disabled, a second submit is stopped above
                button.setAttribute('aria-disabled', 'true');
                button.classList.add('disabled');
                button.querySelector('[data-show-more-wheel]')?.classList.remove('d-none');
            } else {
                button.disabled = true;
            }
        });
    }

    // Whatever reveal button is on screen works
    ready() {
        clearTimeout(this.ringTimer);
        this.revealButtons().forEach((button) => {
            if (this.box !== null) {
                button.removeAttribute('aria-disabled');
                button.removeAttribute('data-bringing');
                button.removeAttribute('aria-busy');
                return;
            }

            button.disabled = false;
            button.removeAttribute('aria-disabled');
            button.classList.remove('disabled');
            button.querySelector('[data-show-more-wheel]')?.classList.add('d-none');
        });
    }

    // The board's mark that the refresh must not re-render it (apps only); `markedNow`: this reveal put it in
    hold() {
        if (!this.board || this.board.querySelector(`[${HOLD}]`) !== null) {
            this.markedNow = false;
            return;
        }

        const mark = document.createElement('span');
        mark.hidden = true;
        mark.setAttribute(HOLD, '1');
        // In the box it goes with the rows it stands for
        (this.box ?? this.board).appendChild(mark);
        this.markedNow = true;
    }

    // Only what this reveal put in
    unhold() {
        if (this.markedNow) {
            this.board?.querySelectorAll(`[${HOLD}]`).forEach((mark) => mark.remove());
        }

        this.markedNow = false;
    }

    // A re-render of the board running: the background refresh's (it marks the root just before) or the library's own
    rendering() {
        return this.board !== null && this.board !== undefined
            && (this.board.hasAttribute('data-msp-quiet-render') || this.board.getAttribute('aria-busy') === 'true');
    }

    // Waits once: after the render (or the cap) the tap is sent, also when the board is busy again by then
    afterRender(form, tapped) {
        const board = this.board;
        let observer = null;
        let timer = null;
        const stop = () => {
            observer?.disconnect();
            clearTimeout(timer);
            this.waiting = null;
        };
        const go = () => {
            stop();
            this.inFlight = false;
            this.tapped = null;
            this.ready();
            // The render may have put another form in its place: the tap is sent only from the one it was made on
            if (form.isConnected && board.contains(form)) {
                this.waited = true;
                try {
                    form.requestSubmit(tapped && tapped.isConnected && form.contains(tapped) ? tapped : null);
                } finally {
                    this.waited = false;
                }
            }
        };
        this.waiting = stop;
        observer = new MutationObserver(() => {
            if (!this.rendering()) {
                go();
            }
        });
        observer.observe(board, { attributes: true, attributeFilter: ['aria-busy', 'data-msp-quiet-render'] });
        timer = setTimeout(go, RENDER_WAIT_MS);
    }

    finished(event) {
        const form = event.target;

        if (!this.isRevealForm(form)) {
            return;
        }

        // Nothing came (204), or no answer. Only an answer that succeeded brought rows: a 204, a failed request and a reveal cut off
        // by leaving the page (Turbo cancels it - the end then carries neither `success` nor an answer) did not
        const nothing = event.detail?.fetchResponse?.statusCode === 204;
        this.end({ nothingCame: nothing || event.detail?.success === false, cutOff: event.detail?.success !== true, says: nothing });
    }

    end({ nothingCame = false, cutOff = false, says = false } = {}) {
        this.inFlight = false;

        // The answer replaced the buttons it changed; whatever is still on screen works again
        this.ready();

        // The apps: a first reveal that brought no rows leaves the board as rendered - the refresh may re-render it again
        if (nothingCame || cutOff) {
            this.unhold();
        }
        this.markedNow = false;

        // Turbo disabled the tapped button meanwhile, which took the focus - give it back to the button while it is still there
        // (an answer with rows focuses the first new row itself)
        if (nothingCame && this.tapped?.isConnected) {
            this.tapped.focus({ preventScroll: true });
        }

        this.tapped = null;

        if (says && this.nothingMoreValue) {
            announce(this.nothingMoreValue);
        }
    }

    dropRowsOnScreen(event) {
        const stream = event.target;
        const action = stream.getAttribute('action');

        if (!ADDING.includes(action)) {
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

        this.brought = true;
        // Turbo puts it in with the next frame
        keepsPlaceOnce();

        this.dropDoubles(template.content);
    }

    dropDoubles(rows) {
        rows.querySelectorAll('tr[id]').forEach((row) => {
            if (document.getElementById(row.id)) {
                row.remove();
            }
        });
    }
}
