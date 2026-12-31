import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { disposeBootstrapInstance } from '../left_page_release.js';
import { sentencesIn, showsMistake, wordsOf } from '../first_wrong_field.js';
import { giveFocus } from '../give_focus.js';
import { bringsASheet, isPageAsBefore, settleHeight } from '../sheet_pull.js';

// A response faster than this opens the modal straight with its content; a slower one shows grey shapes first. What was
// tapped keeps its pressed look meanwhile (press())
const LOADING_DELAY_MS = 300;

// A window its button knew says then that it takes longer than usual (_loading.scss `$loading-slow`)
const SLOW_MS = 10000;

// A click this recent is what started the frame request (focus goes back to it on close)
const TRIGGER_CLICK_WINDOW_MS = 1000;

// Given to a .modal-title without an id, so the dialog can be aria-labelledby it
const TITLE_ID = 'dynamic-modal-title';

// No focus trap: the lists of tom-select are drawn outside the dialog
const OPTIONS = { focus: false };

/**
 * Dynamic Modal Controller
 *
 * Handles the one global modal (#dynamic-modal-container in base.html.twig) that loads its content
 * via the Turbo Frame `modal-frame`.
 *
 * Lifecycle:
 * - turbo:before-fetch-request on the frame (a link with data-turbo-frame="modal-frame" was followed,
 *   or a form inside the modal was submitted) marks that the modal should open when content arrives.
 *   The tapped link or button answers at once: it stays pressed and aria-busy until the window opens or the request fails.
 *   When the modal is not open yet and the response takes longer than LOADING_DELAY_MS, the modal
 *   opens with grey shapes (DESIGN.md "The Loading Rule"); after ten seconds words offer "Try again". Form submissions
 *   inside an open modal never show it.
 *   A button that knows its window (`data-window-waiting="<id of a <template>>"`) opens it at once: the template is the very
 *   window with shapes where the server's words come, so it has its height from the first frame and nothing in it moves
 *   when the content takes its place (docs/design-system/windows.md "A window that stands still").
 * - turbo:frame-load opens the modal and applies the size from the first [data-modal-size] element in the content.
 *   Where the shapes stand the content takes their place, with its size, already in the frame in which Turbo puts it in:
 *   turbo:frame-load comes two frames later, and until then both would stand below each other. Not yet on the pages of
 *   online events (isPageAsBefore()).
 * - The modal closes when the frame becomes empty (Turbo Stream `update` with an empty template,
 *   see _modal_close_stream.html.twig), on a `modal:close` document event, Escape or a backdrop click.
 *   The frame is cleared only after the hide animation finished.
 * - Responses that are not modal content (error pages, a redirect to the login page) are shown
 *   as a normal full page visit instead of an empty or "Content missing" modal.
 *
 * Network error while loading (nothing arrived, the frame is empty): the modal shows "Couldn't load this" with
 * Try again (the same URL once more) and Close, instead of disappearing - a link followed on a bad connection
 * otherwise looks like it did nothing. A form submitted from outside the frame cannot be repeated, so that one closes.
 *
 * Accessibility: the dialog gets focus when shown (the Bootstrap focus trap is off for tom-select),
 * focus goes back to the element that opened it when closed, the dialog is aria-busy while loading
 * and aria-labelledby the content's .modal-title.
 *
 * A link with data-turbo-frame="_top" inside the modal is a normal Turbo Drive visit: the modal
 * stays visible until the new page renders, and since Turbo replaces the whole <body> (backdrop,
 * modal-open class and Bootstrap's inline body styles included), nothing is left behind.
 *
 * Layout, read from the content's [data-modal-size] element like the size:
 * - data-modal-scrollable: header (and footer) stay pinned, only the body scrolls (modal-dialog-scrollable)
 * - data-modal-sheet: on phones a near full screen sheet (a strip of the page stays visible above it); always
 *   scrollable too - the sheet has a fixed height, so a body that doesn't scroll would be clipped. Not for a new window:
 *   a window is as high as what is in it
 * The element must carry data-modal-size (even empty), or these attributes are never read.
 * - data-sheet: in the apps on a phone a sheet with a handle that a finger pulls down (native_sheets.js)
 * - data-modal-fullscreen: a full-screen dialog (Material 3 - the Android app's gallery forms, set under is_android())
 *
 * A window over this one ("Please verify your time" inside the frame, the photo editor at the end of <body>): its Bootstrap
 * events and its Escape travel up to here, and they are not ours. Closing it leaves this window open with everything typed
 * in it.
 *
 * Back button / back gesture (data-modal-history on the same element): the open modal gets a history entry
 * of its own when its content is there, so "back" closes it instead of leaving the page. Turbo's history is
 * paused meanwhile - Turbo answers every pop with a restoration visit, which would build the page under the
 * window anew. Closing the modal otherwise always takes the entry back out, also when a link tapped meanwhile
 * is on its way; a Turbo visit from inside the modal resumes Turbo's history first, which turns the entry into
 * a normal one of the page.
 */
