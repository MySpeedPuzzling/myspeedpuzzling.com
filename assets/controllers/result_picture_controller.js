/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { compressImage } from '../image_compression.js';
import { hasNativeBridgeComponent, sendToNative } from '../native_bridge.js';
import * as engine from '../result_picture/engine.js';
import { showToast } from './reactions_controller.js';

/**
 * "Create your picture" (templates/result_picture/editor.html.twig, docs/features/result-picture.md): the result on the
 * player's own photo or on the puzzle's picture. Everything is drawn here, in the browser (result_picture/engine.js);
 * the server brings the texts and numbers ready in the player's language (ResultPictureFacts).
 *
 * - What is pressed is what moves: the label, or the photo under it; two fingers (or the round corner) size and tilt it.
 * - Out: the apps get a temporary address of the site (their shells take nothing else), a browser that shares files gets
 *   the file, made ahead of the tap (Safari forgets the tap across a slow wait), any other saves it.
 * - A photo added here joins the result when the picture is shared or saved - beside it, never in its way.
 * - Anything that breaks shows the way to the share sheet, which needs nothing of this.
 */
const REMEMBERED = 'msp-result-picture';
const MEMORY = ['format', 'style', 'show', 'all', 'caption', 'view', 'label', 'edit', 'tone', 'whole', 'source'];
const LABEL_SIZE = { min: 0.45, max: 1.35 };
const clamp = (value, min, max) => Math.max(min, Math.min(max, value));
const copy = (value) => (value === undefined ? undefined : JSON.parse(JSON.stringify(value)));

const node = (tag, attributes = {}, ...children) => {
    const element = document.createElement(tag);

    for (const [name, value] of Object.entries(attributes)) {
        if (value !== null && value !== undefined && value !== false) {
            element.setAttribute(name, value === true ? '' : value);
        }
    }

    element.append(...children);

    return element;
};

const icon = (name) => node('i', { class: `bi bi-${name}`, 'aria-hidden': 'true' });

export default class extends Controller {
    static targets = [
        'stage', 'canvas', 'guide', 'hint', 'undo', 'format', 'tab', 'panel', 'styles', 'tones', 'photos', 'keep', 'edits',
        'facts', 'locked', 'lockedText', 'caption', 'place', 'file', 'camera', 'sheet', 'corners', 'main', 'save', 'label', 'fallback', 'work',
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
    };

    async connect() {
        this.alive = true;
        this.placed = null;
        this.history = [];
        this.added = [];
        this.pointers = new Map();
        this.pictures = new Map();
        this.keptBefore = this.photosValue.length;
        this.timers = new Map();
        this.native = hasNativeBridgeComponent('share');
        this.nativeImage = hasNativeBridgeComponent('image-actions');
        this.sharesFiles = !this.native && this.canShareFiles();
        // Chrome's photo picker on Android has no camera (docs/features/result-photos.md "Camera on Android")
        this.camera = this.hasCameraTarget && /Android/i.test(navigator.userAgent);
        this.showActions();

        try {
            await this.open();
        } catch (error) {
            this.giveUp(error);
        }
    }

    disconnect() {
        this.alive = false;
        this.timers.forEach((timer) => clearTimeout(timer));
        cancelAnimationFrame(this.frame);
        this.resizes?.disconnect();
        this.added.forEach((photo) => URL.revokeObjectURL(photo.url));
        this.pictures.clear();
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
            format: engine.FORMATS[remembered.format] ? remembered.format : 'story',
            style: source === null ? 'full' : this.box === null ? 'on_card' : 'on_box',
            // Somebody who keeps a private profile puts their name on it only by their own choice
            show: { time: true, puzzle: true, pieces: true, brand: true, name: !this.factsValue.private, first: true, best: true, team: true, ...remembered.show },
            all: { time: true, puzzle: true, pieces: true, brand: true, name: !this.factsValue.private, first: true, best: true, team: true, rank: true, ppm: true, prediction: true, date: true, ...remembered.all },
            caption: '',
            view: {},
            label: {},
            edit: { look: 'original', turn: 0 },
            tone: undefined,
            whole: undefined,
            source: source ?? 'box',
        };

