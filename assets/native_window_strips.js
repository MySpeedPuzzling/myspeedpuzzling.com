/**
 * The strips behind the iPhone app's glass bars dim and clear together with the page (iOS 26 and later;
 * docs/features/mobile-apps/native-chrome.md "The strips and the dim").
 *
 * WebKit gives a strip the colour of the topmost fixed box at the page's edge, and it looks only when a fixed box comes or
 * goes - never while one fades. So a box of ours lies at each edge, on top of the windows, and as long as a dim moves it is
 * replaced in every frame by one with the colour the page has in that frame. A mask hides the box itself: a transparent
 * colour, `opacity` or a clip would hide it from WebKit too (iOS 27.2). The boxes stand in a small shadow tree of a
 * popover, which lies above every window, <dialog> and list; a new child of <body> in every frame made the browser go through all `:has()` rules of the page (16 times the cost, measured).
 *
 * The colours are those the page has: in the dark look the ground of the page and of what stands at the lower edge is read, so
 * no dark colour is written here. In the light look both count as white, also on a grey page.
 *
 * On an iPad WebKit looks at the upper edge no more once a finger has touched the page (WebKit's `canSampleTopFixedContainerEdge()`;
 * the iPhone looks always), so the app paints that strip itself: every colour of the box at the top also goes to its message
 * handler `mspTopStrip` (apps 1.6.0, only on an iPad), and an empty word when the box is gone. For the same reason the page was
 * seen above its own small bar once that docks under the app's (compact_bar_controller.js), and above a player's header
 * (slim_header_controller.js) and Home's chips (`watchDockedRow`): as long as one stands there and nothing dims, the app hears its colour (`rest`). And above a photo at
 * full size: it hears that one's colour as it is seen, in every frame of its fade (`fade`).
 *
 * This only reads what is on the screen and never opens, closes or dims anything. Without it - an older iOS, an error -
 * the strips are as before: `.bottom-edge` (_window.scss) and WebKit's own choice at the top.
 */
import { DIM_AS_BEFORE } from './native_window_dim.js';
import { whenPageIsReplaced } from './page_replaced.js';
import { SHOWN_VIEWER } from './viewer_lock.js';

export const STRIPS = 'window-strips';

// What dims the page, each with its colour as `background-color`: that of a window, that of a sheet from the bottom (its ground
// is behind the menu at once), and that of the list behind ⋯, which lies above both
const WINDOW_DIM = '.modal-backdrop';
const BOOTSTRAPS_DIM = '.offcanvas-backdrop';
const SHEET_DIMS = [
    BOOTSTRAPS_DIM,
    '.multiscan-sheet-backdrop:not(.d-none)',
    '.players-card-layer.is-sheet:not([hidden]) > .players-card-scrim',
    '.ev-menu-layer.is-sheet:not([hidden]) > .ev-menu-scrim',
].join(', ');
const LIST_DIM = '.action-list-shade';
const DIMS = `${WINDOW_DIM}, ${SHEET_DIMS}, ${LIST_DIM}`;
// The sheet itself stands beside its dim, only Bootstrap's dim is a child of <body>
const SHEETS = ['.players-card-dialog', '.ev-menu-dialog', '.multiscan-sheet:not(.d-none)', '.action-list'].map((sheet) => `:scope > ${sheet}`).join(', ');
const BOOTSTRAPS_SHEET = ':is(.offcanvas, .offcanvas-lg):is(.showing, .show, .hiding)';
// In the browser's top layer, where nothing on <body> lies above it
const DIALOG = 'dialog.modal[open]';
// Above every window and with a `.bottom-edge` of its own colour: the photo viewer, a photo full size, the stage's question.
// While one is open the boxes are away, they would lie white above it
const OWN_COLOUR = 'html.lg-on, dialog[open]:not(.modal)';
// Of these the element with the ground. Only one that reaches the page's upper edge from side to side counts: a photo, not a question
const COVER = `${SHOWN_VIEWER} > .lg-backdrop, dialog[open]:not(.modal)`;
// A question inside a window brings its dim as a shadow, over that window too (_question.scss)
const QUESTION_INSIDE = '.modal .modal.show';
// From the bottom on a phone: the strip behind the menu goes on in the window's ground
const WINDOW = '.modal';
const NOT_FROM_THE_BOTTOM = '.modal-question';
const PHONE = '(max-width: 575.98px)';
// The page's own bar right under the app's, the element with its ground, and what says that it came or went. A page has one kind
const DOCKED_BAR = '.compact-bar.is-visible, .player-header--slim.is-stuck .player-slim, .hf-chips-bar.is-docked';
// Of a row that CSS alone keeps there (watchDockedRow). For this script only: no style knows it
const DOCKED = 'is-docked';
const BAR_CHANGED = 'msp:page-bar-changed';