export default class extends Controller {
    static targets = ['frame', 'loading', 'error'];

    modal = null;
    observer = null;
    pendingOpen = false;
    loadingTimer = null;

    // The content is in the frame, turbo:frame-load is still to come
    contentIsIn = false;

    // The URL the frame is loading - Try again requests it once more
    requestedUrl = null;

    // The form and the button that asked for a window the button knows: Try again sends it once more. Only for such a one, it
    // opens a window and changes nothing
    requestedForm = null;

    // Element that opened the modal - gets focus back when it closes
    trigger = null;
    lastClicked = null;
    lastClickedAt = 0;

    // The tapped link or button while its window is on the way, and what shows it: itself, its row, the menu's button
    busyTrigger = null;
    pressed = null;

    // 'showing' | 'hiding' while Bootstrap animates; Bootstrap ignores show()/hide() during a transition,
    // so a request made meanwhile is queued and replayed when the transition ends
    transition = null;
    queued = null;

    // The window that opened over this one, and whether the Escape on its way is for it
    above = null;
    escapeIsAbove = false;

    // A form of the open window was sent. The sentences that stood in it by then are not why it comes back ("Your profile is
    // private"), unless it was refused for one of them before
    isSent = false;
    stoodBefore = new Set();
    refusedFor = new Set();

    // The history entry of the open modal (data-modal-history)
    historyEntry = false;
    leavingHistoryEntry = false;

    connect() {
        this.modal = Modal.getOrCreateInstance(this.element, OPTIONS);

        // Track when a fetch starts (we want to open modal when content arrives)
        this.frameTarget.addEventListener('turbo:before-fetch-request', this.handleBeforeFetch);
        this.frameTarget.addEventListener('turbo:before-fetch-response', this.handleBeforeFetchResponse);
        this.frameTarget.addEventListener('turbo:fetch-request-error', this.handleFetchError);

        // A form outside the frame that targets it (data-turbo-frame="modal-frame", e.g. the collection selection bar):
        // Turbo fires the fetch events on that form, never on the frame
        document.addEventListener('turbo:before-fetch-request', this.handleExternalFormFetch);
        document.addEventListener('turbo:before-fetch-response', this.handleExternalFormResponse);
        document.addEventListener('turbo:fetch-request-error', this.handleExternalFormError);

        // Open modal when content arrives
        this.frameTarget.addEventListener('turbo:before-frame-render', this.handleBeforeRender);
        this.frameTarget.addEventListener('turbo:frame-load', this.handleFrameLoad);

        // Response without <turbo-frame id="modal-frame"> (e.g. a bare 500 page)
        this.frameTarget.addEventListener('turbo:frame-missing', this.handleFrameMissing);

        // Watch for frame becoming empty (close trigger)
        this.observer = new MutationObserver(this.handleMutation);
        this.observer.observe(this.frameTarget, { childList: true, subtree: true });

        // Close modal on Escape key (Bootstrap only sees it when focus is inside the modal)
        document.addEventListener('keydown', this.handleKeydown);

        document.addEventListener('show.bs.modal', this.handleShowAbove);
        document.addEventListener('keydown', this.handleKeydownAbove, true);

        // Listen for programmatic close events
        document.addEventListener('modal:close', this.handleClose);

        // Remember the clicked link/button - Safari does not focus links on click,
        // so document.activeElement is not enough to return focus later
        document.addEventListener('click', this.handleDocumentClick, true);

        this.element.addEventListener('show.bs.modal', this.handleShow);
        this.element.addEventListener('shown.bs.modal', this.handleShown);
        this.element.addEventListener('hide.bs.modal', this.handleHide);

        // Clear frame content only after close animation finishes
        this.element.addEventListener('hidden.bs.modal', this.handleHidden);

        window.addEventListener('popstate', this.handlePopState);
        document.addEventListener('turbo:before-visit', this.handleBeforeVisit);
    }

