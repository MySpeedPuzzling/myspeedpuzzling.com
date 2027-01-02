import { Controller } from '@hotwired/stimulus';
import { afterClosing } from '../after_closing.js';
import { Turn } from '../after_turn.js';
import { giveFocus } from '../give_focus.js';
import { SheetPull, SLIDE_MS, isPageAsBefore, isStill, settleHeight, sheetHandle } from '../sheet_pull.js';

/**
 * The player's card (docs/features/players-page/README.md "The player card") and the puzzle's (docs/features/puzzle-card.md
 * "The tap"). Sits once on <body>; a tap on an element with the attribute of one of the KINDS (its address; only Twig functions -
 * player_card(), puzzle_card() … - write it) opens that card instead of following the link to the page.
 * One listener for the whole page: rows a Live Component draws again need nothing.
 *   - from 576 px up a popover next to the person or the puzzle's name, kept inside the viewport,
 *   - below that a full-width bottom sheet over a scrim.
 * One card at a time, loaded into <turbo-frame id="player-card"> or "puzzle-card" (KINDS). Closes on × (inside the card,
 * data-players-card-close), Escape, the scrim, a tap outside or - the sheet - a pull down (sheet_pull.js); focus moves into
 * the card and back to what was tapped. In the apps the sheet has a handle and no ×, and it goes down however it is closed.
 * Ctrl/Cmd/Shift/Alt-click and the middle button keep opening the page in a new tab, and a click inside something that lies
 * over the page (IGNORED) follows the link - the card would open under it.
 *
 * The layer lives on <body> (no ancestor can clip or transform it) and goes with the page on a Turbo visit. Motion is
 * CSS only and switched off under prefers-reduced-motion (assets/styles/players/_card.scss).
 */
// `name`: the id of the card's heading; `waiting`: the <template> of what stands in the card until it is there
const PLAYER = { attribute: 'data-player-card', frame: 'player-card', name: 'players-card-name', waiting: 'player-card-waiting' };
const PUZZLE = { attribute: 'data-opens-puzzle-card', frame: 'puzzle-card', name: 'puzzle-card-name', waiting: 'puzzle-card-waiting' };
// The line under a profile's tabs (docs/features/player-header.md): the details of the tier or the place, under what was tapped
const STANDING = { attribute: 'data-standing-card', frame: 'player-card', name: 'players-card-name', waiting: 'standing-card-waiting' };
const KINDS = [PLAYER, PUZZLE, STANDING];
const OPENS = KINDS.map(({ attribute }) => `[${attribute}]`).join(', ');
// One puzzle's row: its picture and its name open the same card, which stands beside the name
// - the nearest one: a card of Home's feed may hold the rows of an opened group and a busy player's covers (no name: beside the cover)
const ROW = '.puzzle-row, .result-row, .times-row, .cmp-puzzle, .hf-compact, .hf-thumb, .hf-card, .community-today-solve, .round-puzzle, .lg-puzzle, .pstats-best';
const ROW_NAME = '.puzzle-row-name, .ps-puzzle-name, .times-puzzle-name, .cmp-puzzle__name, .hf-compact-puzzle, .hf-puzzle-name, .hf-card .name-link, .community-today-puzzle, .lg-puzzle-name, .pstats-best__name';
// From this many letters on the name on the card is a size smaller (templates/puzzle/_card.html.twig)
const LONG_NAME = 33;
// The big picture (photo_viewer_controller.js) lies over the card: a tap or a key there is its own
const VIEWER = '.lg-container';
// No card over a modal, a menu, the search or the card itself: a link there goes to the page
const IGNORED = '.modal, .offcanvas, dialog, .dropdown-menu, .global-search, .ss-overlay, .players-card-layer';
// Something over the page opened or closed: Android's Back closes it first (native_overlay_controller.js)
const CHANGED_EVENT = 'msp:overlay-changed';
const POPOVER_MEDIA = '(min-width: 576px)';
// Distance to the person and to the viewport's edges, px
const GAP = 8;
const EDGE = 12;
// The popover starts this far into a person row - right of the avatar and the name, not at the row's far end
const NAME_WIDTH = 220;
// As large as the picture on the puzzle's card may be (_puzzle-card.scss)
const PICTURE_WIDTH = 72;
const PICTURE_HEIGHT = 66;
// What a list shows for a puzzle without a picture (LazyImageTwigExtension)
const NO_PICTURE = '/placeholder-puzzle.jpg';
// The puzzle in the address of "Add a solve" on the waiting card (templates/puzzle/_card_waiting.html.twig)
const NO_PUZZLE = '00000000-0000-0000-0000-000000000000';
// The row whose card is open (_puzzle-card.scss: seen where the card is a popover beside it)
const ROW_IS_OPEN = 'is-on-its-card';
const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