// Only on a page under the bars (base.html.twig): one the app shows as its own sheet has none
const UNDER_THE_BARS = 'body > .bottom-edge';

const EVENTS = ['show.bs.modal', 'shown.bs.modal', 'hide.bs.modal', 'hidden.bs.modal', 'show.bs.offcanvas', 'hide.bs.offcanvas',
    'hidden.bs.offcanvas', 'msp:overlay-changed', 'toggle', 'close'];
// Of a dim or a window only: buttons and rows have them all the time
const MOTION = ['transitionrun', 'transitionend', 'animationstart', 'animationend'];
// So many frames without a change and nothing moves any more
const QUIET_FRAMES = 4;
// iOS 26 follows the strip's colour with the tint of its bar. The box at the top stays in the page's own colour until it has:
// taken away at once, the strip went grey once more. iOS 27 needs no wait, and there the page's content would come back late
const LEAVING_MS = 500;
const leavesAtOnce = (win) => win.CSS.supports('overflow-anchor', 'auto'); // 27.2 has it, 26.1 not
const WHITE = [255, 255, 255];
const isDark = ([red, green, blue]) => red * .299 + green * .587 + blue * .114 < 128;

/** `rgb()` / `rgba()` as [red, green, blue, alpha]; null for anything else */
export function colourOf(value) {
    const parts = /^rgba?\(([^)]+)\)$/.exec(value ?? '')?.[1].split(/[\s,/]+/).filter(Boolean).map(Number);

    return parts === undefined || parts.length < 3 || parts.some(Number.isNaN) ? null : [...parts.slice(0, 3), parts[3] ?? 1];
}

const inWords = (colour) => `rgb(${colour.map(Math.round).join(', ')})`;

/** `colour` laid over `under`, as opaque as its alpha times `opacity` */
export function over(under, [red, green, blue, alpha], opacity = 1) {
    const share = alpha * opacity;

    return [red, green, blue].map((channel, index) => under[index] * (1 - share) + channel * share);
}

// Of the features of WebKit 26 one it has had since then; the user agent has said "18" ever since
export const paintsStrips = (win = window) => win.nativePlatform === 'ios' && win.CSS?.supports?.('anchor-name', '--strip') === true;

export function installNativeWindowStrips(win = window) {
    if (!paintsStrips(win)) {
        return null;
    }

    const doc = win.document;
    const strips = new WindowStrips(win);
    EVENTS.forEach((type) => doc.addEventListener(type, strips.wake, true));
    MOTION.forEach((type) => doc.addEventListener(type, strips.moved, true));
    // A copy of the page is made, another page comes, this one goes: never a box left behind
    doc.addEventListener('turbo:before-cache', strips.drop);
    whenPageIsReplaced(doc, strips.drop);
    win.addEventListener('pagehide', strips.drop);
    // The app was away in the middle of it: as the page is now
    doc.addEventListener('visibilitychange', () => (doc.visibilityState === 'visible' ? strips.wake() : strips.pause()));
    // The phone turns dark in the evening, with a window open
    win.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', strips.turned);

    if (strips.appListens()) {
        doc.addEventListener(BAR_CHANGED, strips.turned);
        // A page that goes takes its open photo along, and nothing else tells of it
        doc.addEventListener('turbo:render', strips.rest);
        strips.listen();
    }

    return strips;
}