    disconnect() {
        clearTimeout(this.loadingTimer);
        this.frameTarget.removeEventListener('turbo:before-fetch-request', this.handleBeforeFetch);
        this.frameTarget.removeEventListener('turbo:before-fetch-response', this.handleBeforeFetchResponse);
        this.frameTarget.removeEventListener('turbo:fetch-request-error', this.handleFetchError);
        document.removeEventListener('turbo:before-fetch-request', this.handleExternalFormFetch);
        document.removeEventListener('turbo:before-fetch-response', this.handleExternalFormResponse);
        document.removeEventListener('turbo:fetch-request-error', this.handleExternalFormError);
        this.frameTarget.removeEventListener('turbo:before-frame-render', this.handleBeforeRender);
        this.frameTarget.removeEventListener('turbo:frame-load', this.handleFrameLoad);
        this.frameTarget.removeEventListener('turbo:frame-missing', this.handleFrameMissing);
        this.observer?.disconnect();
        document.removeEventListener('keydown', this.handleKeydown);
        document.removeEventListener('show.bs.modal', this.handleShowAbove);
        document.removeEventListener('keydown', this.handleKeydownAbove, true);
        this.above = null;
        document.removeEventListener('modal:close', this.handleClose);
        document.removeEventListener('click', this.handleDocumentClick, true);
        this.element.removeEventListener('show.bs.modal', this.handleShow);
        this.element.removeEventListener('shown.bs.modal', this.handleShown);
        this.element.removeEventListener('hide.bs.modal', this.handleHide);
        this.element.removeEventListener('hidden.bs.modal', this.handleHidden);
        window.removeEventListener('popstate', this.handlePopState);
        document.removeEventListener('turbo:before-visit', this.handleBeforeVisit);
        this.releaseHistory();
        this.release();
        // Bootstrap keeps the instance (and through its element the whole page that went) until dispose()
        // (left_page_release.js) - every visit's <body> stayed in memory for the document's life
        disposeBootstrapInstance(this.modal);
        this.modal = null;
    }

    handleDocumentClick = (event) => {
        const clicked = event.target instanceof Element ? event.target.closest('a, button') : null;
        if (clicked) {
            this.lastClicked = clicked;
            this.lastClickedAt = Date.now();
        }
    };

    handleBeforeFetch = (event) => {
        // Mark that we want to open the modal when content arrives
        this.pendingOpen = true;
        this.contentIsIn = false;
        this.hideError();

        const url = event?.detail?.url;
        const method = String(event?.detail?.fetchOptions?.method ?? 'GET').toUpperCase();
        this.requestedUrl = url && method === 'GET' && !this.externalForm ? String(url) : null;
        this.element.setAttribute('aria-busy', 'true');
        this.rememberSentences(method);

        if (!this.externalForm) {
            this.requestedForm = null;
        }

        // Navigation or form submission inside the already open modal - no shapes, keep the trigger. One that only finishes
        // opening to close again is not open any more: it stays for whatever the new link brings (stayOpen())
        if (this.isOpen() && !this.isClosingNext()) {
            return;
        }

        this.trigger = this.findTrigger();
        this.press();

        clearTimeout(this.loadingTimer);
        this.drawWaitingWindow();

        if (this.waitingWindow !== null) {
            this.requestedForm = this.externalForm ? { form: this.externalForm, button: this.trigger } : null;
            this.showLoading();

            return;
        }

        this.requestedForm = null;

        this.loadingTimer = setTimeout(this.showLoading, LOADING_DELAY_MS);
    };

    waitingWindow = null;
    titleSpeaks = false;

    /** The window its button knows already, with shapes in it */
    drawWaitingWindow() {
        this.removeWaitingWindow();

        const id = this.trigger?.dataset?.windowWaiting;
        const template = id ? document.querySelector(`template#${id}`) : null;

        if (template === null || !this.hasLoadingTarget) {
            return;
        }

        this.waitingWindow = template.content.firstElementChild.cloneNode(true);
        this.loadingTarget.append(this.waitingWindow);
        this.loadingTarget.classList.add('has-own-window');
        this.slowTimer = setTimeout(() => this.showSlow(), SLOW_MS);
    }

