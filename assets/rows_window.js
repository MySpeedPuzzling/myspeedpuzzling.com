import { giveFocus } from './give_focus.js';
import { keepsPlace } from './scroll_anchoring.js';

/**
 * Which rows of a very long list stand in the page (far_rows.js, docs/design-system/long-lists.md): the ones around the screen,
 * at most MOST. The room of the others is kept by empty places of their height, so what the page holds grows neither with the
 * list nor with the scrolling, and the scroll bar tells the truth.
 *
 * - A place is of whole lines: on a tablet and a computer two rows stand beside each other, and one of them alone would push the rest over.
 * - The height of a row that was here is known, of the others the average is taken. Where that was wrong the row at the upper edge
 *   stays where it is (`edge`), and the difference goes into the empty place above it: a page that is moved by a script while a
 *   finger's fling still runs stops on an iPhone. Once it stands still the place gets its own height, and the page moves with it.
 * - The browser holds on to nothing while the list begins above the screen (scroll_anchoring.js): at the end of the first rows it held
 *   on to the button below them, and "Show all" went past every new row. So whatever changes above the list is made up for here too.
 * - A row somebody is in (focus, an open menu) stays in the page wherever they scroll, and its neighbours: Tab goes on from there.
 */
export const MOST = 150;
// Rows ahead and behind of what is on the screen: with a phone's screen one question to the server (far_rows.js AT_ONCE)
const AROUND = 40;
// The screens that have to be there: closer to the end of the rows in the page than this and the next ones come
const NEAR = 2;
const STANDS_STILL = 160;
const RELEASES = ['touchend', 'touchcancel'];
const GUESS = 110;
// $puzzle-rows-two in assets/styles/_variables.scss
const TWO_IN_A_LINE = '(min-width: 744px)';

const IN_USE = '.dropdown-menu.show, [data-bs-toggle="dropdown"][aria-expanded="true"]';

export class RowsWindow {
    /**
     * rows: the element; of: {
     *   isHere(record): can be shown without asking; cardOf(record, take): its element in the page, else null - with `take` also
     *   one that is here and not in the page; letGo(card): it leaves the page; emptyPlace(isAsked): an element that keeps the room
     *   of rows that were asked for, or of others; moved(): other rows are needed; turned(record, top): the row that stood at
     *   `top` before the page got another width
     * }
     */
    constructor(rows, of) {
        this.rows = rows;
        this.of = of;
        this.records = [];
        this.heights = new Map();
        this.from = 0;
        this.to = 0;
        this.twoInALine = window.matchMedia?.(TWO_IN_A_LINE);
        this.width = window.innerWidth;
        this.inALine = this.columns;
        // No row either while it begins on the screen: with another order it is elsewhere
        this.rows.style.overflowAnchor = 'none';
        // Whoever puts a row in need not make up for it (taken_off.js)
        this.rows.dataset.keepsPlace = '';

        this.onScroll = () => this.scrolled();
        this.onResize = () => this.resized();
        this.held = new Set();
        this.onTouch = ({ target, touches }) => this.touched(target, touches);
        this.onRelease = ({ touches }) => (touches?.length > 0 || this.released());
        window.addEventListener('scroll', this.onScroll, { passive: true });
        window.addEventListener('resize', this.onResize);
        // Turned: WebKit often sends `resize` before a media query has its new answer, and no other one after it
        this.twoInALine?.addEventListener?.('change', this.onResize);
        window.addEventListener('touchstart', this.onTouch, { passive: true });
        // A row that grows above the screen (the "More" of a long note) moves nothing; heard before anything is painted
        this.onChange = new MutationObserver(() => this.keepEdge());
        this.onChange.observe(rows, { subtree: true, childList: true, attributes: true, attributeFilter: ['class', 'hidden', 'style', 'open'] });
        this.watchAbove();
    }

    // Something above the list comes late, or goes. Not the page's own height: it changes with the rows', and a ResizeObserver on
    // it would be in one round with theirs (far_rows.js backToPlace())
    watchAbove() {
        const seen = new Set();
        const look = () => {
            for (let part = this.rows; part.parentElement !== null && part !== document.body; part = part.parentElement) {
                for (let above = part.previousElementSibling; above !== null; above = above.previousElementSibling) {
                    if (seen.has(above)) continue;

                    seen.add(above);
                    this.onAbove.observe(above);
                }
            }

            this.keepList();
        };

        this.onAbove = new ResizeObserver(() => this.keepList());
        this.onNewAbove = new MutationObserver(look);

        for (let around = this.rows.parentElement; around !== null && around !== document.documentElement; around = around.parentElement) {
            this.onNewAbove.observe(around, { childList: true });
        }

        look();
    }

