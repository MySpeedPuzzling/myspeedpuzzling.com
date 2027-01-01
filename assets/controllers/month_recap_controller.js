/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { askAboutPictures, askForThem, handPictures, inTurn, takesPictures } from '../native_pictures.js';
import { prefersReducedMotion } from '../reduced_motion.js';
import { ownIcon } from '../own_icon.js';
import * as carousel from '../result_picture/carousel.js';
import { blobOf, canShareFiles, download, icon, isAppleTouch, keepClearOfSystemBar, node, rebuild } from '../result_picture/dom.js';
import * as engine from '../result_picture/engine.js';
import { tellMonthShared } from '../result_picture/joined.js';
import { zip } from '../result_picture/zip.js';
import { say } from '../floating_message.js';

/**
 * The month recap's editor (templates/month_recap/editor.html.twig, docs/features/month-recap.md "The editor"): a ready set
 * of pages from the first moment, everything in it can be changed. Drawn here by result_picture/carousel.js from the texts the
 * server sends (MonthRecapFacts).
 *
 * - It opens after the first pictures - or without them: the others take their places as they come, a picture that does not
 *   come is left out.
 * - Out: a phone that shares files gets all the pages in order, made ahead of the tap (Safari forgets the tap across a slow
 *   wait); any other browser saves one file. Our apps take the pages themselves (native_pictures.js) and share or save them all.
 */
const AT_ONCE = 4;
// What the first page needs; the editor does not wait longer than this for them
const FIRST_PICTURES = 4;
const FIRST_WAIT = 2500;
// Of the places at once, those for pictures no page shows yet: the pages never stand in a line behind them
const BEHIND = 2;
// Share and Save wait this long for the pictures of the pages, then go without those that did not come
const OUT_WAIT = 8000;
// The app opens its share window at once or not at all; saving asks the player first
const OPEN_MS = 10000;
const SAVE_MS = 30000;
// Large pictures kept in memory, each some 4 MB
const MAX_LARGE = 14;
const clone = (value) => JSON.parse(JSON.stringify(value));

export default class extends Controller {
    static targets = ['strip', 'dots', 'undo', 'format', 'tab', 'panel', 'sheet', 'sheetBody', 'file', 'actions', 'main', 'mainText', 'one', 'save', 'work', 'fallback'];

    static values = { facts: Object, texts: Object, logo: String, month: String, sharedUrl: String, token: String };

    async connect() {
        this.alive = true;
        this.left = new Promise((resolve) => { this.leave = resolve; });
        this.history = [];
        this.timers = new Map();
        this.pictures = new Map();
        this.added = [];
        this.tab = 'sets';
        this.app = takesPictures();
        this.sharesFiles = !this.app && canShareFiles();
        this.appAnswered = this.askTheApp();
        this.clearSystemBar = keepClearOfSystemBar(this.element);
        this.clearSystemBar();
        this.later('bar', 1000, this.clearSystemBar);
        window.addEventListener('resize', this.clearSystemBar);

        try {
            await this.open();
        } catch (error) {
            this.giveUp(error);
        }
    }

    disconnect() {
        this.alive = false;
        this.leave();
        window.removeEventListener('resize', this.clearSystemBar);
        this.timers.forEach((timer) => clearTimeout(timer));
        cancelAnimationFrame(this.frame);
        this.resizes?.disconnect();
        this.added.forEach((url) => URL.revokeObjectURL(url));
        this.pictures.clear();
        engine.forget();
    }

    async open() {
        // Once: Stimulus reads a value out of the page's JSON each time it is asked for
        this.facts = this.factsValue;
        this.asking = 0;
        this.waiting = [[], [], []];
        this.asked = new Map();
        this.queue = [];
        this.version = 0;
        this.wakes = new Set();
        const { covers, photos } = this.facts;
        this.covers = covers.map((_, i) => `c${i}`);
        this.photos = photos.map((_, i) => `p${i}`);
        covers.forEach((picture, i) => this.pictures.set(`c${i}`, { ...picture, stand: carousel.placeholder(picture.ratio) }));
        photos.forEach((picture, i) => this.pictures.set(`p${i}`, { ...picture, stand: carousel.placeholder(picture.ratio) }));
        this.lib = this.library();
        // What the buttons say does not wait for the pictures
        const { pages } = this.firstSet();
        this.appAnswered.then(() => {
            if (this.alive && !this.state) {
                this.tellActions(pages.length);
            }
        });
        // The player's own photos stand on the first pages of some sets
        const order = [...this.covers.slice(0, FIRST_PICTURES), ...this.photos.slice(0, FIRST_PICTURES), ...this.covers.slice(FIRST_PICTURES), ...this.photos.slice(FIRST_PICTURES)];
        const first = this.loadAll(order);
        const [logo] = await Promise.all([
            engine.load(this.logoValue).catch(() => null),
            engine.fonts(JSON.stringify(this.facts), carousel.FONTS),
            Promise.race([first, new Promise((resolve) => { this.timers.set('first', setTimeout(resolve, FIRST_WAIT)); })]),
        ]);

        if (!this.alive) {
            return;
        }

        engine.setLogo(logo);
        this.state = { set: this.firstSet(), current: 0 };
        // A browser that can not draw is found out here, before anything is shown
        carousel.renderPage(document.createElement('canvas'), this.state.set, 0, this.facts, this.lib, 0.1);
        this.element.classList.remove('is-loading');
        this.resizes = new ResizeObserver(() => this.later('resize', 50, () => { this.draw(); this.go(this.state.current, false); }));
        this.resizes.observe(this.stripTarget);
        this.refresh();
    }