    /** "This takes longer than usual" in the empty room, Try again in the place of the main button, as wide as that was */
    showSlow() {
        const soon = [...this.waitingWindow.querySelectorAll('[data-window-soon]')];
        const width = Math.max(...soon.map((part) => part.offsetWidth));

        soon.forEach((part) => { part.hidden = true; });
        this.waitingWindow.querySelectorAll('[data-window-slow]').forEach((part) => {
            part.hidden = false;

            if (part.matches('button')) {
                part.style.minWidth = `${width}px`;
            }
        });
    }

    removeWaitingWindow() {
        clearTimeout(this.slowTimer);
        this.waitingWindow?.remove();
        this.waitingWindow = null;

        if (this.hasLoadingTarget) {
            this.loadingTarget.classList.remove('has-own-window');
        }
    }

    externalForm = null;

    handleExternalFormFetch = (event) => {
        const form = event.target;

        if (!(form instanceof HTMLFormElement) || this.frameTarget.contains(form)) {
            return;
        }

        if (event.detail?.fetchOptions?.headers?.['Turbo-Frame'] !== this.frameTarget.id) {
            return;
        }

        this.externalForm = form;
        this.handleBeforeFetch(null);
    };

    handleExternalFormResponse = (event) => {
        if (event.target === this.externalForm) {
            this.externalForm = null;
            this.handleBeforeFetchResponse(event);
        }
    };

    handleExternalFormError = (event) => {
        if (event.target === this.externalForm) {
            this.externalForm = null;
            this.handleFetchError();
        }
    };

    handleBeforeFetchResponse = (event) => {
        this.element.removeAttribute('aria-busy');

        if (!String(event?.detail?.fetchResponse?.contentType ?? '').startsWith('text/vnd.turbo-stream.html')) {
            return;
        }

        // Turbo Stream responses never fire turbo:frame-load, so the request ends here: no window comes, and one with only
        // the shapes goes. A form's own window stays until the stream empties it
        this.pendingOpen = false;

        if (!this.isOpen() || this.isLoading() || this.isClosingNext()) {
            this.close();
        }
    };

    handleFetchError = () => {
        // Network error: nothing will arrive
        this.pendingOpen = false;
        this.stopLoading();

        // Keep an open modal with a form in it (the visitor can submit again); when nothing arrived, say so and
        // offer Try again - closing would look like the tap did nothing. Without a URL to repeat: close.
        // While the old window still closes its content is in the frame, but nobody submitted that.
        if (this.frameTarget.innerHTML.trim() === '' || this.transition === 'hiding' || this.isClosingNext()) {
            if ((this.requestedUrl || this.requestedForm) && this.hasErrorTarget) {
                this.showError();
            } else {
                this.close();
            }
        }
    };

    showError() {
        this.setSize(this.expectedSize());
        this.setLayout(null, this.expectedSheet());
        this.element.removeAttribute('aria-labelledby');
        this.errorTarget.hidden = false;

        if (this.transition === 'hiding') {
            this.queued = 'open';
            return;
        }

        if (this.isClosingNext()) {
            this.stayOpen();
        }

        if (this.isOpen()) {
            this.focusDialog();
        } else {
            this.show();
        }
    }

    hideError() {
        if (this.hasErrorTarget) {
            this.errorTarget.hidden = true;
        }
    }

    retry() {
        if (this.requestedForm?.form.isConnected) {
            const { form, button } = this.requestedForm;
            this.hideError();
            this.drawWaitingWindow();
            this.loadingTarget.hidden = false;
            this.focusDialog();
            // Turbo drops the request still on its way
            form.requestSubmit(button);
            return;
        }

        if (!this.requestedUrl) {
            this.close();
            return;
        }

        const url = this.requestedUrl;
        this.hideError();

        // "This takes longer than usual": the shapes from the start again, the focus stays in the window
        if (this.isLoading()) {
            this.loadingTarget.hidden = true;
            void this.loadingTarget.offsetWidth;
            this.loadingTarget.hidden = false;
            this.focusDialog();
        }

        // A changed src makes Turbo fetch again (and drop the request still on its way, so two answers never race); the
        // same src would be ignored
        this.frameTarget.removeAttribute('src');
        this.frameTarget.src = url;
    }

    dismiss() {
        this.close();
    }

