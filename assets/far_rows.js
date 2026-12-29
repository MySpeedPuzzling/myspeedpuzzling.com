import { session } from '@hotwired/turbo';
import { unpackRows } from './list_rows_data.js';
import { inOrder, linesOf } from './list_rows.js';
import { announce } from './live_region.js';
import { fromKeyboard, welcomeRow } from './new_rows.js';
import { ofThoseSaid } from './row_data.js';
import { showRows } from './remembered_filters.js';
import { takeMenuLines } from './row_menu.js';
import { ROWS_IN_A_STEP, RowsInSteps } from './rows_in_steps.js';
import { RowsWindow } from './rows_window.js';

/**
 * A big list whose page has only its first rows (Services\CollectionWindow, docs/design-system/long-lists.md): the whole list
 * comes once as data, a row when it is to be seen. collection_filter_controller.js decides on this one's records just as on the
 * cards of a list that is all in the page; here is which of them are shown, and in which order. Which of those stand in the page -
 * the ones around the screen - is rows_window.js's.
 *
 * - Until the data is there the first rows can be used, and nothing is said about a list nobody knows: no number, no "nothing
 *   found". Something chosen meanwhile (a remembered order, a filter in the address) waits with the room kept - never the rows
 *   in a wrong order first.
 * - The old rows stay until all the new ones are there; whatever is asked for later drops the answer before it.
 * - What a stream changes, removes or brings back is taken from the page (`adopt`). A row that is not in the page is changed here.
 *   A stream that says only how a puzzle looks (its mark, its menu) does not say what the filters read: the list is asked for
 *   once more, and nobody waits for it (`renew`).
 * - The rows that stood first the last time in this order, or around the place Back returns to, are asked for together with the list
 *   (`askEarly`): one wait instead of two. Only a guess that saves time: the list decides, and what it wants besides is fetched.
 * - Rows that are not to be seen leave the page, marked `data-let-go`: they are still in the list.
 */
// As many as Controller\CollectionListRowsController answers at once
const AT_ONCE = 100;
// Rows that left the page and may be back with the next letter typed
const ON_THE_SHELF = 100;
// Between two questions while somebody scrolls, and how many screens in that time are a fling past the rows
const A_MOMENT = 100;
const FLYING = 2;

// Also the browser's own Back and Forward, and the apps' (no `turbo:before-visit` there)
// `turbo:before-render`: somebody scrolled on while the page was loaded anew (stay_in_place.js)
const LEAVING = ['turbo:visit', 'turbo:before-render', 'popstate', 'pagehide'];
const HANDS = ['wheel', 'touchstart', 'pointerdown', 'keydown'];
// Rows that are new in the page still grow: the "More" of a long comment comes once it was measured
const STILL_GROWING = 1500;

// Which rows stood first, per address and order (ids of puzzles and boxes, on this device only), of the last few lists
const FIRST_ROWS = 'msp-first-rows';
const LISTS_KEPT = 5;
// More than a phone's first screens need nobody waits for
const FIRST = 50;

// One answer is several streams, each with its own frame
const AFTER_THE_LAST_STREAM = 100;

const ROW = /^library-collection-([0-9a-f-]{36})$/;
// puzzle/_row_mark_stream, _status_toggles_stream, _dropdown_actions_stream
const LOOK = /\.puzzle-[a-z-]+-([0-9a-f]{8}-[0-9a-f-]{27})/;

class OutOfDate extends Error {}

const namesOf = (records) => records.map(({ id, puzzles }) => (puzzles === undefined ? [id] : [id, 1]));

export class FarRows {
    /** list: the controller; places: { rows, end, waits, outOfDate }; addresses: { data, rows } */
    constructor(list, places, addresses) {
        this.list = list;
        this.places = places;
        this.addresses = addresses;
        // asking | known | failed | outOfDate - of the list, not of a single row
        this.state = 'asking';
        this.records = new Map();
        this.boxes = new Map();
        this.gone = new Map();
        this.shelf = new Map();
        this.changes = 0;
        this.steps = new RowsInSteps(places.end);
        this.waiting = places.waits.cloneNode(true);
        this.window = new RowsWindow(places.rows, {
            isHere: (record) => this.isHere(record),
            cardOf: (record, take = false) => (take ? this.cardOf(record) : record.card),
            letGo: (card) => this.letGo(card),
            moved: () => this.fillSoon(),
            turned: (record, top) => this.turned(record, top),
            emptyPlace: (isAsked) => this.emptyPlace(isAsked),
        });
        places.rows.setAttribute('role', 'list');

        this.onStream = (event) => this.streamed(event.target);
        this.onLeave = () => this.keepPlace();

        document.addEventListener('turbo:before-stream-render', this.onStream);
        LEAVING.forEach((name) => window.addEventListener(name, this.onLeave));
    }

