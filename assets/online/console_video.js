/**
 * The control room's live video (docs/features/online-competitions/README.md §5.12 "The moderator console", contract
 * phase-1b.md stream VM) - loaded by assets/controllers/online_control_controller.js only when the page has live video
 * (a media server configured and the round's video on: `data-online-control-video-value`), its own chunk; the video
 * SDK is another one again, loaded when the hall is joined (live_session.js).
 *
 * - The moderator joins the hall (`online_video_token`, room `hall`) as `m:{playerId}`, subscribing to nothing by
 *   itself: the grid receives the puzzle cameras of its page only, at the 180p layer, and the spotlight's at the top
 *   layer (console_grid.js subscriptionPlan()) - a camera nobody watches is not sent.
 * - The grid is the control room's own (one tile per participant, its status chips): finished first, the newest tap on
 *   top, PAGE_SIZE tiles a page; each tile gets the camera, a badge saying why there is none, a spotlight button
 *   (click / Enter; ← → step through, Esc closes) and "Bring to the stage".
 * - A tile never moves under the host's pointer (venue-parts.md §3 "As built: the control room's tiles stand still"):
 *   while the pointer is over the grid or the spotlight, was there a moment ago, the spotlight is open or a stage act
 *   waits (console_grid.js orderHeld()), every tile keeps its place and only its state changes (heldOrder()); the new
 *   order comes once the host is away from it, and a click on a tile that moved less than FRESH_TILE_MS ago does
 *   nothing. Another filter is another list: its own order at once (releaseOrder()).
 * - The spotlight says when its picture stands still, keeps the last one visible and asks for another size
 *   (standing_picture.js): a puzzle that stands still looks like a live one.
 * - The host talks on the Stage alone (venue-parts.md §3 "As built: one live sign"). Here stands what the host is now - "Not
 *   live", "Live", "Live, but muted" (live_sign.js, from `online_stage_state` `me.sign`) - with the one way there, always
 *   the same tab (stage_tab.js), and by name who may not hear them.
 * - "Bring to the stage" on every finisher - the participants' stage of the round's day, the same acts as the Lounge
 *   moderation's "Ask to the stage" (`online_stage_act` `ask_guest` / `thank_guest`, design/stage-and-broadcast.md §10
 *   A3): asked (time left to answer, "Withdraw"), on the stage ("Thank you"; said when the stage shows nobody now), the
 *   stage full; never for somebody still solving. The states come from those answers and from the stage's state
 *   (`online_stage_state`, its `guests`), read often while somebody is asked or on the stage, rarely otherwise
 *   (console_room.js StageReader, console_invites.js stageTileView()). The page's top bar links the Stage with its state
 *   (live, how many on it). The guest stays in the hall: their tile keeps its camera.
 *
 * Nothing here touches the control room's own work: a media server that fails leaves the clock, the polls and the grid
 * as they are.
 */

import { dimensionsFor, heldOrder, isFreshTile, LAYER_LOW, movedOnPage, orderHeld, orderTiles, PAGE_SIZE, pageOf, pageWith, stepSpotlight, subscriptionPlan, tileVideoState } from './console_grid.js';
import { hostPerson, speakingHosts } from './host_voices.js';
import { hasKeyboard } from './live_sign.js';
import { formatRemaining, stageFree, stageLinkView, stageTileView } from './console_invites.js';
import { RoomLink, stageAct, StageReader, stageRefusal } from './console_room.js';
import { PEOPLE_MESSAGE, PeopleDirectory, readPeople } from './people.js';
import { hearingOf, roomSign } from './live_sign.js';
import { StageDoor } from './stage_tab.js';
import { LOOK_EVERY_MS, LossOfPicture, pictureCounter, SLEPT_MS, StandingPicture } from './standing_picture.js';
import { scrollBehavior } from '../reduced_motion.js';

// How long a refused "Bring to the stage" / "Thank you"'s message stays on its tile
const STAGE_ERROR_MS = 8000;

// The tile's stage chip (stageTileView() status): asked waits, on the stage is on air, shown nowhere now is grey
const STATE_CHIP = {
    asked: 'warn',
    on_stage: 'bad',
    on_stage_hidden: '',
};