export default class extends Controller {
    connect() {
        this.layer = null;
        this.dialog = null;
        this.frame = null;
        this.anchor = null;
        this.url = null;
        this.kind = PLAYER;
        this.offset = null;
        this.openingEvent = null;
        this.focusOnLoad = false;
        this.scrollFrame = null;
        this.turn = null;
        this.pull = null;
        this.leaving = null;
        this.row = null;
        this.media = window.matchMedia(POPOVER_MEDIA);

        this.onTap = this.onTap.bind(this);
        this.onDocumentClick = this.onDocumentClick.bind(this);
        this.onKeydown = this.onKeydown.bind(this);
        this.onViewportChange = this.onViewportChange.bind(this);
        this.onScroll = this.onScroll.bind(this);
        this.onBeforeRender = this.onBeforeRender.bind(this);
        this.onFrameLoad = this.onFrameLoad.bind(this);
        this.onFrameMissing = this.onFrameMissing.bind(this);
        this.onViewerClosed = this.onViewerClosed.bind(this);

        // Back may bring a copy of the page that was taken with a card open
        this.element.querySelectorAll(':scope > .players-card-layer').forEach((layer) => layer.remove());
        this.element.addEventListener('click', this.onTap);
    }

    disconnect() {
        this.element.removeEventListener('click', this.onTap);
        this.close({ restoreFocus: false, slides: false });
        this.layer?.remove();
        this.layer = null;
        this.dialog = null;
        this.pull = null;
    }

