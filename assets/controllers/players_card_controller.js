import { Controller } from '@hotwired/stimulus';

/**
 * The player card (docs/features/players-page/README.md "The player card"). Sits once on <body>; a tap on an element with
 * `data-player-card` (its address; only the Twig function player_card() writes it) opens that person's card instead of
 * following the link to the profile. One listener for the whole page: rows a Live Component draws again need nothing.
 *   - from 576 px up a popover next to the person, kept inside the viewport,
 *   - below that a full-width bottom sheet over a scrim.
 * One card at a time, loaded into <turbo-frame id="player-card"> (PlayerCardController). Closes on × (inside the card,
 * data-players-card-close), Escape, the scrim, a tap outside or - the sheet - a swipe down; focus moves into the card and
 * back to the person. In the apps the sheet has a handle and no ×.
 * Ctrl/Cmd/Shift/Alt-click and the middle button keep opening the profile in a new tab, and so does a click inside
 * something that lies over the page (IGNORED) - the card would open under it.
 *
 * The layer lives on <body> (no ancestor can clip or transform it) and goes with the page on a Turbo visit. Motion is
 * CSS only and switched off under prefers-reduced-motion (assets/styles/players/_card.scss).
 */
const FRAME_ID = 'player-card';
// No card over a modal, a menu, the search or the card itself: a link there goes to the profile
const IGNORED = '.modal, .offcanvas, dialog, .dropdown-menu, .global-search, .ss-overlay, .players-card-layer';
// Something over the page opened or closed: Android's Back closes it first (native_overlay_controller.js)
const CHANGED_EVENT = 'msp:overlay-changed';
const POPOVER_MEDIA = '(min-width: 576px)';
// Distance to the person and to the viewport's edges, px
const GAP = 8;
const EDGE = 12;
// The popover starts this far into a person row - right of the avatar and the name, not at the row's far end
const NAME_WIDTH = 220;
// The sheet: a pull this far (px), or a flick this fast (px/ms) after at least FLICK_MIN px, closes it - the same as the
// achievement sheet (achievement_sheet_controller.js). The finger moves SLOP px down before it drags the sheet
const CLOSE_DISTANCE = 96;
const FLICK_VELOCITY = 0.6;
const FLICK_MIN = 24;
const SLOP = 8;
const SLIDE_MS = 180;
const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

export default class extends Controller {
    connect() {
        this.layer = null;
        this.dialog = null;
        this.frame = null;
        this.anchor = null;
        this.url = null;
        this.offset = null;
        this.openingEvent = null;
        this.focusOnLoad = false;
        this.scrollFrame = null;
        this.drag = null;
        this.slideTimer = null;
        this.media = window.matchMedia(POPOVER_MEDIA);

        this.onTap = this.onTap.bind(this);
        this.onDocumentClick = this.onDocumentClick.bind(this);
        this.onKeydown = this.onKeydown.bind(this);
        this.onViewportChange = this.onViewportChange.bind(this);
        this.onScroll = this.onScroll.bind(this);
        this.onFrameLoad = this.onFrameLoad.bind(this);
        this.onFrameMissing = this.onFrameMissing.bind(this);
        this.onTouchStart = this.onTouchStart.bind(this);
        this.onTouchMove = this.onTouchMove.bind(this);
        this.onTouchEnd = this.onTouchEnd.bind(this);
        this.onTouchCancel = this.onTouchCancel.bind(this);

        // Back may bring a copy of the page that was taken with a card open
        this.element.querySelectorAll(':scope > .players-card-layer').forEach((layer) => layer.remove());
        this.element.addEventListener('click', this.onTap);
    }

    disconnect() {
        this.element.removeEventListener('click', this.onTap);
        this.close({ restoreFocus: false });
        this.layer?.remove();
        this.layer = null;
        this.dialog = null;
    }