    get known() {
        return this.state === 'known';
    }

    leave() {
        this.stop?.abort();
        window.clearTimeout(this.late);
        window.clearTimeout(this.renewal);
        window.clearTimeout(this.filling);
        this.window.leave();
        document.removeEventListener('turbo:before-stream-render', this.onStream);
        LEAVING.forEach((name) => window.removeEventListener(name, this.onLeave));
        this.letPlaceGo();
        this.state = 'left';
    }

    // ---- The list as data ----

    /** Every connect asks: a page out of a copy may be older than the list */
    async ask() {
        this.state = 'asking';
        this.list.asksForOrder();
        this.placeKey = this.keyOfPlace();
        this.findPlace();
        this.hideAll();
        this.waitForList();

        try {
            let changes, list, rows;

            // What a stream changes meanwhile is newer than either answer: a removed row would come back, a lent one say that it is here
            do {
                changes = this.changes;

                const asked = this.fetch(this.addresses.data, (response) => response.json());
                const early = this.askEarly();
                const answer = await asked;

                if (answer === null) return;

                list = unpackRows(answer);

                if (list === null) throw new OutOfDate();

                rows = await early;

                if (this.state !== 'asking') return;
            } while (changes !== this.changes);

            this.learn(list, rows);
        } catch (error) {
            this.fail(error);
        }
    }

    /** null = nothing to ask for, or it did not come: then they are fetched once the list is known */
    async askEarly() {
        const wanted = this.kept?.rows ?? (this.list.isAnythingChosen() ? this.firstRows()[this.placeOfFirst()] : undefined);

        if (!Array.isArray(wanted)) return null;

        const here = new Set([...this.places.rows.children].map(({ dataset }) => dataset.boxId ?? dataset.puzzleId));
        const rows = wanted.filter(([id]) => !here.has(id));

        if (rows.length === 0) return null;

        try {
            const response = await fetch(this.addressOf(rows.map(([id, isBox]) => ({ id, puzzles: isBox ? [] : undefined }))), { signal: this.stop.signal, credentials: 'same-origin' });

            return response.ok && !response.redirected ? await response.text() : null;
        } catch {
            return null;
        }
    }

    // The order is not in the address of a collection: it is remembered for all of them
    placeOfFirst() {
        return `${location.pathname}${location.search} ${this.list.sortBy}`;
    }

    firstRows() {
        try {
            return JSON.parse(localStorage.getItem(FIRST_ROWS)) ?? {};
        } catch {
            return {};
        }
    }

    // Only what somebody finds again when they come back: an order or a filter in the address, not a word they typed
    keepFirstRows() {
        if (!this.list.isAnythingChosen() || this.list.isSearched()) return;

        const { [this.placeOfFirst()]: before, ...others } = this.firstRows();
        const rows = namesOf(this.window.records.slice(0, FIRST));

        if (JSON.stringify(before) === JSON.stringify(rows)) return;

        try {
            localStorage.setItem(FIRST_ROWS, JSON.stringify(Object.fromEntries([...Object.entries(others).slice(1 - LISTS_KEPT), [this.placeOfFirst(), rows]])));
        } catch {
            // Blocked storage: two waits
        }
    }

    learn(list, rows = null) {
        this.take(list);

        if (rows !== null) {
            this.cardsOf(rows).forEach((card, id) => {
                const record = this.records.get(id) ?? this.boxes.get(id);

                if (record?.card === null) this.shelf.set(id, { card, isNew: true });
            });
        }

        this.state = 'known';
        this.isBehind = false;
        this.list.listIsKnown();
    }

