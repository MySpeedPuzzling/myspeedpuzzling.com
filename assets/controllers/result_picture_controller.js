/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { compressImage } from '../image_compression.js';
import { hasNativeBridgeComponent, sendToNative } from '../native_bridge.js';
import { askAboutPictures, askForThem, handPictures, inTurn, takesPictures } from '../native_pictures.js';
import { ownIcon } from '../own_icon.js';
import { tellPhotoJoined } from '../result_picture/joined.js';
import { blobOf, canShareFiles, download, icon, isAppleTouch, keepClearOfSystemBar, node, rebuild } from '../result_picture/dom.js';
import * as engine from '../result_picture/engine.js';
import { FONTS } from '../result_picture/styles.js';
import { say } from '../floating_message.js';

/**
 * "Create your picture" (templates/result_picture/editor.html.twig, docs/features/result-picture.md): the result on the
 * player's own photo or on the puzzle's picture. Everything is drawn here, in the browser (result_picture/engine.js);
 * the server brings the texts and numbers ready in the player's language (ResultPictureFacts).
 *
 * - What is pressed is what moves: the label, or the photo under it; two fingers (or the round corner) size and tilt it.
 * - Out: the apps from 1.2.0 get the picture itself (native_pictures.js), older ones a temporary address of the site (their
 *   shells take nothing else), a browser that shares files gets
 *   the file, made ahead of the tap (Safari forgets the tap across a slow wait), any other saves it.
 * - Photos added here join the result when the picture is shared or saved - beside it, one after another, never in its way.
 * - Anything that breaks shows the way to the share sheet, which needs nothing of this.
 */
const ANSWER_MS = 30000;
// A share window opens at once or not at all
const OPEN_MS = 10000;
const REMEMBERED = 'msp-result-picture';
const MEMORY = ['format', 'style', 'show', 'all', 'caption', 'view', 'label', 'edit', 'tone', 'type', 'whole', 'source'];
// The order in the strip: what most people want first. "faster" is there only for somebody who was faster than before
const LABELS = ['on_box', 'on_sticker', 'on_card', 'on_stamp', 'on_clear', 'on_bib', 'on_note'];
const POSTERS = ['all', 'faster', 'mosaic', 'news', 'digits', 'timer', 'poster', 'letter', 'instant', 'box', 'both'];
const CORAL = '#fe696a';
// Beside others a photo is never larger than this
const SMALL_SIDE = 1000;
const LABEL_SIZE = { min: 0.45, max: 1.35 };
const clamp = (value, min, max) => Math.max(min, Math.min(max, value));
const copy = (value) => (value === undefined ? undefined : JSON.parse(JSON.stringify(value)));

/**
 * What the app says about a picture. iOS takes the bridge away with the screen, so an answer after that never comes: left
 * (also before the picture was handed over), or silent for too long, counts as handed over - only "refused" and "failed"
 * keep the photos here. Except a share window of an app that tells what comes of it: from then on only that counts.
 */
function answerFromApp() {
    let late = null;
    const reply = { wait: () => { late = setTimeout(() => reply.resolve(true), ANSWER_MS); } };
    reply.promise = new Promise((resolve) => {
        const left = () => document.hidden && reply.resolve(true);
        reply.resolve = (saved) => {
            reply.known = true;
            clearTimeout(late);
            document.removeEventListener('visibilitychange', left);
            resolve(saved);
        };
        document.addEventListener('visibilitychange', left);
        // A look at another app, a locked phone: the window is still open behind it
        reply.willTell = () => document.removeEventListener('visibilitychange', left);
    });

    return reply;
}

export default class extends Controller {
    static targets = [
        'stage', 'canvas', 'guide', 'hint', 'undo', 'format', 'tab', 'panel', 'styles', 'tones', 'photos', 'keep', 'edits',
        'facts', 'locked', 'lockedText', 'caption', 'place', 'file', 'camera', 'sheet', 'corners', 'actions', 'main', 'save', 'story', 'label', 'joins', 'fallback', 'work',
    ];

    static values = {
        facts: Object,
        texts: Object,
        box: String,
        photos: Array,
        logo: String,
        maxPhotos: Number,
        canKeep: Boolean,
        photoUrl: String,
        shareUrl: String,
        token: String,
        title: String,
        storyApp: String,
    };

    async connect() {
        this.alive = true;
        this.left = new Promise((resolve) => { this.leave = resolve; });
        this.handing = new Set();
        this.opening = false;
        this.placed = null;
        this.history = [];
        this.added = [];
        this.coming = 0;
        this.comingAt = 0;
        this.adding = Promise.resolve();
        this.batches = new Set();
        this.keeping = Promise.resolve();
        this.pointers = new Map();
        this.pictures = new Map();
        this.small = new Map();
        this.looked = new Map();
        this.stale = new Set();
        this.unreachable = new Set();
        this.waits = new Set();
        this.keptBefore = this.photosValue.length;
        this.timers = new Map();
        this.native = hasNativeBridgeComponent('share');
        this.nativeImage = hasNativeBridgeComponent('image-actions');
        this.direct = takesPictures();
        this.sharesFiles = !this.native && canShareFiles();
        // Chrome's photo picker on Android has no camera (docs/features/result-photos.md "Camera on Android")
        this.camera = this.hasCameraTarget && /Android/i.test(navigator.userAgent);
        const first = this.firstFormat();
        this.press(this.formatTargets, (button) => button.value === first);
        this.element.style.setProperty('--rpe-shape', engine.FORMATS[first][0] / engine.FORMATS[first][1]);
        this.showActions();
        this.askTheApp().then(() => this.tellActions());
        this.clearSystemBar = keepClearOfSystemBar(this.element);
        this.clearSystemBar();
        this.later('bar', 1000, () => this.clearSystemBar());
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
        this.handing.forEach((reply) => reply.resolve(true));
        this.timers.forEach((timer) => clearTimeout(timer));
        cancelAnimationFrame(this.frame);
        this.resizes?.disconnect();
        this.added.forEach((photo) => URL.revokeObjectURL(photo.url));
        this.pictures.clear();
        this.small.clear();
        this.looked.clear();
        engine.forget();
    }

    async open() {
        const [logo, box, source] = await Promise.all([
            engine.load(this.logoValue).catch(() => null),
            this.boxValue ? engine.load(this.boxValue).catch(() => null) : null,
            this.firstPhoto(),
            engine.fonts(JSON.stringify(this.factsValue)),
        ]);

        if (!this.alive) {
            return;
        }

        engine.setLogo(logo);
        this.box = box;

        if (box === null && source === null) {
            throw new Error('No picture to draw on');
        }

        const remembered = this.remembered();
        this.state = {
            format: this.firstFormat(),
            style: source === null ? 'full' : this.box === null ? 'on_card' : 'on_box',
            // Somebody who keeps a private profile puts their name on it only by their own choice
            show: { time: true, puzzle: true, pieces: true, brand: true, name: !this.factsValue.private, event: true, round: true, first: true, best: true, team: true, ...remembered.show },
            all: { time: true, puzzle: true, pieces: true, brand: true, name: !this.factsValue.private, event: true, round: true, first: true, best: true, team: true, rank: true, ppm: true, prediction: true, date: true, ...remembered.all },
            caption: '',
            view: {},
            label: {},
            edit: { look: 'original', turn: 0 },
            tone: undefined,
            type: undefined,
            whole: undefined,
            source: source ?? 'box',
        };

        this.picture = source === null ? this.box : this.pictures.get(source);
        this.fallbackTarget.hidden = true;
        this.element.classList.remove('is-loading');
        this.tellActions();
        this.resizes = new ResizeObserver(() => this.redraw());
        this.resizes.observe(this.stageTarget);
        this.showTab('style');
        this.refresh();

        if (this.label()) {
            this.hintTarget.hidden = false;
            this.later('hint', 4200, () => { this.hintTarget.hidden = true; });
            this.flash(4200);
        }

        // What only some styles need comes after the first picture
        engine.fonts(JSON.stringify(this.factsValue), FONTS).then(() => {
            if (this.alive && this.state) {
                this.drawThumbnails();
                this.changed();
            }
        });
    }