export class ConsoleVideo {
    /**
     * @param {object} options
     * @param {HTMLElement} options.element      the control room (the controller's element)
     * @param {HTMLElement} options.grid         the grid of tiles
     * @param {object} options.config            data-online-control-video-value: {urls: {token, people, stageState, stageAct}, stageDay, csrfToken, pageSize}
     * @param {function(string, object=): string} options.t
     * @param {function(string, number, object=): string} options.tc   a text with a count
     * @param {function(): number} options.serverNow
     * @param {function(): Array} options.participants   the round's people as online_live tells them
     * @param {function(): void} options.render  draws the grid again (the controller's renderGrid())
     * @param {function(): number} [options.now] the page's clock for holding the order (performance.now())
     * @param {{every: function(function(), number): *, stop: function(*): void}} [options.timers]
     * @param {function(): boolean} [options.isVisible]
     * @param {function(function()): *} [options.nextDraw]   calls when the browser draws the page next
     */
    constructor({
        element,
        grid,
        config,
        t,
        tc = t,
        serverNow,
        render,
        participants = () => [],
        roundView = () => null,
        now = () => performance.now(),
        timers = { every: (fn, ms) => setInterval(fn, ms), stop: (timer) => clearInterval(timer) },
        isVisible = () => document.visibilityState !== 'hidden',
        nextDraw = (fn) => requestAnimationFrame(fn),
    }) {
        this.element = element;
        this.grid = grid;
        this.config = config && typeof config === 'object' ? config : {};
        this.urls = this.config.urls ?? {};
        this.pageSize = Number.isInteger(this.config.pageSize) && this.config.pageSize > 0 ? this.config.pageSize : PAGE_SIZE;
        this.t = t;
        this.tc = tc;
        this.participants = participants;
        this.serverNow = serverNow;
        this.render = render;
        // The round now (round_state.js deriveView(): its screen, the extra time)
        this.roundView = roundView;

        // Who is who, as the hosts may see it (people.js)
        this.people = new PeopleDirectory({ load: () => readPeople(this.urls.people) });

        this.session = null;
        this.connection = 'connecting';
        this.closed = false;
        this.roomOffs = [];
        this.offs = [];

        // The hall: participant id → their camera device's entry (live_session.js withPeople()); the moderators
        this.cameras = new Map();
        this.moderators = [];

        // The grid as last drawn: everybody in the console's order, the page's ids, the tiles by participant
        this.orderedIds = [];
        this.pageIds = [];
        this.pageInfo = pageOf([], 0, this.pageSize);
        this.page = 0;
        this.items = new Map();
        this.tiles = new Map();
        this.spotlightId = null;

        // Does the spotlight's picture move (standing_picture.js): of the one open now; when it was subscribed to again, of all
        this.timers = timers;
        this.isVisible = isVisible;
        this.nextDraw = nextDraw;
        this.drawnAtMs = -Infinity;
        this.standing = null;
        this.loss = null;
        this.standingTimer = null;
        this.standsMs = null;
        this.subscribedAgainAt = [];

        // A tile never moves under the host's pointer (console_grid.js orderHeld()): the ids as drawn last (null = take
        // the console's order as it is), whether a pointer can rest over the grid (a mouse - a touch screen's `:hover`
        // sticks after a tap), the host's last touch, the page as drawn last and when each tile of it last moved
        this.now = now;
        this.heldIds = null;
        this.orderIsHeld = false;
        this.hoverCapable = typeof globalThis.matchMedia === 'function' && globalThis.matchMedia('(hover: hover)').matches === true;
        this.touchedAtMs = -Infinity;
        this.drawnPage = null;
        this.movedAt = new Map();

        // The day's stage (console_invites.js stageSnapshot(), null until it answered), the tiles waiting for an act's
        // answer, a refused act's message per participant
        this.stage = null;
        this.busyStage = new Set();
        this.stageErrors = new Map();
    }

    // ---------------------------------------------------------------- life

    start() {
        const part = (name) => this.element.querySelector(`[data-online-console="${name}"]`);

        this.panel = {
            connection: part('connection'),
            retry: part('retry'),
            live: part('live'),
            liveWord: part('liveWord'),
            liveLine: part('liveLine'),
            liveOpen: part('liveOpen'),
            liveOpenWord: part('liveOpenWord'),
            liveHelp: part('liveHelp'),
            liveElsewhere: part('liveElsewhere'),
            hearing: part('hearing'),
            hearingCount: part('hearingCount'),
            hearingWaiting: part('hearingWaiting'),
            hearingSilenced: part('hearingSilenced'),
            othersTalking: part('othersTalking'),
            stageLink: part('stageLink'),
            stageState: part('stageState'),
            stageWords: part('stageWords'),
        };

        this.buildSpotlight();
        this.buildPager();
        this.watchPointer(this.grid);
        this.watchPointer(this.spot.section);

        // One Stage tab, brought to the front and never loaded again (stage_tab.js)
        this.door = new StageDoor({
            day: this.config.stageDay,
            onChange: () => {
                this.stageReader?.hint();
                this.renderLive();
            },
        });
        this.offs.push(() => this.door.close());

        this.link = new RoomLink({
            tokenUrl: this.urls.token,
            room: 'hall',
            // An id of its own beside the Stage page's: this page has no microphone and is never the host's tile
            call: true,
            csrfToken: this.config.csrfToken,
            joinOptions: {
                people: this.people,
                // A camera stays in its tile while the names are late (live_session.js)
                showUnnamed: true,
                // Only the cameras the grid shows are received (applySubscriptions())
                connectOptions: { autoSubscribe: false },
            },
            onSession: (session) => this.joined(session),
            onLost: () => this.lost(),
            onStatus: (status) => this.setConnection(status),
        });
        this.stageReader = new StageReader({
            url: this.urls.stageState,
            onChange: (stage) => {
                this.stage = stage;
                this.renderStageLink();
                this.renderLive();
                this.render();
            },
        });

        this.listen(this.element, 'click', (event) => this.clicked(event));
        this.listen(this.panel.retry, 'click', () => this.link.retryNow());

        // The apps have no tabs: there both open the Stage as any link does
        if (this.config.tabs !== false) {
            this.listen(this.panel.liveOpen, 'click', (event) => this.openStage(event));
            this.listen(this.panel.stageLink, 'click', (event) => this.openStage(event));
        }

        this.listen(document, 'keydown', (event) => this.keyDown(event));
        this.renderConnection();
        this.renderLive();
        this.link.connect();
        this.stageReader.start();
        this.renderStageLink();
    }

    /**
     * A push of the round's topic: somebody's name changed, or their profile went private
     */
    received(data) {
        if (data?.type === PEOPLE_MESSAGE) {
            this.people.changed();
        }
    }

    close() {
        this.closed = true;
        this.offs.splice(0).forEach((off) => off());
        this.stageReader?.close();

        if (this.spot) {
            this.leaveSpotlight();
            this.spot.pictures?.stop();
        }

        // Lets go of the tiles and the spotlight (lost()), then leaves the hall
        this.link?.close();
    }

    listen(target, type, listener, options) {
        if (!target) {
            return;
        }

        target.addEventListener(type, listener, options);
        this.offs.push(() => target.removeEventListener(type, listener, options));
    }

