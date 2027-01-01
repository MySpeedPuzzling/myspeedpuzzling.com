/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { REFUSED, RoomLink } from '../online/console_room.js';
import { PeopleDirectory, readPeople } from '../online/people.js';
import { HostPublisher } from '../online/host_publisher.js';
import { drawLoungeSound, LoungeSound, soundWanted, storeChoice, storedChoice } from '../online/lounge_sound.js';
import { LIVE_PUZZLES_COMPUTER, stageLayout } from '../online/stage_layout.js';
import { callView } from '../online/stage_call.js';
import { createHeardRow } from '../online/stage_heard.js';
import { keepFresh, patchChildren, patchMain, patchSlideList, shareScreen, slidePicture } from '../online/stage_host_draw.js';
import { drawStageResults, stageResults } from '../online/stage_results.js';
import { STRIP_LAYER } from '../online/compete_video.js';
import { deviceStorage } from '../online/round_settings.js';
import { VenueLive } from '../online_venue_live.js';
import { createHostPuzzle } from '../online/host_puzzle.js';
import { keepHostsAwake } from '../online/hosts_awake.js';
import { uuidv7 } from '../uuid_v7.js';
import { initialsOf } from '../online/stage_layout.js';
import { OnAirGuard } from '../online/on_air_guard.js';
import { comeBack, forget, recall, remember } from '../online/stage_memory.js';
import { callShortcut, shortcutLabel } from '../online/call_keys.js';
import { askInDialog } from '../online/leave_question.js';
import { HostAway } from '../online/host_away.js';
import { isMobileDevice } from '../online/mobile_device.js';
import { keepRoomForBar } from '../online/bar_room.js';
import { dismissEchoHint, echoHintWanted, facingOfTrack, storedDevices } from '../online/call_devices.js';
import { CallDevicesUi } from '../online/call_devices_ui.js';
import { hostPerson } from '../online/host_voices.js';
import { VoiceActivity } from '../online/voice_activity.js';
import { othersOnAir, startLine, startWord } from '../online/stage_start.js';
import { ASKING_SAYS_MS, OwnVoice, signLine, SpaceTalk, stageSign } from '../online/live_sign.js';
import { focusUntilHeld, StageTab } from '../online/stage_tab.js';
import { invitedLongAgo } from '../online/console_invites.js';
import { chooseTranslation } from '../translation_choice.js';
import { renderLivePreview, wallRefs } from '../online/stage_scenes_host.js';
import { joinPublicRoom } from '../online/stage_public_room.js';

/**
 * The hosts' stage page (docs/features/online-competitions/venue-parts.md §3, templates/online_stage/page.html.twig).
 *
 * - **State**: `online_stage_state` at once, on the hosts' signal `stage.signal` (VenueLive) and every POLL_MS; every
 *   click answers the new state. A click carries `version` (the number it was made on): another host's click in
 *   between = refused `outdated`, the page shows the stage as it is now - nobody's scene is overwritten unseen.
 * - **Preview** = stageLayout() (the pure layout of every compete page), drawn with this page's own room: the hosts'
 *   cameras and screens of the hall, the host's own camera from its track. Live: the puzzle cameras of the state's `wall`
 *   (LoungeWall, video ids from `people`) at the small layer, as a computer shows them, let go when they leave the grid.
 * - **The one live sign** (venue-parts.md §3 "As built: one live sign", live_sign.js): "Not live" / "Live" / "Live, but
 *   muted" / "No connection" from what this page sends, never from the server's list alone, with the one coral button it
 *   asks for (Go live, Unmute), "Say something" until the first sound, how many may not hear the host (a number, never
 *   who: this page is shared on a screen), "Hold Space to talk" while muted, "Still live?" after a silent minute. The
 *   control room's tap brings this tab to the front with that button focused (stage_tab.js).
 * - **The host's own camera, microphone and screen** (host_publisher.js, the studio's too) in the day's hall
 *   (RoomLink, `online_video_token` of the day's round now, room `hall`) - RealtimeKit only. The microphone of a
 *   host who is not on the stage (not live, "Hide me") is muted at once, whatever this page published; every compete
 *   page stops playing them too (host_voices.js). A beat every BEAT_MS says this host is here, with camera / screen - a host who goes falls back on the
 *   pages within a beat (StagePresence, StageOnAir).
 * - **What the host hears** (lounge_sound.js, venue-parts.md §4 "Hosts hear the lounge"): the other hosts, and the lounge's
 *   open microphones - by itself once the host started their camera and microphone here, with the switch "Lounge sound".
 *   Who may be heard comes with the state (`lounge`), which is read again on the lounge's signal too.
 * - **Sharing a screen** needs a computer: a phone (no getDisplayMedia) gets the line why. "Everybody sees this, also
 *   what is secret" stands next to Share.
 * - **The puzzle** of the day's round now, as its puzzlers see it (with live video): painted from every state's `puzzle`
 *   (../online/host_puzzle.js; StageHostView, the public rule - a shared screen shows nothing secret).
 * - **Slides**: one picture per upload post (a version 7 id - a resend adds nothing twice), Show, Up / Down, "Not before
 *   the start", Remove.
 * - **The host stays on air** (venue-parts.md §3 "As built: the host stays on air"):
 *   - the call bar (Meet's): Mute (Cmd/Ctrl+D), Camera (Cmd/Ctrl+E), Share, Hide me / Show me (off the stage and back,
 *     the same devices - the competition runs on), Stop live (red, last: the session ends; asks only while the others see
 *     or hear the host). Muting and the camera never leave the room: the publication is muted (the SDK's disable…);
 *   - while on air (camera or microphone published) no click takes the host off without asking (OnAirGuard): the
 *     page's own links open in a new tab on the web, the rest asks "You are live." in the page's own window;
 *   - a page that goes without an asked Leave (a reload, a deploy, the app's page gone) says `away`, not `left`: the
 *     server keeps the host for StagePresence::AWAY_GRACE_MS. The tab remembers what was on (stage_memory.js), so
 *     the page opens with one big "Go live again" - the microphone muted as it was, never open by surprise;
 *   - the connection's real quality (connection_quality.js) stands calm beside the bar - weak = said, with a hint.
 */

const POLL_MS = 5000;
// A read on a connection that broke never ends by itself, and no poll starts before it
const READ_FAILS_AFTER_MS = 2 * POLL_MS;
const BEAT_MS = 10_000;
const DEVICE_KEY = 'msp:stage:device';
// How this host went live last time in this browser: with the camera (nothing kept) or 'off'
const CAMERA_KEY = 'msp:stage:camera';
// The event day on which this tab's microphone brought a first sound (live_sign.js OwnVoice)
const HEARD_KEY = 'msp:stage:heard';
// Another voice of the stage this recently: somebody talks, the host need not
const OTHERS_TALK_MS = 60_000;
// A held Space tells the server once it stays, not with every press
const BEAT_AFTER_HOLD_MS = 400;

/**
 * This page's own id for the stage's presence (StagePresence): one per browser tab, kept across a reload - a host's
 * laptop and phone are two pages, never one field overwritten by turns
 */
function pageDevice() {
    try {
        const kept = window.sessionStorage.getItem(DEVICE_KEY);

        if (kept !== null && /^[a-z0-9-]{1,64}$/.test(kept)) {
            return kept;
        }

        const made = uuidv7();
        window.sessionStorage.setItem(DEVICE_KEY, made);

        return made;
    } catch (e) {
        return uuidv7();
    }
}

function heardOn() {
    try {
        return window.sessionStorage.getItem(HEARD_KEY);
    } catch (e) {
        return null;
    }
}

function rememberHeard(day) {
    try {
        window.sessionStorage.setItem(HEARD_KEY, day);
    } catch (e) {
        // No storage: the hint may come once more after a reload
    }
}

/** The Stage's "Back to the call": shown while a slide is on (layout presentation) */
export function slideOffShown(state) {
    return state?.stage?.layout === 'presentation' && state.stage.slide !== null && state.stage.slide !== undefined;
}

/**
 * Share: the browser can, and "Screen share on the stage" is on (StageHostView `screenShare`; missing = an older
 * answer, allowed as before); a screen already shared stays stoppable
 */
export function shareShown(canShare, sharing, state) {
    return canShare && (state?.screenShare !== false || sharing);
}

function write(element, text) {
    if (element.textContent !== text) {
        element.textContent = text;
    }
}

export default class extends Controller {
    static targets = ['sign', 'signWord', 'signLine', 'hearing', 'hearingCount', 'unmute', 'chooseMic', 'holdSpace', 'still', 'connection', 'previewBox', 'preview', 'previewLine', 'slideOff', 'publicLine', 'back', 'next', 'selfBox', 'selfVideo', 'start', 'startOther', 'startLine', 'bar', 'mute', 'camera', 'micDevices', 'cameraDevices', 'barHint', 'barNotice', 'share', 'hide', 'leave', 'quality', 'leaveDialog', 'shareNote', 'noShare', 'screenTaken', 'room', 'error', 'upload', 'uploading', 'slides', 'slidesEmpty', 'slidesError', 'loungeSwitch', 'loungeLine', 'loungeTap', 'loungeSpeaking', 'guests', 'guestsEmpty', 'counts', 'echoHint'];

    static values = {
        urls: Object,
        day: String,
        video: Boolean,
        topic: String,
        loungeTopic: String,
        hub: String,
        csrfToken: String,
        texts: Object,
    };