    handleBeforeRender = (event) => {
        // A frame inside the window's content; the pages of online events wait for turbo:frame-load
        if (event.target !== this.frameTarget || isPageAsBefore()) {
            return;
        }

        const render = event.detail.render;
        event.detail.render = (current, next) => {
            const content = this.element.querySelector('.modal-content');
            const height = content.offsetHeight;
            render(current, next);

            // Nothing in it: a full page, handleFrameLoad() goes there. Not wanted any more: it is dropped there
            if (!this.pendingOpen || this.frameTarget.innerHTML.trim() === '') {
                return;
            }

            this.contentIsIn = true;

            if (this.isLoading()) {
                const wasSheet = this.element.hasAttribute('data-sheet');
                this.loadingTarget.classList.add('d-none');
                this.fitContent();

                if (wasSheet) {
                    settleHeight(content, height);
                }
            }
        };
    };

    handleFrameLoad = () => {
        const wasLoading = this.isLoading();
        this.titleSpeaks = this.waitingWindow !== null;
        this.stopLoading();

        if (!this.pendingOpen) {
            // The visitor closed the modal while it was loading - drop the late content
            if (!this.isOpen()) {
                this.frameTarget.innerHTML = '';
            }
            return;
        }

        this.pendingOpen = false;

        // Opening from a link, but the response had an empty modal-frame: it is a full page that is not modal
        // content (error page extending base.html.twig, redirect to the login page) - show it as a page.
        // (Inside an open modal an empty frame keeps meaning "close", handled by the MutationObserver.)
        if (this.frameTarget.innerHTML.trim() === '' && (!this.isOpen() || wasLoading || this.isClosingNext())) {
            this.visitFrameUrl();
            return;
        }

        this.open();
    };

    handleFrameMissing = (event) => {
        // A frame in the window's content that says itself what went wrong, or goes quietly: the window stays
        if (event.target !== this.frameTarget && event.defaultPrevented) {
            this.pendingOpen = false;
            this.stopLoading();
            return;
        }

        // The response has no <turbo-frame id="modal-frame"> at all - instead of Turbo's "Content missing",
        // render the response itself as a full page (the visitor sees the real error page)
        event.preventDefault();
        this.pendingOpen = false;
        this.stopLoading();
        this.trigger = null;
        this.close();
        event.detail.visit(event.detail.response);
    };

    handleMutation = () => {
        // Close modal if frame content is empty (cleared by Turbo Stream)
        if (this.frameTarget.innerHTML.trim() === '' && this.isOpen() && !this.isLoading() && !this.isFailed()) {
            this.close();
        }
    };

    handleKeydown = (event) => {
        // A photo viewer open above the modal (`html.lg-on`, photo_viewer_controller.js) takes Esc for itself
        if (event.key === 'Escape' && !this.escapeIsAbove && this.isOpen() && !document.documentElement.classList.contains('lg-on')) {
            this.close();
        }
    };

    handleClose = () => {
        this.close();
    };

    handleShowAbove = (event) => {
        if (event.target !== this.element && this.isOpen()) {
            this.above = event.target;
            // On the window itself: a new answer may have taken it out of the page by the time it is hidden
            this.above.addEventListener('hidden.bs.modal', this.handleHiddenAbove);
        }
    };

    handleHiddenAbove = (event) => {
        event.currentTarget.removeEventListener('hidden.bs.modal', this.handleHiddenAbove);

        if (event.target !== this.above) {
            return;
        }

        this.above = null;

        if (!this.isOpen()) {
            return;
        }

        // Bootstrap takes the class off with any window, and the focus went with the button that was pressed
        document.body.classList.add('modal-open');
        const active = document.activeElement;
        if (active === null || active === document.body || event.target.contains(active)) {
            this.focusDialog();
        }
    };

    // Before anybody else hears the key: by the time it comes up here the window above is already closing
    handleKeydownAbove = (event) => {
        if (event.key === 'Escape' && this.isWindowAbove()) {
            this.escapeIsAbove = true;
            setTimeout(() => {
                this.escapeIsAbove = false;
            });
        }
    };

    isWindowAbove() {
        return this.above !== null && this.above.isConnected && this.above.style.display !== 'none';
    }

    handleShow = (event) => {
        if (event.target === this.element) {
            this.transition = 'showing';
            this.release();
        }
    };

    handleShown = (event) => {
        if (event.target !== this.element) {
            return;
        }

        this.transition = null;

        if (this.isClosingNext()) {
            this.queued = null;
            this.modal.hide();
            return;
        }

        this.claimHistory();

        // With a mouse a window its button knows is ready to type in already, its list open: the focus stays there
        if (!this.titleSpeaks || !this.frameTarget.contains(document.activeElement)) {
            this.focusDialog();
        }
    };