    leave() {
        window.removeEventListener('scroll', this.onScroll);
        window.removeEventListener('resize', this.onResize);
        this.twoInALine?.removeEventListener?.('change', this.onResize);
        window.removeEventListener('touchstart', this.onTouch);
        this.released();
        window.clearTimeout(this.still);
        window.cancelAnimationFrame(this.looks);
        window.cancelAnimationFrame(this.frame);
        this.onChange.disconnect();
        this.onAbove.disconnect();
        this.onNewAbove.disconnect();
        keepsPlace(this, false);
        this.isOver = true;
    }

    // Nothing to do yet, or rows of another list are awaited and the old ones stay as they are
    get isAtRest() {
        return this.isOver || this.lines === undefined || this.rows.hidden || this.rows.getAttribute('aria-busy') === 'true';
    }

    get columns() {
        return this.twoInALine?.matches ? 2 : 1;
    }

    // ---- Heights ----

    get average() {
        return this.heights.size > 0 ? [...this.heights.values()].reduce((sum, height) => sum + height, 0) / this.heights.size : GUESS;
    }

    measure() {
        const first = this.rows.querySelector('[data-puzzle-id], [data-box-id]');

        if (first === null) return;

        // The room between two lines is a margin of the row
        const between = parseFloat(window.getComputedStyle(first).marginTop) || 0;

        this.shown?.forEach((record) => {
            const card = this.of.cardOf(record);

            if (card?.parentElement !== this.rows) return;

            const { height } = card.getBoundingClientRect();

            if (height > 0) this.heights.set(record, height + between);
        });
    }

    /** The lines of the list with their upper edges, from the list's own; the last one is the end */
    lay() {
        const { columns, average } = this;

        this.lines = [];
        this.tops = [0];
        this.lineOf = new Map();

        for (let at = 0; at < this.records.length; at += columns) {
            const line = this.records.slice(at, at + columns);
            const known = line.map((record) => this.heights.get(record)).filter((height) => height !== undefined);

            line.forEach((record) => this.lineOf.set(record, this.lines.length));
            this.lines.push(line);
            this.tops.push(this.tops[this.tops.length - 1] + (known.length > 0 ? Math.max(...known) : average));
        }
    }

    lineAt(y) {
        let [low, high] = [0, Math.max(0, this.lines.length - 1)];

        while (low < high) {
            const middle = Math.ceil((low + high) / 2);

            this.tops[middle] <= y ? low = middle : high = middle - 1;
        }

        return low;
    }

    // ---- What has to be there ----

    /** The records that belong into the page: around the screen, or around one of them (Back) */
    wanted(around = null) {
        const { columns } = this;
        const at = this.lineOf.get(around);
        let [first, last] = this.onScreen();

        if (at !== undefined) {
            first = at;
            last = this.lineAt(this.tops[first] + window.innerHeight);
        }

        const seen = Math.min((last - first + 1) * columns, MOST);
        const more = Math.floor(Math.min(AROUND, (MOST - seen) / 2) / columns);

        this.from = Math.max(0, first - more);
        this.to = Math.min(this.lines.length, last + 1 + more, this.from + Math.floor(MOST / columns));

        return this.inRange;
    }

    get inRange() {
        return this.lines.slice(this.from, this.to).flat();
    }

    onScreen(screens = 0) {
        const { edge } = this;
        const at = edge && edge.card.parentElement === this.rows ? this.lineOf.get(edge.record) : undefined;
        // Counted from the row at the upper edge: the heights may just have been corrected, and the page not yet
        const top = at === undefined ? -this.rows.getBoundingClientRect().top : this.tops[at] - edge.card.getBoundingClientRect().top;
        const room = window.innerHeight * screens;

        return [this.lineAt(Math.max(0, top - room)), this.lineAt(Math.max(0, top + window.innerHeight + room))];
    }

    get isEnough() {
        const [first, last] = this.onScreen(NEAR);

        return first >= this.from && last < this.to;
    }

    // ---- In the page ----

    /** Another list, or the same one that changed: the rows in their order. `isNew`: nobody's place in it is kept */
    show(records, { around = null, isNew = false } = {}) {
        this.before = null;
        this.measure();
        this.records = records;
        const still = new Set(records);
        [...this.heights.keys()].forEach((record) => !still.has(record) && this.heights.delete(record));
        this.lay();
        this.isNew = isNew;

        return this.wanted(around);
    }

    /** Rows that came with the page (Back): how high they are tells more than a guess */
    startWith(records) {
        this.shown ??= records.filter((record) => this.of.cardOf(record)?.parentElement === this.rows);
    }

    /**
     * They have stood in the page until now, with room above them. The row at the edge stays where it is without moving the page: the
     * empty place above it takes the difference, as while somebody scrolls, and gets its own height once the page stands
     */
    takeOver() {
        this.findEdge();
        this.scrolled();
    }