// Only an iPad's app has it
const appListens = (win) => win.webkit?.messageHandlers?.mspTopStrip !== undefined;

/**
 * A `position: sticky` row whose script does not know when it stands at the page's upper edge. Silent everywhere but in an iPad's
 * app. The line it has to touch is a thousandth of the window, so a turned iPad needs no new one. Returns what ends it.
 */
export function watchDockedRow(row, win = window) {
    if (row === null || !appListens(win)) {
        return () => {};
    }

    const isDocked = () => row.classList.contains(DOCKED);
    const say = () => win.document.dispatchEvent(new win.CustomEvent(BAR_CHANGED));
    const observer = new win.IntersectionObserver((entries) => {
        const { isIntersecting } = entries[entries.length - 1];

        if (isIntersecting !== isDocked()) {
            row.classList.toggle(DOCKED, isIntersecting);
            say();
        }
    }, { rootMargin: '0px 0px -99.9% 0px' });

    observer.observe(row);

    // A page kept for Back brings the class along
    if (isDocked()) {
        say();
    }

    return () => {
        observer.disconnect();

        // The row has left the page already
        if (isDocked()) {
            say();
        }
    };
}

export class WindowStrips {
    constructor(win) {
        this.win = win;
        this.doc = win.document;
        this.host = null;
        this.under = null;
        this.shown = '';
        this.quiet = 0;
        this.frame = null;
        this.leaving = null;
        this.page = null;
        // What goes another way than its own close - taken out by a stream or a re-render. Watches only while something dims
        this.watcher = new win.MutationObserver(() => this.wake());
        this.watching = false;
        // The last word the app heard
        this.told = '';
        // What lies over the page with a colour of its own (COVER). It says so on <html> or by its `open`, then by its opacity
        this.cover = null;
        this.covers = new win.MutationObserver(() => this.rest());
        this.fading = null;
        this.opacity = '';
        this.still = 0;
    }

    wake = () => {
        this.quiet = 0;

        if (this.frame === null && (this.host !== null || this.isDimmed())) {
            this.frame = this.win.requestAnimationFrame(this.step);
        }
    };

    moved = (event) => {
        if (event.target instanceof this.win.Element && event.target.matches(`${DIMS}, ${WINDOW}`)) {
            this.wake();
        }
    };

    /** The page has another colour at its upper edge: another look, or its bar came or went */
    turned = () => {
        this.page = null;
        this.wake();
        this.rest();
    };

    /** What an iPad's app hears while nothing dims; a dim's own colours are told as they are painted (put) */
    rest = () => {
        if (!this.appListens()) {
            return;
        }

        this.tellWhatIsSeen();

        if (this.cover !== null) {
            this.still = 0;
            this.fading ??= this.win.requestAnimationFrame(this.fade);
        }
    };

    /** A photo comes and goes in a fade, and the strip above it with it. Nothing runs once it stands still */
    fade = () => {
        this.fading = null;
        this.tellWhatIsSeen();
        // Not the colour: between black and a dark page it stays the same for many frames
        const opacity = this.cover === null ? '' : this.win.getComputedStyle(this.cover).opacity;
        this.still = opacity === this.opacity ? this.still + 1 : 0;
        this.opacity = opacity;

        if (this.cover !== null && this.still < QUIET_FRAMES) {
            this.fading = this.win.requestAnimationFrame(this.fade);
        }
    };

    tellWhatIsSeen() {
        const before = this.cover;
        this.cover = this.coverOverThePage();

        if (this.cover !== before) {
            this.listen();
        }

        if (this.cover !== null) {
            const colour = inWords(this.coveredTop());

            if (colour !== this.told) {
                this.tellTheApp(colour);
            }
        } else if (this.host !== null || this.isDimmed()) {
            // The window under a photo is seen again: its dim was painted while the photo still faded
            if (before !== null) {
                this.page ??= this.colourAtTheTop();
                this.tellTheApp(inWords(this.colours().top));
            }
        } else {
            if (before !== null) {
                this.page = null;
            }

            const colour = this.atRest();

            if (colour !== '' || this.told !== '') {
                this.tellTheApp(colour);
            }
        }
    }

