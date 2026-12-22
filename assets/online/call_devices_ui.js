/**
 * The call bar's devices (venue-parts.md §3 "As built: choose camera and microphone") - the same on the stage
 * (online_stage_controller.js) and in the control room's call (console_video.js):
 *
 * - a small ▾ beside Mic and beside Camera opens Meet's menu: the cameras; the microphones and, where the browser can
 *   send sound to another device (call_devices.js speakerChoosable()), the speakers. A pick switches without leaving
 *   the air (`use()` - HostPublisher.useDevice() / the console's own) and is remembered for this browser;
 * - a device unplugged (`devicechange`, or its track ended on a page in front): the call moves to the system's default
 *   and says so for a moment ("Microphone unplugged - using MacBook Pro Microphone");
 * - a live level on the Mic button while the microphone is open (mic_meter.js), and "You're muted - press ⌘D" above the
 *   bar when the host talks into a muted microphone for about 1.5 s (`hintable()`; the control room's push-to-talk asks
 *   for "Hold Space to talk" instead - `'hold'`, once a page);
 * - a pick while a switch is under way: "One moment…", then that pick; a failed one says what is on now;
 * - the page hidden: the meter lets go; in front again: what was unplugged meanwhile moves now;
 * - the speaker: every `<audio>` / `<video>` under `root` plays on the chosen one, new ones too (watched only while one
 *   is chosen);
 * - a screen reader hears the hint and the notices through one live region the bar keeps (never `role="status"` on an
 *   element that is shown and hidden).
 *
 * The lists come from the page's own navigator, the labels stay in this menu (call_devices.js says why). The texts are
 * the bar's `data-call-devices-texts` (online_stage/_device_texts.html.twig).
 */

import { fallbackFor, idOfTrack, readDevices, rememberDevice, shortName, speakerChoosable, storedDevices } from './call_devices.js';
import { MicMeter, MutedSpeech } from './mic_meter.js';

export const NOTICE_MS = 6000;
// An ended track whose device is still listed: the list is read again this much later
export const LIST_SETTLES_MS = 1000;
const LEVEL_PROPERTY = '--online-mic-level';