    paint() {
        const { rows } = this;

        if (this.isNew) {
            this.edge = null;
            this.isNew = false;
        }

        const parts = [];
        const shown = [];
        let room = null;

        // One empty place for as many lines as follow each other without a row in the page
        const keepRoom = (height, isAsked) => {
            if (room === null || room.isAsked !== isAsked) {
                room = { height: 0, isAsked };
                parts.push(room);
            }

            room.height += height;
        };

        const inUse = this.lines.findIndex((line) => line.some((record) => this.isInUse(this.of.cardOf(record))));

        this.lines.forEach((line, index) => {
            const isWanted = index >= this.from && index < this.to;
            const isHere = (isWanted || (inUse !== -1 && Math.abs(index - inUse) <= 1)) && line.every((record) => this.of.isHere(record));

            if (isHere) {
                parts.push(...line.map((record) => this.of.cardOf(record, true)));
                shown.push(...line);
                room = null;
            } else {
                keepRoom(this.tops[index + 1] - this.tops[index], isWanted);
            }
        });

        const places = [...rows.children].filter((child) => child.dataset.emptyPlace !== undefined);
        const wanted = parts.map((part) => {
            if (part instanceof Element) return part;

            const at = places.findIndex((place) => (place.dataset.emptyPlace === 'asked') === part.isAsked);
            const place = at === -1 ? this.of.emptyPlace(part.isAsked) : places.splice(at, 1)[0];

            place.dataset.emptyPlace = part.isAsked ? 'asked' : '';
            place.style.height = `${part.height}px`;
            // Its height has the room between the rows in it already (Bootstrap's `.row > *`)
            place.style.marginTop = '0';
            // With less motion every change of a style takes a moment (_reduced-motion.scss): measured right after, the place would
            // still have its old height
            place.style.transitionProperty = 'none';

            return place;
        });

        const held = rows.contains(document.activeElement) ? document.activeElement : null;
        const stays = new Set(wanted);

        this.isPainting = true;
        [...rows.children].forEach((child) => {
            if (stays.has(child)) return;

            child.dataset.emptyPlace === undefined ? this.of.letGo(child) : child.remove();
        });

        // Only what stands wrong is moved
        let at = rows.firstElementChild;

        wanted.forEach((child) => {
            if (child === at) {
                at = at.nextElementSibling;
            } else {
                rows.insertBefore(child, at);
            }
        });
        this.isPainting = false;

        // A card that was moved lost it
        if (held !== null && held.isConnected && document.activeElement !== held) giveFocus(held);

        this.shown = shown;
        this.keepEdge();
        this.findEdge();
    }

    isInUse(card) {
        return card !== null && card.parentElement === this.rows && (card.contains(document.activeElement) || card.querySelector(IN_USE) !== null);
    }

    // They stand under each other: half of them need not be asked, and half of the rest
    get childAtEdge() {
        const { children } = this.rows;
        let [low, high] = [0, children.length];

        while (low < high) {
            const middle = (low + high) >> 1;

            children[middle].getBoundingClientRect().bottom > 0 ? high = middle : low = middle + 1;
        }

        return children[low];
    }

    /** The record at the upper edge of the screen and where it stands, also when its row is not in the page; null = the list begins below */
    atEdge() {
        const { top } = this.rows.getBoundingClientRect();

        if (top >= 0 || this.lines === undefined || this.lines.length === 0) return null;

        const card = this.childAtEdge;
        const here = this.shown?.find((record) => this.of.cardOf(record) === card);

        if (here !== undefined) return { record: here, top: card.getBoundingClientRect().top };

        const line = this.lineAt(-top);

        return { record: this.lines[line][0], top: top + this.tops[line] };
    }

    // ---- The row at the upper edge ----

    /** Where it stands on the page, not on the screen: scrolling does not change that */
    findEdge() {
        const { top } = this.rows.getBoundingClientRect();
        let card = top >= 0 ? null : this.childAtEdge ?? null;

        keepsPlace(this, top < 0);

        while (card !== null && card.dataset.emptyPlace !== undefined) card = card.nextElementSibling;

        const at = card?.getBoundingClientRect().top;

        this.edge = card === null ? null : { card, record: this.shown.find((record) => this.of.cardOf(record) === card), top: at, at: at + window.scrollY, listAt: top + window.scrollY, scroll: Math.min(window.scrollY, this.endOfPage) };
    }

    get endOfPage() {
        const { scrollHeight, clientHeight } = document.documentElement;

        return scrollHeight - clientHeight;
    }

    /** A page that gets shorter while somebody is at its end is moved back by the browser, before anybody here is asked: by so much */
    get movedBack() {
        const { scrollY } = window;

        return scrollY >= this.endOfPage - 1 ? Math.max(0, this.edge.scroll - scrollY) : 0;
    }