    /** Two attributes that seldom change, and while a photo lies there its own: a finger that pulls it away sets its opacity */
    listen() {
        this.covers.disconnect();
        this.covers.observe(this.doc, { subtree: true, attributes: true, attributeFilter: ['open'] });
        this.covers.observe(this.doc.documentElement, { attributes: true, attributeFilter: ['class'] });

        if (this.cover !== null) {
            this.covers.observe(this.cover, { attributes: true, attributeFilter: ['class', 'style'] });
        }
    }

    coverOverThePage() {
        if (this.doc.querySelector(UNDER_THE_BARS) === null || this.doc.documentElement.classList.contains(DIM_AS_BEFORE)) {
            return null;
        }

        const cover = this.all(COVER).pop() ?? null;

        if (cover === null) {
            return null;
        }

        const { top, width } = cover.getBoundingClientRect();
        const { backgroundColor, opacity } = this.win.getComputedStyle(cover);

        if (top > 4 || width < this.win.innerWidth * .9 || (colourOf(backgroundColor)?.[3] ?? 0) === 0) {
            return null;
        }

        // Closed and faded out it stays in the page for a moment
        return Number(opacity) === 0 && this.doc.querySelector(OWN_COLOUR) === null ? null : cover;
    }

    /** The colour at the upper edge in this frame: the cover's over what lies under it */
    coveredTop() {
        this.page ??= this.colourAtTheTop();

        const { backgroundColor, opacity } = this.win.getComputedStyle(this.cover);
        const backdrop = this.cover.matches('dialog') ? colourOf(this.win.getComputedStyle(this.cover, '::backdrop').backgroundColor) : null;
        const under = this.colours().top;

        return over(backdrop === null ? under : over(under, backdrop), colourOf(backgroundColor), Number(opacity));
    }

    step = () => {
        this.frame = null;

        try {
            this.paint();
        } catch (error) {
            this.drop();
            this.win.console?.warn('The strips behind the bars stay as WebKit has them', error);
        }
    };

    pause() {
        if (this.frame !== null) {
            this.win.cancelAnimationFrame(this.frame);
            this.frame = null;
        }
    }

    drop = () => {
        this.pause();
        clearTimeout(this.leaving);
        this.leaving = null;
        this.watcher.disconnect();
        this.watching = false;
        this.takeAway();
        this.page = null;
    };

    takeAway() {
        const stood = this.host !== null;

        this.host?.remove();
        this.host = null;
        this.under = null;
        this.shown = '';

        if (stood && this.cover === null) {
            this.tellTheApp(this.atRest());
        }
    }

    appListens() {
        return appListens(this.win);
    }

    /** `colour`: `rgb(…)`, or an empty word for "as WebKit has it" */
    tellTheApp(colour) {
        if (this.appListens()) {
            this.told = colour;
            this.win.webkit.messageHandlers.mspTopStrip.postMessage(colour);
        }
    }

    /** Without a dim and a photo: the docked bar's colour, unless a question lies over it */
    atRest() {
        const colour = this.dockedColour();

        return colour === null || this.doc.querySelector(OWN_COLOUR) !== null ? '' : inWords(colour);
    }

    /** Of the bar docked under an iPad's top bar; null without one and everywhere else, where WebKit looks for itself */
    dockedColour() {
        if (!this.appListens() || this.doc.querySelector(UNDER_THE_BARS) === null) {
            return null;
        }

        const bar = this.all(DOCKED_BAR)[0] ?? null;
        const colour = this.opaque(bar);

        // The strip has one colour from edge to edge: a row in a column counts only where the page beside it has the same
        return colour === null || !this.isNarrow(bar) || inWords(colour) === this.groundAround(bar) ? colour : null;
    }