export class CallDevicesUi {
    /**
     * @param {object} options
     * @param {HTMLElement} options.bar                       the call bar (`data-call-devices-texts`)
     * @param {{microphone: HTMLElement|null, camera: HTMLElement|null}} options.chevrons   the ▾ buttons
     * @param {HTMLElement|null} options.micIcon              where the level shows (the Mic button's round icon)
     * @param {HTMLElement|null} options.hint                 "You're muted…"
     * @param {HTMLElement|null} options.notice               "Microphone unplugged…", a failed pick
     * @param {HTMLElement} options.root                      whose `<audio>` / `<video>` play on the chosen speaker
     * @param {function('camera'|'microphone'): (MediaStreamTrack|null)} options.track   the call's live track
     * @param {function(string, string, {exact: boolean}): Promise<{ok: boolean, error?: string|null}>} options.use
     * @param {function(): boolean} options.muted             nobody hears this microphone now (the level shows nothing)
     * @param {function(): (boolean|'muted'|'hold')} options.hintable   the host muted themselves where they would be
     *                                                        heard otherwise (true / 'muted': "You're muted"), 'hold':
     *                                                        push-to-talk's "Hold Space to talk", false: none
     * @param {function(): string} options.keyLabel           "⌘D" / "Ctrl+D"
     * @param {boolean} options.phone                         a phone: no key to press, unnamed cameras = front / back
     */
    constructor({ bar, chevrons, micIcon = null, hint = null, notice = null, root, track, use, muted, hintable = muted, keyLabel, phone = false, speaker = true, media = globalThis.navigator?.mediaDevices ?? null, storage = null, win = globalThis.window ?? globalThis, meter = null, now = () => Date.now() }) {
        this.bar = bar;
        this.chevrons = chevrons;
        this.micIcon = micIcon;
        this.hint = hint;
        this.notice = notice;
        this.root = root;
        this.track = track;
        this.use = use;
        this.muted = muted;
        this.hintable = hintable;
        this.keyLabel = keyLabel;
        // One switch per kind at a time (kind → its promise) - a pick and an unplug never open two devices, and who
        // comes second waits for the first one's answer
        this.switching = new Map();
        this.opening = 0;
        this.titles = 0;
        this.phone = phone;
        this.media = media;
        this.storage = storage;
        this.win = win;
        this.now = now;
        this.texts = readTexts(bar);
        this.menu = null;
        this.noticeTimer = null;
        this.offs = [];
        this.speech = new MutedSpeech();
        // The hint on show now ('muted' / 'hold'), and whether "Hold Space to talk" was said already (once a page)
        this.hintShown = null;
        this.holdHintSaid = false;
        // A pick while a switch of its kind is under way: "One moment…", then this one (the last pick wins)
        this.waiting = new Map();
        this.observer = null;
        // `speaker`: the page plays voices through elements under `root` (the control room plays none)
        this.speakerOn = speaker && speakerChoosable(win);
        this.speakerId = this.speakerOn ? storedDevices(storage).speaker : null;
        this.meter = meter ?? new MicMeter({ onLevel: (level) => this.level(level) });
        // What a screen reader hears: one region kept on the page, its text changed (a region shown only together
        // with its text is often not read at all); the hint and the notice above the bar are for the eyes
        this.live = win.document?.createElement?.('span') ?? null;

        if (this.live !== null) {
            this.live.className = 'visually-hidden';
            this.live.setAttribute('aria-live', 'polite');
            this.live.setAttribute('aria-atomic', 'true');
            this.live.dataset.callDevicesLive = '';
            bar.append(this.live);
            this.offs.push(() => this.live.remove());
        }

        // No speaker to choose here: the ▾ says what it holds
        if (!this.speakerOn && chevrons?.microphone && typeof this.texts.choose_microphone_only === 'string') {
            chevrons.microphone.setAttribute('aria-label', this.texts.choose_microphone_only);
            chevrons.microphone.title = this.texts.choose_microphone_only;
        }

        for (const [kind, chevron] of Object.entries(chevrons ?? {})) {
            if (chevron) {
                this.listen(chevron, 'click', (event) => {
                    event.stopPropagation();
                    this.toggle(kind, chevron);
                });
            }
        }

        // Any tap of the bar may wake an audio context iOS started suspended
        this.listen(bar, 'pointerdown', () => this.meter.wake?.());
        this.listen(win.document, 'pointerdown', (event) => {
            if (this.menu !== null && !this.menu.element.contains(event.target) && !Object.values(this.chevrons ?? {}).includes(event.target?.closest?.('[data-call-devices]'))) {
                this.close();
            }
        });
        this.listen(win.document, 'keydown', (event) => this.key(event));

        if (typeof media?.addEventListener === 'function') {
            this.listen(media, 'devicechange', () => this.devicesChanged());
        }

        // Hidden: the meter lets its clone go at once (away stops the call's microphone); in front again: what changed
        // meanwhile - a device unplugged behind another tab gets its move now (recover() never moves a hidden page)
        this.listen(win.document, 'visibilitychange', () => this.shown());

        if (this.speakerOn && this.speakerId !== null) {
            this.applySpeaker(this.speakerId);
        }

        this.refresh();
    }

    async shown() {
        this.refresh();

        if (this.win.document?.visibilityState === 'hidden') {
            return;
        }

        await this.devicesChanged();

        for (const kind of ['microphone', 'camera']) {
            if (this.track(kind)?.readyState === 'ended') {
                this.recover(kind);
            }
        }
    }

    listen(target, type, handler) {
        target?.addEventListener?.(type, handler);
        this.offs.push(() => target?.removeEventListener?.(type, handler));
    }

    t(key, params = {}) {
        let text = typeof this.texts[key] === 'string' ? this.texts[key] : key;

        for (const [name, value] of Object.entries(params)) {
            text = text.split(name).join(value);
        }

        return text;
    }

    // ---------------------------------------------------------------- the call's state

    /** After every change of the call: the level follows the microphone, the hint the mute */
    refresh() {
        const microphone = this.track('microphone');
        // A hidden page: no clone kept a moment longer than the call's own microphone (away stops it)
        const hidden = this.win.document?.visibilityState === 'hidden';
        this.meter.follow(microphone !== null && microphone.readyState !== 'ended' && !hidden ? microphone : null);

        if (this.hintKind() === false) {
            this.showHint(this.speech.feed(0, false, this.now()));
        }

        if (this.muted() || microphone === null) {
            this.micIcon?.style?.setProperty?.(LEVEL_PROPERTY, '0');
        }

        if (this.bar.hidden) {
            this.close();
        }
    }