    /** The picture of all the photos needs them all - they come only when somebody chooses it */
    async loadGallery() {
        const chosen = () => this.state.style === 'mosaic';
        const fetches = chosen() && this.missing().length > 0;
        // Also when another style was chosen meanwhile: the sign that something is loading goes
        this.waitFor('gallery', fetches);

        if (fetches) {
            this.fetching ??= this.fetchGallery().finally(() => { this.fetching = null; });
            await this.fetching;

            if (!this.alive) {
                return;
            }

            this.waitFor('gallery', false);
            this.drawThumbnails(['mosaic']);
        }

        if (!chosen()) {
            return;
        }

        if (this.sources().filter((source) => this.pictures.has(source) || this.small.has(source)).length + (this.state.source === 'box' ? 1 : 0) >= 2) {
            if (fetches) {
                this.changed();
            }

            return;
        }

        // Too few of them came: back to the style before, and the word why. A new tap on this one tries again
        this.toast(this.textsValue.photo.failed, 'danger');
        Object.assign(this.state, { style: this.styleBefore, label: {}, tone: undefined, type: undefined });
        this.refresh();
    }

    /** The sign over the picture stays while anything is still on its way */
    waitFor(what, on) {
        this.waits[on ? 'add' : 'delete'](what);
        this.element.classList.toggle('is-fetching', this.waits.size > 0);
    }

    /** One after another, and small */
    async fetchGallery() {
        let slow = false;

        // A photo may be added meanwhile
        for (let [source] = this.missing(); source !== undefined; [source] = this.missing()) {
            try {
                if (slow) {
                    throw new Error('The connection is too slow for more photos');
                }

                const picture = await engine.load(source, SMALL_SIDE);

                if (!this.alive) {
                    return;
                }

                this.small.set(source, picture);
            } catch (error) {
                slow ||= error?.name === 'TimeoutError';
                this.unreachable.add(source);
            }
        }
    }

    missing() {
        return this.sources().filter((source) => !this.pictures.has(source) && !this.small.has(source) && !this.unreachable.has(source));
    }

    sources() {
        return [...this.added.map((photo) => photo.url), ...this.photosValue];
    }

    /**
     * The photos of the result, the one in hand with its edits, the others with its filter; the box only when it is the one
     * in hand. For the little picture in the strip the puzzle's picture stands where a photo has not come yet
     */
    gallery(current, standIns = false) {
        const box = this.state.source === 'box' ? [current] : [];
        const others = this.sources().filter((source) => standIns || !this.unreachable.has(source)).map((source) => {
            if (source === this.state.source) {
                return current;
            }

            const picture = this.pictures.get(source) ?? this.small.get(source);

            return picture ? this.withLook(source, picture) : standIns && (this.box ?? current);
        });
        const all = [...box, ...others].filter(Boolean);

        // The one in hand is always among them
        return all.indexOf(current) < 6 ? all.slice(0, 6) : [current, ...all.filter((picture) => picture !== current)].slice(0, 6);
    }

    withLook(source, picture) {
        const { look } = this.state.edit;

        if (look === 'original') {
            return picture;
        }

        if (this.looked.get(source)?.look !== look) {
            this.looked.set(source, { look, picture: engine.look(picture, look, SMALL_SIDE) });
        }

        return this.looked.get(source).picture;
    }

    /** The first photo that can be had, else the editor starts with the box */
    async firstPhoto() {
        for (const url of this.photosValue) {
            try {
                this.pictures.set(url, await engine.load(url));

                return url;
            } catch (error) {
                // One broken photo is passed over; when the storage does not answer, the others would not come either
                if (error?.name === 'TimeoutError') {
                    return null;
                }
            }
        }

        return null;
    }

    giveUp(error) {
        if (!this.alive) {
            return;
        }

        // The apps' error beacon hears of it (base.html.twig), a browser writes it to its console
        window.reportError?.(error);
        this.element.classList.remove('is-loading');
        this.workTarget.hidden = true;
        this.fallbackTarget.hidden = false;
        this.element.classList.add('is-broken');
    }

    // ---------- drawing

    drawing(style = this.state.style, changes = {}, standIns = false) {
        const { edit } = this.state;
        const picture = engine.prepare(this.picture, { look: edit.look, turn: edit.turn, quad: edit.quad ? Object.assign([...edit.quad], { ratio: edit.ratio }) : null });

        return {
            style,
            fmt: this.state.format,
            d: this.factsValue,
            show: this.shown(style),
            pic: picture,
            picKey: this.state.source + JSON.stringify(edit),
            art: this.box,
            view: this.state.view,
            more: engine.STYLES[style].needsMore ? this.gallery(picture, standIns) : [],
            tone: this.state.tone,
            type: this.state.type,
            whole: this.state.whole,
            caption: this.state.caption,
            ov: this.state.label,
            ...changes,
        };
    }

    /** "All my numbers" starts with everything, the others with what most people want to show */
    shown(style = this.state.style) {
        return style === 'all' ? this.state.all : this.state.show;
    }

    redraw() {
        if (!this.state) {
            return;
        }

        cancelAnimationFrame(this.frame);
        this.frame = requestAnimationFrame(() => this.draw());
    }

    draw() {
        const [width, height] = engine.FORMATS[this.state.format];
        const scale = Math.min((this.stageTarget.clientWidth - 24) / width, (this.stageTarget.clientHeight - 24) / height);

        if (scale <= 0) {
            return;
        }

        this.canvasTarget.style.width = `${width * scale}px`;
        this.canvasTarget.style.height = `${height * scale}px`;

        try {
            this.placed = engine.render(this.canvasTarget, this.drawing(), Math.min(1, scale * Math.min(2, window.devicePixelRatio || 1))) || null;
        } catch (error) {
            this.recover(error);

            return;
        }

        this.drawn = this.snapshot();
        this.placeTarget.hidden = this.placed === null;
        this.guideTarget.hidden = this.placed === null;

        if (this.placed !== null) {
            const canvas = this.canvasTarget.getBoundingClientRect();
            const stage = this.stageTarget.getBoundingClientRect();
            const unit = canvas.width / width;
            Object.assign(this.guideTarget.style, {
                left: `${canvas.left - stage.left + this.placed.x * canvas.width - (this.placed.w * unit) / 2 - 6}px`,
                top: `${canvas.top - stage.top + this.placed.y * canvas.height - (this.placed.h * unit) / 2 - 6}px`,
                width: `${this.placed.w * unit + 12}px`,
                height: `${this.placed.h * unit + 12}px`,
                transform: `rotate(${this.placed.rot}rad)`,
            });
        }
    }

    /** A change that cannot be drawn is taken back - only an editor that never drew anything gives up */
    recover(error) {
        const { drawn } = this;
        this.drawn = null;

        if (!drawn) {
            this.giveUp(error);

            return;
        }

        window.reportError?.(error);
        Object.assign(this.state, drawn);
        this.picture = (drawn.source === 'box' ? this.box : this.pictures.get(drawn.source)) ?? this.picture;
        this.toast(this.textsValue.failed, 'danger');
        this.refresh();
    }

    /** Whatever changed the picture: the file made for sharing is an old one */
    changed() {
        this.revision = (this.revision ?? 0) + 1;
        this.ready = null;
        this.address = null;
        this.redraw();

        if (this.sharesFiles) {
            this.later('export', 500, () => this.makeFile().catch(() => {}));
        }
    }

    later(name, delay, run) {
        clearTimeout(this.timers.get(name));
        this.timers.set(name, setTimeout(() => {
            if (this.alive) {
                run();
            }
        }, delay));
    }

    // ---------- the controls

    refresh() {
        this.buildStyles();
        this.buildTones();
        this.buildPhotos();
        this.buildEdits();
        this.buildFacts();
        this.press(this.formatTargets, (button) => button.value === this.state.format);
        this.captionTarget.value = this.state.caption;
        this.undoTarget.disabled = this.history.length === 0;
        this.offerStory();
        this.changed();
        this.loadGallery();
    }

    press(buttons, isPressed) {
        buttons.forEach((button) => button.setAttribute('aria-pressed', String(isPressed(button))));
    }

    label() {
        return engine.STYLES[this.state.style].overlay !== undefined;
    }