    /** What paints the page behind `element` and at both its sides, as it is now: the nearest box with a ground, if it is that wide */
    groundAround(element) {
        for (let box = element.parentElement; box !== null; box = box.parentElement) {
            const colour = this.opaque(box);

            if (colour !== null) {
                return this.isNarrow(box) ? null : inWords(colour);
            }
        }

        return null;
    }

    /** Only what is drawn: a list in a bar that hides is still in the page, and so is its shade */
    all(selector) {
        return [...this.doc.querySelectorAll(selector)].filter((element) => element.checkVisibility());
    }

    isDimmed() {
        return this.doc.querySelector(UNDER_THE_BARS) !== null && this.all(`${DIMS}, ${DIALOG}`).length > 0;
    }

    paint() {
        const dimmed = this.isDimmed();

        if (dimmed && this.doc.documentElement.classList.contains(DIM_AS_BEFORE)) {
            this.drop();

            return;
        }

        this.page ??= this.colourAtTheTop();

        if (this.doc.querySelector(OWN_COLOUR) !== null) {
            this.takeAway();
            this.watch();

            return;
        }

        const { top, bottom } = this.colours();
        // Without a dim the page's content shows through again behind the menu, at once
        const changed = this.put(dimmed ? this.above() : null, dimmed ? [top, bottom] : [top]);
        this.quiet = changed ? 0 : this.quiet + 1;

        if (dimmed) {
            clearTimeout(this.leaving);
            this.leaving = null;
            this.watch();
        } else if (this.leaving === null) {
            this.leaving = setTimeout(this.drop, leavesAtOnce(this.win) ? 0 : LEAVING_MS);
        }

        if (this.quiet < QUIET_FRAMES) {
            this.frame ??= this.win.requestAnimationFrame(this.step);
        }
    }

    watch() {
        if (!this.watching) {
            this.watching = true;
            // <html> too: the photo viewer says there that it is open
            this.watcher.observe(this.doc.documentElement, { subtree: true, childList: true, attributes: true, attributeFilter: ['class', 'hidden', 'open', 'popover'] });
        }
    }

    /** What lies above everything on <body>: only what is shown after it lies above that */
    above() {
        return this.all(`${DIALOG}, ${LIST_DIM}`).sort((a, b) => Number(a.matches(LIST_DIM)) - Number(b.matches(LIST_DIM))).pop() ?? null;
    }

    /** The page's colour with everything that lies over it at the two edges, from the lowest to the highest */
    colours() {
        let top = this.page;
        const ground = this.pageGround();
        let bottom = ground;
        const styleOf = (element, pseudo) => this.win.getComputedStyle(element, pseudo);
        const dim = (colour, opacity = 1) => {
            if (colour !== null) {
                top = over(top, colour, opacity);
                bottom = over(bottom, colour, opacity);
            }
        };
        const dimWith = (element) => {
            const style = styleOf(element);
            dim(colourOf(style.backgroundColor), Number(style.opacity));
        };
        const phone = this.win.matchMedia(PHONE).matches;
        // Of what stands at the lower edge. Nothing opaque: what lies under it stays to be seen
        const groundOf = (surface) => (isDark(ground) ? this.opaque(surface) : WHITE);
        // Bootstrap's fades in, a <dialog> is there at once
        const cover = (window) => {
            if (phone && window.querySelector(':scope > .modal-dialog')?.matches(NOT_FROM_THE_BOTTOM) === false) {
                // The first one: a question inside the window brings a second
                const colour = groundOf(window.querySelector('.modal-content'));
                bottom = colour === null ? bottom : over(bottom, [...colour, 1], Number(styleOf(window).opacity));
            }
        };
        const sheet = (element) => {
            dimWith(element);
            const surface = this.sheetOf(element);

            // In the middle of a wide window (_filters.scss: at most 640 px) the dimmed page is at both its sides, and the strip has
            // one colour from edge to edge
            if (surface === null || !this.isNarrow(surface)) {
                bottom = groundOf(surface) ?? bottom;
            }
        };

        this.all(SHEET_DIMS).forEach(sheet);
        this.all(WINDOW_DIM).forEach(dimWith);
        this.all(WINDOW).filter((window) => window.style.display === 'block').forEach(cover);
        this.all(QUESTION_INSIDE).forEach((question) => {
            const shadow = styleOf(question.querySelector('.modal-content')).boxShadow;
            // The one as wide as the screen: in the dark look a window has a line of 1px round it, a shadow too
            dim(colourOf(/rgba?\([^)]+\)(?= 0px 0px 0px [1-9]\d{2})/.exec(shadow)?.[0]), Number(styleOf(question).opacity));
        });
        this.all(DIALOG).forEach((dialog) => {
            dim(colourOf(styleOf(dialog, '::backdrop').backgroundColor));
            cover(dialog);
        });
        this.all(LIST_DIM).forEach(sheet);

