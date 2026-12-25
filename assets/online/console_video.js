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
 * - Push-to-talk into the hall: the microphone is turned on by a click and published muted, with every participant
 *   allowed to hear it (contract §8); it is open only while the button or the Space key is
 *   held, or while "Keep talking" is on (console_talk.js), with an on-air indicator.
 * - "Bring to the stage" on every finisher - the participants' stage of the round's day, the same acts as the Lounge
 *   moderation's "Ask to the stage" (`online_stage_act` `ask_guest` / `thank_guest`, design/stage-and-broadcast.md §10
 *   A3): asked (time left to answer, "Withdraw"), on the stage ("Thank you"; said when the stage shows nobody now), the
 *   stage full; never for somebody still solving. The states come from those answers and from the stage's state
 *   (`online_stage_state`, its `guests`), read often while somebody is asked or on the stage, rarely otherwise
 *   (console_room.js StageReader, console_invites.js stageTileView()). The page's top bar links the Stage with its state
 *   (live, how many on it). The guest stays in the hall: their tile keeps its camera.
 * - While the call is open (isCallOpen()) the host never drops it by a click (venue-parts.md §3 "As built: the host
 *   stays on air"): the call bar at the bottom (the microphone open / muted = the latch, Cmd/Ctrl+D; a red Leave that
 *   hangs up), the tools' links in a new tab on the web, every other way off the page asks first (OnAirGuard).
 *
 * Nothing here touches the control room's own work: a media server that fails leaves the clock, the polls and the grid
 * as they are.
 */

import { SOURCE_MICROPHONE } from './live_session.js';
import { dimensionsFor, heldOrder, isFreshTile, movedOnPage, orderHeld, orderTiles, PAGE_SIZE, pageOf, pageWith, stepSpotlight, subscriptionPlan, tileVideoState } from './console_grid.js';
import { hostPerson, speakingHosts } from './host_voices.js';
import { formatOnAir, INITIAL_TALK, isCallOpen, isOnAir, spaceTalks, talkReducer } from './console_talk.js';
import { OnAirGuard } from './on_air_guard.js';
import { askInDialog } from './leave_question.js';
import { callShortcut, shortcutLabel } from './call_keys.js';
import { formatRemaining, stageFree, stageLinkView, stageTileView } from './console_invites.js';
import { RoomLink, stageAct, StageReader, stageRefusal } from './console_room.js';
import { PEOPLE_MESSAGE, PeopleDirectory, readPeople } from './people.js';
import { scrollBehavior } from '../reduced_motion.js';
import { isMobileDevice } from './mobile_device.js';
import { keepRoomForBar } from './bar_room.js';
import { constraintFor, storedDevices } from './call_devices.js';
import { CallDevicesUi } from './call_devices_ui.js';
import { deviceStorage } from './round_settings.js';