    /**
     * The hint talking into this microphone earns now: `hintable()` says 'muted' (true) / 'hold' / false; "Hold Space
     * to talk" is said once a page (the control room's push-to-talk), never again after it went
     */
    hintKind() {
        if (this.bar.hidden) {
            return false;
        }

        const kind = this.hintable();

        if (kind === 'hold') {
            return this.holdHintSaid && this.hintShown !== 'hold' ? false : 'hold';
        }

        return kind ? 'muted' : false;
    }

    level(level) {
        this.micIcon?.style?.setProperty?.(LEVEL_PROPERTY, this.muted() ? '0' : level.toFixed(2));
        const kind = this.hintKind();
        this.showHint(this.speech.feed(level, kind !== false, this.now()), kind);
    }

    showHint(change, kind = null) {
        if (change === null || !this.hint) {
            return;
        }

        if (change === 'show') {
            this.hintShown = kind;
            this.holdHintSaid ||= kind === 'hold';
            this.hint.textContent = kind === 'hold'
                ? this.t('hold_space')
                : this.phone ? this.t('muted_tap') : this.t('muted_key', { '%key%': this.keyLabel() });
            this.announce(this.hint.textContent);
        } else {
            this.hintShown = null;
        }

        this.hint.hidden = change !== 'show';
    }

    say(text) {
        if (!this.notice) {
            return;
        }

        this.win.clearTimeout?.(this.noticeTimer);
        this.notice.textContent = text;
        this.notice.hidden = false;
        this.announce(text);
        this.noticeTimer = this.win.setTimeout?.(() => {
            this.notice.hidden = true;
        }, NOTICE_MS) ?? null;
    }

    /** The notice goes at once (a queued pick done after "One moment…") */
    unsay(text) {
        if (this.notice && !this.notice.hidden && this.notice.textContent === text) {
            this.win.clearTimeout?.(this.noticeTimer);
            this.notice.hidden = true;
        }
    }

    /** The same words again are read again: a region only speaks when its text changes */
    announce(text) {
        if (this.live === null) {
            return;
        }

        this.live.textContent = this.live.textContent === text ? `${text}\u00a0` : text;
    }

    // ---------------------------------------------------------------- the lists

    async lists() {
        let devices = [];

        try {
            devices = await this.media?.enumerateDevices?.() ?? [];
        } catch (e) {
            devices = [];
        }

        return readDevices(devices, { t: (key, params) => this.t(key, params), phone: this.phone });
    }

    /** The menu of a ▾: Camera, or Microphone (+ Speaker) */
    async toggle(kind, chevron) {
        if (this.menu?.kind === kind) {
            this.close();

            return;
        }

        this.close();
        // A second tap while the lists are read: only the last one opens
        const opening = ++this.opening;
        const lists = await this.lists();

        if (opening !== this.opening || this.bar.hidden) {
            return;
        }

        const sections = kind === 'camera'
            ? [['camera', lists.camera]]
            : [['microphone', lists.microphone], ...(this.speakerOn && lists.speaker.length > 0 ? [['speaker', lists.speaker]] : [])];
        this.open(kind, chevron, sections);
    }

    checkedId(kind, list) {
        if (kind === 'speaker') {
            return this.speakerId ?? list.find((item) => item.id === 'default')?.id ?? list[0]?.id ?? null;
        }

        const track = this.track(kind);

        // Nothing open (away, before the start): the one this browser chose - what the next start opens
        if (track === null) {
            const remembered = this.waiting.get(kind)?.id ?? storedDevices(this.storage)[kind];

            return list.some((item) => item.id === remembered) ? remembered : null;
        }

        return idOfTrack(track, list);
    }