    giveUp(error) {
        if (!this.alive) {
            return;
        }

        window.reportError?.(error);
        this.element.classList.remove('is-loading');
        this.element.classList.add('is-broken');
        this.workTarget.hidden = true;
        this.fallbackTarget.hidden = false;
    }

    later(name, delay, run) {
        clearTimeout(this.timers.get(name));
        this.timers.set(name, setTimeout(() => {
            if (this.alive) {
                run();
            }
        }, delay));
    }

    // ---------- pictures: refs are c<n> (a puzzle's), p<n> (the player's photos of it) and n<n> (a photo added here)

    /** `there`: only the pictures that are here by now, the same ones for all the pages of one file */
    library(there = null) {
        const controller = this;
        const solveOf = (ref) => controller.facts.solves[controller.pictures.get(ref)?.solve];

        return {
            get covers() { return there ? there.covers : controller.covers; },
            get photos() { return there ? there.photos : controller.photos; },
            get colours() { return this.covers.map((ref) => controller.pictures.get(ref)?.small_image).find(Boolean) ?? null; },
            picture(ref, big = false) {
                const picture = controller.pictures.get(ref);

                return picture ? (big && picture.large_image) || picture.small_image || (there ? null : picture.stand) : null;
            },
            solve: (ref) => controller.pictures.get(ref)?.solve,
            samePuzzle: (ref, other) => solveOf(ref)?.puzzle === solveOf(other)?.puzzle,
            /** The slowest for its pieces, once there are two times to compare */
            get tough() {
                const pace = (ref) => solveOf(ref).pace;
                const timed = this.covers.filter((ref) => pace(ref));

                return timed.length > 1 ? timed.reduce((a, b) => (pace(b) > pace(a) ? b : a)) : null;
            },
            coverOfSolve(index) { return this.covers.find((ref) => this.solve(ref) === index); },
        };
    }

    /** All of them, a few at a time. Resolves when the first ones are there (or will not come) */
    loadAll(order) {
        this.queue = order.slice(FIRST_PICTURES);
        const first = Promise.all(order.slice(0, FIRST_PICTURES).map((ref) => this.small(ref)));
        Array.from({ length: BEHIND }, () => this.loadRest());

        return first;
    }

    /** What the pages do not show yet, behind everything they do */
    async loadRest() {
        while (this.alive && this.queue.length) {
            let ref;

            try {
                // Chosen when its turn comes: meanwhile the pages may have asked for it themselves
                await this.slot(2, async () => {
                    ref = this.queue.shift();
                    const { small } = this.pictures.get(ref) ?? {};

                    if (small && !this.asked.has(small)) {
                        this.asked.set(small, engine.load(small));
                        await this.asked.get(small).catch(() => {});
                    }
                });
            } catch {
                return;
            }

            if (ref) {
                await this.small(ref);
            }
        }
    }

    /** A picture the pages show, or wait for. The same puzzle twice in a month is one picture */
    async small(ref) {
        const picture = this.pictures.get(ref);

        if (!picture || picture.small_image) {
            return;
        }

        if (!this.asked.has(picture.small)) {
            this.asked.set(picture.small, this.slot(0, () => engine.load(picture.small)));
        }

        try {
            picture.small_image = await this.asked.get(picture.small);
        } catch {
            this.leaveOut(ref);
        }

        if (this.state) {
            this.later('arrived', 250, () => this.redraw());
            this.later('thumbnails', 900, () => this.buildPanel(true));
        }
    }

    /** Small and large together, never more than AT_ONCE under way: each is a request our server works on. 0 goes first */
    async slot(place, run) {
        while (this.asking >= AT_ONCE) {
            await new Promise((resolve) => { this.waiting[place].push(resolve); });
        }

        const next = () => this.waiting.find((line) => line.length)?.shift()();

        if (!this.alive) {
            next();
            throw new Error('The editor is closed');
        }

        this.asking += 1;

        try {
            return await run();
        } finally {
            this.asking -= 1;
            next();
        }
    }

    leaveOut(ref) {
        this.pictures.delete(ref);
        this.covers = this.covers.filter((other) => other !== ref);
        this.photos = this.photos.filter((other) => other !== ref);
    }

    /** The pages that show few pictures show them large */
    large(only = null) {
        const shown = (pages) => pages.filter(carousel.showsBig).flatMap((page) => carousel.picturesOf(page, this.lib));
        const { pages } = this.state.set;
        const wanted = [...new Set(shown(pages))].slice(0, MAX_LARGE);
        const asked = only === null ? wanted : shown([pages[only]]);

        return { wanted, missing: wanted.filter((ref) => asked.includes(ref) && this.pictures.get(ref)?.large && !this.pictures.get(ref).large_image) };
    }

    async loadLarge() {
        const { wanted, missing } = this.large();
        const kept = [...this.pictures.entries()].filter(([ref, picture]) => picture.large && picture.large_image && !wanted.includes(ref));

        kept.slice(0, Math.max(0, kept.length + wanted.length - MAX_LARGE)).forEach(([, picture]) => { picture.large_image = null; });

        await Promise.all(missing.map(async (ref) => {
            const picture = this.pictures.get(ref);
            // One request for a picture asked for twice
            picture.asking ??= this.slot(1, () => engine.load(picture.large)).catch(() => null);
            const image = await picture.asking;
            picture.asking = null;

            if (image === null) {
                // The small one stays
                picture.large = null;
            } else {
                picture.large_image = image;
            }
        }));

        return missing.length > 0;
    }

    /** The small pictures the pages (or one of them) show that are not here yet */
    missing(only = null) {
        return carousel.usedBy(this.state.set, this.facts, this.lib, only).filter((ref) => !this.pictures.get(ref)?.small_image);
    }