    /**
     * The host touched the grid or the spotlight a moment ago - the tiles keep their places (orderHeld()). Leaving
     * counts as a touch: the order comes HOLD_ORDER_MS later, with the next drawing
     */
    watchPointer(target) {
        const touch = () => {
            this.touchedAtMs = this.now();
        };

        for (const type of ['pointerenter', 'pointerleave', 'pointermove', 'pointerdown', 'wheel', 'keydown', 'focusin']) {
            this.listen(target, type, touch, { passive: true });
        }
    }

    /**
     * A mouse rests over the grid or the spotlight now - asked of the page itself (`:hover`), so no enter / leave can
     * get lost (a spotlight closed by Esc under the pointer, another tab); never on a touch screen, whose `:hover` sticks
     */
    pointerOver() {
        if (this.hoverCapable !== true) {
            return false;
        }

        return [this.grid, this.spot?.section].some((element) => element?.matches?.(':hover') === true);
    }

    // ---------------------------------------------------------------- the hall

    joined(session) {
        this.session = session;
        this.roomOffs.push(session.onParticipants((list) => this.roomChanged(list)));
        this.render();
    }

    /**
     * The hall's session is gone (dropped, or the page leaves): its videos and the spotlight's with it
     */
    lost() {
        this.roomOffs.splice(0).forEach((off) => off());

        for (const tile of this.tiles.values()) {
            this.detachTile(tile);
        }

        this.detachSpotlight();
        this.session = null;
        this.cameras = new Map();
        this.moderators = [];
        this.renderOthersTalking();

        if (!this.closed) {
            this.render();
        }
    }

    setConnection(connection) {
        this.connection = connection;
        this.renderConnection();

        for (const tile of this.tiles.values()) {
            this.syncTileVideo(tile);
        }
    }

    roomChanged(list) {
        if (this.closed) {
            return;
        }

        const cameras = new Map();
        const moderators = [];

        for (const entry of Array.isArray(list) ? list : []) {
            if (entry.kind === 'participant' && typeof entry.id === 'string') {
                cameras.set(entry.id, entry);
            } else if (entry.kind === 'moderator') {
                moderators.push(entry);
            }
        }

        // A camera device left the hall or came back: a guest of the stage whose page went (off the stage after 62 s) or
        // came back - the stage is read again soon
        const moved = [...cameras.keys()].filter((id) => !this.cameras.has(id))
            .concat([...this.cameras.keys()].filter((id) => !cameras.has(id)));

        this.cameras = cameras;
        this.moderators = moderators;

        if (moved.some((id) => this.stage?.guests.has(id) === true)) {
            this.stageReader.hint();
        }

        this.renderOthersTalking();
        this.renderConnection();
        this.render();
    }

    /**
     * The cameras received: the page's small, the spotlight's large, every other one not at all
     */
    applySubscriptions() {
        if (this.session === null) {
            return;
        }

        const plan = subscriptionPlan(this.pageIds, this.spotlightId);

        for (const [participantId, entry] of this.cameras) {
            const publication = entry.camera;

            if (!publication) {
                continue;
            }

            const layer = plan.get(participantId);

            if (layer !== undefined) {
                if (publication.isDesired !== true) {
                    publication.setSubscribed(true);
                }

                const isOpened = participantId === this.spotlightId && this.standing !== null;
                const dimensions = dimensionsFor(isOpened && this.standing.size === 'small' ? LAYER_LOW : layer);
                // The opened one stays large: the video service gives the large size only about half of the time, also on a
                // good line (measured). Only where this page sees that the line is too thin and steps down itself
                publication.setVideoDimensions(isOpened && typeof publication.received === 'function' ? { ...dimensions, keep: true } : dimensions);
            } else if (publication.isDesired === true) {
                publication.setSubscribed(false);
            }
        }
    }

    // ---------------------------------------------------------------- the grid (hooks of the controller)

    /**
     * The tiles to draw, in the console's order - held while the host is at the grid (orderHeld(): nobody moves, a tile
     * only changes its state; somebody the filter would take away keeps the place until then): one page of them
     *
     * @param {Array<{participant: object, view: object}>} shown the filtered tiles, in online_live's order
     * @param {Array<{participant: object, view: object}>} [everybody] every participant of the round (the filter's input)
     */
    arrange(shown, everybody = shown) {
        const idOf = (item) => item.participant.participantId;
        const ideal = orderTiles(shown);
        const nowMs = this.now();
        this.orderIsHeld = orderHeld({
            drawn: this.heldIds !== null,
            pointerInside: this.pointerOver(),
            touchedAtMs: this.touchedAtMs,
            nowMs,
            spotlightOpen: this.spotlightId !== null,
            busy: this.busyStage.size > 0,
        });

        let ordered = ideal;

        if (this.orderIsHeld) {
            const pool = new Map((Array.isArray(everybody) ? everybody : []).map((item) => [idOf(item), item]));
            ideal.forEach((item) => pool.set(idOf(item), item));
            ordered = heldOrder(ideal.map(idOf), this.heldIds, pool.keys()).map((id) => pool.get(id));
        }

        this.heldIds = ordered.map(idOf);
        this.orderedIds = this.heldIds;
        this.items = new Map(ordered.map((item) => [idOf(item), item]));

        if (this.spotlightId !== null && !this.items.has(this.spotlightId)) {
            // Filtered out or gone
            this.closeSpotlight(false);
        }

        this.pageInfo = pageOf(ordered, this.page, this.pageSize);
        this.page = this.pageInfo.page;
        this.pageIds = this.pageInfo.items.map((item) => item.participant.participantId);

        // Whatever moved on the page the host looks at: a click there within FRESH_TILE_MS meant what stood there before
        const drawn = { page: this.page, ids: this.pageIds };

        for (const id of movedOnPage(this.drawnPage, drawn)) {
            this.movedAt.set(id, nowMs);
        }

        this.drawnPage = drawn;

        return this.pageInfo.items;
    }

    /**
     * Another filter is another list: its own order at once (the host chose it), held again from then on
     */
    releaseOrder() {
        this.heldIds = null;
        this.drawnPage = null;
    }