    /** What the list is now; a row that was known keeps its card, a box stays open */
    take({ rows, boxes }) {
        this.records = new Map(rows.map((data, position) => [data.puzzleId, Object.assign(this.records.get(data.puzzleId) ?? { id: data.puzzleId, card: null, hidden: false }, { data, position })]));
        this.boxes = new Map(boxes.map((box) => [box.id, Object.assign(this.boxes.get(box.id) ?? { card: null, open: false }, box)]));
        rows.forEach(({ puzzleId }) => this.gone.delete(puzzleId));
        // The copy of a page may have rows that have left the list since
        [...this.places.rows.children].filter((card) => card.dataset.puzzleId !== undefined && !this.records.has(card.dataset.puzzleId)).forEach((card) => card.remove());
        this.adopt();
    }

    renewSoon() {
        this.isBehind = true;
        window.clearTimeout(this.renewal);
        this.renewal = window.setTimeout(() => this.renew(), AFTER_THE_LAST_STREAM);
    }

    // Nobody asked for it, so nobody hears that it failed: the next change tries again, and a row that is fetched is right anyway
    async renew() {
        const { changes } = this;
        let list = null;

        try {
            const response = await fetch(this.addresses.data, { credentials: 'same-origin' });

            if (response.ok && !response.redirected) list = unpackRows(await response.json());
        } catch {
            // No connection
        }

        // Changed since: that change has set the clock again
        if (list === null || !this.known || changes !== this.changes) return;

        this.isBehind = false;
        this.take(list);
        this.list.apply();
    }

    // Before the list is known: rows in the page's own order can stay, anything else waits
    waitForList() {
        const { rows, waits, end } = this.places;
        const chosen = this.list.isAnythingChosen();
        const here = rows.hidden ? 0 : rows.offsetHeight;
        // Hidden rows have no height: the one before counts
        const height = this.height = Math.max(here, this.height ?? this.kept?.height ?? 0);

        this.places.outOfDate.hidden = true;
        // The page itself hid them until this knows what is to be seen
        showRows(this.list.element);
        rows.setAttribute('aria-busy', 'true');
        waits.dispatchEvent(new CustomEvent('loading-place:waiting'));
        // Back finds its old place: the page is as high as it was before the rows are there again
        waits.style.minHeight = `${chosen ? height : height - here}px`;
        waits.hidden = !chosen && height <= here;
        rows.hidden = chosen;
        end.hidden = !waits.hidden;
    }

    fail(error) {
        const { rows, waits, end, outOfDate } = this.places;
        const isOutOfDate = error instanceof OutOfDate;

        if (!this.known) {
            this.state = isOutOfDate ? 'outOfDate' : 'failed';
        }

        rows.hidden = false;
        rows.removeAttribute('aria-busy');
        this.wheel(false);
        // "Try again" within the same second has its own second before the grey shapes
        window.clearTimeout(this.late);
        waits.classList.remove('ls-now');
        waits.style.minHeight = '';
        // Of a list that is known the empty places say it, where the rows would stand
        waits.hidden = isOutOfDate || this.known;
        outOfDate.hidden = !isOutOfDate;
        // The plain link to the next part of the list, for as long as nobody knows the whole one
        end.hidden = this.known;

        if (!this.known) {
            if (!isOutOfDate) waits.dispatchEvent(new CustomEvent('loading-place:failed'));
            this.list.standsInOrderOfPage();
            this.list.apply();

            return;
        }

        // Somebody who scrolls on asks for other rows (fill())
        this.failed = new Set(this.missing.map(({ id }) => id));
        this.onTheWay = null;
        this.window.paint();
        this.say(isOutOfDate ? 'waiting' : 'failed');
    }

    again() {
        this.failed = null;
        this.known ? this.show() : this.ask();
    }

    // null = another question was asked since
    async fetch(address, read) {
        this.stop?.abort();
        const stop = this.stop = new AbortController();

        try {
            const response = await fetch(address, { signal: stop.signal, credentials: 'same-origin' });

            // Closed or not theirs any more, signed out, or a question this version of the site does not know
            if (response.redirected || [400, 401, 403, 404].includes(response.status)) throw new OutOfDate();
            if (!response.ok) throw new Error(`${response.status}`);

            const answer = await read(response);

            return stop.signal.aborted || this.state === 'left' ? null : answer;
        } catch (error) {
            if (stop.signal.aborted || this.state === 'left') return null;

            throw error;
        }
    }