    /** Waits for the pictures of the pages, not for the rest of the month. False: some did not come in time */
    async allHere(only, limit) {
        const { version } = this;
        let wake;
        const changed = new Promise((resolve) => { wake = resolve; });
        this.wakes.add(wake);
        const hint = limit && setTimeout(() => this.tellLoading(true), 400);

        try {
            while (this.alive && version === this.version) {
                const coming = this.missing(only).map((ref) => this.small(ref));

                if (this.large(only).missing.length) {
                    coming.push(this.loadLarge());
                }

                if (coming.length === 0) {
                    return true;
                }

                if (limit?.late) {
                    break;
                }

                // Once more after it: one that is left out gives its place to another
                await Promise.race([Promise.all(coming), changed, ...(limit ? [limit.over] : [])]);
            }

            return false;
        } finally {
            this.wakes.delete(wake);
            clearTimeout(hint);
        }
    }

    tellLoading(loading) {
        if (this.alive && this.waits !== loading) {
            this.waits = loading;
            this.mark();
        }
    }

    // ---------- drawing

    /** The pages the editor opens with */
    firstSet() {
        return this.make(this.facts.solves.length === 1 && this.photos.length ? 'album' : 'letters', 'post');
    }

    make(key, format, show = { name: !this.facts.private, times: true }) {
        return carousel.makeSet(key, this.facts, this.lib, format, show);
    }

    /** Pages made before this are old, and whoever waits for their pictures starts again */
    changed() {
        this.version += 1;
        this.ready = null;
        this.wakes.forEach((wake) => wake());
    }

    /** Everything after a change of the state */
    refresh(panel = true) {
        this.changed();
        this.state.current = Math.min(this.state.current, this.state.set.pages.length - 1);
        this.formatTargets.forEach((button) => button.setAttribute('aria-pressed', String(button.value === this.state.set.format)));
        this.undoTarget.disabled = this.history.length === 0;
        this.redraw();

        if (panel) {
            this.buildPanel();
        }
    }

    redraw() {
        this.revision = (this.revision ?? 0) + 1;
        cancelAnimationFrame(this.frame);
        this.frame = requestAnimationFrame(() => {
            this.draw();
            this.mark();
        });
        this.later('large', 120, async () => {
            if (this.queue.length) {
                // These pages' pictures before the rest of the month
                this.missing().forEach((ref) => this.small(ref));
            }

            if (await this.loadLarge() && this.alive) {
                this.redraw();
            }
        });

        if (this.sharesFiles || this.app) {
            this.later('files', 1200, () => {
                // Not yet: the last picture to come is back here
                if (this.missing().length + this.large().missing.length === 0) {
                    this.makeFiles().catch(() => {});
                }
            });
        }
    }

    draw() {
        const { set, current } = this.state;
        const [width, height] = engine.FORMATS[set.format];
        const { clientWidth, clientHeight } = this.stripTarget;
        const scale = Math.min((clientHeight - 24) / height, (clientWidth - 64) / width);

        if (scale <= 0) {
            return;
        }

        const pages = this.stripTarget.children;

        while (pages.length > set.pages.length) {
            this.stripTarget.lastChild.remove();
        }

        while (pages.length < set.pages.length) {
            this.stripTarget.append(node('div', { class: 'mre-page', 'data-action': 'click->month-recap#tapPage' }, node('canvas', { role: 'img' })));
        }

        this.unit = scale;
        this.pageWidth = width * scale;
        this.stripTarget.style.padding = `0 ${(clientWidth - this.pageWidth) / 2}px`;
        this.hits = [];
        [...pages].forEach((page, i) => {
            const canvas = page.firstElementChild;
            canvas.style.width = `${width * scale}px`;
            canvas.style.height = `${height * scale}px`;
            canvas.setAttribute('aria-label', this.textsValue.pages[set.pages[i].type]);
        });

        // The page in view at once, the others right after it: a long month takes a phone a moment
        const { revision } = this;
        const order = set.pages.map((_, i) => i).sort((a, b) => Math.abs(a - current) - Math.abs(b - current));
        const next = () => {
            const i = order.shift();

            if (i === undefined || !this.alive || revision !== this.revision || !pages[i]) {
                return;
            }

            this.hits[i] = this.drawPage(pages[i].firstElementChild, set, i, Math.min(1, scale * Math.min(2, window.devicePixelRatio || 1)));

            if (order.length >= set.pages.length - 2) {
                next();
            } else {
                setTimeout(next, 0);
            }
        };
        next();
    }

    drawPage(canvas, set, i, scale) {
        try {
            return carousel.renderPage(canvas, set, i, this.facts, this.lib, scale).hits;
        } catch (error) {
            // One page that can not be drawn does not take the others with it
            window.reportError?.(error);

            return [];
        }
    }

    mark() {
        const { set, current } = this.state;
        const count = set.pages.length;
        [...this.stripTarget.children].forEach((page, i) => page.classList.toggle('is-current', i === current));
        this.dotsTarget.replaceChildren(...set.pages.map((_, i) => node('i', { class: i === current ? 'is-on' : null })));
        this.dotsTarget.setAttribute('aria-label', this.textsValue.pageOf.replace('%page%', current + 1).replace('%pages%', count));
        this.tellActions(count);
    }

    /** The row of buttons under the pages: its words, and which of them there are */
    tellActions(count) {
        this.mainTextTarget.textContent = this.waits ? this.textsValue.loading : (this.sharesFiles || this.app ? this.textsValue.share : this.textsValue.save)[count - 1];
        this.mainTarget.querySelector('i').className = `bi bi-${this.sharesFiles || this.app ? 'share' : 'download'}`;
        // A phone's Safari keeps a download among the files - there "Save Image" is in the share window
        this.oneTarget.hidden = count === 1 || this.app || (this.sharesFiles && isAppleTouch());
        this.actionsTarget.classList.remove('is-untold');
    }