    usable(name) {
        const style = engine.STYLES[name];

        return !(
            (style.needsHistory && this.factsValue.history.length < 2)
            || (style.needsPhoto && (this.state.source === 'box' || this.box === null))
            || (style.needsMore && this.sources().length + (this.state.source === 'box' ? 1 : 0) < 2)
            || (style.needsTime && !this.factsValue.seconds)
            || (name === 'on_box' && this.box === null)
        );
    }

    buildStyles() {
        const labels = LABELS.filter((name) => this.usable(name));
        const posters = POSTERS.filter((name) => this.usable(name));
        // On an own photo the labels come first, on the box the posters
        const { strip } = this.textsValue;
        const groups = this.state.source === 'box' ? [[strip.whole, ['full', ...posters]], [strip.box, labels]] : [[strip.photo, [...labels, 'full']], [strip.whole, posters]];

        if (!groups.some(([, names]) => names.includes(this.state.style))) {
            [[, [this.state.style]]] = groups;
        }

        // A thumbnail already drawn stays until its new one is ready
        const drawn = new Map([...this.stylesTarget.querySelectorAll('button')].map((button) => [button.value, button.querySelector('canvas')]));

        rebuild(this.stylesTarget, ...groups.filter(([, names]) => names.length > 0).map(([title, names]) => node(
            'div',
            { class: 'rpe-strip', role: 'group', 'aria-label': title },
            node('span', { class: 'rpe-strip__title', 'aria-hidden': 'true' }, title),
            node('div', { class: 'rpe-strip__row' }, ...names.map((name) => node(
                'button',
                { type: 'button', class: 'rpe-thumb', value: name, 'data-action': 'result-picture#pickStyle', 'aria-pressed': String(name === this.state.style) },
                drawn.get(name) ?? node('canvas', { width: 205, height: 273 }),
                this.textsValue.styles[name],
            ))),
        )));
        this.drawThumbnails();
    }

    /** One after another, between the player's taps. Each shows what a tap on it gives: only the style in hand has its own colour and letters */
    drawThumbnails(names = [...LABELS, 'full', ...POSTERS]) {
        names.forEach((name) => this.stale.add(name));
        const next = () => {
            const button = [...this.stylesTarget.querySelectorAll('button')].find(({ value }) => this.stale.has(value));

            if (!button) {
                this.stale.clear();

                return;
            }

            this.stale.delete(button.value);
            const show = { ...this.shown(button.value), name: false };
            const { tone, type } = button.value === this.state.style ? this.state : {};

            try {
                engine.render(button.querySelector('canvas'), this.drawing(button.value, { fmt: 'post', ov: {}, view: {}, whole: undefined, tone, type, show }, true), 0.19);
            } catch {
                button.remove();
            }

            this.later('thumbnails', 8, next);
        };

        this.later('thumbnails', 80, next);
    }

    buildTones() {
        const style = engine.STYLES[this.state.style];
        const colours = engine.palette(this.box ?? this.picture);
        const auto = style.auto ?? (style.overlay !== undefined ? '#fff' : `linear-gradient(135deg, ${colours.pale} 50%, ${colours.deep} 50%)`);
        const second = `hsl(${colours.second.h}, ${Math.min(64, Math.max(34, colours.second.s))}%, 80%)`;
        const tones = style.tones !== true ? {} : style.overlay !== undefined
            ? { auto, night: '#1c2333', pale: colours.pale, mid: colours.mid, coral: CORAL }
            : { auto, pale: colours.pale, second, mid: colours.mid, deep: colours.deep, sand: '#f5eedf', white: '#fff', night: '#1c2333', coral: CORAL };
        // One circle for one colour: the second of two that look the same stays away, unless it is the chosen one
        const shown = Object.entries(tones).filter(([name]) => !style.without?.includes(name)).reduce((chosen, [name, colour]) => {
            const same = chosen.findIndex(([, other]) => engine.looksSame(other, colour));

            if (same > 0 && name === this.state.tone) {
                chosen.splice(same, 1);
            }

            return same === -1 || name === this.state.tone ? [...chosen, [name, colour]] : chosen;
        }, []);

        this.tonesTarget.hidden = style.tones !== true && style.types !== true;
        // The letters first: the colours are many and run on over the edge, where nobody would look for letters
        rebuild(this.tonesTarget,
            ...(style.types === true ? Object.keys(engine.TYPES).map((name) => node('button', {
                type: 'button',
                class: `rpe-type rpe-type--${name}`,
                value: name,
                'aria-label': this.textsValue.types[name],
                title: this.textsValue.types[name],
                'aria-pressed': String((this.state.type ?? 'modern') === name),
                'data-action': 'result-picture#pickType',
            }, 'Aa')) : []),
            ...(style.types === true && shown.length > 0 ? [node('span', { class: 'rpe-tones__line' })] : []),
            ...(shown.length > 0 ? [this.textsValue.colour] : []),
            ...shown.map(([name, colour]) => node('button', {
                type: 'button',
                class: 'rpe-tone',
                value: name,
                style: `background:${colour}`,
                'aria-label': this.textsValue.tones[name],
                title: this.textsValue.tones[name],
                'aria-pressed': String((this.state.tone ?? 'auto') === name),
                'data-action': 'result-picture#pickTone',
            })),
        );
    }

    buildPhotos() {
        const { photo: texts } = this.textsValue;
        const tile = (value, url, text, ...mark) => node(
            'span',
            { class: 'rpe-tile' },
            node(
                'button',
                { type: 'button', class: 'rpe-thumb rpe-thumb--square', value, 'data-action': 'result-picture#pickPhoto', 'aria-pressed': String(value === this.state.source) },
                node('img', { src: url, alt: '', decoding: 'async', loading: 'lazy' }),
                text,
            ),
            ...mark,
        );
        // In the result already: a quiet mark, nothing to choose
        const kept = () => node('i', { class: 'rpe-tick__mark is-kept', 'aria-hidden': 'true' });
        const tick = (photo, index) => {
            const button = node('button', { type: 'button', class: 'rpe-tick', value: photo.url, 'data-action': 'result-picture#toggleKeep', 'aria-pressed': String(photo.keep), 'aria-label': `${texts.keep}: ${texts.new} ${index + 1}` }, node('i', { class: 'rpe-tick__mark', 'aria-hidden': 'true' }));
            button.disabled = photo.sending;

            return button;
        };
        const added = this.added.map((photo, index) => tile(photo.url, photo.url, photo.kept ? texts.mine : texts.new, ...(photo.kept ? [kept()] : this.canKeepValue ? [tick(photo, index)] : [])));

        rebuild(this.photosTarget,
            node('button', { type: 'button', class: 'rpe-thumb rpe-thumb--square', 'data-action': 'result-picture#choosePhoto' }, node('span', { class: 'rpe-thumb__add' }, ownIcon('plus')), this.textsValue.photo.add),
            ...(this.camera ? [node('button', { type: 'button', class: 'rpe-thumb rpe-thumb--square', 'data-action': 'result-picture#takePhoto' }, node('span', { class: 'rpe-thumb__add' }, icon('camera')), this.textsValue.photo.take)] : []),
            ...added.slice(0, this.comingAt),
            ...Array.from({ length: this.coming }, () => node('span', { class: 'rpe-thumb rpe-thumb--square' }, node('span', { class: 'rpe-thumb__add rpe-thumb__add--wait' }), texts.new)),
            ...added.slice(this.comingAt),
            ...this.photosValue.map((url) => tile(url, url, texts.mine, kept())),
            ...(this.box !== null ? [tile('box', this.boxValue, this.textsValue.photo.box)] : []),
        );

        const current = this.added.find((photo) => photo.url === this.state.source);
        this.keepTarget.hidden = !this.canKeepValue || !current;

        if (!this.keepTarget.hidden) {
            const toggle = node('button', { type: 'button', class: 'rpe-chip', value: current.url, 'aria-pressed': String(current.keep), 'data-action': 'result-picture#toggleKeep' }, node('i', { class: 'rpe-chip__check' }), texts.keep);
            toggle.disabled = current.kept || current.sending;
            rebuild(this.keepTarget, toggle, ...(current.kept || !current.keep ? [node('span', {}, current.kept ? texts.kept : texts.onlyHere)] : []));
        }

        this.tellJoining();
    }