        return { top, bottom };
    }

    sheetOf(dim) {
        const beside = [...dim.parentElement.querySelectorAll(SHEETS)].filter((sheet) => sheet.checkVisibility());

        return beside.pop() ?? (dim.matches(BOOTSTRAPS_DIM) ? this.all(BOOTSTRAPS_SHEET).pop() : null) ?? null;
    }

    isNarrow(sheet) {
        return sheet.offsetWidth > 0 && sheet.offsetWidth < this.win.innerWidth * .9;
    }

    /** The ground of `element` as [red, green, blue]; null when something shows through it */
    opaque(element) {
        const colour = element === null ? null : colourOf(this.win.getComputedStyle(element).backgroundColor);

        return colour?.[3] === 1 ? colour.slice(0, 3) : null;
    }

    /** Where nothing stands on the page: its own ground in the dark look, else white (a grey page's strips stay as they were) */
    pageGround() {
        const colour = this.opaque(this.doc.body) ?? this.opaque(this.doc.documentElement);

        return colour !== null && isDark(colour) ? colour : WHITE;
    }

    /** The page's own colour at its upper edge: of a bar that stands there (WebKit goes on in it), else the page's ground */
    colourAtTheTop() {
        // Asked first: while it slides in it does not stand there yet
        const docked = this.dockedColour();

        if (docked !== null) {
            return docked;
        }

        const width = this.win.innerWidth;

        for (const element of this.doc.elementsFromPoint(width / 2, 4)) {
            if (element.closest(`${DIMS}, ${WINDOW}, .players-card-layer, .lg-container, dialog`) !== null) {
                continue;
            }

            for (let box = element; box !== null && box !== this.doc.body; box = box.parentElement) {
                const colour = this.opaque(box);

                if (colour !== null && ['fixed', 'sticky'].includes(this.win.getComputedStyle(box).position) && box.offsetWidth >= width * .9) {
                    return colour;
                }
            }
        }

        return this.pageGround();
    }

    /** New boxes where the colour is another one: WebKit looks when a box comes. True when it did */
    put(above, strips) {
        const colours = strips.map(inWords);
        const shown = colours.join();

        if (above !== this.under) {
            this.host?.remove();
            this.host = null;
            this.under = above;
        } else if (shown === this.shown && this.host?.isConnected) {
            return false;
        }

        if (this.host === null) {
            this.host = this.doc.createElement('div');
            this.host.className = STRIPS;
            this.host.setAttribute('aria-hidden', 'true');
            this.host.popover = 'manual';
            this.host.attachShadow({ mode: 'open' });
        }

        // A photo over the window: what is seen is told there (fade)
        if (this.cover === null) {
            this.tellTheApp(colours[0]);
        }

        this.host.shadowRoot.replaceChildren(...colours.map((colour, index) => {
            const box = this.doc.createElement('div');
            box.setAttribute('part', `strip ${index === 0 ? 'top' : 'bottom'}`);
            box.style.backgroundColor = colour;

            return box;
        }));

        if (!this.host.isConnected) {
            this.doc.body.append(this.host);
            this.host.showPopover();
        }

        this.shown = shown;

        return true;
    }
}