    // ---------- moving between the pages

    go(i, smooth = true) {
        this.state.current = Math.max(0, Math.min(this.state.set.pages.length - 1, i));
        const still = !smooth || prefersReducedMotion();
        this.held = true;
        this.later('held', still ? 80 : 550, () => { this.held = false; });
        const page = this.stripTarget.children[this.state.current];

        if (page) {
            this.stripTarget.scrollTo({ left: page.offsetLeft - (this.stripTarget.clientWidth - page.offsetWidth) / 2, behavior: still ? 'instant' : 'smooth' });
        }

        this.mark();
    }

    scrolled() {
        if (this.held || !this.state || !this.pageWidth) {
            return;
        }

        const middle = this.stripTarget.scrollLeft + this.stripTarget.clientWidth / 2;
        const pages = [...this.stripTarget.children];
        const distance = (page) => Math.abs(page.offsetLeft + page.offsetWidth / 2 - middle);
        const nearest = pages.indexOf(pages.reduce((best, page) => (distance(page) < distance(best) ? page : best), pages[0]));

        if (nearest !== this.state.current) {
            this.state.current = nearest;
            this.mark();
            this.later('panel', 120, () => this.aboutThisPage());
        }
    }

    aboutThisPage() {
        if (this.tab === 'page' || this.tab === 'pages' || this.tab === 'design') {
            this.buildPanel();
        }
    }

    step(event) {
        const by = { ArrowLeft: -1, ArrowRight: 1 }[event.key];

        if (by) {
            event.preventDefault();
            this.go(this.state.current + by);
            this.aboutThisPage();
        }
    }

    /** What is tapped on the page is what can be changed */
    tapPage(event) {
        const i = [...this.stripTarget.children].indexOf(event.currentTarget);

        if (i !== this.state.current) {
            this.go(i);
            this.aboutThisPage();

            return;
        }

        const box = event.currentTarget.firstElementChild.getBoundingClientRect();
        const [x, y] = [(event.clientX - box.left) / this.unit, (event.clientY - box.top) / this.unit];
        const hit = [...(this.hits[i] ?? [])].reverse().find((area) => x >= area.x && x <= area.x + area.w && y >= area.y && y <= area.y + area.h);
        this.showTab('page');

        if (hit?.kind === 'photo') {
            this.openPicker();
        } else if (hit?.kind === 'text') {
            this.panelTarget.querySelector('input')?.focus();
        }
    }

    // ---------- changes

    remember() {
        this.history.push(JSON.stringify(this.state));
        this.history = this.history.slice(-60);
    }

    change(run) {
        this.remember();
        run(this.state.set, this.state.set.pages[this.state.current]);
        this.refresh();
    }

    undo() {
        const before = this.history.pop();

        if (before) {
            this.state = JSON.parse(before);
            this.typing = false;
            this.refresh();
            this.afterDraw(() => this.go(this.state.current, false));
        }
    }

    afterDraw(run) {
        requestAnimationFrame(() => {
            if (this.alive) {
                run();
            }
        });
    }

    pickFormat({ currentTarget }) {
        this.change((set) => { set.format = currentTarget.value; });
        this.afterDraw(() => this.go(this.state.current, false));
    }

    pickSet({ currentTarget }) {
        this.change((set) => { this.state = { set: this.make(currentTarget.value, set.format, set.show), current: 0 }; });
        this.afterDraw(() => this.go(0, false));
    }

    pickLook({ currentTarget }) {
        this.change((set) => { Object.assign(set, { look: currentTarget.value, key: null }); });
    }

    pickTheme({ currentTarget }) {
        this.change((set) => { set.theme = currentTarget.value; });
    }

    toggle({ currentTarget }) {
        this.change((set) => {
            if (currentTarget.value === 'flow') {
                set.flow = !set.flow;
            } else {
                set.show[currentTarget.value] = !set.show[currentTarget.value];
            }
        });
    }

    surprise() {
        const looks = Object.keys(carousel.LOOKS);
        const pick = (list, not) => list.filter((one) => one !== not)[Math.floor(Math.random() * (list.length - 1))];
        this.change((set) => { Object.assign(set, { look: pick(looks, set.look), theme: pick(carousel.THEMES, set.theme), key: null }); });
    }

    toggleStat({ currentTarget }) {
        const { set, current } = this.state;
        const page = set.pages[current];
        const { maxStats } = carousel.PAGES[page.type];
        const chosen = carousel.statsOf(set, page, this.facts);
        const key = currentTarget.value;

        if (chosen.includes(key)) {
            if (chosen.length === 1 && page.type === 'numbers') {
                this.toast(this.textsValue.keepOne, 'info');
            } else {
                this.change((_, changed) => { changed.stats = chosen.filter((one) => one !== key); });
            }
        } else if (chosen.length >= maxStats) {
            this.toast(this.textsValue.fits[maxStats - 1], 'info');
        } else {
            this.change((_, changed) => { changed.stats = [...chosen, key]; });
        }
    }

    startTyping() {
        this.typing = false;
    }

    type({ currentTarget }) {
        if (!this.typing) {
            this.remember();
            this.typing = true;
        }

        // The page the field was made for: the strip may have been swiped to another meanwhile
        this.writing.text = currentTarget.value.trim() || undefined;
        // At once, only the drawing waits: a tap on Share may be the very thing that ends the typing
        this.changed();
        this.later('text', 120, async () => {
            this.refresh(false);
            // Letters no other text had
            await engine.fonts(currentTarget.value, carousel.FONTS);

            if (this.alive) {
                this.refresh(false);
            }
        });
    }