    updateTile(tile, participant, view) {
        if (!tile.console) {
            this.decorate(tile, participant);
        }

        tile.console.view = view;
        this.tiles.set(participant.participantId, tile);
        this.syncTileVideo(tile);
        this.renderStage(tile.console.studio, participant.participantId, view, tile.console);
    }

    dropTile(tile) {
        this.detachTile(tile);

        if (tile.console && this.tiles.get(tile.console.participantId) === tile) {
            this.tiles.delete(tile.console.participantId);
        }
    }

    afterGrid() {
        this.applySubscriptions();

        for (const tile of this.tiles.values()) {
            this.syncTileVideo(tile);
        }

        this.renderPager();
        this.renderSpotlight();
        // An asked one's two minutes ran out: no longer counted on the top bar's link
        this.renderStageLink();
        this.renderHearing();
    }

    decorate(tile, participant) {
        const photo = tile.element.querySelector('.online-tile-photo');
        const body = tile.element.querySelector('.online-tile-body');

        const video = document.createElement('video');
        video.className = 'online-tile-video';
        video.muted = true;
        video.playsInline = true;
        video.autoplay = true;
        video.setAttribute('aria-hidden', 'true');

        const badge = document.createElement('span');
        badge.className = 'online-tile-video-state';

        const spotlight = document.createElement('button');
        spotlight.type = 'button';
        spotlight.className = 'online-tile-spotlight';
        spotlight.dataset.consoleAction = 'spotlight';
        spotlight.dataset.participantId = participant.participantId;
        spotlight.setAttribute('aria-label', this.t('video_tile_spotlight', { name: participant.name }));
        const icon = document.createElement('i');
        icon.className = 'bi bi-arrows-fullscreen';
        icon.setAttribute('aria-hidden', 'true');
        spotlight.append(icon);

        photo?.append(video, badge, spotlight);

        const studio = document.createElement('div');
        studio.className = 'online-tile-studio';
        body?.append(studio);

        tile.element.dataset.video = 'connecting';
        tile.console = {
            participantId: participant.participantId,
            name: participant.name,
            video,
            badge,
            spotlight,
            studio,
            track: null,
            detach: null,
            playing: false,
            state: null,
            studioKey: null,
            view: null,
        };

        video.addEventListener('playing', () => {
            tile.console.playing = true;
            this.syncTileVideo(tile);
        });
        video.addEventListener('emptied', () => {
            tile.console.playing = false;
            this.syncTileVideo(tile);
        });
    }

    syncTileVideo(tile) {
        const c = tile.console;

        if (!c) {
            return;
        }

        const connected = this.session !== null;
        const entry = connected ? (this.cameras.get(c.participantId) ?? null) : null;
        const onPage = this.pageIds.includes(c.participantId);
        const track = onPage && entry?.camera?.track ? entry.camera.track : null;

        if (track !== c.track) {
            this.detachTile(tile);

            if (track !== null) {
                c.detach = this.session.attach(entry.camera, c.video);
                c.track = track;
            }
        }

        // No video here for good (another tab took over, video turned off, signed out): the panel says why, the tiles
        // say nothing
        const state = this.videoGone()
            ? 'off'
            : tileVideoState({ connected, entry, playing: c.playing && c.track !== null, unreachable: this.connection === 'unreachable' });

        if (c.state !== state) {
            c.state = state;
            tile.element.dataset.video = state;
            c.badge.textContent = state === 'off' ? '' : this.t(`video_tile_${state}`);
            c.badge.className = `online-tile-video-state online-tile-video-state--${state}`;
            c.badge.hidden = state === 'off';
        }
    }

    /**
     * The hall will not come back by itself: the round's video was turned off, signed out
     */
    videoGone() {
        return ['unavailable', 'sign_in', 'forbidden'].includes(this.connection);
    }

    detachTile(tile) {
        const c = tile?.console;

        if (!c) {
            return;
        }

        if (c.detach) {
            try {
                c.detach();
            } catch (e) {
                // Already detached with its track
            }
        }

        c.detach = null;
        c.track = null;
        c.playing = false;
    }

    // ---------------------------------------------------------------- the pager

    buildPager() {
        const nav = document.createElement('nav');
        nav.className = 'online-pager';
        nav.setAttribute('aria-label', this.t('video_pager_label'));
        nav.hidden = true;

        const previous = document.createElement('button');
        previous.type = 'button';
        previous.className = 'btn btn-sm btn-outline-secondary';
        previous.dataset.consoleAction = 'page-previous';
        previous.textContent = `‹ ${this.t('video_pager_previous')}`;

        const label = document.createElement('span');
        label.className = 'online-pager-label small';
        label.setAttribute('aria-live', 'polite');

        const next = document.createElement('button');
        next.type = 'button';
        next.className = 'btn btn-sm btn-outline-secondary';
        next.dataset.consoleAction = 'page-next';
        next.textContent = `${this.t('video_pager_next')} ›`;

        nav.append(previous, label, next);
        this.grid.after(nav);
        this.pager = { nav, previous, label, next };
    }

    renderPager() {
        const info = this.pageInfo;
        const pager = this.pager;

        if (!pager) {
            return;
        }

        pager.nav.hidden = info.pages <= 1;
        pager.previous.disabled = info.page === 0;
        pager.next.disabled = info.page >= info.pages - 1;

        const label = `${this.t('video_pager_page', { page: info.page + 1, pages: info.pages })} · ${this.t('video_pager_range', { from: info.from, to: info.to, total: info.total })}`;

        if (pager.label.textContent !== label) {
            pager.label.textContent = label;
        }
    }

    goToPage(page) {
        this.page = Math.max(0, page);
        this.render();
        this.grid.scrollIntoView?.({ block: 'start', behavior: scrollBehavior() });
    }