// How long a refused "Bring to the stage" / "Thank you"'s message stays on its tile
const STAGE_ERROR_MS = 8000;
// Somebody else on the call spoke this recently: the host talking into the resting microphone may be answering them
export const OTHERS_SPOKE_MS = 10000;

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
     * @param {function(): number} options.serverNow
     * @param {function(): void} options.render  draws the grid again (the controller's renderGrid())
     * @param {function(): number} [options.now] the page's clock for holding the order (performance.now())
     */
    constructor({ element, grid, config, t, serverNow, render, roundView = () => null, now = () => performance.now() }) {
        this.element = element;
        this.grid = grid;
        this.config = config && typeof config === 'object' ? config : {};
        this.urls = this.config.urls ?? {};
        this.pageSize = Number.isInteger(this.config.pageSize) && this.config.pageSize > 0 ? this.config.pageSize : PAGE_SIZE;
        this.t = t;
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
        this.timers = { onAir: null };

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

        this.talk = INITIAL_TALK;
        this.mic = null;
        this.micApplying = false;
        this.onAirSince = null;
        // The host shut the latch themselves (⌘D, Mic, "Stop talking") - Meet's "You're muted" from then on, until on
        // air again; in push-to-talk's rest only "Hold Space to talk", once, when they seem to answer somebody
        this.shutByHost = false;
        this.othersSpeaking = false;
        this.othersSpokeAt = null;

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
            micEnable: part('micEnable'),
            hold: part('hold'),
            latch: part('latch'),
            onAir: part('onAir'),
            onAirTime: part('onAirTime'),
            talkError: part('talkError'),
            othersTalking: part('othersTalking'),
            bar: part('bar'),
            barMic: part('barMic'),
            barLeave: part('barLeave'),
            barQuality: part('barQuality'),
            barMicDevices: part('barMicDevices'),
            barHint: part('barHint'),
            barNotice: part('barNotice'),
            leaveDialog: part('leaveDialog'),
            stageLink: part('stageLink'),
            stageState: part('stageState'),
        };
        this.quality = 'unknown';

        this.buildSpotlight();
        this.buildPager();
        this.bindTalk();
        this.watchPointer(this.grid);
        this.watchPointer(this.spot.section);

        // The call never drops by a click (on_air_guard.js): the tools open in a new tab on the web, the rest asks
        this.guard = new OnAirGuard({
            isOnAir: () => isCallOpen(this.talk),
            ask: () => askInDialog(this.panel.leaveDialog, { title: this.t('video_guard_title'), body: this.t('video_guard_body') }),
            onLeave: () => this.dropMicrophone(),
            // The apps' own Back (bridge `leave-guard`, control.html.twig - only where the shell has it)
            nativeGuard: this.element.hasAttribute('data-native-leave-guard-held-value') ? this.element : null,
            newTabLinks: '[data-online-tool][href]',
        });
        this.offs.push(() => this.guard.stop());
        // Room under the page's end for the fixed bar, its real height (bar_room.js)
        this.offs.push(keepRoomForBar(this.panel.bar));
        // The microphone this browser chose last time, and the bar's ▾ (call_devices_ui.js: microphones + speakers,
        // the level on Mic, "You're muted") - the page's own navigator, never the SDK's
        this.chosenMicrophone = storedDevices(deviceStorage()).microphone;

        if (this.panel.bar && this.panel.barMicDevices) {
            this.devices = new CallDevicesUi({
                bar: this.panel.bar,
                chevrons: { microphone: this.panel.barMicDevices },
                micIcon: this.panel.barMic?.querySelector('.online-stage-bar__icon') ?? null,
                hint: this.panel.barHint,
                notice: this.panel.barNotice,
                root: this.element,
                track: (kind) => (kind === 'microphone' ? this.mic?.track ?? null : null),
                use: (kind, id, options) => this.useMicrophone(id, options),
                muted: () => !isOnAir(this.talk),
                hintable: () => this.hintKind(),
                keyLabel: () => shortcutLabel('D'),
                phone: isMobileDevice(),
                // The control room plays no voices (talk only): nothing a speaker choice could change
                speaker: false,
                storage: deviceStorage(),
            });
            this.offs.push(() => this.devices.stop());
        }

        this.link = new RoomLink({
            tokenUrl: this.urls.token,
            room: 'hall',
            // Push-to-talk: always heard, whatever the stage does (host_voices.js)
            call: true,
            csrfToken: this.config.csrfToken,
            joinOptions: {
                people: this.people,
                // A camera stays in its tile while the names are late (live_session.js)
                showUnnamed: true,
                // The host's voice reaches every participant (contract §8)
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
                this.render();
            },
        });

        this.listen(this.element, 'click', (event) => this.clicked(event));
        this.listen(this.panel.retry, 'click', () => this.link.retryNow());
        this.listen(document, 'keydown', (event) => this.keyDown(event));
        this.listen(document, 'keyup', (event) => this.keyUp(event));
        this.listen(document, 'visibilitychange', () => {
            // Ended while hidden (unplugged behind another tab): moved now, or the call's microphone goes
            if (document.visibilityState === 'visible' && this.mic !== null && this.mic.track.readyState === 'ended') {
                this.microphoneEnded(this.mic.track);
            }

            if (document.visibilityState !== 'visible') {
                this.dispatchTalk({ type: 'release_all' });

                // A phone in a pocket never keeps the call's microphone open (the bar shows it muted when back); a
                // computer behind another tab keeps talking, as in Meet
                if (this.talk.latched && isMobileDevice()) {
                    this.dispatchTalk({ type: 'latch' });
                }
            }
        });
        this.listen(window, 'blur', () => this.dispatchTalk({ type: 'release_all' }));

        this.renderConnection();
        this.renderTalk();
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
        window.clearInterval(this.timers.onAir);
        this.offs.splice(0).forEach((off) => off());
        this.stageReader?.close();
        // Lets go of the tiles, the spotlight and the microphone (lost()), then leaves the hall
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
        this.watchQuality(session.room ?? null);
        this.renderTalk();
        this.render();
    }

    /**
     * The hall's session is gone (dropped, or the page leaves): its videos, the spotlight's and the microphone with it
     */
    lost() {
        this.roomOffs.splice(0).forEach((off) => off());

        for (const tile of this.tiles.values()) {
            this.detachTile(tile);
        }

        this.detachSpotlight();
        this.dropMicrophone();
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
        this.renderTalk();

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

                publication.setVideoDimensions(dimensionsFor(layer));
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
        const badge = document.createElement('span');
        badge.className = 'online-tile-video-state';
        stage.append(video, badge);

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
        const keys = document.createElement('span');
        keys.className = 'small text-body-secondary';
        keys.textContent = this.t('video_spotlight_keys');
        nav.append(previous, next, keys);

        side.append(head, chips, finish, studio, nav);
        section.append(stage, side);
        this.grid.before(section);

        this.spot = { section, video, badge, name, chips, finish, studio, close, previous, next, track: null, detach: null, playing: false, studioKey: null, opener: null };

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
        const connected = this.session !== null;
        const entry = connected ? (this.cameras.get(id) ?? null) : null;
        const track = entry?.camera?.track ?? null;

        spot.section.hidden = false;
        spot.section.dataset.participantId = id;

        if (track !== spot.track) {
            this.detachSpotlight();

            if (track !== null) {
                spot.detach = this.session.attach(entry.camera, spot.video);
                spot.track = track;
            }
        }

        const state = tileVideoState({ connected, entry, playing: spot.playing && spot.track !== null, unreachable: this.connection === 'unreachable' });
        spot.section.dataset.video = state;
        spot.badge.textContent = this.t(`video_tile_${state}`);
        spot.badge.className = `online-tile-video-state online-tile-video-state--${state}`;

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
        // Cmd/Ctrl+D: the call's microphone open or muted (Meet's key; the latch) - never while typing
        if (callShortcut(event) === 'microphone' && this.talk.mic === 'ready') {
            event.preventDefault();
            this.latchByHost();

            return;
        }

        if (spaceTalks(event) && this.talk.mic === 'ready') {
            // Never a page scroll, a click on the focused button or a radio's toggle - only talking
            event.preventDefault();

            if (!event.repeat) {
                this.dispatchTalk({ type: 'press', source: 'space' });
            }

            return;
        }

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

    keyUp(event) {
        if (this.talk.holders.includes('space') && (event.code === 'Space' || event.key === ' ')) {
            event.preventDefault();
            this.dispatchTalk({ type: 'release', source: 'space' });
        }
    }

    // ---------------------------------------------------------------- push-to-talk

    bindTalk() {
        const { micEnable, hold, latch } = this.panel;

        this.listen(micEnable, 'click', () => this.enableMicrophone());
        this.listen(latch, 'click', () => this.latchByHost());
        this.listen(this.panel.barMic, 'click', () => this.latchByHost());
        this.listen(this.panel.barLeave, 'click', () => this.hangUp());
        this.listen(hold, 'pointerdown', (event) => {
            if (event.button !== 0) {
                return;
            }

            event.preventDefault();
            hold.setPointerCapture?.(event.pointerId);
            this.dispatchTalk({ type: 'press', source: 'pointer' });
        });

        for (const type of ['pointerup', 'pointercancel', 'lostpointercapture']) {
            this.listen(hold, type, () => this.dispatchTalk({ type: 'release', source: 'pointer' }));
        }

        // A press is a hold, never a click; a long touch never opens a menu
        this.listen(hold, 'click', (event) => event.preventDefault());
        this.listen(hold, 'contextmenu', (event) => event.preventDefault());
    }

    async enableMicrophone() {
        if (this.session === null || this.connection !== 'connected') {
            this.dispatchTalk({ type: 'failed', reason: 'not_connected' });

            return;
        }

        this.dispatchTalk({ type: 'enable' });

        if (this.talk.mic !== 'starting') {
            return;
        }

        let track = null;

        try {
            // The microphone this browser chose, exactly (Chrome leaves an `ideal` id aside); gone = the default
            const ask = (exact) => navigator.mediaDevices.getUserMedia({ audio: constraintFor('microphone', this.chosenMicrophone, { exact }), video: false });
            let stream;

            try {
                stream = await ask(this.chosenMicrophone !== null);
            } catch (e) {
                if (this.chosenMicrophone === null || !['OverconstrainedError', 'NotFoundError', 'NotReadableError'].includes(e?.name)) {
                    throw e;
                }

                stream = await ask(false);
            }

            track = stream.getAudioTracks()[0] ?? null;

            if (track === null) {
                throw Object.assign(new Error('No microphone track'), { name: 'NotFoundError' });
            }

            // Silent from the first moment - the publishing included
            track.enabled = false;

            if (this.closed || this.session === null) {
                track.stop();

                return;
            }

            const publication = await this.session.publish(track, { source: SOURCE_MICROPHONE });

            try {
                await publication.mute();
            } catch (e) {
                // Not left behind half on: the next try starts from nothing
                this.session?.unpublish(track).catch(() => {});

                throw e;
            }

            this.mic = { track, publication };
            this.watchMicrophone(track);
            this.dispatchTalk({ type: 'enabled' });
        } catch (e) {
            track?.stop();

            let reason = 'mic_failed';

            if (e?.name === 'NotAllowedError' || e?.name === 'SecurityError') {
                reason = 'mic_denied';
            } else if (e?.name === 'NotFoundError' || e?.name === 'OverconstrainedError') {
                reason = 'mic_missing';
            }

            this.dispatchTalk({ type: 'failed', reason });
        }
    }

    /**
     * Unplugged, or taken away by the browser: on a page in front the call moves to the system's default and says so
     * (call_devices_ui.js recover()); nothing to move to = the call's microphone is gone, as before (hidden: decided
     * once the page is in front again)
     */
    watchMicrophone(track) {
        track.addEventListener('ended', () => this.microphoneEnded(track));
    }

    /**
     * The call's microphone ended. Hidden: kept (ended - nobody hears it) until the page is in front again, then the
     * same move (visibilitychange in start()) - an unplug behind another tab is never left without a try
     */
    async microphoneEnded(track) {
        if (this.mic?.track !== track || globalThis.document?.visibilityState === 'hidden') {
            return;
        }

        const moved = (await this.devices?.recover('microphone')) === true;

        if (!moved && this.mic?.track === track) {
            this.dropMicrophone();
            this.dispatchTalk({ type: 'failed', reason: 'mic_failed' });
        }
    }

    /**
     * Another microphone without leaving the call (the bar's ▾): the new track takes the old one's place in the room
     * (the session's replaceTrack() - muted stays muted), the old one stopped after. `exact`: picked by the host
     */
    async useMicrophone(id, { exact = true } = {}) {
        const before = this.chosenMicrophone;
        this.chosenMicrophone = typeof id === 'string' && id !== '' ? id : null;
        const old = this.mic;

        if (old === null || this.session === null) {
            return { ok: true };
        }

        let track = null;

        try {
            const stream = await navigator.mediaDevices.getUserMedia({ audio: constraintFor('microphone', this.chosenMicrophone, { exact }), video: false });
            track = stream.getAudioTracks()[0] ?? null;
        } catch (e) {
            this.chosenMicrophone = before;

            return { ok: false, error: 'mic_failed' };
        }

        if (track === null || this.mic !== old || this.closed || this.session === null) {
            track?.stop();

            return { ok: false, error: null };
        }

        // Heard only while on air - the same as the old one
        track.enabled = isOnAir(this.talk);
        const session = this.session;
        // Dropped, the page or the session gone meanwhile: the room may hold the new track now - it goes
        const gone = () => this.mic !== old || this.closed || this.session !== session;
        const letGo = () => {
            session.unpublish(track).catch(() => {});
            track.stop();

            return { ok: false, error: null };
        };
        let publication;

        try {
            publication = await session.replaceTrack(old.track, track);
        } catch (e) {
            // The session forgot the old one already (realtimekit_session.js replaceTrack()): out of the room, the new
            // one published from nothing - silent first, as enableMicrophone() does; applyMicrophone() opens it on air
            await session.unpublish(old.track).catch(() => {});

            if (gone()) {
                return letGo();
            }

            try {
                track.enabled = false;
                publication = await session.publish(track, { source: SOURCE_MICROPHONE });
                await publication.mute();
            } catch (again) {
                session.unpublish(track).catch(() => {});
                track.stop();

                // Nothing reaches the room: the call's microphone is gone, as when its device ends - the panel says so
                if (gone()) {
                    return { ok: false, error: null };
                }

                this.dropMicrophone();
                this.dispatchTalk({ type: 'failed', reason: 'mic_failed' });

                return { ok: false, error: 'microphone_lost' };
            }
        }

        if (gone()) {
            return letGo();
        }

        this.mic = { track, publication };
        this.watchMicrophone(track);
        old.track.stop();
        this.applyMicrophone();
        this.renderBar();

        return { ok: true };
    }

    dropMicrophone() {
        const mic = this.mic;
        this.mic = null;

        if (mic !== null) {
            if (this.session !== null) {
                this.session.unpublish(mic.track).catch(() => {});
            }

            mic.track.stop();
        }

        if (this.talk.mic !== 'error') {
            this.dispatchTalk({ type: 'off' });
        }
    }

    /** The bar's red Leave: the call ends at once - asked first only while the hall hears the host */
    async hangUp() {
        if (isOnAir(this.talk) && !(await askInDialog(this.panel.leaveDialog, { title: this.t('video_leave_title'), body: this.t('video_leave_body'), danger: true }))) {
            return;
        }

        this.dropMicrophone();
    }

    /** The latch by the host's own hand (never the phone's pocket rule): shut now = "You're muted" applies */
    latchByHost() {
        const latched = this.talk.latched;
        this.dispatchTalk({ type: 'latch' });
        this.shutByHost = this.talk.mic === 'ready' && latched && !this.talk.latched;
        this.devices?.refresh();
    }

    /**
     * Which hint talking into the silent microphone gets (call_devices_ui.js): after the host shut the latch, Meet's
     * "You're muted - press ⌘D"; at push-to-talk's rest nothing - only "Hold Space to talk" (once, call_devices_ui.js)
     * when somebody else on the call spoke in the last 10 s. A phone has its Hold button in sight: never that one
     */
    hintKind() {
        if (this.talk.mic !== 'ready' || isOnAir(this.talk)) {
            return false;
        }

        if (this.shutByHost) {
            return 'muted';
        }

        const recently = this.othersSpeaking || (this.othersSpokeAt !== null && Date.now() - this.othersSpokeAt <= OTHERS_SPOKE_MS);

        return recently && !isMobileDevice() ? 'hold' : false;
    }

    dispatchTalk(event) {
        const before = this.talk;
        this.talk = talkReducer(this.talk, event);

        if (this.talk === before) {
            return;
        }

        if (isOnAir(this.talk) || this.talk.mic !== 'ready') {
            this.shutByHost = false;
        }

        this.countOnAir();
        this.applyMicrophone();
        this.renderTalk();
    }

    /** The connection's real quality (connection_quality.js through the room facade), calm in the call bar */
    watchQuality(room) {
        if (room === null || typeof room.on !== 'function') {
            return;
        }

        const onQuality = (quality, participant) => {
            if (participant === undefined || participant === null || participant === room.localParticipant || participant.identity === room.localParticipant?.identity) {
                this.quality = typeof quality === 'string' ? quality : 'unknown';
                this.renderBar();
            }
        };
        room.on('connectionQualityChanged', onQuality);
        this.roomOffs.push(() => room.off?.('connectionQualityChanged', onQuality));
        this.quality = room.localParticipant?.connectionQuality ?? 'unknown';
        this.renderBar();
    }

    /** The call bar: shown while the call is open; the microphone = the latch (open = everybody hears the host) */
    renderBar() {
        const { bar, barMic, barLeave, barQuality } = this.panel ?? {};

        if (!bar) {
            return;
        }

        const open = this.talk.mic === 'ready';
        bar.hidden = !open;
        this.guard?.sync();
        this.devices?.refresh();

        if (!open) {
            return;
        }

        const muted = !this.talk.latched;
        const draw = (button, { off, label, tip, key = null }) => {
            if (!button) {
                return;
            }

            button.classList.toggle('is-off', off);
            button.title = key === null ? this.t(tip) : `${this.t(tip)} (${shortcutLabel(key)})`;
            button.setAttribute('aria-label', `${this.t(label)}. ${this.t(tip)}`);
            const text = button.querySelector('.online-stage-bar__label');

            if (text !== null && text.textContent !== this.t(label)) {
                text.textContent = this.t(label);
            }
        };
        draw(barMic, { off: muted, label: muted ? 'video_bar_unmute' : 'video_bar_mute', tip: muted ? 'video_bar_tip_unmute' : 'video_bar_tip_mute', key: 'D' });
        draw(barLeave, { off: false, label: 'video_bar_leave', tip: 'video_bar_tip_leave' });

        if (barQuality) {
            const kind = this.quality === 'excellent' ? 'good' : this.quality;
            const shown = ['good', 'poor', 'lost'].includes(kind);
            barQuality.hidden = !shown;
            barQuality.dataset.quality = shown ? kind : '';
            const text = shown ? this.t(`video_bar_quality_${kind}`) : '';

            if (barQuality.textContent !== text) {
                barQuality.textContent = text;
            }
        }
    }

    /** The time on air = the time they were heard */
    countOnAir() {
        const heard = isOnAir(this.talk);

        if (heard && this.onAirSince === null) {
            this.onAirSince = Date.now();
            window.clearInterval(this.timers.onAir);
            this.timers.onAir = window.setInterval(() => this.renderOnAirTime(), 250);
        } else if (!heard && this.onAirSince !== null) {
            this.onAirSince = null;
            window.clearInterval(this.timers.onAir);
        }
    }

    /**
     * The microphone follows the state - one mute / unmute at a time, until it is where the state wants it
     */
    async applyMicrophone() {
        if (this.micApplying) {
            return;
        }

        this.micApplying = true;
        let failed = false;

        try {
            for (let guard = 0; guard < 10; guard++) {
                const publication = this.mic?.publication;

                if (!publication) {
                    break;
                }

                const wanted = isOnAir(this.talk);

                if ((publication.isMuted === true) !== wanted) {
                    break;
                }

                await (wanted ? publication.unmute() : publication.mute());
            }
        } catch (e) {
            // The connection went - connectionChanged() drops the microphone. Still connected: nobody hears the host, so
            // the panel must not say "on air"
            failed = this.mic !== null && isOnAir(this.talk) && this.mic.publication.isMuted === true && this.connection === 'connected';
        } finally {
            this.micApplying = false;
        }

        if (failed) {
            this.dropMicrophone();
            this.dispatchTalk({ type: 'failed', reason: 'mic_failed' });

            return;
        }

        // Never live by mistake: a track not on air is silent
        if (this.mic !== null && !isOnAir(this.talk)) {
            this.mic.track.enabled = false;
        }
    }

    renderTalk() {
        const panel = this.panel;

        if (!panel) {
            return;
        }

        const { mic, latched, error, holders } = this.talk;
        const onAir = isOnAir(this.talk);
        const usable = this.connection === 'connected';

        if (panel.micEnable) {
            panel.micEnable.hidden = mic === 'ready';
            panel.micEnable.disabled = mic === 'starting' || !usable;
            panel.micEnable.textContent = this.t(mic === 'starting' ? 'video_talk_starting' : 'video_talk_enable');
        }

        if (panel.hold) {
            panel.hold.hidden = mic !== 'ready';
            panel.hold.classList.toggle('is-held', holders.length > 0);
            panel.hold.setAttribute('aria-pressed', holders.length > 0 ? 'true' : 'false');
        }

        if (panel.latch) {
            panel.latch.hidden = mic !== 'ready';
            panel.latch.setAttribute('aria-pressed', latched ? 'true' : 'false');
            panel.latch.textContent = this.t(latched ? 'video_talk_latch_on' : 'video_talk_latch');
            panel.latch.classList.toggle('btn-danger', latched);
            panel.latch.classList.toggle('btn-outline-danger', !latched);
        }

        if (panel.onAir) {
            panel.onAir.hidden = !onAir;
        }

        this.element.querySelector('.online-console')?.classList.toggle('is-on-air', onAir);

        if (panel.talkError) {
            panel.talkError.hidden = error === null;
            panel.talkError.textContent = error === null ? '' : this.t(`video_talk_error_${error}`);
        }

        this.renderOnAirTime();
        this.renderBar();
    }

    renderOnAirTime() {
        if (!this.panel?.onAirTime) {
            return;
        }

        const text = this.onAirSince === null ? '' : formatOnAir(Date.now() - this.onAirSince);

        if (this.panel.onAirTime.textContent !== text) {
            this.panel.onAirTime.textContent = text;
        }
    }

    renderOthersTalking() {
        // A stage page's microphone is open only while it is on air; this host's own is no other
        const me = hostPerson(this.session?.identity);
        const names = speakingHosts(this.moderators.filter((entry) => hostPerson(entry.identity) !== me), true);

        // Speaking now, or until a moment ago (hintKind())
        if (names.length > 0 || this.othersSpeaking) {
            this.othersSpokeAt = Date.now();
        }

        this.othersSpeaking = names.length > 0;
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
        const chipText = state.status === null ? '' : this.t(`video_stage_${state.status}`, { time: formatRemaining(state.remainingMs) });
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

        if (!link || !state) {
            return;
        }

        const view = stageLinkView(this.stage, this.serverNow());
        const parts = [
            view.live ? this.t('video_stage_link_live') : null,
            view.onStage > 0 ? this.t('video_stage_link_on_stage', { count: view.onStage }) : null,
            view.asked > 0 ? this.t('video_stage_link_asked', { count: view.asked }) : null,
        ].filter((part) => part !== null);
        const text = parts.join(' · ');

        if (state.textContent !== text) {
            state.textContent = text;
        }

        state.hidden = text === '';
        link.dataset.stageLive = view.live ? 'true' : 'false';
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