    /** Beside the button, from every tab: how many photos go to the result with the picture, and who will see them */
    tellJoining() {
        const waiting = this.added.filter((photo) => photo.keep && !photo.kept).length;
        // Those still being made smaller count as well, as far as the result has room
        const coming = [...this.batches].reduce((sum, batch) => sum + batch.left, 0);
        const count = this.canKeepValue ? waiting + Math.min(coming, Math.max(0, this.room())) : 0;
        this.joinsTarget.hidden = count === 0;
        this.joinsTarget.querySelector('span').textContent = count === 0 ? '' : this.textsValue.photo.joins[count - 1];
    }

    showJoining() {
        this.showTab('photo');
        this.photosTarget.querySelector('.rpe-tick[aria-pressed="true"]')?.closest('.rpe-tile').scrollIntoView?.({ block: 'nearest', inline: 'center' });
    }

    buildEdits() {
        const { edit } = this.state;
        const button = (attributes, content, pressed = null) => node('button', { type: 'button', class: 'rpe-chip rpe-chip--tool', ...attributes, 'aria-pressed': pressed === null ? null : String(pressed) }, ...content);
        const tools = [];

        if (this.state.source !== 'box') {
            tools.push(button({ 'data-action': 'result-picture#openCorners' }, [icon('bounding-box'), this.textsValue.edit.straighten], Boolean(edit.quad)));
        }

        tools.push(button({ 'data-action': 'result-picture#turn' }, [icon('arrow-clockwise'), this.textsValue.edit.turn]));

        if (this.label() || this.state.style === 'full') {
            tools.push(button({ 'data-action': 'result-picture#toggleWhole' }, [icon('arrows-angle-expand'), this.textsValue.edit.whole], this.state.whole ?? engine.startsWhole(this.picture, this.state.format, this.state.style)));
        }

        rebuild(this.editsTarget, ...tools, node('span', { class: 'rpe-tools__line' }), ...Object.entries(this.textsValue.looks).map(([name, text]) => button({ value: name, 'data-action': 'result-picture#pickLook' }, [this.lookPreview(name), text], edit.look === name)));
    }

    /** The player's own photo with the filter on, as small as a coin */
    lookPreview(name) {
        const side = 56;
        const coin = node('canvas', { class: 'rpe-chip__look', width: side, height: side, 'aria-hidden': 'true' });
        const [width, height] = engine.size(this.picture);
        const part = Math.min(width, height) * 0.7;
        const g = coin.getContext('2d');
        g.save();
        g.translate(side / 2, side / 2);
        g.rotate((this.state.edit.turn * Math.PI) / 2);
        g.drawImage(this.picture, (width - part) / 2, (height - part) / 2, part, part, -side / 2, -side / 2, side, side);
        g.restore();

        try {
            const seen = engine.look(coin, name);

            if (seen !== coin) {
                g.drawImage(seen, 0, 0);
            }
        } catch {
            // The word alone says it too
        }

        return coin;
    }

    buildFacts() {
        const facts = this.factsValue;
        const values = {
            time: facts.seconds ? engine.fmt(facts.seconds) : facts.unfinished,
            puzzle: '',
            pieces: facts.pieces,
            brand: facts.brand,
            event: facts.facts.event ?? null,
            round: facts.facts.round ?? null,
            first: facts.facts.first ? '' : null,
            best: facts.facts.best ? '' : null,
            team: facts.facts.team ?? null,
            rank: facts.facts.rank ?? null,
            ppm: facts.tiles.ppm?.[0] ?? null,
            prediction: facts.tiles.prediction?.[0] ?? null,
            date: facts.facts.date ?? null,
            name: '',
        };
        const show = this.shown();

        rebuild(this.factsTarget, ...Object.entries(values).filter(([, value]) => value !== null && value !== undefined).map(([name, value]) => node(
            'button',
            { type: 'button', class: 'rpe-chip', value: name, 'aria-pressed': String(Boolean(show[name])), 'data-action': 'result-picture#toggleFact' },
            node('i', { class: 'rpe-chip__check' }),
            node('span', {}, this.textsValue.facts[name], ...(value === '' ? [] : [' ', node('b', {}, value)])),
        )));
    }

    showTab(name) {
        this.tabTargets.forEach((tab) => tab.setAttribute('aria-selected', String(tab.value === name)));
        this.panelTargets.forEach((panel) => { panel.hidden = panel.dataset.panel !== name; });
    }

    // ---------- what the player does

    snapshot() {
        return Object.fromEntries(MEMORY.map((key) => [key, copy(this.state[key])]));
    }

    /** The state before a change, for Undo. `batch` are the photos that came with it: taken back, they do not join the result */
    remember(batch = null) {
        this.history.push({ ...this.snapshot(), batch });
        this.history = this.history.slice(-60);
        this.undoTarget.disabled = false;
    }

    async undo() {
        const { batch, ...before } = this.history.pop() ?? {};

        if (!before.format) {
            return;
        }

        if (batch) {
            batch.undone = true;
            batch.left = 0;
            batch.photos.filter((photo) => !photo.kept && !photo.sending).forEach((photo) => { photo.keep = false; });
        }

        this.captionStarted = false;
        const source = this.state.source;
        this.unreachable.clear();
        Object.assign(this.state, before);

        if (before.source !== source) {
            this.picture = await this.pictureOf(before.source);
        }

        this.refresh();
    }

    openTab(event) {
        this.showTab(event.currentTarget.value);

        if (event.currentTarget.value === 'label') {
            this.flash(1400);
        }
    }

    pickFormat(event) {
        this.remember();
        Object.assign(this.state, { format: event.currentTarget.value, label: {}, view: {}, whole: undefined });
        this.save({ format: this.state.format });
        this.refresh();
    }

    pickStyle(event) {
        this.remember();
        const before = this.state.style;
        this.styleBefore = before === 'mosaic' ? this.styleBefore : before;
        // What did not come before may come now
        this.unreachable.clear();
        Object.assign(this.state, { style: event.currentTarget.value, label: {}, tone: undefined, type: undefined });
        this.press([...this.stylesTarget.querySelectorAll('button')], (button) => button.value === this.state.style);
        this.buildTones();
        this.buildEdits();
        this.buildFacts();
        this.drawThumbnails([before, this.state.style]);
        // The hint speaks of a label
        this.hintTarget.hidden ||= !this.label();
        this.changed();
        this.flash();
        this.loadGallery();
    }

    pickTone(event) {
        this.remember();
        this.state.tone = event.currentTarget.value === 'auto' ? undefined : event.currentTarget.value;
        this.buildTones();
        this.drawThumbnails([this.state.style]);
        this.changed();
    }

    pickType(event) {
        this.remember();
        this.state.type = event.currentTarget.value === 'modern' ? undefined : event.currentTarget.value;
        this.buildTones();
        this.drawThumbnails([this.state.style]);
        this.changed();
    }

    toggleFact(event) {
        this.remember();
        const show = this.shown();
        show[event.currentTarget.value] = !show[event.currentTarget.value];
        this.save({ show: this.state.show, all: this.state.all });
        this.buildFacts();
        this.drawThumbnails();
        this.changed();
    }

    showLocked() {
        this.lockedTextTarget.hidden = !this.lockedTextTarget.hidden;
        this.lockedTarget.setAttribute('aria-expanded', String(!this.lockedTextTarget.hidden));

        if (!this.lockedTextTarget.hidden) {
            this.lockedTextTarget.scrollIntoView({ block: 'nearest' });
        }
    }

    startCaption() {
        this.captionStarted = false;
    }

    typeCaption() {
        if (!this.captionStarted) {
            this.remember();
            this.captionStarted = true;
        }

        this.state.caption = this.captionTarget.value.trim();
        this.later('caption', 250, async () => {
            this.drawThumbnails();
            // Letters no other text had
            await engine.fonts(this.state.caption, FONTS);

            if (this.alive) {
                this.changed();
            }
        });
        this.changed();
    }

    findCalmPlace() {
        this.remember();
        this.state.label = {};
        this.changed();
        this.flash();
    }

    level() {
        if (this.placed) {
            this.remember();
            this.state.label = { x: this.placed.x, y: this.placed.y, s: this.placed.s, rot: 0 };
            this.changed();
            this.flash();
        }
    }

    // ---------- photos