    /**
     * Meet's menu: `role="menu"` holding one `role="group"` per section (Microphone, Speaker), each named by its title
     * (`aria-labelledby` - the title itself left out of the menu's own content), radio items with a ✓
     */
    open(kind, chevron, sections) {
        const doc = this.win.document;
        const element = doc.createElement('div');
        element.className = 'online-stage-devices';
        element.setAttribute('role', 'menu');
        element.setAttribute('aria-label', chevron.getAttribute('aria-label') ?? '');
        const items = [];

        for (const [section, list] of sections) {
            const group = doc.createElement('div');
            group.setAttribute('role', 'group');
            const title = doc.createElement('p');
            title.className = 'online-stage-devices__title';
            title.id = `online-stage-devices-${section}-${++this.titles}`;
            title.setAttribute('aria-hidden', 'true');
            title.textContent = this.t(section);
            group.setAttribute('aria-labelledby', title.id);
            group.append(title);
            element.append(group);

            if (list.length === 0) {
                const none = doc.createElement('p');
                none.className = 'online-stage-devices__none';
                none.setAttribute('role', 'menuitem');
                none.setAttribute('aria-disabled', 'true');
                none.textContent = this.t('none');
                group.append(none);
                continue;
            }

            const checked = this.checkedId(section, list);

            for (const item of list) {
                const button = doc.createElement('button');
                button.type = 'button';
                button.className = 'online-stage-devices__item';
                button.setAttribute('role', 'menuitemradio');
                button.setAttribute('aria-checked', item.id === checked ? 'true' : 'false');
                const mark = doc.createElement('i');
                mark.className = 'bi bi-check2';
                mark.setAttribute('aria-hidden', 'true');
                const label = doc.createElement('span');
                label.textContent = item.label;
                button.append(mark, label);
                button.addEventListener('click', () => this.pick(section, item));
                group.append(button);
                items.push(button);
            }
        }

        this.bar.append(element);
        chevron.setAttribute('aria-expanded', 'true');
        this.menu = { kind, element, chevron, items };
        (items.find((button) => button.getAttribute('aria-checked') === 'true') ?? items[0])?.focus?.();
    }

    close({ focus = false } = {}) {
        if (this.menu === null) {
            return;
        }

        const { element, chevron } = this.menu;
        this.menu = null;
        element.remove();
        chevron.setAttribute('aria-expanded', 'false');

        if (focus) {
            chevron.focus?.();
        }
    }

    key(event) {
        if (this.menu === null) {
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            this.close({ focus: true });

            return;
        }

        // Tab leaves the menu as it leaves any menu: closed, the focus moves on from the ▾ (the browser's own step)
        if (event.key === 'Tab') {
            this.close({ focus: true });

            return;
        }

        const { items } = this.menu;
        const at = items.indexOf(this.win.document.activeElement);
        const next = {
            ArrowDown: at === -1 ? 0 : (at + 1) % items.length,
            ArrowUp: at === -1 ? items.length - 1 : (at + items.length - 1) % items.length,
            Home: 0,
            End: items.length - 1,
        }[event.key];

        if (next !== undefined) {
            event.preventDefault();
            items[next]?.focus?.();
        }
    }

    async pick(kind, item) {
        this.close({ focus: true });

        if (kind === 'speaker') {
            this.speakerId = item.id;
            rememberDevice(this.storage, 'speaker', item.id);
            this.applySpeaker(item.id);

            return;
        }

        // A switch of this kind under way (another pick, an unplug): this pick comes right after it, never lost
        if (this.switching.has(kind)) {
            const first = !this.waiting.has(kind);
            this.waiting.set(kind, item);
            this.say(this.t('one_moment'));

            if (first) {
                await this.switching.get(kind);
                const last = this.waiting.get(kind);
                this.waiting.delete(kind);
                this.unsay(this.t('one_moment'));

                if (last !== undefined) {
                    await this.pick(kind, last);
                }
            }

            return;
        }

        await this.oneAtATime(kind, async () => {
            const result = await this.use(kind, item.id, { exact: true });

            if (result?.ok) {
                rememberDevice(this.storage, kind, item.id);
                this.refresh();
            } else if (result?.error !== null && !this.bar.hidden) {
                this.say(this.t(this.failedText(kind, result?.error)));
            }

            return result?.ok === true;
        });
    }

    /**
     * What a failed pick says - from what is on now, never from the error alone: "still on the one before" only when
     * the one before still works
     */
    failedText(kind, error) {
        const now = this.track(kind);

        if (error === `${kind}_lost` || now === null || now.readyState !== 'live') {
            return `${kind}_lost`;
        }

        return 'switch_failed';
    }

    /** One switch per kind: a second one gets the first one's answer (true = the call has a device again) */
    oneAtATime(kind, task) {
        if (!this.switching.has(kind)) {
            this.switching.set(kind, Promise.resolve().then(task).catch(() => false).finally(() => this.switching.delete(kind)));
        }

        return this.switching.get(kind);
    }

    // ---------------------------------------------------------------- unplugged