    connect() {
        this.letSleep = keepHostsAwake();
        this.state = null;
        this.session = null;
        this.list = [];
        this.offs = [];
        // This page's own id, on every act: of two pages of the host (a duplicated tab, the old tab of a reload) only the
        // one that beat last may say `away` / `left` (StagePresence)
        this.tabId = uuidv7();
        this.busy = false;
        this.previewTiles = new Map();
        // The hosts' cameras in the preview with their name, a muted microphone and the ring while they speak: identity → tile
        this.hostTiles = new Map();
        this.voiceActivity = null;
        this.lastBeat = null;
        this.device = pageDevice();
        // The live sign (live_sign.js): in the video now, and ever since this page opened
        this.inRoom = false;
        this.wasInRoom = false;
        this.signNow = 'off';
        // From the tap on "Go live" until the sign says so, and what the video's connection says meanwhile
        this.goingLive = false;
        this.starting = false;
        this.linkStatus = null;
        // "Go live" tapped, the page not in the video yet: `{join, memory}` - on the stage only once it is (joinStage())
        this.awaited = null;
        this.voice = new OwnVoice({ heard: heardOn() === this.dayValue });
        this.othersTalkedAt = null;
        // Space held: the microphone open though muted
        this.spaceOpen = false;
        this.publisher = new HostPublisher({
            media: navigator.mediaDevices ?? null,
            session: () => this.session,
            // The camera and microphone this browser chose last time (call_devices.js)
            devices: storedDevices(deviceStorage()),
            phone: () => isMobileDevice(),
            onChange: (what) => {
                // The platform took the camera of a hidden page (iOS mutes it, Android ends it): away now
                // (its all-off beat went out in onAway already - not a second time)
                if ((what === 'camera_muted' || what === 'camera_ended') && this.awayWatch.check()) {
                    return;
                }

                this.afterMedia();

                // Unplugged on a page in front: the system's default, said for a moment (call_devices_ui.js)
                if (what === 'camera_ended' || what === 'microphone_ended') {
                    this.devices?.recover(what === 'camera_ended' ? 'camera' : 'microphone');
                }
            },
            onError: (key) => this.showError(`error_${key}`),
        });
        // A phone hiding the page while on air (host_away.js): the stage falls back at once, the microphone stops
        // (`awayWatch`, never `away`: that is the method sending `act: away` as the page goes)
        this.awayWatch = new HostAway({
            publisher: this.publisher,
            isOnAir: () => this.isOnAir() && !this.hidden,
            isHidden: () => document.visibilityState === 'hidden',
            // A phone: its camera-off or microphone-only host is away on a hidden page too (nothing else tells it) - never
            // an iPad or a touch laptop (a coarse pointer alone): those keep a host with the camera off on air
            isPhone: () => isMobileDevice(),
            onAway: () => {
                this.lastBeat = { camera: false, microphone: false, screen: false };
                // The page may sleep from now on: sent the way a leaving page sends, in this very task
                this.sendAsPageGoes({ act: 'beat', camera: false, microphone: false, screen: false });
                this.render();
            },
            onBack: () => {
                this.syncMicrophone();
                this.beat();
                this.render();
            },
            // A tablet: the platform took the camera of the hidden page (or gave it back), the microphone goes on
            onCamera: () => {
                this.beat({ hiding: document.visibilityState === 'hidden' });
                this.render();
            },
            onNeedsTap: (error) => {
                if (error !== null) {
                    this.showError(`error_${error}`);
                }

                this.render();
            },
        });
        this.onVisibility = () => {
            if (document.visibilityState === 'hidden') {
                this.space.release();
                this.awayWatch.check();
            } else {
                this.awayWatch.shown();
            }
        };
        document.addEventListener('visibilitychange', this.onVisibility);
        this.people = new PeopleDirectory({ load: () => readPeople(this.urlsValue.people) });
        this.puzzle = createHostPuzzle(this.element);

        if (this.hasLoungeSwitchTarget) {
            this.sound = new LoungeSound({ box: this.roomTarget, day: this.dayValue, playsHosts: true, onChange: () => this.renderSound(), ask: () => this.read() });
            // What this browser was told last time - without a tap it never takes the sound from another window
            this.sound.setOn(soundWanted({ stored: storedChoice(deviceStorage()) }));
        }

        this.live = new VenueLive({
            hubUrl: this.hubValue,
            topic: this.topicValue,
            // A microphone opened, muted, somebody taken out: whom the host hears changes now, not with the next poll
            moreTopics: this.loungeTopicValue === '' ? [] : [this.loungeTopicValue],
            pollMs: POLL_MS,
            ask: async () => {
                await this.read();

                return false;
            },
            // Behind another window the sound goes on: whom the host hears must not wait until this one is looked at
            isVisible: () => document.visibilityState !== 'hidden' || this.sound?.playsHere() === true,
        });
        this.live.start();
        this.beatTimer = window.setInterval(() => this.beat(), BEAT_MS);
        this.onLeave = () => this.goneWithoutAsking();
        window.addEventListener('pagehide', this.onLeave);
        // Back from the browser's back-forward cache: the same page alive again - its next going is told again
        this.onShow = (event) => {
            if (event.persisted) {
                this.wentAway = false;
                this.stageTab?.here();

                // Restored after a Leave's visit: still here, so the guard holds again (and the page beats)
                if (this.guard?.leaving === true) {
                    this.guard.stayed();
                } else {
                    this.beat();
                }
            }
        };
        window.addEventListener('pageshow', this.onShow);

        // The host stays on air (venue-parts.md §3 "As built: the host stays on air")
        this.hidden = false;
        this.leftStage = false;
        this.wentAway = false;
        this.quality = 'unknown';
        this.memory = recall(undefined, this.dayValue, Date.now());
        this.guard = new OnAirGuard({
            // Hidden from the stage ("Hide me") is off air: nobody sees or hears the host, so nothing asks
            isOnAir: () => this.isOnAir() && !this.hidden,
            ask: () => this.askLeave('page'),
            onLeave: () => this.leftOnPurpose(),
            // The Leave's visit failed (offline): the page and its camera are still here - on the stage again, asked again
            onStay: () => {
                this.wentAway = false;
                this.beat();
                this.render();
            },
            // The apps' own Back (bridge `leave-guard`, only where the shell has it)
            nativeGuard: this.element.hasAttribute('data-native-leave-guard-held-value') ? this.element : null,
            // The page's own links: a new tab on the web while on air
            newTabLinks: '[data-on-air-new-tab] a[href]',
        });
        this.space = new SpaceTalk({
            canTalk: () => this.signNow === 'muted' && this.publisher.published('microphone'),
            hold: (open) => this.holdOpen(open),
            keep: () => {
                this.spaceOpen = false;
                this.setMuted(false);
            },
        });
        this.onKey = (event) => {
            this.shortcut(event);
            this.space.down(event);
        };
        this.onKeyUp = (event) => this.space.up(event);
        this.onBlur = () => this.space.release();
        document.addEventListener('keydown', this.onKey);
        document.addEventListener('keyup', this.onKeyUp);
        window.addEventListener('blur', this.onBlur);

        if (this.videoValue) {
            this.stageTab = new StageTab({ day: this.dayValue, onShow: () => this.broughtUp() });
            this.signTimer = window.setInterval(() => this.renderSign(), 1000);
        }

        // Room under the page's end for the fixed bar, its real height (bar_room.js)
        this.offs.push(keepRoomForBar(this.hasBarTarget ? this.barTarget : null));

        // The bar's ▾ menus, the level on Mic, "You're muted" (call_devices_ui.js) - the page's own navigator
        if (this.hasBarTarget && this.hasMicDevicesTarget) {
            this.devices = new CallDevicesUi({
                bar: this.barTarget,
                chevrons: { microphone: this.micDevicesTarget, camera: this.hasCameraDevicesTarget ? this.cameraDevicesTarget : null },
                micIcon: this.muteTarget.querySelector('.online-stage-bar__icon'),
                hint: this.hasBarHintTarget ? this.barHintTarget : null,
                notice: this.hasBarNoticeTarget ? this.barNoticeTarget : null,
                root: this.element,
                track: (kind) => (this.publisher.paused ? null : this.publisher.track(kind)),
                use: async (kind, id, options) => {
                    const used = await this.publisher.useDevice(kind, id, options);
                    this.afterMedia();

                    return used;
                },
                muted: () => this.micShouldBeMuted(),
                // Only the host's own mute, where they would be heard otherwise - never "press ⌘D" off air
                hintable: () => this.selfMuted === true && !this.spaceOpen && this.state?.live === true && this.state?.me?.onAir === true && !this.hidden && !this.publisher.paused,
                onLevel: (level) => this.heardLevel(level),
                phone: isMobileDevice(),
                storage: deviceStorage(),
            });
            this.offs.push(() => this.devices.stop());
        }

        // "Use headphones to avoid echo" by the speaker's name too: read again when a device comes or goes
        this.outputLabel = '';
        this.onDevicesChanged = () => this.readOutputLabel();
        navigator.mediaDevices?.addEventListener?.('devicechange', this.onDevicesChanged);

        this.read();
    }