    onTap(event) {
        const anchor = event.target instanceof Element ? event.target.closest('[data-player-card]') : null;

        // Answered by somebody else already, or a new tab or window: the browser follows the link to the profile
        if (anchor === null || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        const url = anchor.getAttribute('data-player-card');

        if (!url || event.target.closest(IGNORED) !== null) {
            return;
        }

        event.preventDefault();

        // The same person again closes their card
        if (this.isOpen() && this.currentAnchor() === anchor) {
            this.close();
            return;
        }

        this.openingEvent = event;
        this.show(anchor, url);
    }

    show(anchor, url) {
        const wasOpen = this.isOpen();

        this.ensureLayer();
        this.resetDrag();
        this.dialog.scrollTop = 0;
        this.anchor = anchor;
        this.url = url;
        this.applyMode();

        // A fresh frame per card: nothing of the previous person stays on screen while the next one loads
        this.removeFrame();
        const frame = document.createElement('turbo-frame');
        frame.id = FRAME_ID;
        frame.className = 'players-card-frame ls-now';
        // A load that takes long or fails says so with "Try again" (loading_place_controller.js)
        frame.setAttribute('data-controller', 'loading-place');
        frame.append(document.getElementById('player-card-waiting').content.cloneNode(true));
        frame.addEventListener('turbo:frame-load', this.onFrameLoad);
        frame.addEventListener('turbo:frame-missing', this.onFrameMissing);
        this.dialog.appendChild(frame);
        this.frame = frame;
        this.focusOnLoad = true;
        frame.setAttribute('src', url);

        this.layer.hidden = false;
        this.place();

        if (!wasOpen) {
            document.addEventListener('click', this.onDocumentClick);
            document.addEventListener('keydown', this.onKeydown);
            window.addEventListener('resize', this.onViewportChange);
            window.addEventListener('scroll', this.onScroll, { passive: true, capture: true });
            document.dispatchEvent(new CustomEvent(CHANGED_EVENT));
        }
    }

    /**
     * The person the card belongs to. A list drawn again meanwhile (a Live Component) has another element for them
     */
    currentAnchor() {
        if (this.anchor !== null && !this.anchor.isConnected) {
            this.anchor = [...document.querySelectorAll(`[data-player-card="${CSS.escape(this.url)}"]`)]
                .find((element) => element.getClientRects().length > 0) ?? this.anchor;
        }

        return this.anchor !== null && this.anchor.isConnected ? this.anchor : null;
    }

    close({ restoreFocus = true } = {}) {
        // Not isOpen(): a layer that went away with its page still has its listeners
        if (this.layer === null || this.layer.hidden) {
            return;
        }

        this.layer.hidden = true;
        this.resetDrag();
        this.removeFrame();

        document.removeEventListener('click', this.onDocumentClick);
        document.removeEventListener('keydown', this.onKeydown);
        window.removeEventListener('resize', this.onViewportChange);
        window.removeEventListener('scroll', this.onScroll, { capture: true });

        if (this.scrollFrame !== null) {
            cancelAnimationFrame(this.scrollFrame);
            this.scrollFrame = null;
        }

        const anchor = this.currentAnchor();
        this.anchor = null;
        this.offset = null;
        this.openingEvent = null;

        if (restoreFocus) {
            anchor?.focus({ preventScroll: true });
        }

        document.dispatchEvent(new CustomEvent(CHANGED_EVENT));
    }

    isOpen() {
        return this.layer !== null && this.layer.isConnected && this.layer.hidden === false;
    }

    ensureLayer() {
        if (this.layer !== null && this.layer.isConnected) {
            return;
        }

        // A page refreshed in place throws away what the server did not send - the layer too, open or not
        this.close({ restoreFocus: false });

        const layer = document.createElement('div');
        layer.className = 'players-card-layer';
        layer.hidden = true;
        // Favorite and Compare answer into the card also on a page that switched Turbo off (base.html.twig `no_analytics`)
        layer.setAttribute('data-turbo', 'true');

        const scrim = document.createElement('div');
        scrim.className = 'players-card-scrim';
        scrim.setAttribute('data-players-card-close', '');

        // Named by the card's heading (templates/players/_card.html.twig) once it has loaded
        const dialog = document.createElement('div');
        dialog.className = 'players-card-dialog';
        dialog.setAttribute('role', 'dialog');
        dialog.setAttribute('aria-labelledby', 'players-card-name');
        dialog.tabIndex = -1;
        dialog.addEventListener('touchstart', this.onTouchStart, { passive: true });
        dialog.addEventListener('touchmove', this.onTouchMove, { passive: false });
        dialog.addEventListener('touchend', this.onTouchEnd);
        dialog.addEventListener('touchcancel', this.onTouchCancel);

        layer.append(scrim, dialog);
        document.body.appendChild(layer);

        this.layer = layer;
        this.dialog = dialog;
    }

    removeFrame() {
        if (this.frame === null) {
            return;
        }

        this.frame.removeEventListener('turbo:frame-load', this.onFrameLoad);
        this.frame.removeEventListener('turbo:frame-missing', this.onFrameMissing);
        this.frame.remove();
        this.frame = null;
    }

    isSheet() {
        return this.media.matches === false;
    }

    applyMode() {
        const sheet = this.isSheet();
        this.layer.classList.toggle('is-sheet', sheet);
        this.dialog.setAttribute('aria-modal', sheet ? 'true' : 'false');
    }

    /**
     * Popover: beside the person (right of the name, else left of the row), else under or over them - always inside
     * the viewport. Remembered as an offset from the person, so the popover scrolls with them. The sheet is CSS.
     */
    place() {
        const style = this.dialog.style;

        if (this.isSheet()) {
            style.top = '';
            style.left = '';
            this.offset = null;
            return;
        }

        const person = this.currentAnchor();

        // Gone from the page: the card stays where it is
        if (person === null) {
            this.offset = null;
            return;
        }

        const anchor = person.getBoundingClientRect();
        const viewportWidth = document.documentElement.clientWidth;
        const viewportHeight = window.innerHeight;
        const width = this.dialog.offsetWidth;
        const height = this.dialog.offsetHeight;
        const fitsRight = (left) => left + width <= viewportWidth - EDGE;
        const clamp = (value, min, max) => Math.max(min, Math.min(value, max));

        let left = anchor.left + Math.min(anchor.width, NAME_WIDTH) + GAP;
        let top = anchor.top - 2 * GAP;

        if (!fitsRight(left)) {
            left = anchor.left - width - GAP;

            if (left < EDGE) {
                // No room on either side: under the person, or over them when that is where the room is
                left = anchor.left;
                top = anchor.bottom + GAP;

                if (top + height > viewportHeight - EDGE && anchor.top - GAP - height >= EDGE) {
                    top = anchor.top - GAP - height;
                }
            }
        }

        left = clamp(left, EDGE, Math.max(EDGE, viewportWidth - width - EDGE));
        top = clamp(top, EDGE, Math.max(EDGE, viewportHeight - height - EDGE));

        this.offset = { top: top - anchor.top, left: left - anchor.left };
        style.top = `${top}px`;
        style.left = `${left}px`;
    }

    // The popover is position: fixed - it follows the person while the page scrolls
    onScroll() {
        if (this.offset === null || this.scrollFrame !== null || this.currentAnchor() === null) {
            return;
        }

        this.scrollFrame = requestAnimationFrame(() => {
            this.scrollFrame = null;

            const person = this.currentAnchor();

            if (this.offset === null || person === null) {
                return;
            }

            const anchor = person.getBoundingClientRect();
            this.dialog.style.top = `${anchor.top + this.offset.top}px`;
            this.dialog.style.left = `${anchor.left + this.offset.left}px`;
        });
    }

    onViewportChange() {
        if (!this.isOpen()) {
            return;
        }

        this.applyMode();
        this.place();
    }

    onFrameLoad() {
        // A page that wants no Turbo visit from it still gets none: the ways out of the card load the next page in full
        if (this.turboIsOff()) {
            this.dialog.querySelectorAll('a[data-turbo-frame="_top"]').forEach((link) => link.setAttribute('data-turbo', 'false'));
        }

        // The loaded card is taller or shorter than the placeholder - keep it inside the viewport
        this.place();

        // Into the card once it has its name; after Favorite / Compare the pressed button is gone - stay in the card
        if (this.focusOnLoad || !this.dialog.contains(document.activeElement)) {
            this.focusOnLoad = false;
            this.dialog.focus({ preventScroll: true });
        }
    }

    // A Favorite / Compare answer that is not the card (e.g. the full comparison to swap someone out): a full visit.
    // The card itself did not come: an error page is no place to land on, "Try again" stands in the card instead
    onFrameMissing(event) {
        if (this.focusOnLoad && !event.detail.response.redirected) {
            return;
        }

        event.preventDefault();
        this.close({ restoreFocus: false });

        if (this.turboIsOff()) {
            window.location.assign(event.detail.response.url);
            return;
        }

        event.detail.visit(event.detail.response);
    }

    turboIsOff() {
        return document.body.getAttribute('data-turbo') === 'false';
    }

    onDocumentClick(event) {
        if (!this.isOpen() || event === this.openingEvent) {
            return;
        }

        const target = event.target;

        if (target.closest('[data-players-card-close]')) {
            this.close();
            return;
        }

        // Inside the card - also what its own tap has replaced meanwhile ("Try again") -, or in the members modal the card
        // opened on top of itself
        if (event.composedPath().includes(this.dialog) || target.closest('.modal')) {
            return;
        }

        this.close({ restoreFocus: false });
    }

    // ---- The sheet follows a finger that pulls it down while its content is at the top ----

    onTouchStart(event) {
        this.drag = this.isSheet() && event.touches.length === 1 && this.slideTimer === null
            ? { startX: event.touches[0].clientX, startY: event.touches[0].clientY, y: 0, lastY: 0, lastTime: 0, velocity: 0, moving: false }
            : null;
    }

    onTouchMove(event) {
        const drag = this.drag;

        if (drag === null || event.touches.length !== 1) {
            return;
        }

        const y = event.touches[0].clientY;

        if (!drag.moving) {
            const pull = y - drag.startY;

            // Up, sideways, or the content is not at its top: an ordinary scroll
            if (pull < 0 || this.dialog.scrollTop > 0 || Math.abs(event.touches[0].clientX - drag.startX) > Math.max(pull, SLOP)) {
                this.drag = null;
                return;
            }

            if (pull < SLOP) {
                return;
            }

            drag.moving = true;
            drag.startY = y;
            this.dialog.style.transition = 'none';
        } else if (event.timeStamp > drag.lastTime) {
            drag.velocity = (y - drag.lastY) / (event.timeStamp - drag.lastTime);
        }

        event.preventDefault();
        drag.y = Math.max(0, y - drag.startY);
        drag.lastY = y;
        drag.lastTime = event.timeStamp;
        this.dialog.style.transform = `translateY(${drag.y}px)`;
    }

    onTouchEnd() {
        const drag = this.drag;
        this.drag = null;

        if (drag === null || !drag.moving) {
            return;
        }

        const closes = drag.y > CLOSE_DISTANCE || (drag.velocity > FLICK_VELOCITY && drag.y > FLICK_MIN);
        const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        if (closes && still) {
            this.close();
            return;
        }

        this.dialog.style.transition = still ? 'none' : `transform ${SLIDE_MS}ms ease-out`;
        this.dialog.style.transform = closes ? 'translateY(100%)' : '';

        if (closes) {
            this.slideTimer = setTimeout(() => this.close(), SLIDE_MS);
        }
    }

    onTouchCancel() {
        this.resetDrag();
    }

    resetDrag() {
        clearTimeout(this.slideTimer);
        this.slideTimer = null;
        this.drag = null;

        if (this.dialog !== null) {
            this.dialog.style.transition = '';
            this.dialog.style.transform = '';
        }
    }

    onKeydown(event) {
        if (!this.isOpen()) {
            return;
        }

        // The members modal over the card closes first
        if (document.querySelector('.modal.show')) {
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            this.close();
            return;
        }

        if (event.key === 'Tab') {
            this.keepFocusInside(event);
        }
    }

    keepFocusInside(event) {
        const focusable = Array.from(this.dialog.querySelectorAll(FOCUSABLE))
            .filter((element) => element.getClientRects().length > 0);
        const active = document.activeElement;

        if (focusable.length === 0) {
            event.preventDefault();
            this.dialog.focus({ preventScroll: true });
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];

        if (!this.dialog.contains(active)) {
            event.preventDefault();
            first.focus();
        } else if (event.shiftKey && (active === first || active === this.dialog)) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && active === last) {
            event.preventDefault();
            first.focus();
        }
    }
}