    handleHide = (event) => {
        if (event.target !== this.element) {
            return;
        }

        // Bootstrap's own Escape on this window
        if (this.escapeIsAbove) {
            event.preventDefault();
            return;
        }

        // Closed while it was loading (a tap beside it never comes through close()): the late content is not wanted
        if (this.isLoading()) {
            this.pendingOpen = false;
        }

        // It stays: what is in it asks first (leave_question_controller.js)
        if (event.defaultPrevented) {
            return;
        }

        this.transition = 'hiding';
    };

    handleHidden = (event) => {
        if (event.target !== this.element) {
            return;
        }

        this.transition = null;
        document.body.classList.remove('modal-open');

        // The history entry goes with its window, however it was closed and whatever a link tapped meanwhile answers: the
        // next window takes one of its own
        if (this.historyEntry) {
            this.historyEntry = false;
            this.leavingHistoryEntry = true;
            history.back();
        }

        // A new link was followed while the modal was closing
        if (this.queued === 'open') {
            this.queued = null;

            // Still waiting for the content: drop the old one, show the shapes
            if (this.pendingOpen) {
                this.frameTarget.innerHTML = '';
                this.showLoading();
            } else if (this.isFailed()) {
                this.frameTarget.innerHTML = '';
                this.show();
            } else {
                this.open();
            }
            return;
        }

        this.frameTarget.innerHTML = '';
        this.element.removeAttribute('aria-labelledby');
        this.setLayout(null);
        this.hideError();

        // A new link was followed while the modal was closing, and it is too early for the shapes: its request, its timer
        // and what opened it stay
        if (this.loadingTimer !== null) {
            return;
        }

        this.stopLoading();
        this.requestedUrl = null;

        // Return focus to whatever opened the modal (unless the page changed meanwhile)
        const trigger = this.trigger;
        this.trigger = null;
        if (trigger && trigger.isConnected && typeof trigger.focus === 'function') {
            giveFocus(trigger);
        }
    };

    showLoading = () => {
        clearTimeout(this.loadingTimer);
        this.loadingTimer = null;

        // Content already arrived, or the request was abandoned
        if (!this.pendingOpen || this.contentIsIn || (this.isOpen() && !this.isClosingNext())) {
            return;
        }

        if (this.transition === 'hiding') {
            this.queued = 'open';
            return;
        }

        if (!this.hasLoadingTarget) {
            return;
        }

        this.setSize(this.waitingWindow === null ? this.expectedSize() : this.waitingWindow.dataset.modalSize);
        this.setLayout(this.waitingWindow, this.waitingWindow === null ? this.expectedSheet() : undefined);
        this.element.removeAttribute('aria-labelledby');
        this.element.setAttribute('aria-busy', 'true');
        // Only a link can be asked for again
        this.loadingTarget.querySelectorAll('.ls-again').forEach((again) => {
            again.hidden = this.requestedUrl === null;
        });
        this.loadingTarget.hidden = false;

        if (this.isClosingNext()) {
            this.stayOpen();
            return;
        }

        this.show();
    };

    stopLoading() {
        clearTimeout(this.loadingTimer);
        this.loadingTimer = null;
        this.release();
        this.element.removeAttribute('aria-busy');
        this.contentIsIn = false;

        if (this.hasLoadingTarget) {
            this.loadingTarget.hidden = true;
            this.loadingTarget.classList.remove('d-none');
        }

        this.removeWaitingWindow();
    }

    isFailed() {
        return this.hasErrorTarget && !this.errorTarget.hidden;
    }

    isLoading() {
        return this.hasLoadingTarget && !this.loadingTarget.hidden;
    }

    // Asked for again each time: whatever disposed the instance meanwhile, the window still opens
    show() {
        this.modal = Modal.getOrCreateInstance(this.element, OPTIONS);
        this.modal.show();
    }