    // ---------------------------------------------------------------- the spotlight

    buildSpotlight() {
        const section = document.createElement('section');
        section.className = 'online-spotlight';
        section.hidden = true;
        section.tabIndex = -1;
        section.setAttribute('aria-label', this.t('video_spotlight_title'));

        const stage = document.createElement('div');
        stage.className = 'online-spotlight-stage';
        const video = document.createElement('video');
        video.className = 'online-spotlight-video';
        video.muted = true;
        video.playsInline = true;
        video.autoplay = true;
        video.setAttribute('aria-hidden', 'true');
        // The last picture, over the video while that has none to show
        const last = document.createElement('canvas');
        last.className = 'online-spotlight-last';
        last.setAttribute('aria-hidden', 'true');
        last.hidden = true;
        const badge = document.createElement('span');
        badge.className = 'online-tile-video-state';
        stage.append(video, last, badge);

        const side = document.createElement('div');
        side.className = 'online-spotlight-side';

        const head = document.createElement('div');
        head.className = 'online-spotlight-head';
        const name = document.createElement('h3');
        name.className = 'h5 mb-0 online-spotlight-name';
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn-close';
        close.dataset.consoleAction = 'spotlight-close';
        close.setAttribute('aria-label', this.t('video_spotlight_close'));
        head.append(name, close);

        const chips = document.createElement('ul');
        chips.className = 'online-tile-chips list-unstyled';
        const finish = document.createElement('p');
        finish.className = 'online-tile-finish';
        const studio = document.createElement('div');
        studio.className = 'online-tile-studio';

        const nav = document.createElement('div');
        nav.className = 'online-spotlight-nav';
        const previous = document.createElement('button');
        previous.type = 'button';
        previous.className = 'btn btn-sm btn-outline-secondary';
        previous.dataset.consoleAction = 'spotlight-previous';
        previous.textContent = '‹';
        previous.setAttribute('aria-label', this.t('video_spotlight_previous'));
        const next = document.createElement('button');
        next.type = 'button';
        next.className = 'btn btn-sm btn-outline-secondary';
        next.dataset.consoleAction = 'spotlight-next';
        next.textContent = '›';
        next.setAttribute('aria-label', this.t('video_spotlight_next'));
        nav.append(previous, next);

        if (hasKeyboard()) {
            const keys = document.createElement('span');
            keys.className = 'small text-body-secondary';
            keys.textContent = this.t('video_spotlight_keys');
            nav.append(keys);
        }

        side.append(head, chips, finish, studio, nav);
        section.append(stage, side);
        this.grid.before(section);

        this.spot = { section, video, last, lastAt: 0, pictures: pictureCounter(video), badge, name, chips, finish, studio, close, previous, next, track: null, detach: null, playing: false, studioKey: null, opener: null };

        video.addEventListener('playing', () => {
            this.spot.playing = true;
            this.renderSpotlight();
        });
        video.addEventListener('emptied', () => {
            this.spot.playing = false;
            this.renderSpotlight();
        });
    }

    openSpotlight(participantId, opener = null) {
        if (!this.items.has(participantId)) {
            return;
        }

        const wasClosed = this.spotlightId === null;

        if (this.spotlightId !== participantId) {
            this.watchSpotlight(participantId);
        }

        this.spotlightId = participantId;
        this.spot.opener = opener ?? this.spot.opener;
        this.page = pageWith(this.orderedIds, participantId, this.pageSize) ?? this.page;
        this.render();

        if (wasClosed) {
            this.spot.section.scrollIntoView?.({ block: 'nearest', behavior: scrollBehavior() });
            this.spot.close.focus({ preventScroll: true });
        }
    }

    closeSpotlight(render = true) {
        const id = this.spotlightId;

        if (id === null) {
            return;
        }

        const opener = this.spot.opener;
        this.spotlightId = null;
        this.spot.opener = null;
        this.leaveSpotlight();
        this.detachSpotlight();
        this.spot.section.hidden = true;

        if (render) {
            this.render();
            // Back where the spotlight was opened from - or to the camera's own tile
            (opener?.isConnected ? opener : this.tiles.get(id)?.console?.spotlight)?.focus({ preventScroll: true });
        }
    }

    detachSpotlight() {
        if (!this.spot) {
            return;
        }

        if (this.spot.detach) {
            try {
                this.spot.detach();
            } catch (e) {
                // Already detached with its track
            }
        }

        this.spot.detach = null;
        this.spot.track = null;
        this.spot.playing = false;
    }

    /**
     * Another camera in the spotlight: watched from now on. Its tile's picture stands in until the large one is there
     */
    watchSpotlight(participantId) {
        this.leaveSpotlight();
        this.keepLastPicture(this.tiles.get(participantId)?.console?.video);

        if (this.spot.pictures !== null) {
            this.standing = new StandingPicture(this.subscribedAgainAt);
            this.loss = new LossOfPicture();
            // The host opened it just now: the page is drawn
            this.drawnAtMs = this.now();
            this.standingTimer = this.timers.every(() => this.lookAtSpotlight(), LOOK_EVERY_MS);
        }
    }

    leaveSpotlight() {
        if (this.standingTimer !== null) {
            this.timers.stop(this.standingTimer);
        }

        this.standing = null;
        this.standingTimer = null;
        this.standsMs = null;
        this.spot.last.hidden = true;
    }

    /**
     * What the element shows now, drawn over the spotlight until its video shows a new picture (never black in between)
     */
    keepLastPicture(video) {
        const { last, pictures } = this.spot;

        if (pictures === null || !(video?.videoWidth > 0)) {
            return;
        }

        try {
            last.width = video.videoWidth;
            last.height = video.videoHeight;
            last.getContext('2d').drawImage(video, 0, 0);
            last.hidden = false;
            this.spot.lastAt = pictures.count;
        } catch (e) {
            // No picture to keep: as without it
        }
    }