    async pictureOf(source) {
        if (source === 'box') {
            return this.box;
        }

        if (!this.pictures.has(source)) {
            this.pictures.set(source, await engine.load(source));
            this.unreachable.delete(source);
        }

        return this.pictures.get(source);
    }

    async pickPhoto(event) {
        const source = event.currentTarget.value;

        if (source !== this.state.source) {
            await this.usePhoto(source);
        }
    }

    async usePhoto(source, batch = null) {
        // The last one asked for wins, however late an earlier one comes
        const asked = this.asked = (this.asked ?? 0) + 1;
        let picture;
        this.waitFor('photo', true);

        try {
            picture = await this.pictureOf(source);
        } catch {
            if (asked !== this.asked) {
                return;
            }

            this.waitFor('photo', false);
            this.toast(this.textsValue.photo.failed, 'danger');

            return;
        }

        if (!this.alive || asked !== this.asked) {
            return;
        }

        this.waitFor('photo', false);
        this.remember(batch);
        this.picture = picture;
        // From one photo to another everything stays; only between photo and box labels and whole pictures change places
        const keepsStyle = (source === 'box') === (this.state.source === 'box') || (source === 'box' ? !this.label() : this.label());
        Object.assign(this.state, {
            source,
            view: {},
            label: {},
            whole: undefined,
            edit: { look: 'original', turn: 0 },
            style: keepsStyle ? this.state.style : source === 'box' ? 'full' : this.box === null ? 'on_card' : 'on_box',
            tone: keepsStyle ? this.state.tone : undefined,
            type: keepsStyle ? this.state.type : undefined,
        });
        this.refresh();
    }

    choosePhoto() {
        this.fileTarget.click();
    }

    takePhoto() {
        this.cameraTarget.click();
    }

    /** One photo or more of them. Picked again before the first ones are ready: those wait for their turn */
    addPhotos(event) {
        const input = event.currentTarget;
        const files = [...(input.files ?? [])];

        if (files.length === 0) {
            return;
        }

        const { added } = this;
        // `left`: how many are still to come, `saved`: did the picture go out meanwhile (one answer per try), `undone`: the step was taken back
        const batch = { files, added, left: files.length, photos: [], saved: [], undone: false };
        const { batches } = this;
        batches.add(batch);
        this.tellJoining();
        this.adding = this.adding.then(() => this.takeIn(batch)).catch((error) => {
            window.reportError?.(error);
        }).finally(() => {
            batches.delete(batch);

            if (!this.isHere(added)) {
                return;
            }

            this.coming = 0;
            this.waitFor('adding', false);
            this.buildPhotos();

            if (batches.size === 0) {
                input.value = '';
            }
        });
    }

    /** Still on the page, and on the same visit of it */
    isHere(added) {
        return this.alive && this.added === added;
    }

    /** How many more photos the result holds, with those that are to join it */
    room(added = this.added) {
        return this.maxPhotosValue - (this.canKeepValue ? this.keptBefore + added.filter((photo) => photo.keep || photo.kept).length : added.length);
    }

    /**
     * One after another: a phone has no memory for many open photos. The first that is ready is the photo in hand, the others
     * join the strip in the order they were picked. No more than the result holds - but one always, for the picture alone.
     * Somebody who saved the picture and left gets the rest into the result all the same: the page is not touched any more
     */
    async takeIn(batch) {
        const { files, added } = batch;
        const here = () => this.isHere(added);
        const wanted = async () => here() || Promise.any(batch.saved.map(async (saved) => await saved || Promise.reject(new Error('Not saved')))).catch(() => false);
        const most = Math.max(1, this.room(added));
        const hadRoom = this.room(added) > 0;
        let [ready, failed, next] = [0, 0, 0];

        if (here()) {
            this.waitFor('adding', true);
        }

        while (next < files.length && ready < most && await wanted()) {
            const file = files[next];
            batch.left = batch.undone ? 0 : Math.min(files.length - next, most - ready);
            next += 1;

            if (here()) {
                this.comingAt = ready;
                this.coming = ready === 0 ? 0 : Math.min(files.length - next + 1, most - ready);
                this.buildPhotos();
            }

            let photo;

            try {
                // Always drawn again: smaller, upright, and without where and when it was taken
                photo = await compressImage(file);
            } catch {
                failed += 1;
                continue;
            }

            const url = here() ? URL.createObjectURL(photo) : null;
            const token = [...crypto.getRandomValues(new Uint8Array(16))].map((byte) => byte.toString(16).padStart(2, '0')).join('');
            this.order = (this.order ?? 0) + 1;
            const one = { url, file: photo, keep: !batch.undone && this.canKeepValue && this.room(added) > 0, kept: false, sending: false, token, order: this.order };
            added.splice(ready, 0, one);
            batch.photos.push(one);
            batch.left = Math.max(0, batch.left - 1);
            ready += 1;

            if (ready === 1 && here()) {
                await this.usePhoto(url, batch);

                if (here()) {
                    this.waitFor('adding', false);
                }
            }
        }

        batch.left = 0;

        if (!here()) {
            // Left without saving: nothing more is to be done, so nothing is to be said
            if (failed > 0 && await wanted()) {
                this.tellAdded(files.length, ready, failed, 0, true);
            }

            return;
        }

        this.coming = 0;

        if (ready > 1) {
            this.buildPhotos();
            this.buildStyles();
            // With the picture of all of them in hand: the new ones are in it too
            this.loadGallery();
        }

        this.tellAdded(files.length, ready, failed, files.length - next, hadRoom);
    }

    /** Once for all of them: what could not be opened, what had no room, and where several photos make one picture */
    tellAdded(picked, ready, failed, leftOut, hadRoom) {
        const { photo: texts } = this.textsValue;

        if (failed > 0) {
            this.toast(picked === 1 ? texts.failed : texts.failedSome, 'danger');
        }

        if (leftOut > 0) {
            this.toast(hadRoom ? texts.leftOut : texts.onlyFirst, 'info');
        } else if (ready === 1 && this.canKeepValue && !hadRoom) {
            this.toast(texts.full, 'info');
        } else if (ready > 1 && this.alive && this.state.style !== 'mosaic') {
            this.toast(texts.together, 'info');
        }
    }

    /** The tick on a photo, or the switch for the one in hand */
    toggleKeep(event) {
        const photo = this.added.find((other) => other.url === event.currentTarget.value);

        if (!photo.keep && this.room() <= 0) {
            this.toast(this.textsValue.photo.full, 'info');

            return;
        }

        photo.keep = !photo.keep;
        this.buildPhotos();
    }

    /**
     * Beside the share: photos that cannot be kept never stop it. Asked again meanwhile, it waits for the first round.
     * `saved` is the app's answer, which can come after the player left - or never, so nothing else waits for it
     */
    async keepPhotos(saved = Promise.resolve(true)) {
        const { adding, added } = this;
        this.batches.forEach((batch) => { batch.saved.push(saved); });

        if (!await saved) {
            return;
        }

        this.keeping = this.keeping.then(() => adding).then(() => this.sendPhotos(added)).catch((error) => {
            window.reportError?.(error);
        });
    }

    /** One after another, in the order they were picked: the first one may become the cover. One that fails stops no other */
    async sendPhotos(added) {
        const photos = this.canKeepValue ? added.filter((photo) => photo.keep && !photo.kept).sort((one, other) => one.order - other.order) : [];
        const answers = [];

        for (const photo of photos) {
            // Switched off while the others were on their way
            if (photo.keep) {
                photo.sending = true;
                this.showPhotos(added);
                const { ok, status } = await this.sendPhoto(photo);
                photo.kept = ok;
                // Refused for good (the result is full meanwhile, or no photo): the next saving does not ask again
                photo.keep = status !== 422;
                photo.sending = false;
                answers.push(photo.kept);
                this.showPhotos(added);
            }
        }

        if (answers.includes(true)) {
            tellPhotoJoined(this.photoUrlValue);
        }

        if (answers.length > 0) {
            const { photo: texts } = this.textsValue;
            const allKept = !answers.includes(false);
            this.toast(answers.length === 1 ? (allKept ? texts.kept : texts.notKept) : (allKept ? texts.keptMany[answers.length - 1] : texts.notKeptSome), allKept ? 'success' : 'danger');
        }
    }