    open() {
        // Don't open modal if frame is empty (safety check for edge cases)
        if (this.frameTarget.innerHTML.trim() === '') {
            return;
        }

        this.fitContent();

        // Name the dialog after the content's title
        const title = this.frameTarget.querySelector('.modal-title');
        if (title) {
            if (!title.id) {
                title.id = TITLE_ID;
            }
            this.element.setAttribute('aria-labelledby', title.id);
        } else {
            this.element.removeAttribute('aria-labelledby');
        }

        if (this.transition === 'hiding') {
            this.queued = 'open';
            return;
        }

        this.queued = null;

        if (this.isOpen()) {
            const refusal = this.refusal();
            // refused_form.js was here first: the topmost mistake is in sight and has the focus, a field above the sentence too
            const isShown = showsMistake(this.frameTarget);

            // On a phone on its side the whole window scrolls (_window.scss): new content starts at its top, like a new body does.
            // A refused form stays at its buttons, where it says how much is missing
            if (!isShown && (refusal !== null || this.frameTarget.querySelector('.form-end-wrong') === null)) {
                this.element.querySelector('.modal-content').scrollTop = 0;
            }

            // It was sent from the buttons far down, and what is wrong with the whole of it stands at the top: seen and heard
            if (!isShown && refusal !== null && this.transition === null) {
                this.element.scrollTop = 0;
                refusal.tabIndex = -1;
                giveFocus(refusal);
                this.claimHistory();

                return;
            }

            // Shapes swapped for the content, or the content re-rendered (form with errors):
            // when the focused element was replaced, bring focus back into the dialog
            if (this.transition === null && (!this.element.contains(document.activeElement) || (this.titleSpeaks && document.activeElement === this.element))) {
                this.focusDialog();
            }

            // Opened with the shapes: only now it is known that Back closes it
            if (this.transition === null) {
                this.claimHistory();
            }
            return;
        }

        this.show();
    }

    close() {
        this.pendingOpen = false;
        this.stopLoading();

        if (this.transition === 'showing') {
            this.queued = 'close';
            return;
        }

        this.queued = null;
        this.modal.hide();
        // Content cleanup and focus return deferred to handleHidden (after animation)
    }

    // Closed while it still opens: it closes when the animation ends
    isClosingNext() {
        return this.queued === 'close';
    }

    // Instead of closing: what the next link brings takes the place of the old content
    stayOpen() {
        this.queued = null;
        this.release();
        this.frameTarget.innerHTML = '';
    }

    isOpen() {
        return this.element.classList.contains('show');
    }

    /**
     * The tap is answered at once: what was tapped stays pressed, and a second tap does nothing (_dynamic-modal.scss). In a
     * row that opens as a whole the row shows it, in a menu that closed the button of the menu.
     */
    press() {
        this.release();

        const trigger = this.trigger;

        if (trigger === null || trigger !== this.lastClicked) {
            return;
        }

        const row = trigger.matches('[data-row-link-target]') ? trigger.closest('[data-controller~="row-link"]') : null;
        // The computer's top bar: the word stands right before its panel (desk_menu_controller.js)
        const menu = trigger.closest('.desk-panel')?.previousElementSibling
            ?? trigger.closest('.dropdown-menu')?.parentElement?.querySelector('[data-bs-toggle="dropdown"]') ?? null;
        this.busyTrigger = trigger;
        this.busyTrigger.setAttribute('aria-busy', 'true');
        this.pressed = row ?? menu ?? trigger;
        this.pressed.setAttribute('data-window-coming', '');
    }

    release() {
        this.busyTrigger?.removeAttribute('aria-busy');
        this.pressed?.removeAttribute('data-window-coming');
        this.busyTrigger = null;
        this.pressed = null;
    }

    /** A button that opens a question says so itself: the shapes stand in the card the question will have */
    expectedSize() {
        return this.trigger?.dataset?.modalSize ?? null;
    }

    /** The shapes come up like what follows them, or the window would change while the player looks at it */
    expectedSheet() {
        return bringsASheet(this.requestedUrl) ? 'look' : null;
    }

    /** The size and layout the content asks for: its first element with data-modal-size */
    fitContent() {
        const sizeEl = this.frameTarget.querySelector('[data-modal-size]');
        this.setSize(sizeEl ? sizeEl.dataset.modalSize : null);
        this.setLayout(sizeEl);
    }

    setSize(size) {
        const dialog = this.element.querySelector('.modal-dialog');
        dialog.classList.remove('modal-sm', 'modal-lg', 'modal-xl', 'modal-question');
        if (size) {
            dialog.classList.add(size);
        }
    }