    // ---------- the pages

    pickPage({ currentTarget }) {
        if (this.dropped) {
            return;
        }

        this.go(Number(currentTarget.value));
        this.buildPanel();
    }

    movePage({ currentTarget }) {
        const { set, current } = this.state;
        const to = current + Number(currentTarget.value);

        if (to >= 0 && to < set.pages.length) {
            this.change(({ pages }) => {
                [pages[current], pages[to]] = [pages[to], pages[current]];
                this.state.current = to;
            });
            this.afterDraw(() => this.go(to));
        }
    }

    removePage() {
        if (this.state.set.pages.length === 1) {
            this.toast(this.textsValue.keepPage, 'info');

            return;
        }

        this.change(({ pages }) => {
            pages.splice(this.state.current, 1);
            this.state.current = Math.max(0, this.state.current - 1);
        });
        this.afterDraw(() => this.go(this.state.current));
    }

    /** A long press lifts a page, then it goes where the finger goes (the two buttons do the same without one) */
    lift(event) {
        const page = event.target.closest('[data-page]');
        this.dropped = false;

        if (!page || event.button > 0) {
            return;
        }

        const rail = event.currentTarget;
        const start = { x: event.clientX, y: event.clientY };
        let lifted = false;
        // A finger on its way through the row must be able to scroll it: only a lifted page holds it still
        const hold = (touch) => { if (lifted) touch.preventDefault(); };
        const move = (pointer) => {
            if (!lifted) {
                if (Math.hypot(pointer.clientX - start.x, pointer.clientY - start.y) > 8) {
                    stop();
                }

                return;
            }

            const other = [...rail.querySelectorAll('[data-page]')].find((one) => {
                const box = one.getBoundingClientRect();

                return one !== page && pointer.clientX > box.left && pointer.clientX < box.right && pointer.clientY > box.top && pointer.clientY < box.bottom;
            });

            if (other) {
                other[page.compareDocumentPosition(other) & Node.DOCUMENT_POSITION_FOLLOWING ? 'after' : 'before'](page);
            }
        };
        const stop = () => {
            clearTimeout(this.timers.get('lift'));
            rail.removeEventListener('touchmove', hold);
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', drop);
            window.removeEventListener('pointercancel', stop);
            page.classList.remove('is-lifted');
        };
        const drop = () => {
            stop();

            if (lifted) {
                const order = [...rail.querySelectorAll('[data-page]')].map((one) => Number(one.value));
                // The click that ends the press is not a choice of a page
                this.dropped = true;
                this.later('dropped', 300, () => { this.dropped = false; });

                if (order.some((from, to) => from !== to)) {
                    this.change((set) => {
                        set.pages = order.map((i) => set.pages[i]);
                        this.state.current = order.indexOf(Number(page.value));
                    });
                    this.afterDraw(() => this.go(this.state.current));
                }
            }
        };
        rail.addEventListener('touchmove', hold, { passive: false });
        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', drop);
        window.addEventListener('pointercancel', stop);
        this.later('lift', event.pointerType === 'mouse' ? 150 : 350, () => {
            lifted = true;
            page.classList.add('is-lifted');
            navigator.vibrate?.(10);
        });
    }

    openAdder() {
        if (this.state.set.pages.length >= carousel.MAX_PAGES) {
            this.toast(this.textsValue.full, 'info');

            return;
        }

        const { set } = this.state;
        const types = Object.keys(carousel.PAGES).filter((type) => carousel.usable(type, this.facts, this.lib));
        this.openSheet(this.textsValue.addPage, node('div', { class: 'mre-types' }, ...types.map((type) => {
            const canvas = node('canvas');
            this.drawPage(canvas, { ...set, format: 'post', flow: false, pages: [carousel.makePage(type)] }, 0, 0.2);

            return node('button', { type: 'button', class: 'rpe-thumb mre-type', value: type, 'data-action': 'month-recap#addPage' }, canvas, this.textsValue.pages[type]);
        })));
    }

    addPage({ currentTarget }) {
        this.closeSheet();
        this.change(({ pages }) => {
            this.state.current += 1;
            pages.splice(this.state.current, 0, carousel.makePage(currentTarget.value));
        });
        this.afterDraw(() => this.go(this.state.current));
    }

    // ---------- the picture picker: the numbers are the order

    openPicker() {
        const page = this.state.set.pages[this.state.current];
        this.picked = [...carousel.picturesOf(page, this.lib)];
        this.buildPicker();
    }

    buildPicker() {
        const { max } = carousel.PAGES[this.state.set.pages[this.state.current].type];
        const choice = (ref) => {
            const { small, solve } = this.pictures.get(ref);
            const place = this.picked.indexOf(ref);

            return node(
                'button',
                { type: 'button', value: ref, 'aria-pressed': String(place >= 0), 'aria-label': this.facts.solves[solve]?.puzzle ?? this.textsValue.picker.mine, 'data-action': 'month-recap#pick' },
                node('img', { src: small, alt: '', loading: 'lazy' }),
                ...(place < 0 ? [] : [node('b', {}, max === 1 ? '✓' : String(place + 1))]),
            );
        };
        const use = node('button', { type: 'button', class: 'btn btn-primary', 'data-action': 'month-recap#usePicked' }, this.textsValue.picker.use[Math.max(1, this.picked.length) - 1]);
        use.disabled = this.picked.length === 0;
        const scrolled = this.sheetBodyTarget.scrollTop;
        const again = !this.sheetTarget.hidden;
        this.openSheet(
            max === 1 ? this.textsValue.picker.one : this.textsValue.picker.many,
            node('h3', { class: 'mre-label' }, this.textsValue.picker.mine),
            node(
                'div',
                { class: 'mre-pick' },
                node('button', { type: 'button', class: 'mre-pick__add', 'aria-label': this.textsValue.photo.add, 'data-action': 'month-recap#chooseFile' }, ownIcon('plus')),
                ...this.photos.map(choice),
            ),
            ...(this.covers.length ? [node('h3', { class: 'mre-label' }, this.textsValue.picker.covers), node('div', { class: 'mre-pick' }, ...this.covers.map(choice))] : []),
            node('div', { class: 'mre-sheet-foot' }, use),
        );

        if (again) {
            this.sheetBodyTarget.scrollTop = scrolled;
        }
    }