    showPhotos(added) {
        if (this.isHere(added)) {
            this.buildPhotos();
        }
    }

    async sendPhoto(photo) {
        const body = new FormData();
        body.append('_token', this.tokenValue);
        body.append('photo_token', photo.token);
        body.append('photo', photo.file, 'photo.jpg');

        try {
            return await fetch(this.photoUrlValue, { method: 'POST', body, credentials: 'same-origin', signal: AbortSignal.timeout?.(90000) });
        } catch {
            return { ok: false };
        }
    }

    pickLook(event) {
        this.edit({ look: event.currentTarget.value });
    }

    turn() {
        this.edit({ turn: (this.state.edit.turn + 1) % 4 });
    }

    toggleWhole(event) {
        this.remember();
        this.state.whole = event.currentTarget.getAttribute('aria-pressed') !== 'true';
        this.state.label = {};
        this.buildEdits();
        this.changed();
    }

    edit(changes) {
        this.remember();
        this.state.edit = { ...this.state.edit, ...changes };
        this.state.label = {};
        this.buildEdits();
        this.drawThumbnails();
        this.changed();
    }

    // ---------- straighten: four corners, the shape comes from the box

    openCorners() {
        const [width, height] = engine.size(this.picture);
        this.sheetTarget.hidden = false;
        this.workTarget.inert = true;
        const scale = Math.min(Math.min(this.sheetTarget.clientWidth - 76, 420) / width, Math.min(this.sheetTarget.clientHeight - 260, 420) / height);
        const [w, h] = [width * scale, height * scale];
        this.quad = copy(this.state.edit.quad) ?? [[0.14, 0.16], [0.86, 0.16], [0.86, 0.84], [0.14, 0.84]];
        const svg = (tag, attributes) => {
            const element = document.createElementNS('http://www.w3.org/2000/svg', tag);
            Object.entries(attributes).forEach(([name, value]) => element.setAttribute(name, value));

            return element;
        };
        const canvas = node('canvas', { width: Math.round(w * 2), height: Math.round(h * 2), style: `width:${w}px;height:${h}px` });
        canvas.getContext('2d').drawImage(this.picture, 0, 0, canvas.width, canvas.height);
        const area = svg('svg', { viewBox: `0 0 ${w} ${h}` });
        const polygon = svg('polygon', { class: 'rpe-corners__area' });
        const dots = this.quad.map((_, index) => svg('circle', { r: 13, class: 'rpe-corners__dot', tabindex: 0, role: 'button', 'aria-label': `${this.textsValue.edit.corner} ${index + 1}` }));
        area.append(polygon, ...dots);
        this.cornersTarget.replaceChildren(canvas, area);
        this.cornersTarget.style.width = `${w}px`;

        const update = () => {
            polygon.setAttribute('points', this.quad.map(([x, y]) => `${x * w},${y * h}`).join(' '));
            dots.forEach((dot, index) => {
                dot.setAttribute('cx', this.quad[index][0] * w);
                dot.setAttribute('cy', this.quad[index][1] * h);
            });
        };
        update();

        let held = null;
        const at = (event) => {
            const box = area.getBoundingClientRect();

            return [clamp((event.clientX - box.left) / box.width, 0, 1), clamp((event.clientY - box.top) / box.height, 0, 1)];
        };
        area.addEventListener('pointerdown', (event) => {
            const [x, y] = at(event);
            const distances = this.quad.map((point) => Math.hypot((point[0] - x) * w, (point[1] - y) * h));
            held = distances.indexOf(Math.min(...distances));
            area.setPointerCapture(event.pointerId);
        });
        area.addEventListener('pointermove', (event) => {
            if (held !== null) {
                this.quad[held] = at(event);
                update();
            }
        });
        ['pointerup', 'pointercancel'].forEach((name) => area.addEventListener(name, () => { held = null; }));
        dots.forEach((dot, index) => dot.addEventListener('keydown', (event) => {
            const step = { ArrowLeft: [-0.01, 0], ArrowRight: [0.01, 0], ArrowUp: [0, -0.01], ArrowDown: [0, 0.01] }[event.key];

            if (step) {
                event.preventDefault();
                this.quad[index] = this.quad[index].map((value, axis) => clamp(value + step[axis], 0, 1));
                update();
            }
        }));
        this.sheetTarget.querySelector('button')?.focus({ preventScroll: true });
    }

    closeCorners() {
        this.sheetTarget.hidden = true;
        this.workTarget.inert = false;
        this.editsTarget.querySelector('button')?.focus({ preventScroll: true });
    }

    closeCornersOutside(event) {
        if (event.target === this.sheetTarget) {
            this.closeCorners();
        }
    }

    straighten() {
        if (!this.cornersHold()) {
            this.toast(this.textsValue.edit.cornersFailed, 'danger');

            return;
        }

        this.closeCorners();
        const [width, height] = this.box === null ? [0, 1] : engine.size(this.box);
        this.edit({ quad: this.quad, ratio: width > 0 ? width / height : undefined });
    }

    /** Four corners of something: in their order, none on a line with the others */
    cornersHold() {
        const turns = this.quad.map(([x, y], index) => {
            const [bx, by] = this.quad[(index + 1) % 4];
            const [cx, cy] = this.quad[(index + 2) % 4];

            return (bx - x) * (cy - by) - (by - y) * (cx - bx);
        });

        return turns.every((turn) => turn > 0.004);
    }

    keepCrooked() {
        this.closeCorners();

        if (this.state.edit.quad) {
            this.edit({ quad: undefined, ratio: undefined });
        }
    }

    // ---------- moving things on the picture

    at(event) {
        const box = this.canvasTarget.getBoundingClientRect();

        return [(event.clientX - box.left) / box.width, (event.clientY - box.top) / box.height];
    }

    onLabel([x, y], margin = 30) {
        const [width, height] = engine.FORMATS[this.state.format];

        return this.placed !== null
            && Math.abs(x - this.placed.x) * width < this.placed.w / 2 + margin
            && Math.abs(y - this.placed.y) * height < this.placed.h / 2 + margin;
    }

    placedLabel() {
        return { x: this.placed.x, y: this.placed.y, s: this.placed.s, rot: this.placed.rot };
    }

    /** The label stays where it is while the photo moves under it */
    pinLabel() {
        if (this.placed && this.state.label.x === undefined) {
            this.state.label = this.placedLabel();
        }
    }

    /** In pixels: the picture is higher than wide, its shares would bend every turn */
    fingers() {
        const { width, height } = this.canvasTarget.getBoundingClientRect();
        const [a, b] = [...this.pointers.values()].map(([x, y]) => [x * width, y * height]);

        return { distance: Math.hypot(a[0] - b[0], a[1] - b[1]), angle: Math.atan2(b[1] - a[1], b[0] - a[0]) };
    }

    grabAt(event) {
        if (!this.state) {
            return;
        }

        this.stageTarget.setPointerCapture(event.pointerId);
        this.pointers.set(event.pointerId, this.at(event));
        this.hintTarget.hidden = true;

        if (this.pointers.size === 1) {
            const point = this.at(event);
            const onLabel = this.onLabel(point);
            this.grab = { onLabel, point, label: onLabel ? this.placedLabel() : null, view: { x: 0, y: 0, zoom: 1, ...this.state.view } };
            this.tap = { x: event.clientX, y: event.clientY, moved: false };

            if (onLabel) {
                this.guideTarget.classList.add('is-on');
            }
        } else if (this.pointers.size === 2 && this.grab) {
            Object.assign(this.grab, this.fingers(), {
                label: this.grab.onLabel ? this.placedLabel() : null,
                view: { x: 0, y: 0, zoom: 1, ...this.state.view },
            });
        }
    }