    // ---- What is in the page ----

    rows() {
        return [...this.records.values()];
    }

    /** Whether the page says something else than was known: a card drawn anew, taken off, back with Undo */
    adopt() {
        let changed = false;
        const { rows } = this.places;

        [...rows.children].forEach((card) => {
            const { puzzleId, boxId } = card.dataset;

            if (boxId !== undefined) {
                const box = this.boxes.get(boxId);

                if (box !== undefined && box.card !== card) {
                    box.card = card;
                    changed = true;
                }
            } else if (puzzleId !== undefined) {
                const record = this.records.get(puzzleId) ?? this.gone.get(puzzleId);

                if (record === undefined || (record.card === card && this.records.has(puzzleId))) return;

                this.gone.delete(puzzleId);
                this.records.set(puzzleId, record);
                record.card = card;
                // A card drawn by a stream says less than the data: what it does not say stays
                record.data = { ...record.data, ...card.dataset };
                changed = true;
            }
        });

        this.records.forEach((record) => {
            if (record.card !== null && record.card.parentElement !== rows) {
                this.forget(record.id);
                changed = true;
            }
        });

        this.boxes.forEach((box) => {
            if (box.card !== null && box.card.parentElement !== rows) box.card = null;
        });

        return changed;
    }

    forget(id) {
        const record = this.records.get(id);

        if (record === undefined) return;

        this.records.delete(id);
        this.gone.set(id, { ...record, card: null });
    }

    /** Cards came, went or were replaced (Stimulus reports them, this one's own included) */
    changed() {
        if (this.known && this.places.rows.isConnected && this.adopt()) {
            this.list.apply();
        }
    }

    // A change on rows that have no card in the page does nothing there: it is written down here
    streamed(stream) {
        const action = stream.getAttribute('action');
        const target = stream.getAttribute('target');
        const targets = stream.getAttribute('targets');
        const look = LOOK.exec(targets ?? '')?.[1];
        const ids = [target, ...(stream.getAttribute('rows') ?? '').split(' ')].map((id) => ROW.exec(id ?? '')?.[1]).filter((id) => id !== undefined);

        // An answer on its way may be older than this
        this.changes++;
        // A card that is not in the page would come back as it was before: it is fetched anew
        this.shelf.forEach(({ card }, key) => {
            const { puzzleId } = card.dataset;

            if (ids.includes(puzzleId) || (look !== undefined && look === puzzleId)
                || (target && card.querySelector(`#${CSS.escape(target)}`) !== null)
                || (targets && card.querySelector(targets) !== null)) this.shelf.delete(key);
        });

        if (this.known && (this.isBehind || this.records.has(look))) this.renewSoon();

        // Its row in the page takes them itself (turbo-stream-actions.js)
        if (action === 'set_data') {
            const values = JSON.parse(stream.getAttribute('values'));

            ids.map((id) => this.records.get(id)).filter((record) => record !== undefined).forEach((record) => {
                record.data = { ...record.data, ...ofThoseSaid(record.data, values) };
            });

            return;
        }

        const away = ids.map((id) => this.records.get(id)).filter((record) => record !== undefined && record.card === null);

        if (away.length === 0) return;

        if (['remove', 'take_off', 'leave_together'].includes(action)) {
            away.forEach(({ id }) => this.forget(id));
        } else if (action === 'replace') {
            const card = stream.querySelector('template')?.content.querySelector('[data-puzzle-id]');

            if (card) away[0].data = { ...away[0].data, ...card.dataset };
        } else {
            return;
        }

        queueMicrotask(() => this.known && this.list.apply());
    }

    // ---- What is to be seen ----

    isTogether(box) {
        const members = box.puzzles.map((id) => this.records.get(id));

        return !this.list.sortsBoxesApart && members.every((record) => record !== undefined && !record.hidden);
    }

    /** The puzzles that fit, in the order of the moment - those of a closed box too */
    get fitting() {
        return this.ordered.filter(({ puzzles, hidden }) => puzzles === undefined && !hidden).map(({ id }) => id);
    }

    isHere(record) {
        return record.card !== null || this.shelf.has(record.id);
    }