    async devicesChanged() {
        const lists = await this.lists();

        for (const kind of ['microphone', 'camera']) {
            const track = this.track(kind);

            if (track !== null && this.unplugged(kind, track, lists).gone) {
                await this.recover(kind, { lists });
            }
        }

        if (this.speakerOn && this.speakerId !== null && lists.speaker.length > 0 && !lists.speaker.some((item) => item.id === this.speakerId)) {
            const fallback = fallbackFor(lists.speaker, this.speakerId);
            this.speakerId = null;
            this.applySpeaker('');

            if (fallback !== null) {
                this.say(this.t('unplugged_speaker', { '%device%': shortName(fallback) }));
            }
        }
    }

    /**
     * Is the call's device gone? `gone`: no longer listed (unplugged), or the system's default ended (the default now
     * means another device - opened again); `to`: where the call goes. A device still listed whose track ended (taken
     * by another app, a phone's camera) is no unplug: the page goes on as without this feature
     */
    unplugged(kind, track, lists) {
        const list = lists[kind] ?? [];
        const id = idOfTrack(track, list);

        if (id === null || id === '' || id.startsWith('facing:') || list.length === 0) {
            return { gone: false, to: null };
        }

        if (id === 'default') {
            return track.readyState === 'ended' ? { gone: true, to: list.find((item) => item.id === 'default') ?? null } : { gone: false, to: null };
        }

        return list.some((item) => item.id === id) ? { gone: false, to: null } : { gone: true, to: fallbackFor(list, id) };
    }

    /**
     * The call's device was unplugged on a page in front: the system's default, said for a moment with the name of the
     * device that really opened. Hidden: never - a phone's camera "ends" in the background (host_away.js decides there).
     * A switch already under way (a pick, the other signal of the same unplug): its answer. True = the call has a device
     * again
     */
    recover(kind, { lists = null } = {}) {
        if (this.switching.has(kind)) {
            return this.switching.get(kind);
        }

        if (this.win.document?.visibilityState === 'hidden') {
            return Promise.resolve(false);
        }

        return this.oneAtATime(kind, async () => {
            const track = this.track(kind);
            let known = lists ?? await this.lists();
            let { gone, to } = track === null ? { gone: false, to: null } : this.unplugged(kind, track, known);

            // The track ended before the browser's list changed (an unplug tells both, in either order): a moment later
            if (!gone && track?.readyState === 'ended') {
                await new Promise((resolve) => {
                    this.win.setTimeout?.(resolve, LIST_SETTLES_MS) ?? resolve();
                });
                known = await this.lists();
                ({ gone, to } = this.unplugged(kind, track, known));
            }

            if (!gone || to === null) {
                return false;
            }

            const result = await this.use(kind, to.id, { exact: false });

            if (!result?.ok) {
                return false;
            }

            // An asked device may not be the one that opens: the name of the one that did
            const opened = this.track(kind);
            const now = await this.lists();
            const openedId = idOfTrack(opened, now[kind]);
            const name = now[kind].find((item) => item.id === openedId) ?? null;
            this.say(this.t(`unplugged_${kind}`, { '%device%': name !== null ? shortName(name) : (String(opened?.label ?? '') || shortName(to)) }));
            this.refresh();

            return true;
        });
    }

    // ---------------------------------------------------------------- the speaker

    applySpeaker(id) {
        if (!this.speakerOn || !this.root) {
            return;
        }

        const sink = id ?? '';

        // New players (a voice that joined) play on the chosen speaker too - watched only while one is chosen: the
        // system's own needs nothing
        if (sink !== '' && this.observer === null && typeof this.win.MutationObserver === 'function') {
            this.observer = new this.win.MutationObserver(() => this.applySpeaker(this.speakerId));
            this.observer.observe(this.root, { childList: true, subtree: true });
        } else if (sink === '' && this.observer !== null) {
            this.observer.disconnect();
            this.observer = null;
        }

        for (const element of this.root.querySelectorAll('audio, video')) {
            if (element.sinkId !== sink && typeof element.setSinkId === 'function') {
                element.setSinkId(sink).catch(() => {});
            }
        }
    }

    stop() {
        this.close();
        this.observer?.disconnect();
        this.observer = null;
        this.offs.splice(0).forEach((off) => off());
        this.win.clearTimeout?.(this.noticeTimer);
        this.meter.stop();
    }
}

function readTexts(bar) {
    try {
        const texts = JSON.parse(bar?.dataset?.callDevicesTexts ?? '{}');

        return texts !== null && typeof texts === 'object' ? texts : {};
    } catch (e) {
        return {};
    }
}