    move(event) {
        if (!this.grab || !this.pointers.has(event.pointerId)) {
            return;
        }

        if (!this.tap.moved) {
            if (this.pointers.size === 1 && Math.hypot(event.clientX - this.tap.x, event.clientY - this.tap.y) < 5) {
                return;
            }

            this.tap.moved = true;
            this.remember();
        }

        this.pointers.set(event.pointerId, this.at(event));
        const { grab } = this;

        if (this.pointers.size >= 2) {
            const { distance, angle } = this.fingers();

            if (grab.onLabel) {
                this.state.label = { ...grab.label, s: clamp((grab.label.s * distance) / grab.distance, LABEL_SIZE.min, LABEL_SIZE.max), rot: grab.label.rot + angle - grab.angle };
            } else {
                this.pinLabel();
                this.state.view = { ...grab.view, zoom: clamp((grab.view.zoom * distance) / grab.distance, 1, 4) };
            }
        } else {
            const [x, y] = this.at(event);
            const [dx, dy] = [x - grab.point[0], y - grab.point[1]];

            if (grab.onLabel) {
                const snap = (value, reach) => (Math.abs(value - 0.5) < reach ? 0.5 : value);
                this.state.label = { ...grab.label, x: snap(clamp(grab.label.x + dx, 0.05, 0.95), 0.018), y: snap(clamp(grab.label.y + dy, 0.05, 0.95), 0.012) };
                this.stageTarget.classList.toggle('is-centred-x', this.state.label.x === 0.5);
                this.stageTarget.classList.toggle('is-centred-y', this.state.label.y === 0.5);
            } else {
                this.pinLabel();
                this.state.view = { ...grab.view, x: clamp(grab.view.x + dx * 3.2, -1, 1), y: clamp(grab.view.y + dy * 3.2, -1, 1) };
            }
        }

        this.changed();
    }

    release(event) {
        this.pointers.delete(event.pointerId);

        // One finger of two left: the other goes on from where it is
        if (this.pointers.size === 1) {
            this.grab = { ...this.grab, point: [...this.pointers.values()][0], label: this.grab?.onLabel && this.placed ? this.placedLabel() : null, view: { x: 0, y: 0, zoom: 1, ...this.state.view } };

            return;
        }

        if (this.pointers.size > 0 || !this.grab) {
            return;
        }

        if (!this.tap.moved && event.type === 'pointerup') {
            // Beside the picture: nothing was meant
            if (this.grab.point.some((share) => share < 0 || share > 1)) {
                this.grab = null;

                return;
            }

            this.showTab(this.grab.onLabel || !this.label() ? 'label' : 'photo');
            this.flash(this.grab.onLabel ? 1600 : 0);
        } else {
            this.flash(1200);
        }

        this.grab = null;
        this.tap = null;
        this.stageTarget.classList.remove('is-centred-x', 'is-centred-y');
    }

    zoom(event) {
        if (!this.state) {
            return;
        }

        event.preventDefault();

        if (event.deltaY === 0) {
            return;
        }

        // One turn of the wheel is one step back
        if (!this.wheeling) {
            this.remember();
        }

        this.wheeling = true;
        this.later('wheel', 400, () => { this.wheeling = false; });
        const closer = event.deltaY < 0;

        if (this.onLabel(this.at(event), 0)) {
            this.state.label = { ...this.placedLabel(), s: clamp(this.placed.s * (closer ? 1.04 : 0.96), LABEL_SIZE.min, LABEL_SIZE.max) };
        } else {
            this.pinLabel();
            this.state.view = { x: 0, y: 0, zoom: 1, ...this.state.view };
            this.state.view.zoom = clamp(this.state.view.zoom * (closer ? 1.05 : 0.95), 1, 4);
        }

        this.changed();
    }

    /** The keyboard's way to move and size the label */
    nudge(event) {
        const moves = { ArrowLeft: [-0.02, 0], ArrowRight: [0.02, 0], ArrowUp: [0, -0.02], ArrowDown: [0, 0.02] };
        const sizes = { '+': 1.05, '=': 1.05, '-': 0.95 };

        if (!this.placed || (!moves[event.key] && !sizes[event.key])) {
            return;
        }

        event.preventDefault();
        this.remember();
        const label = this.placedLabel();
        const [dx, dy] = moves[event.key] ?? [0, 0];
        this.state.label = { ...label, x: clamp(label.x + dx, 0.05, 0.95), y: clamp(label.y + dy, 0.05, 0.95), s: clamp(label.s * (sizes[event.key] ?? 1), LABEL_SIZE.min, LABEL_SIZE.max) };
        this.changed();
        this.flash();
    }

    /** The round corner: size and tilt in one move, also with a mouse */
    holdCorner(event) {
        event.preventDefault();
        event.stopPropagation();
        const handle = event.currentTarget;
        const box = this.canvasTarget.getBoundingClientRect();
        const [cx, cy] = [box.left + this.placed.x * box.width, box.top + this.placed.y * box.height];
        const start = { distance: Math.hypot(event.clientX - cx, event.clientY - cy), angle: Math.atan2(event.clientY - cy, event.clientX - cx), label: this.placedLabel() };
        handle.setPointerCapture(event.pointerId);
        clearTimeout(this.timers.get('flash'));
        this.remember();

        handle.onpointermove = (move) => {
            const angle = start.label.rot + Math.atan2(move.clientY - cy, move.clientX - cx) - start.angle;
            this.state.label = {
                ...start.label,
                rot: Math.abs(angle) < 0.03 ? 0 : angle,
                s: clamp((start.label.s * Math.hypot(move.clientX - cx, move.clientY - cy)) / start.distance, LABEL_SIZE.min, LABEL_SIZE.max),
            };
            this.changed();
        };
        handle.onpointerup = handle.onpointercancel = () => {
            handle.onpointermove = null;
            this.flash(1200);
        };
    }

    /** Shows the label's frame for a moment */
    flash(duration = 900) {
        if (!this.label()) {
            return;
        }

        this.guideTarget.classList.toggle('is-on', duration > 0);
        this.later('flash', duration, () => this.guideTarget.classList.remove('is-on'));
    }

    // ---------- out

    /** What this browser or app can do decides the buttons: one leads, the others stay small */
    showActions() {
        const shares = this.native || this.sharesFiles;
        this.mainTarget.dataset.does = shares ? 'share' : 'save';
        this.mainTarget.querySelector('[data-share]').hidden = !shares;
        this.mainTarget.querySelector('[data-save]').hidden = shares;
        this.saveTarget.hidden = !shares || (this.native ? !this.nativeImage : isAppleTouch());
        this.labelTarget.hidden = shares;
    }

    /** The row is seen from now on: nothing in it changes its words or its width */
    tellActions() {
        this.actionsTarget.classList.remove('is-untold');
    }

    /** An app that takes the picture itself also says what else the phone can do */
    async askTheApp() {
        if (this.direct) {
            this.can = await askAboutPictures();

            if (this.alive) {
                this.saveTarget.hidden = this.can.saves === false;
                this.offerStory();
            }
        }
    }

    /** Instagram gets what is on the screen: only a picture in the shape of a story */
    offerStory() {
        if (this.hasStoryTarget) {
            this.storyTarget.hidden = !(this.can?.stories === true && this.storyAppValue !== '' && (this.state?.format ?? this.firstFormat()) === 'story');
        }
    }

    lead() {
        return this.mainTarget.dataset.does === 'share' ? this.share() : this.savePicture();
    }

    async makeFile() {
        // Nobody sends a picture with half of the photos - nor another style than the one in sight when they tapped
        const { style } = this.state;

        if (style === 'mosaic') {
            await this.adding;
        }

        await this.loadGallery();

        if (this.state.style !== style) {
            throw Object.assign(new Error('Another style was chosen meanwhile'), { name: 'StyleChanged' });
        }

        const { revision } = this;

        if (this.ready?.revision === revision) {
            return this.ready.file;
        }

        const canvas = document.createElement('canvas');
        engine.render(canvas, this.drawing(), 1);
        const blob = await blobOf(canvas, 'image/jpeg');
        // Phones give a page little canvas memory
        canvas.width = 0;
        const file = new File([blob], `myspeedpuzzling-${this.state.format}.jpg`, { type: 'image/jpeg', lastModified: Date.now() });

        if (revision === this.revision) {
            this.ready = { revision, file };
        }

        return file;
    }