    /** Puts the rows of the moment into the page, the missing ones once they are all there. True when they stand there */
    async show() {
        if (!this.known) return false;

        const criteria = this.list.criteria();

        if (this.laidFor !== undefined && criteria !== this.laidFor) {
            this.steps.startAgain();
            this.letPlaceGo();
        }

        const isAnotherList = criteria !== this.laidFor;
        this.laidFor = criteria;

        const boxes = [...this.boxes.values()];
        const together = new Set(boxes.filter((box) => this.isTogether(box)));

        this.together = together;
        this.ordered = inOrder(
            this.rows().map((row) => ({ row, data: row.data, position: row.position })),
            boxes.map((box) => ({ row: box, puzzles: box.puzzles, name: box.name, isApart: !together.has(box) })),
            this.list.sortBy,
        );
        this.lines = linesOf(this.ordered, together);

        const all = this.lines.flatMap(({ cards }) => cards);
        const shown = this.lines.slice(0, this.steps.limit).flatMap(({ cards }) => cards);

        all.forEach((record, index) => { record.place = [index + 1, all.length]; });
        this.window.show(shown, { around: this.placeIn(shown), isNew: isAnotherList });
        this.failed = null;
        this.onTheWay = null;

        const turn = this.turn = (this.turn ?? 0) + 1;

        try {
            for (;;) {
                const missing = this.missing;

                if (missing.length === 0) break;

                this.waitForRows(isAnotherList);

                if (await this.bring(missing.slice(0, AT_ONCE)) === false || turn !== this.turn) return false;

                if (this.isShorter) {
                    this.isShorter = false;

                    return this.show();
                }
            }
        } catch (error) {
            this.fail(error);

            return false;
        }

        this.stop?.abort();
        this.settle();

        return true;
    }

    get missing() {
        return this.window.inRange.filter((record) => !this.isHere(record));
    }

    /** While somebody scrolls: a moment later, and not for rows a fling goes past */
    fillSoon() {
        this.filling ??= window.setTimeout(() => {
            this.filling = null;

            const before = this.scrolledTo ?? window.scrollY;
            this.scrolledTo = window.scrollY;

            if (this.window.moves && Math.abs(window.scrollY - before) > FLYING * window.innerHeight) {
                this.fillSoon();
            } else {
                this.fill();
            }
        }, A_MOMENT);
    }

    /** The rows around the screen that are not here; their room is kept meanwhile */
    async fill() {
        if (!this.known || this.places.rows.getAttribute('aria-busy') === 'true') return;

        let { missing } = this;

        if (missing.length === 0 || (this.onTheWay && missing.every(({ id }) => this.onTheWay.has(id)))) return;

        if (this.failed && missing.every(({ id }) => this.failed.has(id))) {
            this.say('failed');

            return;
        }

        this.failed = null;

        const turn = this.turn = (this.turn ?? 0) + 1;

        try {
            while (missing.length > 0) {
                const asked = missing.slice(0, AT_ONCE);

                this.onTheWay = new Set(asked.map(({ id }) => id));
                this.say('waiting');

                if (await this.bring(asked) === false || turn !== this.turn) return;

                this.onTheWay = null;

                if (this.isShorter) {
                    this.isShorter = false;
                    this.show();

                    return;
                }

                this.window.paint();
                ({ missing } = this);
            }

            this.window.corrected();
        } catch (error) {
            this.fail(error);
        }
    }

    // Room for rows that are not in the page; for the ones that were asked for with the grey shapes, or what went wrong
    emptyPlace(isAsked) {
        const place = isAsked ? this.waiting.cloneNode(true) : document.createElement('div');

        delete place.dataset.collectionFilterTarget;
        place.hidden = false;

        if (!isAsked) place.setAttribute('aria-hidden', 'true');

        return place;
    }

    say(word) {
        [...this.places.rows.children].filter(({ dataset }) => dataset.emptyPlace === 'asked').forEach((place) => {
            place.dispatchEvent(new CustomEvent(`loading-place:${word}`));
        });
    }

    // Rows the server does not send have left the list since
    async bring(missing) {
        const { changes } = this;
        const html = await this.fetch(this.addressOf(missing), (response) => response.text());

        if (html === null) return false;

        // Something on the list was changed meanwhile: asked once more
        if (changes !== this.changes) return true;

        const came = this.cardsOf(html);

        missing.forEach((record) => {
            const card = came.get(record.id);

            if (card === undefined) {
                record.puzzles === undefined ? this.forget(record.id) : this.boxes.delete(record.id);
                this.isShorter = true;
            } else {
                this.shelf.set(record.id, { card, isNew: true });
            }
        });

        return true;
    }