    disconnect() {
        this.letSleep?.();
        this.live?.stop();
        window.clearInterval(this.beatTimer);
        window.removeEventListener('pagehide', this.onLeave);
        window.removeEventListener('pageshow', this.onShow);
        document.removeEventListener('keydown', this.onKey);
        document.removeEventListener('keyup', this.onKeyUp);
        window.removeEventListener('blur', this.onBlur);
        window.clearInterval(this.signTimer);
        window.clearTimeout(this.holdBeat);
        this.stageTab?.close();
        document.removeEventListener('visibilitychange', this.onVisibility);
        navigator.mediaDevices?.removeEventListener?.('devicechange', this.onDevicesChanged);
        this.awayWatch.stop();
        this.goneWithoutAsking();
        this.guard?.stop();
        this.link?.close();
        this.sound?.close();
        this.voiceActivity?.stop();
        this.voiceActivity = null;
        this.offPeople?.();
        this.publisher.close();
        this.offs.splice(0).forEach((off) => off());
    }

    t(key) {
        const text = this.textsValue[key];

        return typeof text === 'string' ? text : key;
    }

    /** A text with a number in it: `{message, locale}` (_texts.html.twig) */
    tc(key, count) {
        const text = this.textsValue[key];

        return chooseTranslation(text?.message ?? key, count, text?.locale ?? 'en').replaceAll('%count%', String(count));
    }

    // ---------------------------------------------------------------- the server

    async read() {
        const reading = this.sound?.reading();

        try {
            const response = await fetch(this.urlsValue.state, { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin', signal: AbortSignal.timeout?.(READ_FAILS_AFTER_MS) });

            if (response.ok) {
                this.took(await response.json(), reading);
            }
        } catch (e) {
            // The next poll
        }
    }

    /** `of`: which part of the page says what went wrong - the stage's buttons, or the slides */
    async post(body, of = 'stage') {
        const reading = this.sound?.reading();

        try {
            const response = await fetch(this.urlsValue.act, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': this.csrfTokenValue },
                credentials: 'same-origin',
                // The page's own id on every act (StagePresence: only the page that beat last may go)
                body: JSON.stringify({ day: this.dayValue, tab: this.tabId, ...body }),
            });
            const data = await response.json().catch(() => null);

            if (data !== null && typeof data === 'object' && 'stage' in data) {
                this.took(data, reading);
            }

            if (!response.ok) {
                this.showErrorText(typeof data?.message === 'string' ? data.message : this.t('error_failed'), of);

                return false;
            }

            this.showError(null, of);
            // The control room's sign reads the server's word: now, not with its next poll
            this.stageTab?.changed(this.signNow);

            return true;
        } catch (e) {
            this.showError('error_failed', of);

            return false;
        }
    }

    act(act, extra = {}, of = 'stage') {
        if (this.state === null) {
            return Promise.resolve(false);
        }

        return this.post({ act, version: this.state.version, ...extra }, of);
    }

    took(state, reading) {
        const wasMuted = this.micShouldBeMuted();
        this.state = state;
        this.sound?.setLounge(state.lounge, reading);
        // The Stage's voices: a guest on it is heard here whatever "Listen to the Lounge" says
        this.sound?.setStageVoices(state.voices);
        // The day's round now: its puzzle as its puzzlers see it (StageHostView `puzzle`, the public rule)
        this.puzzle?.took(state);

        // The hall is joined once the page knows whose key to ask for - not after the host's Leave. The day's round now may
        // be another one by the time a new key is needed
        if (this.videoValue && typeof state.tokenUrl === 'string') {
            if (this.link === undefined && !this.leftStage) {
                this.joinHall(state.tokenUrl);
            } else if (this.link) {
                this.link.tokenUrl = state.tokenUrl;
            }
        }

        // Off air, or off the stage: this host's microphone closes at once; on air again: open unless they muted themselves
        if (wasMuted !== this.micShouldBeMuted()) {
            this.syncMicrophone();
        }

        this.render();
    }

    /** What the others get from this page now - the beat (StagePresence) */
    sent() {
        return {
            camera: this.publisher.sending('camera'),
            // Hidden from the stage: the microphone is nobody's
            microphone: this.publisher.published('microphone') && !this.hidden,
            screen: this.publisher.published('screen'),
        };
    }

    /** `hiding`: sent the way a leaving page sends - the browser may put a hidden page to sleep */
    beat({ hiding = false } = {}) {
        // Asked to leave, the page on its way: the interval's next beat would put the host back on the stage after `left`
        if (!this.videoValue || this.state === null || this.guard?.leaving === true) {
            return;
        }

        const { camera, microphone, screen } = this.sent();

        // A page back after a reload says nothing before "Go live again": the host's grace is not ended by it
        if (!camera && !screen && !microphone && this.lastBeat === null) {
            return;
        }

        this.lastBeat = { camera, microphone, screen };
        // Beating = alive: a page brought back (bfcache, a failed Leave) tells its next going again
        this.wentAway = false;

        // `muted`: the control room's sign says it (StageHostView `me.sign`)
        const report = { act: 'beat', camera, microphone, screen, muted: this.isMuted() };

        if (hiding) {
            this.sendAsPageGoes(report);

            return;
        }

        const told = this.post({ ...report, device: this.device });

        // The report that makes the stage live (the server derives `live` from it, a join alone does not): its answer is a
        // bare "ok" and the microphone stays closed until the page has read it - read now, not with the next poll (a page
        // the push does not reach)
        return this.hidden || (this.state.live === true && this.state.me?.onAir === true) ? told : told.then(async (ok) => {
            if (ok) {
                await this.read();
            }

            return ok;
        });
    }

    /** The host asked to go ("Leave", the Leave of the page's question): off the stage at once */
    left() {
        if (this.lastBeat === null || !this.videoValue) {
            return;
        }

        this.lastBeat = null;
        this.sendAsPageGoes({ act: 'left' });
    }

    /** The page went by itself (a reload, a crash, a visit nobody asked about): kept on the stage for the grace */
    away() {
        if (this.lastBeat === null || !this.videoValue) {
            return;
        }

        this.lastBeat = null;
        this.sendAsPageGoes({ act: 'away', ...this.sent() });
    }

    sendAsPageGoes(body) {
        // Beacons can not carry the CSRF header: a plain keepalive fetch
        try {
            fetch(this.urlsValue.act, {
                method: 'POST',
                keepalive: true,
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.csrfTokenValue },
                credentials: 'same-origin',
                body: JSON.stringify({ day: this.dayValue, tab: this.tabId, device: this.device, ...body }),
            }).catch(() => {});
        } catch (e) {
            // The beat's age says it after GONE_AFTER
        }
    }

    /** `pagehide` or the controller's end without an asked Leave: away while on air, else simply gone */
    goneWithoutAsking() {
        if (this.wentAway) {
            return;
        }

        this.wentAway = true;
        this.stageTab?.gone();

        if (this.guard?.leaving === true) {
            return;
        }

        if (this.isOnAir()) {
            this.away();
        } else {
            this.left();
        }
    }

    /** The Leave of the page's question before a link, Back, a form: nothing is remembered, off the stage at once */
    leftOnPurpose() {
        forget();
        this.left();
    }

    // ---------------------------------------------------------------- on air

    /** The host's camera or microphone (or screen) is published on the stage - what the leave guard holds */
    isOnAir() {
        return !this.leftStage && (this.publisher.has('camera') || this.publisher.has('microphone') || this.publisher.has('screen'));
    }

    /** The others see or hear this host now: the stage is live, the host on it and not hidden */
    shownToOthers() {
        return this.isOnAir() && this.state?.live === true && this.state?.me?.onAir === true && !this.hidden;
    }

    /**
     * The page's own window: `page` = a link, Back, a form while on air; `bar` = the bar's Leave while the others see
     * the host. Promise<boolean>: true = leave
     */
    askLeave(kind) {
        const bar = kind === 'bar';

        return askInDialog(this.hasLeaveDialogTarget ? this.leaveDialogTarget : null, {
            title: this.t(bar ? 'leave_title' : 'guard_title'),
            body: this.t(bar ? 'leave_body' : 'guard_body'),
            danger: bar,
            yes: this.t(bar ? 'leave' : 'guard_leave'),
        });
    }

    /** Cmd/Ctrl+D the microphone, Cmd/Ctrl+E the camera (Meet's) - only while the host has them, never in a field */
    shortcut(event) {
        const what = callShortcut(event);

        if (what === null || !this.isOnAir()) {
            return;
        }

        event.preventDefault();

        if (what === 'microphone') {
            this.toggleMute();
        } else {
            this.toggleCamera();
        }
    }

    /** "Stop live" on the bar: the video session ends at once - asked first only while the others see or hear the host */
    async leaveStage() {
        if (this.shownToOthers() && !(await this.askLeave('bar'))) {
            return;
        }

        const listed = this.state?.me?.onAir === true;
        forget();
        this.left();
        this.leftStage = true;
        this.awaited = null;
        this.hidden = false;
        this.spaceOpen = false;
        this.selfMuted = false;
        this.inRoom = false;
        this.wasInRoom = false;
        this.awayWatch.stop();
        this.link?.close();
        this.link = null;
        this.sound?.setSession(null);
        this.publisher.close();
        this.session = null;
        this.list = [];
        this.guard.sync();
        this.render();

        if (listed) {
            await this.actOnce('leave');
        }
    }