    /** The app's shell takes a picture from an address of this site only */
    async makeAddress() {
        const { revision } = this;

        if (this.address?.revision === revision && Date.now() - this.address.at < 15 * 60 * 1000) {
            // Still to be had? The shells give up without a word when it is not; offline, this throws
            const { ok } = await fetch(this.address.url, { method: 'HEAD', cache: 'no-store', signal: AbortSignal.timeout?.(10000) });

            if (ok) {
                return this.address.url;
            }
        }

        const body = new FormData();
        body.append('_token', this.tokenValue);
        body.append('picture', await this.makeFile(), 'picture.jpg');
        const response = await fetch(this.shareUrlValue, { method: 'POST', body, credentials: 'same-origin', signal: AbortSignal.timeout?.(30000) });
        const { url } = response.ok ? await response.json() : { url: null };

        if (!url) {
            throw new Error(`The picture was not taken (${response.status})`);
        }

        this.address = { revision, url, at: Date.now() };

        return url;
    }

    async busy(button, run) {
        if (button.disabled) {
            return;
        }

        button.disabled = true;
        button.classList.add('is-busy');

        try {
            await run();
        } catch (error) {
            // Stopped, not broken: what there is to say was said where it stopped
            if (error?.name !== 'StyleChanged') {
                this.toast(this.textsValue.failed, 'danger');
            }
        } finally {
            button.disabled = false;
            button.classList.remove('is-busy');
        }
    }

    share() {
        return this.busy(this.mainTarget, async () => {
            if (this.native) {
                await this.handOver('share', {
                    picture: 'share',
                    // An older app never says whether it was shared: handed over counts
                    sent: (reply) => reply.resolve(true),
                    answered: (reply, { result, tells }) => this.windowAnswered(reply, result, tells),
                });

                return;
            }

            const file = this.ready?.revision === this.revision ? this.ready.file : await this.makeFile();

            try {
                await navigator.share({ files: [file] });
                this.keepPhotos();
            } catch (error) {
                if (error?.name === 'NotAllowedError') {
                    // The picture took longer than the tap lasts - it is ready now
                    this.toast(this.textsValue.ready, 'info');
                } else if (error?.name !== 'AbortError') {
                    throw error;
                }
            }
        });
    }

    /** Android opens the share window and never learns the rest; iOS tells once it is closed: nothing shared, nothing joins - also when it never gets to tell */
    windowAnswered(reply, result, tells) {
        if (result === 'opened') {
            if (tells === true) {
                reply.willTell();
            } else {
                reply.resolve(true);
            }

            return;
        }

        reply.resolve(result === 'completed');

        if (result !== 'completed' && result !== 'cancelled') {
            this.toast(this.textsValue.failed, 'danger');
        }
    }

    /**
     * Gives the picture to the app's shell; the photos join as soon as it is out, or the player left meanwhile.
     * `picture`: the older apps' component that takes an address
     */
    async handOver(event, { picture, sent, answered, files = async () => [await this.makeFile()] }) {
        const opens = this.direct && event !== 'save';

        if (opens && this.opening) {
            // Share and Instagram right after each other: one window at a time, the first one tapped
            return;
        }

        this.opening ||= opens;
        const reply = answerFromApp();
        this.keepPhotos(reply.promise);
        // Left before it is handed over: the photos join, the app opens nothing over the next page
        this.handing.add(reply);

        try {
            if (this.direct) {
                const pictures = await files();
                const taken = await inTurn(async () => {
                    const batch = await this.handDirectly(pictures, picture !== null);

                    if (batch === null) {
                        return false;
                    }

                    this.handing.delete(reply);
                    const data = event === 'story' ? { appId: this.storyAppValue } : {};

                    // A window opens at once or never; once it is open it stays so as long as they like
                    if (!await askForThem(event, batch, { data, left: this.left, wait: opens ? OPEN_MS : ANSWER_MS, answered: (said) => answered(reply, said) })) {
                        // Neither opened nor left: there is no window
                        if (opens && this.alive && !reply.known) {
                            throw new Error('The app opened nothing');
                        }

                        reply.resolve(true);
                    }

                    return true;
                });

                if (taken) {
                    if (!opens) {
                        await reply.promise;
                    }

                    return;
                }
            }

            const imageUrl = this.alive && picture !== null ? await this.makeAddress() : null;

            if (!this.alive) {
                reply.resolve(true);

                return;
            }

            this.handing.delete(reply);

            if (await sendToNative(picture, event, { imageUrl, title: this.titleValue }, event === 'save' ? (data) => answered(reply, data) : null)) {
                sent(reply);
            } else {
                throw new Error('The app does not take the picture');
            }
        } catch (error) {
            reply.resolve(!this.alive);

            if (!this.alive) {
                return;
            }

            throw error;
        } finally {
            this.handing.delete(reply);

            if (opens) {
                this.opening = false;
            }
        }

        await reply.promise;
    }

    /** The batch the app holds; null when the page was left, or the app did not take it and there is another way */
    async handDirectly(files, another) {
        try {
            return await handPictures(files, () => this.alive);
        } catch (error) {
            window.reportError?.(error);

            if (!another) {
                throw error;
            }

            return null;
        }
    }

    savePicture() {
        const button = this.mainTarget.dataset.does === 'save' ? this.mainTarget : this.saveTarget;

        return this.busy(button, async () => {
            if (this.nativeImage) {
                await this.handOver('save', {
                    picture: 'image-actions',
                    sent: (reply) => reply.wait(),
                    answered: (reply, { result }) => {
                        // Refused or failed: the photos stay here too
                        reply.resolve(result === 'saved');
                        const text = { saved: this.textsValue.saved, denied: this.textsValue.denied }[result] ?? this.textsValue.failed;
                        this.toast(text, result === 'saved' ? 'success' : 'danger');
                    },
                });
            } else {
                download(await this.makeFile());
                this.toast(this.textsValue.downloaded);
                this.keepPhotos();
            }
        });
    }

    /** Into Instagram's own story editor: the photo, and the label on it as a sticker of its own; a whole picture as it is */
    shareStory() {
        return this.busy(this.storyTarget, () => this.handOver('story', {
            picture: null,
            answered: (reply, { result }) => this.windowAnswered(reply, result, false),
            files: async () => {
                const picture = await this.makeFile();
                const { overlay } = engine.STYLES[this.state.style];

                if (!overlay) {
                    return [picture];
                }

                const photo = document.createElement('canvas');
                engine.render(photo, { ...this.drawing(), withoutLabel: true }, 1);
                const ground = await blobOf(photo, 'image/jpeg');
                photo.width = 0;

                return [ground, await blobOf(engine.sticker(this.drawing(), overlay), 'image/png')];
            },
        }));
    }

    /** The label alone on a see-through ground, to be put on a story by hand */
    saveLabel() {
        return this.busy(this.labelTarget, async () => {
            const canvas = engine.sticker(this.drawing(), engine.STYLES[this.state.style].overlay ?? 'card');
            download(new File([await blobOf(canvas, 'image/png')], 'myspeedpuzzling-label.png', { type: 'image/png' }));
            this.toast(this.textsValue.downloaded);
        });
    }

    async copyText() {
        const facts = this.factsValue;
        const show = this.shown();
        const lines = [
            this.state.caption,
            [facts.puzzle, show.brand && facts.brand, facts.piecesLine].filter(Boolean).join(', '),
            [show.time && facts.seconds && engine.fmt(facts.seconds), show.first && facts.facts.first, show.best && facts.facts.best].filter(Boolean).join(', '),
            '#speedpuzzling #jigsawpuzzle #myspeedpuzzling',
        ];

        try {
            await navigator.clipboard.writeText(lines.filter(Boolean).join('\n'));
            this.toast(this.textsValue.textCopied);
        } catch {
            this.toast(this.textsValue.failed, 'danger');
        }
    }

    toast(message, type = 'success') {
        say(message, type);
    }

    // ---------- the choices of this device

    /** The format used last time, a story at first */
    firstFormat() {
        const { format } = this.remembered();

        return Object.keys(engine.FORMATS).includes(format) ? format : 'story';
    }

    remembered() {
        try {
            const kept = JSON.parse(localStorage.getItem(REMEMBERED) ?? '{}');

            return kept !== null && typeof kept === 'object' ? kept : {};
        } catch {
            return {};
        }
    }

    save(changes) {
        try {
            localStorage.setItem(REMEMBERED, JSON.stringify({ ...this.remembered(), ...changes }));
        } catch {
            // Private browsing: the next picture starts from the usual choices
        }
    }
}