    lookAtSpotlight() {
        const camera = this.session === null ? null : (this.cameras.get(this.spotlightId)?.camera ?? null);
        // For the next looks
        void this.loss.read(camera, this.now());
        const { standsMs, ask } = this.standing.look({
            isLosing: this.loss.isLosing,
            count: this.spot.pictures.count,
            nowMs: this.now(),
            // A page the browser does not draw now (covered by another window) counts no pictures either
            watching: camera !== null && camera.isMuted !== true && this.isVisible() && this.now() - this.drawnAtMs <= SLEPT_MS,
        });
        this.standsMs = standsMs;
        this.nextDraw(() => {
            this.drawnAtMs = this.now();
        });

        if (ask === 'again') {
            if (this.spot.last.hidden) {
                this.keepLastPicture(this.spot.video);
            }

            Promise.resolve(camera.resubscribe?.()).catch(() => {});
        } else if (ask !== null) {
            this.applySubscriptions();
        }

        this.renderSpotlightPicture();
    }

    renderSpotlight() {
        const spot = this.spot;
        const id = this.spotlightId;

        if (!spot) {
            return;
        }

        if (id === null) {
            spot.section.hidden = true;

            return;
        }

        const item = this.items.get(id);
        const tile = this.tiles.get(id);

        spot.section.hidden = false;
        spot.section.dataset.participantId = id;
        this.renderSpotlightPicture();

        const name = item?.participant?.name ?? '';

        if (spot.name.textContent !== name) {
            spot.name.textContent = name;
        }

        // The tile's own chips and finish line, as the control room draws them
        if (tile) {
            spot.chips.replaceChildren(...[...tile.chips.children].map((node) => node.cloneNode(true)));
            spot.finish.textContent = tile.finish.textContent;
            spot.finish.className = tile.finish.className;
            spot.finish.hidden = tile.finish.hidden;
        }

        spot.previous.disabled = this.orderedIds[0] === id;
        spot.next.disabled = this.orderedIds[this.orderedIds.length - 1] === id;
        this.renderStage(spot.studio, id, item?.view ?? null, spot);
    }

    /** The spotlight's camera and the line on it */
    renderSpotlightPicture() {
        const spot = this.spot;
        const connected = this.session !== null;
        const entry = connected ? (this.cameras.get(this.spotlightId) ?? null) : null;
        const track = entry?.camera?.track ?? null;

        if (track !== spot.track) {
            this.detachSpotlight();

            if (track !== null) {
                spot.detach = this.session.attach(entry.camera, spot.video);
                spot.track = track;
            }
        }

        let state = tileVideoState({ connected, entry, playing: spot.playing && spot.track !== null, unreachable: this.connection === 'unreachable' });

        // A new picture came, or the camera is off or gone: the kept one would say something else
        if (!spot.last.hidden && (spot.pictures.count > spot.lastAt || !['playing', 'loading'].includes(state))) {
            spot.last.hidden = true;
        }

        // Only what shows a picture can stand still; without any, the badge says that it is loading
        if (this.standsMs !== null && (state === 'playing' || !spot.last.hidden)) {
            state = 'standing';
        }

        spot.section.dataset.video = state;
        spot.badge.textContent = state === 'standing'
            ? this.t('video_spotlight_standing', { seconds: Math.floor(this.standsMs / 1000) })
            : this.t(`video_tile_${state}`);
        spot.badge.className = `online-tile-video-state online-tile-video-state--${state}`;
    }

    // ---------------------------------------------------------------- clicks and keys

    clicked(event) {
        const button = event.target.closest?.('[data-console-action]');

        if (!button || !this.element.contains(button)) {
            return;
        }

        // A tile that moved a moment ago: the click was aimed at what stood there before - nothing happens (a keyboard's
        // or a script's click, `detail` 0, moved nothing under a finger)
        const tileId = button.closest?.('.online-tile')?.dataset?.participantId ?? null;

        if (tileId !== null && event.detail !== 0 && isFreshTile(this.movedAt.get(tileId), this.now())) {
            event.preventDefault();
            event.stopImmediatePropagation();

            return;
        }

        const action = button.dataset.consoleAction;
        const participantId = button.dataset.participantId ?? this.spotlightId;

        switch (action) {
            case 'spotlight':
                this.openSpotlight(participantId, button);
                break;
            case 'spotlight-close':
                this.closeSpotlight();
                break;
            case 'spotlight-previous':
                this.stepSpotlight(-1);
                break;
            case 'spotlight-next':
                this.stepSpotlight(1);
                break;
            case 'page-previous':
                this.goToPage(this.page - 1);
                break;
            case 'page-next':
                this.goToPage(this.page + 1);
                break;
            case 'stage-bring':
                this.bring(participantId);
                break;
            case 'stage-end':
                this.endGuest(participantId);
                break;
            default:
                break;
        }
    }

    stepSpotlight(step) {
        const next = stepSpotlight(this.orderedIds, this.spotlightId, step);

        if (next !== null && next !== this.spotlightId) {
            this.openSpotlight(next);
        }
    }

    keyDown(event) {
        if (this.spotlightId === null || event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }

        const tag = String(event.target?.tagName ?? '').toUpperCase();

        if (['INPUT', 'TEXTAREA', 'SELECT'].includes(tag) || event.target?.isContentEditable) {
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            this.closeSpotlight();
        } else if (event.key === 'ArrowLeft') {
            event.preventDefault();
            this.stepSpotlight(-1);
        } else if (event.key === 'ArrowRight') {
            event.preventDefault();
            this.stepSpotlight(1);
        }
    }

    // ---------------------------------------------------------------- the live sign, and the way to the Stage