    /** "Go live" after "Stop live": the hall again, camera and microphone with this tap, on the stage */
    async rejoin(camera) {
        if (typeof this.state?.tokenUrl !== 'string') {
            return;
        }

        this.leftStage = false;
        this.wentAway = false;
        // On air again: every way off asks again, whatever an earlier Leave left behind
        this.guard.rearm();
        this.link = undefined;
        this.joinHall(this.state.tokenUrl);
        await this.startMedia({ camera, join: true });
    }

    /** Hide me / Show me: off the stage and back - the competition and the host's devices go on */
    async toggleHidden() {
        if (this.state?.me?.onAir === true && !this.hidden) {
            this.hidden = true;
            await this.publisher.hold(true);
            this.syncMicrophone();
            this.beat();
            this.render();
            await this.actOnce('leave');
        } else {
            this.hidden = false;
            await this.publisher.hold(false);
            this.awaited = { join: true, memory: null };
            this.link?.retryNow();
            this.beat();
            this.render();

            if (this.inRoom) {
                await this.joinStage();
            }
        }

        this.render();
    }

    /** A join / leave made on a state another host had just changed is refused once - asked again on the new one */
    async actOnce(act) {
        const done = await this.act(act);

        if (!done && this.state !== null) {
            const listed = this.state.me?.onAir === true;

            if ((act === 'join' && !listed) || (act === 'leave' && listed)) {
                return this.act(act);
            }

            return true;
        }

        return done;
    }

    // ---------------------------------------------------------------- the hall

    joinHall(tokenUrl) {
        this.link = new RoomLink({
            tokenUrl,
            room: 'hall',
            csrfToken: this.csrfTokenValue,
            joinOptions: {
                people: this.people,
                showUnnamed: true,
                // The host's voice reaches every page of the day
                // Only what the preview shows and the voices the host hears are received - never 150 cameras
                connectOptions: { autoSubscribe: false },
            },
            onSession: (session) => this.joined(session),
            onLost: () => this.lost(),
            onStatus: (status) => {
                this.sound?.setLink(status);
                this.linkStatus = status;
                this.renderLink();

                if (REFUSED.includes(status)) {
                    this.videoRefused();
                }
            },
        });
        this.link.connect();
    }

    /**
     * The server gives this host no key (live video switched off for the whole site, signed out, no longer a host): nobody
     * can hear them and the page asks no more by itself. So nothing of theirs stays open behind a bar that says "live
     * video" - camera and microphone go off, the page says that it did not work, and "Go live" is there again: every tap
     * asks anew. Before a tap nothing is open and the words beside the sign are enough
     */
    async videoRefused() {
        if (!this.isOnAir()) {
            return;
        }

        const { memory } = this.awaited ?? { memory: null };
        this.awaited = null;
        this.goingLive = false;
        this.memory ??= memory;
        this.left();
        await this.publisher.stopAll();
        // Signed out, no longer a host: their own words say what to do
        this.showError(this.linkStatus === 'unavailable' ? 'error_failed' : this.linkStatus);
        this.guard.sync();
        this.render();
    }

    /**
     * On the stage, now that this page is in the video: a `join` told before would have the server count a host whom
     * nobody can hear
     */
    async joinStage() {
        const join = this.awaited?.join === true;
        this.awaited = null;

        if (join && this.state?.me?.onAir !== true && !(await this.actOnce('join'))) {
            // Refused: the page says why, nothing is on its way any more
            this.goingLive = false;
        }
    }

    /**
     * Beside the sign, only what is not yet or no longer so: a good connection needs no words - but in the video is not
     * live yet: "Connecting…" stays until the sign says "Live", never a moment with no word of what is going on
     */
    renderLink() {
        // While the browser asks the host for the camera nothing connects: the sign says what is waited for
        const asking = Number.isFinite(this.askingAt) && Date.now() - this.askingAt >= ASKING_SAYS_MS;
        const status = (this.linkStatus === null || this.linkStatus === 'connected') && this.goingLive && !asking ? 'connecting' : this.linkStatus;
        write(this.connectionTarget, status === null || status === 'connected' || this.t(status) === status ? '' : this.t(status));
    }

    async joined(session) {
        this.session = session;
        this.sound?.setSession(session);
        this.offs.push(session.onParticipants((list) => {
            this.list = list;
            this.sound?.setList(list);
            this.renderPreview();
        }));
        this.watchQuality(session.room ?? null);
        // The public stage meeting beside the hall (S's): nothing joins it yet
        const publicRoom = joinPublicRoom({ role: 'host', hall: session });

        if (publicRoom !== null) {
            this.offs.push(() => publicRoom.leave());
        }

        await this.publisher.publish();
        this.inRoom = this.session === session;
        this.wasInRoom ||= this.inRoom;
        this.syncMicrophone();
        // Published again after a drop: the other pages hear of it now, not with the next beat
        this.beat();
        this.render();

        // "Go live" was tapped before the page was in
        if (this.inRoom && this.awaited !== null) {
            this.joinStage().then(() => this.render());
        }
    }

    lost() {
        this.sound?.setSession(null);
        this.previewTiles.forEach((tile) => tile.detach?.());
        this.previewTiles.clear();
        this.offs.splice(0).forEach((off) => off());
        this.publisher.lost();
        this.space.release();
        this.inRoom = false;
        this.session = null;
        this.list = [];
        this.render();
    }

    /** The connection's real quality (connection_quality.js through the room facade) - calm, beside the bar */
    watchQuality(room) {
        if (room === null || typeof room.on !== 'function') {
            return;
        }

        const own = (participant) => participant === undefined || participant === null || participant === room.localParticipant
            || participant.identity === room.localParticipant?.identity;
        const onQuality = (quality, participant) => {
            if (own(participant)) {
                this.quality = typeof quality === 'string' ? quality : 'unknown';
                this.renderQuality();
            }
        };
        room.on('connectionQualityChanged', onQuality);
        this.offs.push(() => room.off?.('connectionQualityChanged', onQuality));
        this.quality = room.localParticipant?.connectionQuality ?? 'unknown';
        this.renderQuality();
    }

    /**
     * "Go live" - with the camera, or without it as this host chose last time in this browser -, or "Go live again" after a
     * reload (stage_memory.js comeBack(): the camera as it was, the microphone muted as it was - unknown = muted)
     */
    async start() {
        await this.goLive(this.wantsCamera());
    }

    /** The quiet button beside it: "Without camera", or "With camera" for who chose without */
    async startOther() {
        const camera = !this.wantsCamera();

        if (await this.goLive(camera)) {
            try {
                if (camera) {
                    deviceStorage()?.removeItem(CAMERA_KEY);
                } else {
                    deviceStorage()?.setItem(CAMERA_KEY, 'off');
                }
            } catch (e) {
                // Asked anew next time
            }

            this.render();
        }
    }

    wantsCamera() {
        try {
            return deviceStorage()?.getItem(CAMERA_KEY) !== 'off';
        } catch (e) {
            return true;
        }
    }

    /**
     * One tap, one start: on a slow connection the page may not have its first answer yet - the tap is seen at once
     * ("Connecting…", no button left to press), and a second one starts nothing beside it
     *
     * @returns {Promise<boolean>} whether the microphone (and the camera) started
     */
    async goLive(camera) {
        if (this.starting) {
            return false;
        }

        // This tap is the one the browser waits for before it plays the other hosts: no "Tap to hear" beside a live host
        this.sound?.startAudio();
        this.starting = true;
        this.goingLive = true;
        this.renderStarting();

        try {
            return await this.startLive(camera);
        } finally {
            this.starting = false;
            this.renderStarting();
        }
    }

    renderStarting() {
        this.startTarget.disabled = this.starting;
        this.startOtherTarget.disabled = this.starting;

        if (!this.starting && !this.isOnAir()) {
            this.goingLive = false;
        }

        this.renderLink();
    }

    async startLive(camera) {
        // Tapped before the page's first answer: that one is waited for, never a second tap
        if (this.state === null) {
            await this.read();
        }

        this.guard.rearm();

        // Back from a long while away (or a refused try): this tap takes camera and microphone again
        if (this.awayWatch.needsTap) {
            this.showError(null);
            await this.awayWatch.tap();
            this.render();

            return true;
        }

        if (this.leftStage) {
            await this.rejoin(camera);

            return this.isOnAir();
        }

        const back = this.comeBackNow();

        if (back !== null) {
            this.selfMuted = back.muted;
            this.hidden = back.hidden;
            await this.startMedia({ camera: back.camera, join: false });

            return this.isOnAir();
        }

        // Nobody on the stage yet: this host goes on it; another host on it: beside them (venue-parts.md §3 "As built: two
        // hosts"). Hiding stays one tap on the bar
        await this.startMedia({ camera, join: true });

        return this.isOnAir();
    }

    /** What "Go live again" brings back now - null: nothing to come back to, or the host has their camera already */
    comeBackNow() {
        if (this.isOnAir() || this.leftStage || this.state === null) {
            return null;
        }

        return comeBack({ memory: this.memory, listedOnAir: this.state.me?.onAir === true });
    }