    pick({ currentTarget }) {
        const { max } = carousel.PAGES[this.state.set.pages[this.state.current].type];
        const ref = currentTarget.value;

        if (max === 1) {
            this.picked = [ref];
        } else if (this.picked.includes(ref)) {
            this.picked = this.picked.filter((one) => one !== ref);
        } else if (this.picked.length < max) {
            this.picked.push(ref);
        } else {
            this.toast(this.textsValue.fits[max - 1], 'info');

            return;
        }

        this.buildPicker();
        this.sheetBodyTarget.querySelector(`button[value="${ref}"]`)?.focus({ preventScroll: true });
    }

    usePicked() {
        this.closeSheet();
        this.change((_, page) => { page.pictures = clone(this.picked); });
    }

    chooseFile() {
        this.fileTarget.click();
    }

    /** Photos from this device stay on it: they are only drawn */
    async addPhotos() {
        const { max } = carousel.PAGES[this.state.set.pages[this.state.current].type];
        const files = [...this.fileTarget.files];
        this.fileTarget.value = '';

        for (const file of files) {
            const url = URL.createObjectURL(file);

            try {
                const image = await engine.load(url);

                if (!this.alive) {
                    URL.revokeObjectURL(url);

                    return;
                }

                const ref = `n${this.added.length}`;
                this.added.push(url);
                this.pictures.set(ref, { small: url, large: null, ratio: null, small_image: image });
                this.photos = [...this.photos, ref];
                this.picked = max === 1 ? [ref] : [...(this.picked ?? []), ref].slice(0, max);
            } catch {
                URL.revokeObjectURL(url);
                this.toast(this.textsValue.photo.failed, 'danger');
            }
        }

        if (!this.sheetTarget.hidden) {
            this.buildPicker();
        }
    }

    // ---------- the sheet

    openSheet(title, ...content) {
        const close = node('button', { type: 'button', class: 'rpe-icon', 'aria-label': this.textsValue.close, 'data-action': 'month-recap#closeSheet' }, icon('x-lg'));
        this.sheetBodyTarget.replaceChildren(node('div', { class: 'mre-sheet-head' }, node('h2', { class: 'h5 mb-0', id: 'mre-sheet-title' }, title), close), ...content);

        if (this.sheetTarget.hidden) {
            this.before = document.activeElement;
            this.sheetTarget.hidden = false;
            this.sheetBodyTarget.scrollTop = 0;
            close.focus({ preventScroll: true });
        }
    }

    closeSheet() {
        this.sheetTarget.hidden = true;
        this.before?.focus?.({ preventScroll: true });
    }

    closeSheetOutside(event) {
        if (event.target === this.sheetTarget) {
            this.closeSheet();
        }
    }

    // ---------- the panel under the pages

    openTab({ currentTarget }) {
        this.showTab(currentTarget.value);
    }

    showTab(name) {
        const other = this.tab !== name;
        this.tab = name;
        this.buildPanel();

        if (other) {
            this.panelTarget.scrollTop = 0;
        }
    }

    /** `behind`: only because a picture came, nobody asked for it */
    buildPanel(behind = false) {
        // Somebody holds a page, or is about to write: nothing is taken from under their hands
        if (this.panelTarget.querySelector('.is-lifted') || (behind && this.panelTarget.querySelector('input:focus'))) {
            return;
        }

        this.typing = false;
        this.tabTargets.forEach((tab) => tab.setAttribute('aria-selected', String(tab.value === this.tab)));
        this.panelTarget.setAttribute('aria-labelledby', `mre-tab-${this.tab}`);
        const scrolled = this.panelTarget.querySelector('.rpe-rail')?.scrollLeft ?? 0;
        this.thumbnails = [];
        rebuild(this.panelTarget, ...{ sets: () => this.setsPanel(), design: () => this.designPanel(), page: () => this.pagePanel(), pages: () => this.pagesPanel() }[this.tab]());
        const rail = this.panelTarget.querySelector('.rpe-rail');

        if (rail) {
            rail.scrollLeft = scrolled;
        }

        this.drawThumbnails();
    }

    /** One after another, so the panel is there at once */
    drawThumbnails() {
        const queue = this.thumbnails;
        const next = () => {
            const [canvas, set, i] = queue.shift() ?? [];

            if (canvas && this.alive && queue === this.thumbnails) {
                this.drawPage(canvas, set, i, 0.18);
                setTimeout(next, 0);
            }
        };
        next();
    }

    thumbnail(set, i) {
        const canvas = node('canvas');
        this.thumbnails.push([canvas, set, i]);

        return canvas;
    }

    setsPanel() {
        const { set } = this.state;

        return [node('div', { class: 'rpe-rail' }, ...Object.keys(carousel.SETS).map((key) => {
            const made = this.make(key, 'post', set.show);
            const pages = made.pages.slice(0, 2).map((_, i) => this.thumbnail(made, i));

            return node('button', { type: 'button', class: 'rpe-thumb mre-set', value: key, 'aria-pressed': String(set.key === key), 'data-action': 'month-recap#pickSet' }, node('span', { class: `mre-fan${pages.length === 1 ? ' mre-fan--one' : ''}` }, ...pages), this.textsValue.sets[key]);
        }))];
    }