    /**
     * "Go live", "Unmute", "To the Stage", the top bar's Stage link: the one Stage tab (stage_tab.js). With a key held (a
     * new window, a download) the click stays the browser's
     */
    openStage(event) {
        if (event.defaultPrevented || event.button > 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        const went = this.door.open(event.currentTarget.href);

        // A blocked window: the link opens it as links do
        if (went !== 'blocked') {
            event.preventDefault();
        }

        if (this.panel.liveElsewhere) {
            this.panel.liveElsewhere.hidden = went !== 'elsewhere';
        }
    }

    /**
     * The sign (live_sign.js) from the host's own word on the server, with the one way on: not live - "Go live", muted -
     * "Unmute", live - "To the Stage". Before the first answer the words stay empty: nothing is claimed
     */
    renderLive() {
        const { live, liveWord, liveLine, liveOpen, liveOpenWord, liveHelp } = this.panel ?? {};

        if (!live) {
            return;
        }

        const sign = roomSign(this.stage?.sign);
        // Live, but no Stage tab in this browser: on the host's phone or another computer - no button here unmutes that
        const elsewhere = (sign === 'live' || sign === 'muted') && this.door.knows && !this.door.isOpen();
        live.dataset.sign = sign ?? 'unknown';
        writeText(liveWord, sign === null ? '' : this.t(`video_live_${sign}`));
        writeText(liveLine, this.liveLine(sign, elsewhere));
        writeText(liveOpenWord, this.t(elsewhere ? 'video_live_open_here' : `video_live_open_${sign ?? 'off'}`));
        writeText(liveHelp, elsewhere || sign === 'live' || sign === 'away' ? '' : this.t(sign === 'muted' ? `video_live_help_muted${hasKeyboard() ? '' : '_tap'}` : 'video_live_help'));

        // Live: nothing to do here, only a way
        liveOpen?.classList.toggle('btn-outline-primary', sign !== 'live' && !elsewhere);
        liveOpen?.classList.toggle('btn-outline-secondary', sign === 'live' || elsewhere);
        this.renderHearing();
    }

    liveLine(sign, elsewhere) {
        if (elsewhere) {
            return this.t('video_live_line_elsewhere');
        }

        // Heard, not seen: a host with the camera off, or a tablet whose camera stops while the control room is in front
        if (sign === 'live' && this.stage?.cameraOff === true) {
            return this.t('video_live_line_camera_off');
        }

        return sign === null || sign === 'live' ? '' : this.t(sign === 'away' ? 'video_live_line_away' : 'video_live_line_nobody');
    }

    /**
     * Who may not hear the hosts, by name - this page is for the hosts' eyes. Waiting for a tap = "6 may not hear you";
     * whoever turned the sound off chose it: named under it, never counted there. Only while the host is live
     */
    renderHearing() {
        const { hearing, hearingCount, hearingWaiting, hearingSilenced } = this.panel ?? {};

        if (!hearing) {
            return;
        }

        const { waiting, silenced } = hearingOf(this.participants(), this.serverNow());
        const sign = roomSign(this.stage?.sign);
        hearing.hidden = (sign !== 'live' && sign !== 'muted') || waiting.length + silenced.length === 0;

        if (hearing.hidden) {
            return;
        }

        writeText(hearingCount, waiting.length > 0 ? this.tc('video_hearing_waiting', waiting.length) : this.tc('video_hearing_silenced', silenced.length));
        writeText(hearingWaiting, waiting.length > 0 ? this.t('video_hearing_waiting_names', { names: waiting.join(', ') }) : '');
        writeText(hearingSilenced, silenced.length > 0 ? this.t('video_hearing_silenced_names', { names: silenced.join(', ') }) : '');
    }

    renderOthersTalking() {
        // This host's own microphone is on their Stage page
        const me = hostPerson(this.session?.identity);
        const names = speakingHosts(this.moderators.filter((entry) => hostPerson(entry.identity) !== me), true);

        const box = this.panel?.othersTalking;

        if (!box) {
            return;
        }
        const text = names.length === 0 ? '' : this.t('video_talk_others', { name: names.join(', ') });

        box.hidden = text === '';

        if (box.textContent !== text) {
            box.textContent = text;
        }
    }

    renderConnection() {
        const badge = this.panel?.connection;

        if (!badge) {
            return;
        }

        const kind = {
            connected: 'text-bg-success',
            connecting: 'text-bg-secondary',
            reconnecting: 'text-bg-warning',
            // A problem: white words on the dark red ground (online_rounds.scss) - never dark words on red
            failed: 'online-console-problem',
            unreachable: 'online-console-problem',
            unavailable: 'text-bg-secondary',
            sign_in: 'online-console-problem',
            forbidden: 'online-console-problem',
        }[this.connection] ?? 'text-bg-secondary';

        // Connected, but who is who does not come: the cameras are there, a name may be missing
        const namesLate = this.connection === 'connected' && this.people.state() !== 'ready';
        const text = this.t(`video_connection_${this.connection}`) + (namesLate ? ` · ${this.t('video_names_loading')}` : '');

        if (badge.textContent !== text) {
            badge.textContent = text;
        }

        badge.dataset.names = namesLate ? 'loading' : 'ready';
        badge.className = `badge ${kind}`;

        if (this.panel.retry) {
            this.panel.retry.hidden = this.connection !== 'unreachable';
        }
    }

    // ---------------------------------------------------------------- the day's stage ("Bring to the stage")

    /**
     * The tile's part about the stage (console_invites.js stageTileView()): its chip - asked with the time left, on the
     * stage, on it but shown nowhere now - and the one thing to do: "Bring to the stage" (not solving - stageFree(); disabled while
     * the stage is full), "Withdraw" (asked), "Thank you" (on the stage). Drawn anew only when that changes - only the
     * countdown's text moves, never a button under a pointer about to click it.
     */
    renderStage(container, participantId, view, holder) {
        if (!container) {
            return;
        }

        const serverNow = this.serverNow();
        // Their phone can go on air: ready in this round and not offline (review_control.js participantView())
        const cameraReady = (typeof view?.readiness === 'string' && view.readiness !== 'ready') || view?.online === false ? false : null;
        const state = stageTileView(this.stage, participantId, stageFree(view?.finished === true, this.roundView()), serverNow, cameraReady);
        const busy = this.busyStage.has(participantId);
        const error = this.stageErrors.get(participantId) ?? null;
        const errorText = error !== null && error.until > Date.now() ? error.text : '';
        const chipText = state.status === null ? '' : this.t(`video_stage_${state.late ? 'asked_late' : state.status}`, { time: formatRemaining(state.remainingMs) });
        const key = JSON.stringify([state.status, state.canBring, state.full, state.noCamera, state.canWithdraw, state.canThank, busy, errorText]);

        if (holder.studioKey === key) {
            if (holder.studioChip && holder.studioChip.textContent !== chipText) {
                holder.studioChip.textContent = chipText;
            }

            return;
        }

        holder.studioKey = key;
        holder.studioChip = null;
        const nodes = [];

        if (state.status !== null) {
            const chip = document.createElement('span');
            chip.className = `online-chip online-chip--${STATE_CHIP[state.status] || 'muted'} online-studio-chip`;
            chip.dataset.stage = state.status;
            chip.textContent = chipText;
            holder.studioChip = chip;
            nodes.push(chip);
        }

        if (state.canBring) {
            const bring = this.stageButton('stage-bring', participantId, this.t('video_stage_bring'), 'btn-outline-primary', busy || state.full || state.noCamera, 'bi-easel');

            if (state.noCamera) {
                bring.title = this.t('video_stage_no_camera');
            }

            nodes.push(bring);
        }

        if (state.full) {
            nodes.push(this.stageNote(this.t('video_stage_full'), 'text-muted'));
        } else if (state.noCamera) {
            nodes.push(this.stageNote(this.t('video_stage_no_camera'), 'text-muted'));
        }

        if (state.canWithdraw) {
            nodes.push(this.stageButton('stage-end', participantId, this.t('video_stage_withdraw'), 'btn-outline-secondary', busy, 'bi-x-lg'));
        }

        if (state.canThank) {
            nodes.push(this.stageButton('stage-end', participantId, this.t('video_stage_thank_you'), 'btn-outline-secondary', busy, 'bi-hand-thumbs-up'));
        }

        if (errorText !== '') {
            const message = this.stageNote(errorText);
            message.setAttribute('role', 'status');
            nodes.push(message);
        }

        container.replaceChildren(...nodes);
        container.hidden = nodes.length === 0;
    }

    // A refusal in the error's colour; a reason (the stage is full) muted
    stageNote(text, look = 'online-studio-error') {
        const note = document.createElement('span');
        note.className = `${look} small`;
        note.textContent = text;

        return note;
    }

    stageButton(action, participantId, label, style, disabled, icon) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = `btn btn-sm ${style}`;
        button.dataset.consoleAction = action;
        button.dataset.participantId = participantId;
        button.disabled = disabled;

        const symbol = document.createElement('i');
        symbol.className = `bi ${icon} me-1`;
        symbol.setAttribute('aria-hidden', 'true');
        button.append(symbol, document.createTextNode(this.busyStage.has(participantId) ? this.t('video_stage_working') : label));

        return button;
    }