    keepEdge() {
        const { edge } = this;

        if (this.isPainting || !edge || edge.card.parentElement !== this.rows) return;

        // What is above the list may have changed too: that is keepList()'s
        const listAt = this.rows.getBoundingClientRect().top + window.scrollY;

        this.makeUpFor(edge.card.getBoundingClientRect().top + window.scrollY - edge.at - (listAt - edge.listAt));
        // Its own correction is no news: answered with another one, a page that did not follow at once would never stand
        this.onChange.takeRecords();
    }

    keepList() {
        const { edge } = this;

        // Also while other rows are on their way: the old ones are still read
        if (this.isOver || this.rows.hidden || !edge || edge.card.parentElement !== this.rows) return;

        const by = this.rows.getBoundingClientRect().top + window.scrollY - edge.listAt;

        // From here on the list begins there, and the row is by as much further down
        this.edge = { ...edge, listAt: edge.listAt + by };
        this.makeUpFor(by);
    }

    /**
     * The row at the edge stands `by` pixels too low on the page: the empty place above it takes them, else the page moves along -
     * except for what the browser has moved it already
     */
    makeUpFor(by) {
        if (Math.abs(by) < .5) return;

        const { edge, movedBack } = this;
        let place = edge.card.previousElementSibling;

        while (place !== null && place.dataset.emptyPlace === undefined) place = place.previousElementSibling;

        const height = place === null ? 0 : parseFloat(place.style.height);

        if (this.moves && place !== null && height - by >= 0) {
            place.style.height = `${height - by}px`;

            if (movedBack > 0) window.scrollBy({ top: movedBack, behavior: 'instant' });
        } else {
            if (movedBack + by !== 0) window.scrollBy({ top: movedBack + by, behavior: 'instant' });

            // Where the page belongs, also when it is too short for that now: the next correction in the same moment counts from here
            this.edge = { ...edge, at: edge.at + by, scroll: movedBack > 0 ? edge.scroll + by : window.scrollY };
        }
    }

    // ---- Somebody scrolls, or turns the phone ----

    scrolled() {
        this.moves = true;
        this.waitUntilItStands();
        this.frame ??= window.requestAnimationFrame(() => {
            this.frame = null;

            if (this.isAtRest) return;

            this.findEdge();

            if (!this.isEnough) this.move();
        });
    }

    // A finger that rests on the screen scrolls nothing, but the page is in its hand; where it lets go a glide may begin. The end of the
    // touch is told to what it began on, which may have left the page meanwhile: then it does not reach the window
    touched(target, touches) {
        // The first finger: whatever is remembered of another one is over
        if (!(touches?.length > 1)) this.released();

        this.held.add(target);
        this.moves = true;
        this.before = null;
        RELEASES.forEach((name) => target.addEventListener(name, this.onRelease, { passive: true }));
        this.waitUntilItStands();
    }

    released() {
        if (this.held.size === 0) return;

        this.held.forEach((target) => RELEASES.forEach((name) => target.removeEventListener(name, this.onRelease)));
        this.held.clear();
        this.waitUntilItStands();
    }

    waitUntilItStands() {
        window.clearTimeout(this.still);
        window.cancelAnimationFrame(this.looks);

        if (this.held.size === 0) this.still = window.setTimeout(() => this.look(), STANDS_STILL);
    }

    // No scroll was heard for a while: the page stands, or it was too busy to hear one. Two pictures at the same place tell
    look() {
        const { scrollY } = window;

        this.looks = window.requestAnimationFrame(() => {
            this.looks = window.requestAnimationFrame(() => {
                window.scrollY === scrollY ? this.stands() : this.waitUntilItStands();
            });
        });
    }

    move() {
        this.measure();
        this.lay();
        this.wanted();
        this.paint();
        this.of.moved();
    }

    /** New rows are in: their heights are known now. While somebody scrolls that waits until the page stands */
    corrected() {
        if (!this.moves) this.stands();
    }

    // The empty places get their own height again, now that a script may move the page
    stands() {
        this.moves = false;
        this.before = null;

        if (this.isAtRest) return;

        this.findEdge();
        this.measure();
        this.lay();
        this.isEnough || this.wanted();
        this.paint();
        this.of.moved();
    }

    // Other widths, other heights. One turn may come here twice, first with as many rows in a line as before: then the row that was at
    // the edge before the turn is still the one to keep, not where the first answer has put the page
    resized() {
        const { columns, edge } = this;
        const isSameWidth = window.innerWidth === this.width;

        if (isSameWidth && columns === this.inALine) return;

        this.width = window.innerWidth;
        this.inALine = columns;
        this.heights.clear();

        if (this.isAtRest) return;

        if (!isSameWidth || !this.before) this.before = { record: edge?.record ?? null, top: edge?.top };

        const { record: around, top } = this.before;

        this.measure();
        this.lay();
        this.wanted(around);
        this.paint();
        this.of.turned(around, top);
    }
}