    addressOf(records) {
        const address = new URL(this.addresses.rows, location.href);

        address.searchParams.set('ids', records.filter(({ puzzles }) => puzzles === undefined).map(({ id }) => id).join(','));
        address.searchParams.set('boxes', records.filter(({ puzzles }) => puzzles !== undefined).map(({ id }) => id).join(','));

        return address.href;
    }

    cardsOf(html) {
        const answer = document.createElement('template');
        answer.innerHTML = html;
        takeMenuLines(answer.content, this.list.element);

        return new Map([...answer.content.children].map((card) => [card.dataset.boxId ?? card.dataset.puzzleId, card]));
    }

    waitForRows(isAnotherList) {
        const { rows, waits } = this.places;

        if (rows.getAttribute('aria-busy') === 'true') return;

        rows.setAttribute('aria-busy', 'true');
        waits.dispatchEvent(new CustomEvent('loading-place:waiting'));

        // The old rows stay; after a second they give way to the grey shapes, in the same room
        if (isAnotherList) {
            window.clearTimeout(this.late);
            this.late = window.setTimeout(() => {
                if (rows.getAttribute('aria-busy') !== 'true') return;
                waits.style.minHeight = `${rows.offsetHeight}px`;
                waits.hidden = false;
                waits.classList.add('ls-now');
                rows.hidden = true;
                this.places.end.hidden = true;
            }, 1000);
        }
    }

    settle() {
        const { rows, waits, outOfDate } = this.places;

        window.clearTimeout(this.late);
        rows.hidden = false;
        rows.removeAttribute('aria-busy');
        outOfDate.hidden = true;
        waits.classList.remove('ls-now');
        waits.style.minHeight = '';
        waits.hidden = true;
        this.window.paint();
        this.steps.count(this.lines);
        this.list.showChosen();
        this.placeKey = this.keyOfPlace();
        this.keepFirstRows();
        this.backToPlace();
        // Now the heights of these rows are known, and somebody may have scrolled while they were fetched
        this.window.corrected();
    }

    cardOf(record) {
        if (record.card === null) {
            const { card, isNew } = this.shelf.get(record.id);

            this.shelf.delete(record.id);
            delete card.dataset.letGo;
            record.card = card;
            if (isNew && record.puzzles === undefined) record.data = { ...record.data, ...card.dataset };
        }

        const { card, place } = record;

        // A screen reader counts the list, not the rows in the page
        card.setAttribute('role', 'listitem');
        card.setAttribute('aria-posinset', place[0]);
        card.setAttribute('aria-setsize', place[1]);
        card.style.display = '';
        card.classList.remove('row-waits');

        if (record.puzzles === undefined) {
            const box = [...this.together].find(({ puzzles }) => puzzles.includes(record.id));

            card.classList.toggle('collection-in-box', box !== undefined);
            card.classList.toggle('is-open', box?.open === true);
        } else {
            card.classList.remove('is-apart');
            card.classList.toggle('is-open', record.open);
            this.list.writeLent(card, record.puzzles.map((id) => this.records.get(id)));
        }

        return card;
    }

    letGo(card) {
        const { boxId, puzzleId } = card.dataset;
        const record = boxId === undefined ? this.records.get(puzzleId) : this.boxes.get(boxId);

        if (record?.card === card) {
            record.card = null;
            this.shelf.set(record.id, { card, isNew: false });

            if (this.shelf.size > ON_THE_SHELF) this.shelf.delete(this.shelf.keys().next().value);
        }

        card.dataset.letGo = '';
        card.remove();
    }

    // ---- What a person does ----

    /** "Show 50 more", "Show all". While the list is not known the button is what it says it is: a link to the next part */
    async more(event, limit) {
        if (!this.known) return;

        event.preventDefault();

        const first = this.lines[this.steps.limit];

        this.steps.raise(limit);
        this.wheel(true);

        const came = await this.show();

        this.wheel(false);

        if (!came) return;

        const card = first?.cards[0]?.card;

        if (card?.isConnected) welcomeRow(card, fromKeyboard(event));

        announce(this.steps.words);
    }