    designPanel() {
        const { set, current } = this.state;
        const { texts } = { texts: this.textsValue };
        const switchOf = (name, text, on) => node('button', { type: 'button', class: 'rpe-chip', value: name, 'aria-pressed': String(Boolean(on)), 'data-action': 'month-recap#toggle' }, node('i', { class: 'rpe-chip__check' }), text);

        return [
            node('div', { class: 'rpe-rail' }, ...Object.keys(carousel.LOOKS).map((look) => node('button', { type: 'button', class: 'rpe-thumb', value: look, 'aria-pressed': String(set.look === look), 'data-action': 'month-recap#pickLook' }, this.thumbnail({ ...set, format: 'post', look }, current), texts.looks[look]))),
            node('div', { class: 'rpe-tones' }, texts.colour, ...carousel.THEMES.map((theme) => node('button', {
                type: 'button', class: 'rpe-tone', value: theme, style: `background:${carousel.groundOf(set.look, theme, this.lib.colours)}`,
                'aria-label': texts.colours[theme], title: texts.colours[theme], 'aria-pressed': String(set.theme === theme), 'data-action': 'month-recap#pickTheme',
            }))),
            node(
                'div',
                { class: 'rpe-facts mre-switches' },
                ...(set.pages.length > 1 && (set.look === 'big' || this.covers.length + this.photos.length > 0) ? [switchOf('flow', texts.flows[set.look], set.flow)] : []),
                switchOf('name', texts.name, set.show.name),
                switchOf('times', texts.times, set.show.times),
                node('button', { type: 'button', class: 'rpe-chip', 'data-action': 'month-recap#surprise' }, icon('dice-5'), texts.surprise),
            ),
        ];
    }

    pagePanel() {
        const { set, current } = this.state;
        const page = set.pages[current];
        const type = carousel.PAGES[page.type];
        const texts = this.textsValue;
        const label = (text, hint) => node('h3', { class: 'mre-label' }, text, ...(hint ? [' ', node('small', {}, hint)] : []));
        const words = [];
        const pictures = [];
        const statistics = [];

        if (type.text) {
            const input = node('input', {
                type: 'text', class: 'form-control rpe-caption', maxlength: type.long ? 120 : 40, placeholder: type.text(this.facts, set.look) || texts.addTitle, 'aria-label': texts.words,
                'data-action': 'focus->month-recap#startTyping input->month-recap#type',
            });
            input.value = page.text ?? '';
            this.writing = page;
            words.push(label(texts.words), input);
        }

        if (type.pictures) {
            pictures.push(label(texts.pictures), node(
                'div',
                { class: 'mre-used' },
                ...carousel.picturesOf(page, this.lib).map((ref) => node('img', { src: this.pictures.get(ref).small, alt: '' })),
                node('button', { type: 'button', class: 'rpe-chip', 'data-action': 'month-recap#openPicker' }, icon('images'), texts.choose),
            ));
        }

        if (type.stats) {
            const chosen = carousel.statsOf(set, page, this.facts);
            statistics.push(label(texts.statistics, texts.statisticsHint[type.maxStats - 1]), node('div', { class: 'rpe-facts' }, ...carousel.statsFor(set, this.facts).map((key) => [key, this.facts.stats[key]]).map(([key, stat]) => node(
                'button',
                { type: 'button', class: 'rpe-chip', value: key, 'aria-pressed': String(chosen.includes(key)), 'data-action': 'month-recap#toggleStat' },
                node('i', { class: 'rpe-chip__check' }),
                node('span', {}, stat.name, ' ', node('b', {}, stat.value)),
            ))));
        }

        const note = texts.notes[page.type];

        return [
            ...(note ? [node('p', { class: 'mre-note' }, note)] : []),
            // The numbers page is about its numbers, every other one about its pictures and words
            ...(page.type === 'numbers' ? [...statistics, ...words] : [...pictures, ...words, ...statistics]),
        ];
    }

    pagesPanel() {
        const { set, current } = this.state;
        const texts = this.textsValue;
        const tool = (action, value, name, text) => node('button', { type: 'button', class: 'rpe-chip rpe-chip--tool', value, 'data-action': `month-recap#${action}` }, icon(name), text);

        return [
            node(
                'div',
                { class: 'rpe-rail', 'data-action': 'pointerdown->month-recap#lift' },
                ...set.pages.map((page, i) => node('button', { type: 'button', class: 'rpe-thumb', value: i, 'data-page': true, 'aria-pressed': String(i === current), 'data-action': 'month-recap#pickPage' }, this.thumbnail({ ...set, format: 'post' }, i), texts.pages[page.type])),
                node('button', { type: 'button', class: 'rpe-thumb', 'data-action': 'month-recap#openAdder' }, node('span', { class: 'rpe-thumb__add' }, ownIcon('plus')), texts.addPage),
            ),
            node('div', { class: 'rpe-tools' }, tool('movePage', '-1', 'arrow-left', texts.earlier), tool('movePage', '1', 'arrow-right', texts.later), tool('removePage', '', 'trash', texts.remove)),
        ];
    }

    // ---------- out