    async startMedia({ camera, join }) {
        // No hall without live video; while it connects the tracks wait and go out on joined()
        if (this.link === undefined || this.link === null) {
            this.showError('error_not_connected');

            return;
        }

        // Every tap asks again where the page had given up, or waits for its next try
        this.link.retryNow();
        await this.publisher.hold(this.hidden);
        // The browser may ask the host now: the sign says so once it takes longer than a known device needs
        this.askingAt = Date.now();
        const asking = setTimeout(() => this.renderSign(), ASKING_SAYS_MS);
        let started;

        try {
            started = await this.publisher.start({ muted: this.micShouldBeMuted(), camera });
        } finally {
            clearTimeout(asking);
            this.askingAt = null;
        }

        if (!started.ok) {
            this.showError(`error_${started.error}`);
        } else {
            this.showError(null);
            // Joining the stage is going live - once the page is in the video (joined())
            this.awaited = { join, memory: this.memory };
            this.memory = null;
            this.goingLive = !this.hidden;
            this.syncMicrophone();
            this.joinedWithSound();
            // Names are there once the microphone is allowed: the speaker's for the echo hint
            this.readOutputLabel();
            this.beat();

            if (this.inRoom) {
                await this.joinStage();
            } else if (REFUSED.includes(this.linkStatus)) {
                await this.videoRefused();
            }
        }

        this.guard.sync();
        this.render();
    }

    /**
     * The host talks from here: the stage's voices come to this window (the other hosts, the guests) - the Lounge only as
     * "Listen to the Lounge" says, off unless this browser turned it on (Jan, 12-24: a join never turns it on)
     */
    joinedWithSound() {
        this.sound?.takeOver();
    }

    toggleLoungeSound() {
        const on = this.loungeSwitchTarget.checked;
        storeChoice(deviceStorage(), on);
        this.sound?.setOn(on, { tap: true });
    }

    startLoungeSound() {
        this.sound?.startAudio();
    }

    renderSound() {
        if (this.sound !== undefined) {
            drawLoungeSound({ toggle: this.loungeSwitchTarget, line: this.loungeLineTarget, tap: this.loungeTapTarget, speaking: this.loungeSpeakingTarget }, this.sound.status(), (key) => this.t(key));
        }
    }

    afterMedia() {
        this.beat();
        this.render();
    }

    micShouldBeMuted() {
        return this.isMuted() || this.hidden === true || this.state?.live !== true || this.state?.me?.onAir !== true;
    }

    syncMicrophone() {
        this.publisher.setMuted(this.micShouldBeMuted());
    }

    /** The host's own mute - not while they hold Space */
    isMuted() {
        return this.selfMuted === true && !this.spaceOpen;
    }

    toggleMute() {
        this.sound?.startAudio();
        this.setMuted(!(this.selfMuted === true));
    }

    setMuted(muted) {
        this.selfMuted = muted;
        this.syncMicrophone();
        this.render();
        // The control room hears of it now, not with the next beat
        this.beat();
    }

    /** Space held: the microphone open until it goes up */
    holdOpen(open) {
        this.spaceOpen = open;
        this.syncMicrophone();
        this.render();
        window.clearTimeout(this.holdBeat);
        this.holdBeat = window.setTimeout(() => this.beat(), BEAT_AFTER_HOLD_MS);
    }

    async toggleCamera() {
        await this.publisher.camera(!this.publisher.cameraIsOn());
        this.beat();
        this.render();
    }

    /** The bar's one Share button: share, or stop sharing */
    async toggleShare() {
        if (this.publisher.has('screen')) {
            await this.stopShare();
        } else {
            await this.share();
        }
    }

    async share() {
        if (!this.publisher.canShare()) {
            this.render();

            return;
        }

        if (this.state?.screenTaken === true) {
            this.screenTakenTarget.hidden = false;

            return;
        }

        await this.shareNow(false);
    }

    async shareInstead() {
        await this.shareNow(true);
    }

    async shareNow(replace) {
        // The picker first (it needs this click), the beat, then the stage's share; refused = the screen goes down at once
        const outcome = await shareScreen(this.publisher, () => this.act('share', { replace }), () => this.beat());

        if (outcome === 'refused' && this.state?.screenTaken === true) {
            this.screenTakenTarget.hidden = false;
        }

        this.render();
    }

    async stopShare() {
        await this.publisher.stop('screen');
        this.beat();
        await this.act('stop_share');
        this.render();
    }

    // ---------------------------------------------------------------- the stage's buttons

    /** The Stage's way back from a slide to the call */
    slideOff() {
        this.act('slide_off');
    }

    next() {
        this.act('next');
    }

    back() {
        this.act('back');
    }

    // ---------------------------------------------------------------- slides