    onTap(event) {
        const anchor = event.target instanceof Element ? event.target.closest(OPENS) : null;

        // Answered by somebody else already, or a new tab or window: the browser follows the link
        if (anchor === null || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        const kind = KINDS.find(({ attribute }) => anchor.hasAttribute(attribute));
        const url = anchor.getAttribute(kind.attribute);

        if (!url || event.target.closest(IGNORED) !== null) {
            return;
        }

        // The pages of online events stay as they are until March 2027, and a page without the waiting card opens none
        if (kind === PUZZLE && (document.body.classList.contains('links-as-before') || document.getElementById(PUZZLE.waiting) === null)) {
            return;
        }

        event.preventDefault();

        // The same person or puzzle again closes the card
        if (this.isOpen() && this.isSame(anchor, url)) {
            this.close();
            return;
        }

        this.openingEvent = event;
        this.show(anchor, url, kind);
    }

    isSame(anchor, url) {
        const current = this.currentAnchor();
        const row = anchor.closest(ROW);

        return current === anchor || (current !== null && url === this.url && row !== null && row === current.closest(ROW));
    }

    show(anchor, url, kind) {
        const wasOpen = this.isOpen();

        this.ensureLayer();

        // The one before still goes down: gone, so this one comes up from below again
        if (this.leaving !== null) {
            this.putAway();
            void this.layer.offsetWidth;
        }

        this.pull.reset();
        this.anchor = anchor;
        this.url = url;
        this.kind = kind;
        this.dialog.setAttribute('aria-labelledby', kind.name);
        this.applyMode();
        this.markRow(kind === PUZZLE ? anchor.closest(ROW) : null);

        // A fresh frame per card: nothing of the previous person stays on screen while the next one loads
        this.removeFrame();
        const frame = document.createElement('turbo-frame');
        frame.id = kind.frame;
        frame.className = 'players-card-frame ls-now';
        frame.classList.toggle('is-rating', anchor.hasAttribute('data-rating-card'));
        // A load that takes long or fails says so with "Try again" (loading_place_controller.js)
        frame.setAttribute('data-controller', 'loading-place');
        frame.append(document.getElementById(kind.waiting).content.cloneNode(true));
        frame.addEventListener('turbo:before-frame-render', this.onBeforeRender);
        frame.addEventListener('turbo:frame-load', this.onFrameLoad);
        frame.addEventListener('turbo:frame-missing', this.onFrameMissing);
        this.dialog.appendChild(frame);
        this.frame = frame;

        if (kind === PUZZLE) {
            this.fillFromTheRow(anchor);
        }

        this.focusOnLoad = true;
        frame.setAttribute('src', url);

        this.layer.hidden = false;
        // Not before: nothing scrolls while it is hidden, and the browser gives it back the place of the card before
        this.dialog.scrollTop = 0;
        this.place();

        if (!wasOpen) {
            // The page may grow after the turn's last scroll
            this.turn = new Turn({ grows: () => this.isOpen() && this.place() });
            document.addEventListener('click', this.onDocumentClick);
            document.addEventListener('keydown', this.onKeydown);
            window.addEventListener('resize', this.onViewportChange);
            // Turned: WebKit often sends `resize` before a media query has its new answer, and no other one after it
            this.media.addEventListener?.('change', this.onViewportChange);
            window.addEventListener('scroll', this.onScroll, { passive: true, capture: true });
            document.dispatchEvent(new CustomEvent(CHANGED_EVENT));
        }
    }

    /** What the row knows of the puzzle stands on its card at once, and the card has its height before it is there */
    fillFromTheRow(anchor) {
        const part = (name) => this.frame.querySelector(`[data-waiting-${name}]`);
        const { cardName, cardFacts, cardBox } = anchor.dataset;
        const picture = this.pictureBeside(anchor);
        const box = part('box');

        part('name').textContent = cardName;
        part('name').closest('h2').classList.toggle('is-long', [...cardName].length >= LONG_NAME);
        part('facts').textContent = cardFacts;

        // Only one the browser has already: a new one would come later than the card. A puzzle without one has the icon there
        if (picture?.complete && picture.naturalWidth > 0 && !picture.src.endsWith(NO_PICTURE)) {
            const copy = document.createElement('img');
            const scale = Math.min(PICTURE_WIDTH / picture.naturalWidth, PICTURE_HEIGHT / picture.naturalHeight);
            copy.alt = '';
            copy.width = Math.round(picture.naturalWidth * scale);
            copy.height = Math.round(picture.naturalHeight * scale);
            copy.src = picture.currentSrc || picture.src;
            part('picture').classList.remove('is-empty');
            part('picture').append(copy);
        }

        // A guest has none
        if (box !== null) {
            if (cardBox === 'none') {
                box.remove();
                part('numbers').classList.add('is-empty');
            } else if (cardBox === 'under') {
                part('numbers').after(box);
            } else {
                box.classList.toggle('has-two-lines', cardBox === 'two');
            }
        }

        this.frame.querySelectorAll('[data-puzzle-card-add]').forEach((link) => {
            link.setAttribute('href', link.dataset.puzzleCardAdd.replace(NO_PUZZLE, this.url.split('/').pop()));
        });
        this.keepTheRowsAddress(anchor);
        this.leavesInFull();
    }

    // In what was tapped, else the row's: a link too, or lying under the name's link (puzzle/_row_compact.html.twig)
    pictureBeside(anchor) {
        return anchor.querySelector('img') ?? anchor.closest(ROW)?.querySelector(`[${PUZZLE.attribute}] img, .puzzle-row-picture img`);
    }

    markRow(row) {
        this.row?.classList.remove(ROW_IS_OPEN);
        this.row = row;
        row?.classList.add(ROW_IS_OPEN);
    }

    /** The row's link may name a tab of the puzzle's page (Pair, Team): so do the ways to it from the card */
    keepTheRowsAddress(anchor) {
        const address = anchor?.getAttribute('href');

        if (this.kind === PUZZLE && address) {
            this.frame?.querySelectorAll('[data-puzzle-card-page]').forEach((link) => link.setAttribute('href', address));
        }
    }

    /**
     * What was tapped. A list drawn again meanwhile (a Live Component) has another element for it
     */
    currentAnchor() {
        if (this.anchor !== null && !this.anchor.isConnected) {
            this.anchor = [...document.querySelectorAll(`[${this.kind.attribute}="${CSS.escape(this.url)}"]`)]
                .find((element) => element.getClientRects().length > 0) ?? this.anchor;
        }

        return this.anchor !== null && this.anchor.isConnected ? this.anchor : null;
    }

    /** `slides`: the sheet goes down first - always after a pull, in the apps however it is closed (movesAsASheet()) */
    close({ restoreFocus = true, slides = this.movesAsASheet() } = {}) {
        // Not isOpen(): a layer that went away with its page still has its listeners
        if (this.layer === null || this.layer.hidden) {
            return;
        }

        const goesDown = slides && this.layer.isConnected && this.isSheet() && !isStill();

        if (this.leaving !== null) {
            if (!goesDown) {
                this.putAway();
            }

            return;
        }

        // Closed for everybody from here on; only the eyes still see it go
        if (goesDown) {
            this.layer.classList.add('is-leaving');
            this.leaving = afterClosing(() => this.putAway(), SLIDE_MS);
        } else {
            this.putAway();
        }

        this.turn.stop();
        document.removeEventListener('click', this.onDocumentClick);
        document.removeEventListener('keydown', this.onKeydown);
        window.removeEventListener('resize', this.onViewportChange);
        this.media.removeEventListener?.('change', this.onViewportChange);
        window.removeEventListener('scroll', this.onScroll, { capture: true });

        if (this.scrollFrame !== null) {
            cancelAnimationFrame(this.scrollFrame);
            this.scrollFrame = null;
        }

        const anchor = this.currentAnchor();
        this.markRow(null);
        this.anchor = null;
        this.offset = null;
        this.openingEvent = null;

        if (restoreFocus) {
            giveFocus(anchor);
        }

        document.dispatchEvent(new CustomEvent(CHANGED_EVENT));
    }

    putAway() {
        const wasLeaving = this.leaving !== null;
        this.leaving?.();
        this.leaving = null;
        this.layer.hidden = true;
        this.layer.classList.remove('is-leaving');
        this.pull.reset();
        this.removeFrame();

        if (wasLeaving) {
            document.dispatchEvent(new CustomEvent(CHANGED_EVENT));
        }
    }

    isOpen() {
        return this.layer !== null && this.layer.isConnected && this.layer.hidden === false && this.leaving === null;
    }

    ensureLayer() {
        if (this.layer !== null && this.layer.isConnected) {
            return;
        }

        // A page refreshed in place throws away what the server did not send - the layer too, open or not
        this.close({ restoreFocus: false, slides: false });

        const layer = document.createElement('div');
        layer.className = 'players-card-layer';
        layer.hidden = true;
        // Favorite and Compare answer into the card also on a page that switched Turbo off (base.html.twig `no_analytics`)
        layer.setAttribute('data-turbo', 'true');

        const scrim = document.createElement('div');
        scrim.className = 'players-card-scrim';
        scrim.setAttribute('data-players-card-close', '');

        // Named by the card's heading (show())
        const dialog = document.createElement('div');
        dialog.className = 'players-card-dialog';
        dialog.setAttribute('role', 'dialog');
        dialog.tabIndex = -1;
        // It does not bubble
        dialog.addEventListener('lgAfterClose', this.onViewerClosed, true);

        // The apps: the handle, the first stop of a screen reader too
        const handle = sheetHandle();

        if (handle !== null) {
            handle.setAttribute('data-players-card-close', '');
            dialog.append(handle);
            // Android: a pull on the sheet never loads the page behind it again
            dialog.setAttribute('data-native-prevent-pull-to-refresh', '');
        }

        layer.append(scrim, dialog);
        document.body.appendChild(layer);

        this.layer = layer;
        this.dialog = dialog;
        this.pull = new SheetPull(dialog, {
            active: () => this.isOpen() && this.isSheet(),
            close: () => this.close({ slides: true }),
            dim: () => scrim,
        });
    }

    removeFrame() {
        if (this.frame === null) {
            return;
        }

        this.frame.removeEventListener('turbo:before-frame-render', this.onBeforeRender);
        this.frame.removeEventListener('turbo:frame-load', this.onFrameLoad);
        this.frame.removeEventListener('turbo:frame-missing', this.onFrameMissing);
        this.frame.remove();
        this.frame = null;
    }

    /** In the apps, but not yet on the pages of online events: there only a pull moves it */
    movesAsASheet() {
        return window.isNativeApp === true && !isPageAsBefore();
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

        const person = this.standsBeside();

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

        // The line on a profile: beside the tapped part it would lie over the others
        const standsUnder = this.kind === STANDING;
        let left = anchor.left + Math.min(anchor.width, NAME_WIDTH) + GAP;
        let top = anchor.top - 2 * GAP;

        if (standsUnder || !fitsRight(left)) {
            left = anchor.left - width - GAP;

            if (standsUnder || left < EDGE) {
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

    // A puzzle's card stands beside its name also when the picture was tapped, so it never moves between the two
    standsBeside() {
        const anchor = this.currentAnchor();

        return (this.kind === PUZZLE ? anchor?.closest(ROW)?.querySelector(ROW_NAME) : null) ?? anchor;
    }

    // The popover is position: fixed - it follows the person while the page scrolls, out of the window too. Only what WebKit still
    // scrolls after a turn places it anew, inside the window: where the person stood at `resize` was only on the way
    onScroll() {
        if (this.offset === null || this.scrollFrame !== null || this.currentAnchor() === null) {
            return;
        }

        // Asked now: a finger may come before the frame, and the card would go by the offset of an earlier place
        const turns = this.turn.goesOn();

        this.scrollFrame = requestAnimationFrame(() => {
            this.scrollFrame = null;

            const person = this.standsBeside();

            if (this.offset === null || person === null) {
                return;
            }

            if (turns) {
                this.place();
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

        this.turn.goesOn();
        this.applyMode();
        this.place();
    }

    /** In the apps the sheet goes from the height of the grey shapes to that of the card, a line more or less, without a jump */
    onBeforeRender(event) {
        if (event.target !== this.frame || !this.movesAsASheet() || !this.isSheet()) {
            return;
        }

        const { render } = event.detail;
        event.detail.render = (current, next) => {
            const before = this.dialog.offsetHeight;
            render(current, next);
            settleHeight(this.dialog, before);
        };
    }

    onFrameLoad() {
        this.leavesInFull();
        this.keepTheRowsAddress(this.currentAnchor());

        // The loaded card is taller or shorter than the placeholder - keep it inside the viewport
        this.place();

        // Into the card once it has its name; after Favorite / Compare the pressed button is gone - stay in the card
        if (this.focusOnLoad || !this.dialog.contains(document.activeElement)) {
            this.focusOnLoad = false;
            giveFocus(this.dialog);
        }
    }

    // A Favorite / Compare answer that is not the card (e.g. the full comparison to swap someone out): a full visit.
    // The card itself did not come: an error page is no place to land on, "Try again" stands in the card instead
    onFrameMissing(event) {
        if (this.focusOnLoad && !event.detail.response.redirected) {
            return;
        }

        event.preventDefault();
        this.close({ restoreFocus: false, slides: false });

        if (this.turboIsOff()) {
            window.location.assign(event.detail.response.url);
            return;
        }

        event.detail.visit(event.detail.response);
    }

    // A page that wants no Turbo visit from it still gets none: the ways out of the card load the next page in full
    leavesInFull() {
        if (this.turboIsOff()) {
            this.dialog.querySelectorAll('a[data-turbo-frame="_top"]').forEach((link) => link.setAttribute('data-turbo', 'false'));
        }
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

        // Inside the card - also what its own tap has replaced meanwhile ("Try again") -, or in the members modal or the big
        // picture the card opened on top of itself. The viewer is closed already when the tap that closes it comes by here
        if (event.composedPath().includes(this.dialog) || target.closest(`.modal, ${VIEWER}`)) {
            return;
        }

        this.close({ restoreFocus: false });
    }

    onKeydown(event) {
        if (!this.isOpen()) {
            return;
        }

        // The members modal or the big picture over the card closes first
        if (document.querySelector('.modal.show') || document.documentElement.classList.contains('lg-on')) {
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

    // The big picture is closed: back to the one on the card
    onViewerClosed(event) {
        if (this.isOpen()) {
            giveFocus(event.target.querySelector('a[data-photo-viewer-target="item"]'));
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