    toggleBox(event) {
        const box = this.boxes.get(event.currentTarget.closest('[data-box-id]').dataset.boxId);

        box.open = !box.open;
        event.currentTarget.setAttribute('aria-expanded', box.open ? 'true' : 'false');
        this.show();
    }

    /** The puzzles from one row or box to another as they stand in the list, whether in the page or not (Shift and a tap) */
    between(id, other) {
        const ids = this.window.records.map((record) => record.id);
        const [from, to] = [ids.indexOf(id), ids.indexOf(other)].sort((a, b) => a - b);

        return from === -1 ? [] : [...new Set(this.window.records.slice(from, to + 1).flatMap(({ id: puzzle, puzzles }) => puzzles ?? [puzzle]))];
    }

    wheel(turns) {
        this.places.end.querySelector('[data-show-more-wheel]').classList.toggle('d-none', !turns);
    }

    // "Show all" is no link: nothing to tap until the list is known (RowsInSteps shows it then)
    hideAll() {
        const all = this.places.end.querySelector('[data-show-more-all]');

        if (all !== null) all.hidden = true;
    }

    // ---- Back ----

    keyOfPlace() {
        return `msp-far-rows:${session.restorationIdentifier}:${location.pathname}${location.search}`;
    }

    // When this is called the address may already be the next page's: the key is the one of the rows that are here
    keepPlace() {
        const { rows, end, waits } = this.places;

        if (!this.known || rows.hidden || !rows.isConnected) return;

        const { top } = rows.getBoundingClientRect();
        const bottom = Math.max(...[rows, end, waits].filter(({ hidden }) => !hidden).map((part) => part.getBoundingClientRect().bottom));
        // The row at the upper edge, not the pixel: rows above it may be higher or lower next time
        const edge = this.window.atEdge();

        try {
            sessionStorage.setItem(this.placeKey, JSON.stringify({
                height: Math.round(bottom - top),
                ...(edge === null ? {} : { row: edge.record.id, top: edge.top, rows: namesOf(this.window.inRange.slice(0, AT_ONCE)) }),
            }));
        } catch {
            // Blocked storage: Back shows the first rows
        }
    }

    findPlace() {
        try {
            this.kept = JSON.parse(sessionStorage.getItem(this.placeKey));
        } catch {
            this.kept = null;
        }

        this.letPlaceGo();

        if (this.kept?.row !== undefined) this.takePlace(this.kept);
    }

    // Whoever moves the page meanwhile keeps what they moved to
    takePlace(place) {
        this.place = place;
        this.onHand = () => this.letPlaceGo();
        HANDS.forEach((name) => window.addEventListener(name, this.onHand, { passive: true }));
    }

    placeIn(records) {
        return records.find(({ id }) => id === this.place?.row) ?? null;
    }

    turned(record, top) {
        if (record !== null) {
            this.letPlaceGo();
            this.takePlace({ row: record.id, top });
            this.backToPlace();
        }

        this.fillSoon();
    }

    backToPlace() {
        if (!this.place) return;

        this.putInPlace();

        if (this.onGrowth !== undefined) return;

        // Heard before anything is painted. A ResizeObserver on the list would be in one round with the rows' own ones
        // (expandable_text_controller.js) and end in "loop completed with undelivered notifications"
        this.onGrowth = new MutationObserver(() => this.putInPlace());
        this.onGrowth.observe(this.places.rows, { subtree: true, childList: true, attributes: true });
        this.placed = window.setTimeout(() => this.letPlaceGo(), STILL_GROWING);
    }

    putInPlace() {
        const { row, top } = this.place;
        const card = [...this.places.rows.children].find(({ dataset }) => (dataset.puzzleId ?? dataset.boxId) === row);
        const by = card === undefined ? 0 : card.getBoundingClientRect().top - top;

        if (Math.abs(by) >= 1) window.scrollBy({ top: by, behavior: 'instant' });
    }

    letPlaceGo() {
        this.place = null;
        window.clearTimeout(this.placed);
        this.onGrowth?.disconnect();
        this.onGrowth = undefined;
        HANDS.forEach((name) => window.removeEventListener(name, this.onHand));
    }
}