        this.picture = source === null ? this.box : this.pictures.get(source);
        this.fallbackTarget.hidden = true;
        this.element.classList.remove('is-loading');
        this.resizes = new ResizeObserver(() => this.redraw());
        this.resizes.observe(this.stageTarget);
        this.showTab('style');
        this.refresh();

        if (this.label()) {
            this.hintTarget.hidden = false;
            this.later('hint', 4200, () => { this.hintTarget.hidden = true; });
            this.flash(4200);
        }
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

    drawing(style = this.state.style, changes = {}) {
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
            tone: this.state.tone,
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
        this.changed();
    }

    /** New buttons in place of the old ones - whoever goes by the keyboard stays where they were */
    rebuild(target, ...nodes) {
        const focused = target.contains(document.activeElement) ? document.activeElement : null;
        const same = (button) => button.value === focused.value && button.dataset.action === focused.dataset.action;
        target.replaceChildren(...nodes);

        if (focused) {
            [...target.querySelectorAll('button')].find(same)?.focus({ preventScroll: true });
        }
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
            || (style.needsTime && !this.factsValue.seconds)
            || (name === 'on_box' && this.box === null)
        );
    }

    buildStyles() {
        const usable = Object.keys(engine.STYLES).filter((name) => this.usable(name));
        const labels = usable.filter((name) => engine.STYLES[name].overlay !== undefined);
        const posters = ['all', ...usable.filter((name) => !labels.includes(name) && name !== 'all' && name !== 'full')];
        // On an own photo the labels come first, on the box the posters
        const groups = this.state.source === 'box' ? [['full', ...posters], labels] : [[...labels, 'full'], posters];

        if (!usable.includes(this.state.style)) {
            [[this.state.style]] = groups;
        }

        this.rebuild(this.stylesTarget, ...groups.flatMap((names, index) => [
            ...(index > 0 ? [node('span', { class: 'rpe-rail__line' })] : []),
            ...names.map((name) => node(
                'button',
                { type: 'button', class: 'rpe-thumb', value: name, 'data-action': 'result-picture#pickStyle', 'aria-pressed': String(name === this.state.style) },
                node('canvas', { width: 205, height: 273 }),
                this.textsValue.styles[name],
            )),
        ]));
        this.drawThumbnails();
    }

    /** One after another, between the player's taps */
    drawThumbnails() {
        const buttons = [...this.stylesTarget.querySelectorAll('button')];
        const next = () => {
            const button = buttons.shift();

            if (!button?.isConnected) {
                return;
            }

            const show = { ...this.shown(button.value), name: false };

            try {
                engine.render(button.querySelector('canvas'), this.drawing(button.value, { fmt: 'post', ov: {}, view: {}, whole: undefined, show }), 0.19);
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
        const tones = style.overlay !== undefined
            ? { auto: style.overlay === 'stamp' ? '#fe696a' : '#fff', night: '#1c2333', pale: colours.pale, coral: '#fe696a' }
            : { auto: `linear-gradient(135deg, ${colours.pale} 50%, ${colours.deep} 50%)`, pale: colours.pale, mid: colours.mid, deep: colours.deep, white: '#fff', night: '#1c2333', coral: '#fe696a' };

        this.tonesTarget.hidden = style.tones !== true;
        this.rebuild(this.tonesTarget, this.textsValue.colour, ...Object.entries(tones).map(([name, colour]) => node('button', {
            type: 'button',
            class: 'rpe-tone',
            value: name,
            style: `background:${colour}`,
            'aria-label': this.textsValue.tones[name],
            title: this.textsValue.tones[name],
            'aria-pressed': String((this.state.tone ?? 'auto') === name),
            'data-action': 'result-picture#pickTone',
        })));
    }

    buildPhotos() {
        const tile = (value, url, text) => node(
            'button',
            { type: 'button', class: 'rpe-thumb rpe-thumb--square', value, 'data-action': 'result-picture#pickPhoto', 'aria-pressed': String(value === this.state.source) },
            node('img', { src: url, alt: '', decoding: 'async', loading: 'lazy' }),
            text,
        );

        this.rebuild(this.photosTarget,
            node('button', { type: 'button', class: 'rpe-thumb rpe-thumb--square', 'data-action': 'result-picture#choosePhoto' }, node('span', { class: 'rpe-thumb__add' }, icon('plus-lg')), this.textsValue.photo.add),
            ...(this.camera ? [node('button', { type: 'button', class: 'rpe-thumb rpe-thumb--square', 'data-action': 'result-picture#takePhoto' }, node('span', { class: 'rpe-thumb__add' }, icon('camera')), this.textsValue.photo.take)] : []),
            ...this.added.map((photo) => tile(photo.url, photo.url, this.textsValue.photo.new)),
            ...this.photosValue.map((url) => tile(url, url, this.textsValue.photo.mine)),
            ...(this.box !== null ? [tile('box', this.boxValue, this.textsValue.photo.box)] : []),
        );

        const current = this.added.find((photo) => photo.url === this.state.source);
        this.keepTarget.hidden = !current || !this.canKeepValue;

        if (current) {
            const toggle = node('button', { type: 'button', class: 'rpe-chip', 'aria-pressed': String(current.keep), 'data-action': 'result-picture#toggleKeep' }, node('i', { class: 'rpe-chip__check' }), this.textsValue.photo.keep);
            toggle.disabled = current.kept === true;
            this.rebuild(this.keepTarget, toggle, node('span', {}, current.kept ? this.textsValue.photo.kept : current.keep ? this.textsValue.photo.keepNote : this.textsValue.photo.onlyHere));
        }
    }

    buildEdits() {
        const { edit } = this.state;
        const button = (attributes, content, pressed = null) => node('button', { type: 'button', class: 'rpe-chip rpe-chip--tool', ...attributes, 'aria-pressed': pressed === null ? null : String(pressed) }, ...content);
        const [width, height] = engine.size(this.picture);
        const [w, h] = engine.FORMATS[this.state.format];
        const coversLittle = Math.min((w / h) / (width / height), (width / height) / (w / h)) < 0.62;
        const tools = [];

        if (this.state.source !== 'box') {
            tools.push(button({ 'data-action': 'result-picture#openCorners' }, [icon('bounding-box'), this.textsValue.edit.straighten], Boolean(edit.quad)));
        }

        tools.push(button({ 'data-action': 'result-picture#turn' }, [icon('arrow-clockwise'), this.textsValue.edit.turn]));

        if (this.label() || this.state.style === 'full') {
            tools.push(button({ 'data-action': 'result-picture#toggleWhole' }, [icon('arrows-angle-expand'), this.textsValue.edit.whole], this.state.whole ?? coversLittle));
        }

        this.rebuild(this.editsTarget, ...tools, ...Object.entries(this.textsValue.looks).map(([name, text]) => button({ value: name, 'data-action': 'result-picture#pickLook' }, [text], edit.look === name)));
    }

    buildFacts() {
        const facts = this.factsValue;
        const values = {
            time: facts.seconds ? engine.fmt(facts.seconds) : facts.unfinished,
            puzzle: '',
            pieces: facts.pieces,
            brand: facts.brand,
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

        this.rebuild(this.factsTarget, ...Object.entries(values).filter(([, value]) => value !== null && value !== undefined).map(([name, value]) => node(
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

    /** The state before a change, for Undo */
    remember() {
        this.history.push(this.snapshot());
        this.history = this.history.slice(-60);
        this.undoTarget.disabled = false;
    }

    async undo() {
        const before = this.history.pop();

        if (!before) {
            return;
        }

        this.captionStarted = false;
        const source = this.state.source;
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
        Object.assign(this.state, { style: event.currentTarget.value, label: {}, tone: undefined });
        this.press([...this.stylesTarget.querySelectorAll('button')], (button) => button.value === this.state.style);
        this.buildTones();
        this.buildEdits();
        this.buildFacts();
        this.changed();
        this.flash();
    }

    pickTone(event) {
        this.remember();
        this.state.tone = event.currentTarget.value === 'auto' ? undefined : event.currentTarget.value;
        this.buildTones();
        this.drawThumbnails();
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
            await engine.fonts(this.state.caption);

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
        }

        return this.pictures.get(source);
    }

    async pickPhoto(event) {
        const source = event.currentTarget.value;

        if (source !== this.state.source) {
            await this.usePhoto(source);
        }
    }

    async usePhoto(source) {
        // The last one asked for wins, however late an earlier one comes
        const asked = this.asked = (this.asked ?? 0) + 1;
        let picture;
        this.element.classList.add('is-fetching');

        try {
            picture = await this.pictureOf(source);
        } catch {
            if (asked !== this.asked) {
                return;
            }

            this.element.classList.remove('is-fetching');
            this.toast(this.textsValue.photo.failed, 'danger');

            return;
        }

        if (!this.alive || asked !== this.asked) {
            return;
        }

        this.element.classList.remove('is-fetching');
        this.remember();
        this.picture = picture;
        const keepsStyle = source === 'box' ? !this.label() : this.label();
        Object.assign(this.state, {
            source,
            view: {},
            label: {},
            whole: undefined,
            edit: { look: 'original', turn: 0 },
            style: keepsStyle ? this.state.style : source === 'box' ? 'full' : this.box === null ? 'on_card' : 'on_box',
            tone: keepsStyle ? this.state.tone : undefined,
        });
        this.refresh();
    }

    choosePhoto() {
        this.fileTarget.click();
    }

    takePhoto() {
        this.cameraTarget.click();
    }

    async addPhoto(event) {
        const input = event.currentTarget;
        const file = input.files?.[0];

        if (!file) {
            return;
        }

        let photo;
        this.element.classList.add('is-fetching');

        try {
            // Always drawn again: smaller, upright, and without where and when it was taken
            photo = await compressImage(file);
            input.value = '';
        } catch {
            input.value = '';
            this.element.classList.remove('is-fetching');
            this.toast(this.textsValue.photo.failed, 'danger');

            return;
        }

        if (!this.alive) {
            return;
        }

        const hasRoom = this.canKeepValue && this.keptBefore + this.added.filter((other) => other.keep).length < this.maxPhotosValue;
        const url = URL.createObjectURL(photo);
        this.added.unshift({ url, file: photo, keep: hasRoom, kept: false, token: [...crypto.getRandomValues(new Uint8Array(16))].map((byte) => byte.toString(16).padStart(2, '0')).join('') });
        await this.usePhoto(url);

        if (this.canKeepValue && !hasRoom) {
            this.toast(this.textsValue.photo.full, 'info');
        }
    }

    toggleKeep() {
        const photo = this.added.find((other) => other.url === this.state.source);

        if (!photo.keep && this.keptBefore + this.added.filter((other) => other.keep).length >= this.maxPhotosValue) {
            this.toast(this.textsValue.photo.full, 'info');

            return;
        }

        photo.keep = !photo.keep;
        this.buildPhotos();
    }

    /** Beside the share: a photo that cannot be kept never stops it */
    async keepPhoto() {
        const photo = this.added.find((other) => other.url === this.state.source);

        if (!this.canKeepValue || !photo?.keep || photo.kept || photo.sending) {
            return;
        }

        photo.sending = true;
        const body = new FormData();
        body.append('_token', this.tokenValue);
        body.append('photo_token', photo.token);
        body.append('photo', photo.file, 'photo.jpg');

        try {
            const response = await fetch(this.photoUrlValue, { method: 'POST', body, credentials: 'same-origin', signal: AbortSignal.timeout?.(90000) });
            photo.kept = response.ok;
            this.toast(response.ok ? this.textsValue.photo.kept : this.textsValue.photo.notKept, response.ok ? 'success' : 'danger');
        } catch {
            this.toast(this.textsValue.photo.notKept, 'danger');
        } finally {
            photo.sending = false;

            if (this.alive) {
                this.buildPhotos();
            }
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
        // Safari keeps a download among the files, not the photos: there "Save Image" is in the share window
        const isApple = /iPhone|iPad|iPod/.test(navigator.userAgent) || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
        this.saveTarget.hidden = !shares || (this.native ? !this.nativeImage : isApple);
        this.labelTarget.hidden = shares;
    }

    lead() {
        return this.mainTarget.dataset.does === 'share' ? this.share() : this.savePicture();
    }

    blobOf(canvas, type) {
        return new Promise((resolve, reject) => {
            canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('The picture could not be made'))), type, 0.92);
        });
    }

    async makeFile() {
        const { revision } = this;

        if (this.ready?.revision === revision) {
            return this.ready.file;
        }

        const canvas = document.createElement('canvas');
        engine.render(canvas, this.drawing(), 1);
        const blob = await this.blobOf(canvas, 'image/jpeg');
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
            return this.address.url;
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
        } catch {
            this.toast(this.textsValue.failed, 'danger');
        } finally {
            button.disabled = false;
            button.classList.remove('is-busy');
        }
    }

    share() {
        return this.busy(this.mainTarget, async () => {
            if (this.native) {
                const imageUrl = await this.makeAddress();

                if (!await sendToNative('share', 'share', { imageUrl, title: this.titleValue })) {
                    throw new Error('The app does not share');
                }

                this.keepPhoto();

                return;
            }

            const file = this.ready?.revision === this.revision ? this.ready.file : await this.makeFile();

            try {
                await navigator.share({ files: [file] });
                this.keepPhoto();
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

    savePicture() {
        const button = this.mainTarget.dataset.does === 'save' ? this.mainTarget : this.saveTarget;

        return this.busy(button, async () => {
            if (this.nativeImage) {
                const imageUrl = await this.makeAddress();
                const sent = await sendToNative('image-actions', 'save', { imageUrl, title: this.titleValue }, ({ result }) => {
                    const text = { saved: this.textsValue.saved, denied: this.textsValue.denied }[result] ?? this.textsValue.failed;
                    this.toast(text, result === 'saved' ? 'success' : 'danger');
                });

                if (!sent) {
                    throw new Error('The app does not save');
                }
            } else {
                this.download(await this.makeFile());
                this.toast(this.textsValue.downloaded);
            }

            this.keepPhoto();
        });
    }

    /** The label alone on a see-through ground, to be put on a story by hand */
    saveLabel() {
        return this.busy(this.labelTarget, async () => {
            const canvas = engine.sticker(this.drawing(), engine.STYLES[this.state.style].overlay ?? 'card');
            this.download(new File([await this.blobOf(canvas, 'image/png')], 'myspeedpuzzling-label.png', { type: 'image/png' }));
            this.toast(this.textsValue.downloaded);
        });
    }

    download(file) {
        const url = URL.createObjectURL(file);
        const link = node('a', { href: url, download: file.name, 'data-turbo': 'false' });
        document.body.append(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 60000);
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

    canShareFiles() {
        try {
            // A computer's share window leads nowhere near Instagram: there the picture is saved
            return window.matchMedia('(pointer: coarse)').matches
                && typeof navigator.canShare === 'function'
                && navigator.canShare({ files: [new File([''], 'picture.jpg', { type: 'image/jpeg' })] });
        } catch {
            return false;
        }
    }

    toast(message, type = 'success') {
        showToast(message, type, this.textsValue.close);
    }

    // ---------- the choices of this device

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