    setLayout(contentRoot, sheetKind = contentRoot?.getAttribute('data-sheet') ?? null) {
        const dialog = this.element.querySelector('.modal-dialog');
        const sheet = contentRoot !== null && contentRoot.hasAttribute('data-modal-sheet');
        dialog.classList.toggle('modal-dialog-scrollable', sheet || (contentRoot !== null && contentRoot.hasAttribute('data-modal-scrollable')));
        dialog.classList.toggle('modal-sheet-sm-down', sheet);
        dialog.classList.toggle('modal-fullscreen', contentRoot !== null && contentRoot.hasAttribute('data-modal-fullscreen'));

        if (sheetKind === null) {
            this.element.removeAttribute('data-sheet');
        } else {
            this.element.setAttribute('data-sheet', sheetKind);
        }
    }

    handlePopState = () => {
        // Our own history.back() after the modal was closed - Turbo listens again from here on
        if (this.leavingHistoryEntry) {
            this.leavingHistoryEntry = false;
            this.resumeTurboHistory();

            // The next window was there first
            if (this.isOpen() && this.transition === null) {
                this.claimHistory();
            }
            return;
        }

        // Back button / back gesture while the modal is open: the entry is gone already, just close
        if (this.historyEntry) {
            this.historyEntry = false;
            this.resumeTurboHistory();
            this.close();
        }
    };

    handleBeforeVisit = () => {
        // The page may be kept for Back: without a pressed button
        this.release();

        // A link from inside the modal leaves the page: Turbo needs its history back for the new page,
        // and starting it again replaces the modal's entry with a normal entry of this page
        if (this.historyEntry) {
            this.historyEntry = false;
            this.resumeTurboHistory();
        }
    };

    claimHistory() {
        const contentRoot = this.frameTarget.querySelector('[data-modal-size]');

        // The entry of the window before is still on its way out: handlePopState() comes back here
        if (this.historyEntry || this.leavingHistoryEntry || contentRoot === null || !contentRoot.hasAttribute('data-modal-history')) {
            return;
        }

        const turboHistory = window.Turbo?.session?.history;
        if (!turboHistory || typeof turboHistory.stop !== 'function') {
            return;
        }

        turboHistory.stop();
        history.pushState({ dynamicModal: true }, '', window.location.href);
        this.historyEntry = true;
    }

    releaseHistory() {
        if (this.historyEntry) {
            this.historyEntry = false;
            this.resumeTurboHistory();
        }
    }

    resumeTurboHistory() {
        const turboHistory = window.Turbo?.session?.history;
        if (turboHistory && typeof turboHistory.start === 'function') {
            turboHistory.start();
        }
    }

    rememberSentences(method) {
        if (!this.isOpen()) {
            this.refusedFor.clear();
        }

        this.isSent = this.isOpen() && method !== 'GET';
        this.stoodBefore = new Set(this.isSent ? sentencesIn(this.frameTarget).map(wordsOf).filter((words) => !this.refusedFor.has(words)) : []);
    }

    /** What a sent form was refused for as a whole, if it was: the sentence of a form (form/fields.html.twig) or of what took its place */
    refusal() {
        if (isPageAsBefore()) {
            return null;
        }

        const refusal = sentencesIn(this.frameTarget)
            .find((sentence) => sentence.closest('.modal-body') !== null && !this.stoodBefore.has(wordsOf(sentence))) ?? null;

        if (this.isSent && refusal !== null) {
            this.refusedFor.add(wordsOf(refusal));
        }

        return refusal;
    }

    focusDialog() {
        // The dialog itself (tabindex="-1", labelled by the title) - screen readers announce it,
        // the next Tab reaches the close button. Open before its words were there: the title says them now
        const title = this.titleSpeaks ? this.frameTarget.querySelector('.modal-title') : null;

        if (title !== null) {
            title.tabIndex = -1;
        }

        giveFocus(title ?? this.element);
    }

    findTrigger() {
        if (this.lastClicked && this.lastClicked.isConnected && Date.now() - this.lastClickedAt < TRIGGER_CLICK_WINDOW_MS) {
            return this.lastClicked;
        }

        const active = document.activeElement;
        return active && active !== document.body && !this.element.contains(active) ? active : null;
    }

    visitFrameUrl() {
        // Turbo sets src to the requested URL (or the redirect target)
        const url = this.frameTarget.src;
        this.trigger = null;
        this.close();

        if (!url) {
            return;
        }

        if (window.Turbo) {
            window.Turbo.visit(url);
        } else {
            window.location.assign(url);
        }
    }
}