    /** Every page as a file of its own, named so that any list keeps their order */
    async makeFiles(only = null, limit = null) {
        const { version } = this;
        const stillTheSame = () => {
            if (!this.alive || version !== this.version) {
                throw new Error('Changed meanwhile');
            }
        };

        // Made without a picture: good until that one is here too
        if (only === null && this.ready && (this.whole || this.missing().length + this.large().missing.length > 0)) {
            return this.ready;
        }

        const whole = await this.allHere(only, limit);
        stillTheSame();
        const here = (ref) => Boolean(this.pictures.get(ref)?.small_image);
        const lib = this.library({ covers: this.covers.filter(here), photos: this.photos.filter(here) });
        const { set } = this.state;
        const files = [];

        for (const [i, page] of set.pages.entries()) {
            if (only !== null && i !== only) {
                continue;
            }

            const canvas = document.createElement('canvas');
            carousel.renderPage(canvas, set, i, this.facts, lib, 1);
            const blob = await blobOf(canvas, 'image/jpeg');
            // Phones give a page little canvas memory
            canvas.width = 0;
            files.push(new File([blob], `myspeedpuzzling-${this.monthValue}-${String(i + 1).padStart(2, '0')}-${page.type}.jpg`, { type: 'image/jpeg', lastModified: Date.now() }));
            stillTheSame();
        }

        if (only === null) {
            Object.assign(this, { ready: files, whole });
        }

        return files;
    }

    async busy(button, run) {
        if (button.disabled || !this.state) {
            return;
        }

        button.disabled = true;
        button.classList.add('is-busy');

        try {
            await run();
        } catch {
            this.toast(this.textsValue.failed, 'danger');
        } finally {
            button.disabled = false;
            button.classList.remove('is-busy');
        }
    }

    /** A change made while the files were made starts them again - the newest pages go out. One wait for them all */
    async currentFiles(only = null) {
        const limit = { late: false };
        limit.over = new Promise((resolve) => { limit.timer = setTimeout(() => { limit.late = true; resolve(); }, OUT_WAIT); });

        try {
            for (;;) {
                try {
                    return await this.makeFiles(only, limit);
                } catch (error) {
                    if (!this.alive || error?.message !== 'Changed meanwhile') {
                        throw error;
                    }
                }
            }
        } finally {
            clearTimeout(limit.timer);
            this.tellLoading(false);
        }
    }

    lead() {
        return this.busy(this.mainTarget, async () => {
            const files = await this.currentFiles();

            if (this.app) {
                await this.handOver('share', files, ({ result }) => {
                    // iOS tells once the window is closed. Android never does: an open window is not a shared month, the card stays
                    if (result === 'completed') {
                        this.tellShared();
                        this.toast(this.textsValue.stays);
                    } else if (result !== 'opened' && result !== 'cancelled') {
                        this.toast(this.textsValue.failed, 'danger');
                    }
                });

                return;
            }

            if (this.sharesFiles && navigator.canShare({ files })) {
                try {
                    await navigator.share({ files });
                    this.tellShared();
                    this.toast(this.textsValue.stays);
                } catch (error) {
                    if (error?.name === 'NotAllowedError') {
                        // The pages took longer than the tap lasts - they are ready now
                        this.toast(this.textsValue.ready, 'info');
                    } else if (error?.name !== 'AbortError') {
                        throw error;
                    }
                }

                return;
            }

            download(files.length === 1 ? files[0] : await zip(files, `myspeedpuzzling-${this.monthValue}.zip`));
            this.toast(this.textsValue.downloaded);
            this.tellShared();
        });
    }

    /** An app that takes the pages also says whether this phone can save them */
    async askTheApp() {
        if (this.app) {
            const { saves } = await askAboutPictures();

            if (this.alive && this.hasSaveTarget) {
                this.saveTarget.hidden = saves === false;
            }
        }
    }

    /** All the pages into the phone's photos, in their order */
    saveAll() {
        return this.busy(this.saveTarget, async () => {
            const files = await this.currentFiles();
            await this.handOver('save', files, ({ result }) => {
                if (result === 'saved') {
                    this.tellShared();
                }

                this.toast({ saved: this.textsValue.saved[files.length - 1], denied: this.textsValue.denied }[result] ?? this.textsValue.failed, result === 'saved' ? 'success' : 'danger');
            });
        });
    }

    /** Waits for its turn and for the app's first word; what it says later still counts */
    handOver(event, files, answered) {
        return inTurn(async () => {
            const batch = await handPictures(files, () => this.alive);

            if (batch === null) {
                return;
            }

            const said = await askForThem(event, batch, { answered, left: this.left, wait: event === 'save' ? SAVE_MS : OPEN_MS });

            // Somebody may still be reading the question about their photos: nothing is said then
            if (!said && this.alive && event !== 'save') {
                throw new Error('The app opened nothing');
            }
        });
    }

    saveThis() {
        return this.busy(this.oneTarget, async () => {
            download((await this.currentFiles(this.state.current))[0]);
            this.toast(this.textsValue.downloaded);
            this.tellShared();
        });
    }

    async copyText() {
        try {
            await navigator.clipboard.writeText(`${this.facts.post}\n#speedpuzzling #jigsawpuzzle #myspeedpuzzling`);
            this.toast(this.textsValue.textCopied);
        } catch {
            this.toast(this.textsValue.failed, 'danger');
        }
    }

    /** The card on Home has done its work. Beside the pictures, never in their way */
    tellShared() {
        if (this.told) {
            return;
        }

        this.told = true;
        const body = new FormData();
        body.append('_token', this.tokenValue);
        fetch(this.sharedUrlValue, { method: 'POST', body, credentials: 'same-origin', keepalive: true })
            .then((response) => {
                this.told = response.ok;

                if (response.ok) {
                    tellMonthShared(this.monthValue);
                }
            })
            .catch(() => { this.told = false; });
    }

    toast(message, type = 'success') {
        say(message, type);
    }
}