    async upload() {
        const files = [...(this.uploadTarget.files ?? [])];
        this.uploadTarget.value = '';

        if (files.length === 0) {
            return;
        }

        this.uploadingTarget.hidden = false;
        this.showError(null, 'slides');

        for (const file of files) {
            const body = new FormData();
            body.append('file', file);
            body.append('slideId', uuidv7());

            try {
                const response = await fetch(this.urlsValue.slides, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'X-CSRF-Token': this.csrfTokenValue },
                    credentials: 'same-origin',
                    body,
                });

                if (!response.ok) {
                    const data = await response.json().catch(() => null);
                    this.showErrorText(typeof data?.message === 'string' ? data.message : this.t('error_failed'), 'slides');
                    break;
                }
            } catch (e) {
                this.showError('error_failed', 'slides');
                break;
            }
        }

        this.uploadingTarget.hidden = true;
        await this.read();
    }

    slideClicked(button) {
        const id = button.dataset.slideId;
        const what = button.dataset.slideAct;
        const slides = this.state?.slides ?? [];
        const order = slides.map((slide) => slide.id);
        const at = order.indexOf(id);

        if (what === 'show') {
            this.act('slide', { slideId: id }, 'slides');
        } else if (what === 'remove') {
            if (window.confirm(this.t('slide_remove_confirm'))) {
                this.post({ act: 'remove', slideId: id }, 'slides');
            }
        } else if (what === 'hold') {
            // One slide and the state the host sees it should get - never a list from a snapshot that may be old
            // (another host's hold just now must stay)
            const slide = slides.find((one) => one.id === id);
            if (slide !== undefined) {
                this.post({ act: 'hold', slideId: id, held: !slide.notBeforeStart }, 'slides');
            }
        } else if ((what === 'up' && at > 0) || (what === 'down' && at >= 0 && at < order.length - 1)) {
            const to = what === 'up' ? at - 1 : at + 1;
            [order[at], order[to]] = [order[to], order[at]];
            this.post({ act: 'arrange', order }, 'slides');
        }
    }

    // ---------------------------------------------------------------- drawing

    showError(key, of = 'stage') {
        this.showErrorText(key === null ? null : this.t(key), of);
    }

    showErrorText(text, of = 'stage') {
        const line = of === 'slides' ? this.slidesErrorTarget : this.errorTarget;
        line.hidden = text === null || text === '';
        line.textContent = text ?? '';
    }

    render() {
        const state = this.state;

        if (state === null) {
            return;
        }

        // Back / Next step through the slides - nothing to step through without one
        const hasSlides = (state.slides ?? []).length > 0;
        this.backTarget.hidden = !hasSlides;
        this.nextTarget.hidden = !hasSlides;

        // The Stage: a slide on - "Back to the call"
        if (this.hasSlideOffTarget) {
            this.slideOffTarget.hidden = !slideOffShown(state);
        }

        const started = this.isOnAir();

        if (this.videoValue && this.hasStartTarget) {
            this.renderBar(state, started);
        }

        this.guard?.sync();
        this.renderSlides();
        this.renderPreview();
        this.renderGuests();

        // Counts of the round now (ready, solving, finished) - worded by the server (StageHostView::countsOf())
        if (this.hasCountsTarget && this.state) {
            this.countsTarget.textContent = typeof this.state?.counts === 'string' ? this.state.counts : '';
        }
    }

    /**
     * People on the stage (venue-parts.md §3): asked (waiting for their answer) and on the stage, each with "Take back" /
     * "Thank you" (act `thank_guest`). Names are the organiser's, set as text only.
     */
    renderGuests() {
        if (!this.hasGuestsTarget) {
            return;
        }

        const guests = Array.isArray(this.state?.guests) ? this.state.guests : [];
        const late = (guest) => invitedLongAgo(guest.expiresAtMs, this.state?.serverNowMs);
        const key = JSON.stringify(guests.map((guest) => [guest.inviteId, guest.onStage, guest.muted === true, guest.name, late(guest)]));

        if (key === this.guestsKey) {
            return;
        }

        this.guestsKey = key;
        this.guestsEmptyTarget.hidden = guests.length > 0;
        this.guestsTarget.replaceChildren(...guests.map((guest) => {
            const item = document.createElement('li');
            item.className = 'd-flex align-items-center gap-2 mb-1';
            item.dataset.stageGuest = guest.participantId;
            const name = document.createElement('span');
            name.textContent = guest.name;
            const status = document.createElement('span');
            status.className = 'small text-body-secondary';
            // Their own microphone off: still on the stage, nobody hears them (StageGuests)
            status.textContent = this.t(guest.onStage ? (guest.muted === true ? 'guest_on_stage_muted' : 'guest_on_stage') : (late(guest) ? 'guest_late' : 'guest_waiting'));
            const thank = document.createElement('button');
            thank.type = 'button';
            thank.className = 'btn btn-sm btn-outline-secondary ms-auto';
            thank.textContent = this.t(guest.onStage ? 'guest_thank' : 'guest_withdraw');
            thank.addEventListener('click', () => this.post({ act: 'thank_guest', inviteId: guest.inviteId }));
            item.append(name, status, thank);

            return item;
        }));
    }

    /**
     * The host's own part: "Go live" / "Go live again" with the line under it, the call bar once started. Every button keeps its place and size whatever its state (no jump when toggling)
     */
    renderBar(state, started) {
        // Away for long (or refused): the same one button, inside whose tap camera and microphone come back
        const tapBack = this.awayWatch.needsTap;
        const back = tapBack ? { known: true, muted: this.selfMuted === true } : this.comeBackNow();
        this.startTarget.hidden = started && !tapBack;
        const others = othersOnAir(state);
        this.startTarget.textContent = this.t(startWord({ back }));
        const camera = this.wantsCamera();
        this.startOtherTarget.hidden = this.startTarget.hidden || back !== null;
        this.startOtherTarget.textContent = this.t(camera ? 'without_camera' : 'with_camera');

        const listed = state.me?.onAir === true && !this.hidden;
        const micOff = this.isMuted();
        const cameraOff = !this.publisher.cameraIsOn();
        // Before "Go live again": what comes back; on air with the camera off: what the others see instead
        const line = startLine({ back, tapBack, started, away: this.awayWatch.away, cameraOff, withoutCamera: !camera, leftStage: this.leftStage, others });
        this.startLineTarget.hidden = line === null;
        this.startLineTarget.textContent = line === null ? '' : this.t(line);
        this.barTarget.hidden = !started;
        // "Everyone … sees and hears you once you are live" only until the host is
        if (this.hasPublicLineTarget) {
            this.publicLineTarget.hidden = started || back !== null;
        }
        this.drawBarButton(this.muteTarget, { off: micOff, label: micOff ? 'unmute' : 'mute', tip: micOff ? 'tip_unmute' : 'tip_mute', key: 'D' });
        this.drawBarButton(this.cameraTarget, { off: cameraOff, label: cameraOff ? 'camera_on' : 'camera_off', tip: cameraOff ? 'tip_camera_on' : 'tip_camera_off', key: 'E' });
        // Hide me / Show me; before the host was ever on the stage it is "Go live"
        this.drawBarButton(this.hideTarget, { off: !listed, label: listed ? 'hide' : (this.hidden ? 'show' : 'join'), tip: listed ? 'tip_hide' : (this.hidden ? 'tip_show' : 'tip_join') });
        this.drawBarButton(this.leaveTarget, { off: false, label: 'leave', tip: 'tip_leave' });

        // The Stage shares a screen only with "Screen share on the stage" on (StageHostView `screenShare`); a screen
        // shared already stays stoppable
        const sharing = this.publisher.has('screen');
        const canShare = shareShown(this.publisher.canShare(), sharing, state);
        this.shareTarget.hidden = !canShare;
        this.drawBarButton(this.shareTarget, { off: false, on: sharing, label: sharing ? 'stop_share' : 'share', tip: sharing ? 'tip_stop_share' : 'tip_share' });
        this.shareNoteTarget.hidden = !canShare || !started;
        this.noShareTarget.hidden = canShare || !started;

        if (state.screenTaken !== true) {
            this.screenTakenTarget.hidden = true;
        }

        const track = this.publisher.cameraIsOn() ? this.publisher.track('camera') : null;

        if (this.selfVideoTarget.srcObject?.getVideoTracks?.()[0] !== track) {
            this.selfVideoTarget.srcObject = track === null ? null : new MediaStream([track]);
        }

        this.selfBoxTarget.hidden = track === null;
        // The host's own preview as in a mirror (Meet, FaceTime) - never a back camera, and never what the others see
        // (the stage preview and every watcher get the camera as it is)
        this.selfVideoTarget.classList.toggle('is-mirrored', track !== null && facingOfTrack(track) !== 'environment');
        this.renderSign();
        this.renderQuality();
        this.devices?.refresh();
        this.renderEcho(started);

        // Every change of the host's own buttons: a reload brings it back (stage_memory.js)
        // (not while away: the platform's hold on the camera is no choice of the host)
        if (started && !this.awayWatch.away && !this.awayWatch.cameraGone) {
            remember(undefined, { day: this.dayValue, camera: this.publisher.cameraIsOn(), muted: this.selfMuted === true, hidden: this.hidden }, Date.now());
        }
    }

    // ---------------------------------------------------------------- the live sign (live_sign.js)

    signOfPage() {
        return stageSign({
            started: this.isOnAir(),
            listed: this.state?.me?.onAir === true && this.state?.live === true,
            hidden: this.hidden,
            away: this.awayWatch.away || this.awayWatch.needsTap,
            connected: this.inRoom && this.quality !== 'lost',
            wasConnected: this.wasInRoom,
            microphone: this.publisher.published('microphone'),
            muted: this.isMuted(),
        });
    }

    /** Drawn with every change and once a second: "Nobody hears you" and "Still live?" come by the clock alone */
    renderSign() {
        if (!this.hasSignTarget || this.state === null) {
            return;
        }

        const now = Date.now();
        const sign = this.signOfPage();

        if (sign !== this.signNow) {
            if (this.signNow === 'off') {
                this.voice.start();
            }

            this.signNow = sign;
        }

        // Live, or not on the way there any more (hidden, stopped, the devices gone, away)
        if (sign !== 'off' || (!this.isOnAir() && !this.starting) || this.hidden || this.awayWatch.away || this.awayWatch.needsTap) {
            this.goingLive = false;
        }

        this.renderLink();
        const held = this.spaceOpen && sign === 'live';
        const mayNotHear = Number.isInteger(this.state.mayNotHear) ? this.state.mayNotHear : 0;
        const line = held ? null : signLine({ sign, askingForMs: Number.isFinite(this.askingAt) ? now - this.askingAt : 0, voice: this.voice.state(), mayNotHear });
        this.keepWidth(held);
        this.signTarget.dataset.sign = sign;
        write(this.signWordTarget, this.t(`sign_${sign}`));
        write(this.signLineTarget, line === null || line === 'may_not_hear' ? '' : this.t(`sign_${line}`));

        if (this.hasHearingTarget) {
            this.hearingTarget.hidden = line !== 'may_not_hear';

            if (line === 'may_not_hear') {
                write(this.hearingCountTarget, this.tc('sign_may_not_hear', mayNotHear));
            }
        }

        // The same menu as the bar's ▾ beside Mute
        this.chooseMicTarget.hidden = line !== 'nothing_heard' || this.barTarget.hidden;
        // The key's button stays where it is, without its colour while the key is down
        this.unmuteTarget.hidden = sign !== 'muted' && !held;
        this.unmuteTarget.classList.toggle('btn-primary', !held);
        this.unmuteTarget.classList.toggle('btn-outline-secondary', held);

        if (this.hasHoldSpaceTarget) {
            // Held: the hint is followed, so its place says what the key does now
            this.holdSpaceTarget.hidden = this.unmuteTarget.hidden;
            write(this.holdSpaceTarget, this.t(held ? 'sign_while_you_hold' : 'sign_hold_space'));
        }

        const gone = sign === 'lost' || (this.isOnAir() && this.awayWatch.away);
        this.selfBoxTarget.classList.toggle('is-gone', gone);
        this.previewBoxTarget.classList.toggle('is-gone', gone);

        if (this.hasStillTarget) {
            if (this.previewTarget.querySelector('.is-speaking') !== null) {
                this.othersTalkedAt = now;
            }

            const othersTalk = this.othersTalkedAt !== null && now - this.othersTalkedAt < OTHERS_TALK_MS;
            const asks = sign === 'live' && !held && !othersTalk && this.voice.asks();

            if (this.stillTarget.hidden === asks) {
                this.stillTarget.hidden = !asks;
            }
        }
    }

    /** While Space is held "Live" takes the place "Live, but muted" had: the button beside it must not jump with every press */
    keepWidth(held) {
        const say = this.signWordTarget.parentElement;

        if (!held) {
            say.style.minWidth = '';
        } else if (say.style.minWidth === '') {
            say.style.minWidth = `${say.getBoundingClientRect().width}px`;
        }
    }

    /** Every level the microphone's meter really measured (call_devices_ui.js) */
    heardLevel(level) {
        if (this.signNow !== 'live') {
            this.voice.rest();

            return;
        }

        const before = this.voice.state();
        const heardBefore = this.voice.heard;
        this.voice.feed(level);

        if (this.voice.heard && !heardBefore) {
            rememberHeard(this.dayValue);
        }

        if (this.voice.state() !== before) {
            this.renderSign();
        }
    }

    /** "Choose a microphone" in the hint "We can't hear you yet": opens the call bar's own menu */
    chooseMicrophone() {
        this.micDevicesTarget.click();
    }

    /** "Stay live": not asked again for ten minutes */
    stayLive() {
        this.voice.stay();
        this.renderSign();
    }

    /** The control room's "Go live" / "Unmute" brought this tab to the front: its button has the focus, a key is enough */
    broughtUp() {
        const button = [this.unmuteTarget, this.startTarget].find((one) => !one.hidden && one.closest('[hidden]') === null);

        if (button === undefined) {
            return;
        }

        focusUntilHeld(button);

        if (button === this.unmuteTarget) {
            this.space.arm(button);
            button.addEventListener('blur', () => this.space.disarm(), { once: true });
        }
    }

    /**
     * "Use headphones to avoid echo" (call_devices.js echoHintWanted()): on the stage with a microphone, no headset by the
     * names of the microphone and the speaker, until dismissed in this browser
     */
    renderEcho(started) {
        if (!this.hasEchoHintTarget) {
            return;
        }

        const microphone = this.publisher.paused ? null : this.publisher.track('microphone');
        const onAir = started && microphone !== null && this.state?.me?.onAir === true && !this.hidden;
        this.echoHintTarget.hidden = !echoHintWanted({ onAir, labels: [microphone?.label ?? '', this.outputLabel ?? ''], storage: deviceStorage() });
    }

    dismissEcho() {
        dismissEchoHint(deviceStorage());
        this.echoHintTarget.hidden = true;
    }

    /** The speaker the call plays on, by name (the chosen one, else the system's) - '' where the browser lists none (Safari) */
    async readOutputLabel() {
        try {
            const outputs = (await navigator.mediaDevices.enumerateDevices()).filter((device) => device.kind === 'audiooutput');
            const chosen = storedDevices(deviceStorage()).speaker ?? 'default';
            this.outputLabel = (outputs.find((device) => device.deviceId === chosen) ?? outputs.find((device) => device.deviceId === 'default') ?? outputs[0])?.label ?? '';
        } catch (e) {
            this.outputLabel = '';
        }

        if (this.state !== null && this.element.isConnected) {
            this.render();
        }
    }

    /** A round button of the bar: its icon, its word, what it does to the others (the tooltip), and whether it is off */
    drawBarButton(button, { off, on = false, label, tip, key = null }) {
        const words = this.t(label);
        const tipText = key === null ? this.t(tip) : `${this.t(tip)} (${shortcutLabel(key)})`;
        button.classList.toggle('is-off', off);
        button.classList.toggle('is-on', on);
        button.title = tipText;
        button.setAttribute('aria-label', `${words}. ${this.t(tip)}`);
        const text = button.querySelector('.online-stage-bar__label');

        if (text !== null && text.textContent !== words) {
            text.textContent = words;
        }
    }

    renderQuality() {
        if (!this.hasQualityTarget) {
            return;
        }

        const shown = this.isOnAir() && ['good', 'excellent', 'poor', 'lost'].includes(this.quality);
        const kind = this.quality === 'excellent' ? 'good' : this.quality;
        this.qualityTarget.hidden = !shown;
        this.qualityTarget.dataset.quality = shown ? kind : '';
        const text = shown ? this.t(`quality_${kind}`) : '';

        if (this.qualityTarget.textContent !== text) {
            this.qualityTarget.textContent = text;
        }
    }

    renderSlides() {
        const slides = this.state?.slides ?? [];
        const shownId = this.state?.stage?.slide?.id ?? null;
        this.slidesEmptyTarget.hidden = slides.length > 0;
        // Keyed by the slide's id: a fresh presigned URL of the same slide never re-downloads its picture
        patchSlideList(this.slidesTarget, slides, (body, slide, index, item) => {
            item.className = 'online-stage-slide';
            item.classList.toggle('is-shown', slide.id === shownId);
            const actions = document.createElement('div');
            actions.className = 'online-stage-slide-actions';
            const button = (what, text, pressed = null) => {
                const one = document.createElement('button');
                one.type = 'button';
                one.className = 'btn btn-sm btn-outline-secondary';
                one.dataset.slideId = slide.id;
                one.dataset.slideAct = what;
                one.textContent = text;

                if (pressed !== null) {
                    one.setAttribute('aria-pressed', pressed ? 'true' : 'false');
                }

                one.addEventListener('click', () => this.slideClicked(one));

                return one;
            };
            actions.append(
                button('show', this.t(slide.id === shownId ? 'slide_shown' : 'slide_show')),
                button('hold', this.t('slide_hold'), slide.notBeforeStart),
                ...(index > 0 ? [button('up', this.t('slide_up'))] : []),
                ...(index < slides.length - 1 ? [button('down', this.t('slide_down'))] : []),
                button('remove', this.t('slide_remove')),
            );
            const parts = [actions];

            if (slide.notBeforeStart && this.state?.started !== true) {
                const held = document.createElement('p');
                held.className = 'small mb-0';
                held.textContent = this.t('held');
                parts.push(held);
            }

            body.replaceChildren(...parts);
        });
    }

    /** The preview: the same layout the compete pages draw, with this page's own room - only what changed is redrawn */
    renderPreview() {
        const state = this.state;

        if (state === null) {
            return;
        }

        const isLive = state.stage?.scene === 'live';
        const drawn = stageLayout({
            stage: state.stage,
            video: this.videoValue ? { inHall: this.session !== null, unreachable: false, ...(isLive ? { cameras: this.list.filter((one) => one.camera).map((one) => one.identity) } : {}) } : null,
            wall: isLive ? this.wallRefs() : [],
            puzzleSlots: LIVE_PUZZLES_COMPUTER,
        });
        // A guest on the Stage: the call as the phones draw it - every tile inside the box, named (stage_call.js, §12.3)
        const layout = callView(drawn) ?? drawn;
        this.previewLineTarget.textContent = !layout.show
            ? this.t('preview_empty')
            : (state.stage?.fallback === true ? this.t('fallback') : (layout.line !== null ? this.t('video_down')
                // Several rounds a day: the preview names the one it shows, a phone shows the one of its own link
                : ((state.stage?.scene === 'results' || isLive) && typeof state.results?.round === 'string' ? this.t('results_own_round') : '')));

        if (!layout.show) {
            // Nobody on the Stage: the event's logo above "The stage is empty" - the same picture from one answer to the next
            if (layout.empty && typeof layout.logo === 'string') {
                if (this.previewLogo === undefined) {
                    this.previewLogo = slidePicture(document, layout.logo);
                    this.previewLogo.alt = '';
                    this.previewLogo.className = 'online-stage-preview-logo';
                }

                keepFresh(this.previewLogo, layout.logo);
                patchChildren(this.previewTarget, [this.previewLogo]);
            } else {
                this.previewTarget.replaceChildren();
            }
            this.releasePuzzles([]);
            this.drawHeard([]);
            this.drawHostTiles();

            return;
        }

        this.drawHeard(layout.heard);

        if (layout.main.kind === 'live') {
            this.renderLivePreview(layout);

            return;
        }

        this.releasePuzzles([]);
        this.previewTarget.classList.remove('is-live');

        if (this.previewBox === undefined) {
            this.previewBox = document.createElement('div');
            this.previewBox.className = 'online-stage-preview-main';
            this.previewTilesBox = document.createElement('div');
            this.previewTilesBox.className = 'online-stage-preview-tiles';
        }

        const main = layout.main;
        const kind = main.kind === 'video' ? (main.screen ? 'screen' : 'camera') : null;
        const results = main.kind === 'results' || (main.kind === 'call' && this.state.results !== null && this.state.results !== undefined) ? this.resultRows() : null;
        if (main.kind === 'person' || main.kind === 'call') {
            this.offPeople ??= this.people.onChange(() => this.renderPreview());
        }

        const personName = main.kind === 'person' ? (this.people.host(main.video)?.name ?? '') : '';
        const key = main.kind === 'call' ? `call|${JSON.stringify([main.people.map((person) => person.video), results])}`
            : results !== null ? `results|${JSON.stringify([this.state.results?.round ?? null, results])}` : main.kind === 'slide' ? `slide|${main.slide.id}`
            : (main.kind === 'video' ? `video|${main.video}|${kind}` : (main.kind === 'person' ? `person|${main.video}|${main.away}|${personName}`
                : (main.kind === 'pair' ? `pair|${main.hosts.map((host) => host.video).join('|')}` : `words|${main.kind}`)));
        this.previewBox.classList.toggle('is-pair', main.kind === 'pair');
        this.previewBox.classList.toggle('is-call', main.kind === 'call');
        patchMain(this.previewBox, key, () => {
            if (main.kind === 'call') {
                // Everybody on the Stage as equal tiles inside the box, each named - the results under them
                const call = document.createElement('div');
                call.className = 'online-stage-preview-call';
                call.dataset.people = String(main.people.length);
                call.append(...main.people.map((person) => this.hostTile(person.video)));

                if (results === null) {
                    return [call];
                }

                const title = document.createElement('p');
                title.className = 'online-stage-results-title';
                title.textContent = [this.t('results'), this.state.results?.round ?? ''].filter((part) => part !== '').join(' - ');
                const list = document.createElement('div');
                list.className = 'online-stage-preview-call-results';
                list.append(title, drawStageResults(document, results, { block: 'online-stage', empty: this.t('no_results'), extraTime: this.t('extra_time') }));

                return [call, list];
            }

            if (main.kind === 'pair') {
                // Two hosts as the phones show them: two equal tiles, in the layout's order
                const pair = document.createElement('div');
                pair.className = 'online-stage-preview-pair';
                pair.append(...main.hosts.map((host) => this.hostTile(host.video)));

                return [pair];
            }

            if (main.kind === 'person') {
                // As the phones draw it (stage_panel.js): camera off or coming back = the initials, never a frozen picture
                const initials = document.createElement('span');
                initials.className = 'online-stage-preview-initials';
                initials.textContent = initialsOf(personName);
                if (!main.away) {
                    return [initials];
                }

                const words = document.createElement('p');
                words.className = 'online-stage-preview-words';
                words.textContent = this.t('host_away');

                return [initials, words];
            }

            if (main.kind === 'slide') {
                const img = slidePicture(document, main.slide.url);
                img.alt = this.t('slide');

                return [img];
            }

            if (main.kind === 'video') {
                return [kind === 'camera' ? this.hostTile(main.video) : this.videoOf(main.video, kind)];
            }

            if (results !== null) {
                const title = document.createElement('p');
                title.className = 'online-stage-results-title';
                title.textContent = [this.t('results'), this.state.results?.round ?? ''].filter((part) => part !== '').join(' - ');

                return [title, drawStageResults(document, results, { block: 'online-stage', empty: this.t('no_results'), extraTime: this.t('extra_time') })];
            }

            const words = document.createElement('p');
            words.className = 'online-stage-preview-words';
            words.textContent = this.t(main.kind === 'break' ? 'break' : 'on_air');

            return [words];
        });

        this.previewBox.classList.toggle('is-results', results !== null && main.kind !== 'call');

        if (main.kind === 'video') {
            // Its track may have changed (a host joined again): videoOf attaches it to the same element
            this.videoOf(main.video, kind);
        } else if (main.kind === 'pair') {
            main.hosts.forEach((host) => this.hostTile(host.video));
        } else if (main.kind === 'call') {
            main.people.forEach((person) => this.hostTile(person.video));
        } else if (main.kind === 'slide') {
            keepFresh(this.previewBox.children[0], main.slide.url);
        }

        patchChildren(this.previewTilesBox, layout.tiles.map((tile) => this.hostTile(tile.video)));
        patchChildren(this.previewTarget, [this.previewBox, this.previewTilesBox]);
        this.drawHostTiles();
    }

    /** The guests everybody hears and nobody sees: the phones' small pills with their names (stage_heard.js) */
    drawHeard(heard) {
        if (this.heardRow === undefined) {
            this.heardRow = createHeardRow(document, { block: 'online-stage', muted: this.t('host_muted') });
            // Under the picture, outside what scrolls: never over it, never out of sight
            this.previewTarget.after(this.heardRow.element);
        }

        this.heardNow = heard;

        if (heard.length > 0) {
            this.offPeople ??= this.people.onChange(() => this.renderPreview());
        }

        const muted = new Set((this.state?.guests ?? []).filter((guest) => guest.muted === true).map((guest) => String(guest.participantId).toLowerCase()));
        this.heardRow.update(heard.map(({ id, video }) => ({ video, name: this.people.person(video)?.name ?? '', muted: id !== null && muted.has(id) })));
    }

    /** A host's camera in the preview: the picture, their name, and what the others need to know - muted, speaking */
    hostTile(identity) {
        let tile = this.hostTiles.get(identity);

        if (tile === undefined) {
            const element = document.createElement('div');
            element.className = 'online-stage-preview-host';
            const name = document.createElement('span');
            name.className = 'online-stage-preview-host-name';
            const mic = document.createElement('span');
            mic.className = 'online-stage-preview-host-mic';
            mic.setAttribute('role', 'img');
            mic.setAttribute('aria-label', this.t('host_muted'));
            mic.title = this.t('host_muted');
            mic.hidden = true;
            const icon = document.createElement('i');
            icon.className = 'bi bi-mic-mute-fill';
            icon.setAttribute('aria-hidden', 'true');
            mic.append(icon);
            element.append(name, mic);
            tile = { element, name, mic };
            this.hostTiles.set(identity, tile);
        }

        // The same video element as ever (videoOf keeps its track attached), always first in the tile
        const video = this.videoOf(identity, 'camera');

        if (tile.element.firstChild !== video) {
            // A video of before a lost connection goes (lost() makes new ones)
            [...tile.element.querySelectorAll('video')].filter((one) => one !== video).forEach((one) => one.remove());
            tile.element.prepend(video);
        }

        return tile.element;
    }

    /**
     * Each host tile: the name, the crossed microphone while that host is muted (their own page's microphone as RealtimeKit
     * has it, for this page its own), the ring while they speak (voice_activity.js - the voices this page receives anyway,
     * and its own microphone). A tile not shown now is skipped and kept for its host's return (one per host, few).
     */
    drawHostTiles() {
        const shown = new Set([...this.hostTiles].filter(([, tile]) => tile.element.isConnected).map(([identity]) => identity));
        const own = this.state?.me?.video ?? null;
        const voices = [];

        for (const [identity, tile] of this.hostTiles) {
            if (!shown.has(identity)) {
                continue;
            }

            const muted = this.hostMuted(identity);
            // A host by the hosts' names, a guest on the Stage by the organiser's name for them (the people answer)
            const name = this.people.host(identity)?.name ?? this.people.person(identity)?.name ?? '';

            if (tile.name.textContent !== name) {
                tile.name.textContent = name;
            }

            tile.name.hidden = name === '';
            tile.mic.hidden = muted !== true;
            tile.element.classList.toggle('is-muted', muted === true);

            if (muted !== false) {
                continue;
            }

            const track = identity === own
                ? this.publisher.track('microphone')
                : this.list.find((entry) => entry.kind === 'moderator' && hostPerson(entry.identity) === identity && entry.microphoneState === 'open')?.microphone?.track?.mediaStreamTrack ?? null;

            if (track) {
                voices.push({ key: identity, track });
            }
        }

        for (const { video } of this.heardNow ?? []) {
            const microphone = this.list.find((entry) => entry.kind === 'participant' && entry.identity === video)?.microphone ?? null;
            const track = microphone?.isMuted === true ? null : microphone?.track?.mediaStreamTrack ?? null;

            if (track) {
                voices.push({ key: video, track });
            }
        }

        if (voices.length > 0 || this.voiceActivity !== null) {
            this.voiceActivity ??= new VoiceActivity({ onChange: () => this.drawSpeaking() });
            this.voiceActivity.follow(voices);
        }

        this.drawSpeaking();
    }

    drawSpeaking() {
        const speaking = this.voiceActivity?.speaking() ?? new Set();

        for (const [identity, tile] of this.hostTiles) {
            tile.element.classList.toggle('is-speaking', speaking.has(identity) && this.hostMuted(identity) === false);
        }

        this.heardRow?.mark(speaking);
    }

    /**
     * Is this host muted now? This page's own: its microphone as published (muted, or off air - nobody hears it); another
     * host: none of their pages (stage, control room call) publishes an open microphone. null = not known (not in the hall)
     */
    hostMuted(identity) {
        if (identity === this.state?.me?.video) {
            return this.micShouldBeMuted() || !this.publisher.has('microphone');
        }

        const pages = this.list.filter((entry) => entry.kind === 'moderator' && hostPerson(entry.identity) === identity);

        return pages.length === 0 ? null : !pages.some((entry) => entry.microphoneState === 'open');
    }

    /** The Live scene (the Broadcast's): stage_scenes_host.js */
    renderLivePreview(layout) {
        renderLivePreview(this, layout);
    }

    wallRefs() {
        return wallRefs(this);
    }

    /** Puzzle cameras no longer in the grid: unsubscribed, never kept for later (a rotating grid would pile them up) */
    releasePuzzles(shown) {
        for (const [key, tile] of this.previewTiles) {
            if (!key.endsWith('|puzzle') || shown.includes(key.slice(0, -'|puzzle'.length))) {
                continue;
            }

            try {
                tile.detach?.();
                tile.publication?.setSubscribed?.(false);
            } catch (e) {
                // Gone already
            }

            tile.video.remove();
            this.previewTiles.delete(key);
        }
    }

    /** The rows the phones show, by the organiser's names (theirs: each viewer's `people`) */
    resultRows() {
        this.offPeople ??= this.people.onChange(() => this.renderPreview());

        return stageResults(this.state?.results?.board ?? null, (id) => {
            const person = this.people.personById(id);

            if (person === null) {
                this.people.missedId(id);
            }

            return person;
        });
    }

    /** A camera or screen of the hall - the host's own camera from its track */
    videoOf(identity, kind) {
        const key = `${identity}|${kind}`;
        let tile = this.previewTiles.get(key);

        if (tile === undefined) {
            const video = document.createElement('video');
            video.autoplay = true;
            video.muted = true;
            video.playsInline = true;
            tile = { video, detach: null, publication: null };
            this.previewTiles.set(key, tile);
        }

        const own = identity === this.state?.me?.video;
        const track = own ? this.publisher.track(kind) : null;

        if (own) {
            if (tile.video.srcObject?.getVideoTracks?.()[0] !== track) {
                tile.video.srcObject = track === null ? null : new MediaStream([track]);
            }
        } else if (this.session !== null) {
            const entry = this.list.find((one) => one.identity === identity);
            const publication = kind === 'screen' ? entry?.screen : entry?.camera;

            if (publication && publication !== tile.publication) {
                try {
                    tile.detach?.();
                    publication.setSubscribed?.(true);
                    tile.detach = this.session.attach(publication, tile.video) ?? null;
                    tile.publication = publication;
                } catch (e) {
                    // The next change attaches it again
                }
            }

            // A puzzle camera of the Live scene: the small layer, like the control room's grid
            if (kind === 'puzzle' && publication) {
                try {
                    publication.setVideoDimensions?.(STRIP_LAYER);
                } catch (e) {
                    // Said again with the next change
                }
            }
        }

        return tile.video;
    }
}