    /**
     * The top bar's "Stage" link: its state beside the name - "Live" while the hosts are on air, how many stand on it and
     * wait for their answer; nothing while the stage is quiet (or has not answered yet)
     */
    renderStageLink() {
        const link = this.panel?.stageLink;
        const state = this.panel?.stageState;
        const words = this.panel?.stageWords;

        if (!link || !state || !words) {
            return;
        }

        const view = stageLinkView(this.stage, this.serverNow());
        const parts = [
            view.muted ? this.t('video_stage_link_muted') : (view.live ? this.t('video_stage_link_live') : null),
            view.onStage > 0 ? this.t('video_stage_link_on_stage', { count: view.onStage }) : null,
            view.asked > 0 ? this.t('video_stage_link_asked', { count: view.asked }) : null,
        ].filter((part) => part !== null);
        const text = parts.join(' · ');

        writeText(words, text);
        state.hidden = text === '';
        link.dataset.stageLive = view.muted ? 'muted' : String(view.live);
    }

    async bring(participantId) {
        if (typeof participantId !== 'string' || this.busyStage.has(participantId)) {
            return;
        }

        await this.act(participantId, 'ask_guest', { participantId });
    }

    async endGuest(participantId) {
        const guest = typeof participantId === 'string' ? this.stage?.guests.get(participantId.toLowerCase()) ?? null : null;

        if (guest === null || this.busyStage.has(participantId)) {
            return;
        }

        await this.act(participantId, 'thank_guest', { inviteId: guest.inviteId });
    }

    async act(participantId, act, fields) {
        this.busyStage.add(participantId);
        this.stageErrors.delete(participantId);
        this.render();

        const answer = await stageAct({ url: this.urls.stageAct, day: this.config.stageDay, csrfToken: this.config.csrfToken }, act, fields);
        this.busyStage.delete(participantId);

        if (this.closed) {
            return;
        }

        if (answer.kind !== 'ok') {
            const refusal = stageRefusal(answer);
            this.stageErrors.set(participantId, { text: refusal.message ?? this.t(`video_stage_error_${refusal.key}`), until: Date.now() + STAGE_ERROR_MS });
            window.setTimeout(() => this.render(), STAGE_ERROR_MS + 50);
        }

        // Accepted or refused, the answer carries the stage as it is now (a refusal of the stage's rules too)
        if (!this.stageReader.apply(answer.data)) {
            this.render();
        }

        this.stageReader.hint();
    }
}

function writeText(element, text) {
    if (element && element.textContent !== text) {
        element.textContent = text;
    }
}
