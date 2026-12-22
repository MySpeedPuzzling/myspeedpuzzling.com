/**
 * "While I puzzle - you can change this any time" on the compete page (docs/features/online-competitions/venue-parts.md
 * §2 "Get ready", "As built: screens") - a panel on the seam (panels.js).
 *
 * - **The switches** (round_settings.js, each kept on the device): Live results (on), Hear the talk (off - stored and
 *   shown with "Available when the hosts open the talk": the lounge's sound, part F, is not built), Beeps before the
 *   start (on). "Make my time-lapse" is its own panel right under this one (timelapse_panel.js, on the server); "Add my
 *   result to my profile" comes with part B.
 * - **Test my microphone** (mic_level.js): opens it, a level bar for 10 s, closes it - nothing is sent. The tap also asks
 *   the system for the permission now, so the question does not come in the lounge.
 * - **Where**: Get ready (`checklist`) and the lobby (`waiting`) fold it behind "Change my settings" (Get ready since
 *   2026-12-21: the defaults are right for nearly everyone) - in the lobby the device stays ready (a puzzler who went back to the checklist would drop out of "96 of 150 are ready" and could miss
 *   the start).
 * - **Which device** (compete_flow.js deviceLook(), never a rule of its own): a device that only films sees no switches
 *   (`look` camera); the Done button of a pairing and the simple timer see them.
 * - No DOM at import; the storage, getUserMedia and the timers are injected (tests/online-round-screens-harness.mjs).
 */

import { register } from './panels.js';
import { deviceStorage, saveSetting, settingOn } from './round_settings.js';
import { openMicLevel } from './mic_level.js';

export const SCREENS = Object.freeze(['checklist', 'waiting']);
// The switches in the order they stand - the key of each one's texts is `settings_<name>`
export const SWITCHES = Object.freeze(['liveResults', 'hearTalk', 'startBeeps']);
// A level this loud at least once during the test: the microphone hears
export const HEARD_LEVEL = 0.05;

/**
 * Whether this device sees the switches: not the device that only films (venue-parts.md §2 "Get ready")
 *
 * @param {{look: string}|null} device   context.device() - compete_flow.js deviceLook()
 */
export function showsSettings(device) {
    return device?.look !== 'camera';
}

export function createSettingsPanel({ storage = deviceStorage(), mic = (options) => openMicLevel(options), timers = null } = {}) {
    let element = null;
    let context = null;
    let parts = null;
    let screen = null;
    let open = false;
    let test = null;
    let heard = 0;
    // A level came in: the bar is shown only then - a browser without an AudioContext opens the microphone without one
    let measured = false;
    let micNote = '';
    let pageListeners = null;

    const make = (tag, className) => {
        const node = element.ownerDocument.createElement(tag);
        node.className = className;

        return node;
    };

    // The texts by literal key (CompeteTextsTest reads them)
    const switchTexts = (name) => {
        const t = context.t;

        switch (name) {
            case 'liveResults':
                return { label: t('settings_live_results'), help: t('settings_live_results_help') };
            case 'hearTalk':
                return { label: t('settings_hear_talk'), help: t('settings_hear_talk_help') };
            default:
                return { label: t('settings_start_beeps'), help: t('settings_start_beeps_help') };
        }
    };

    const switchRow = (name) => {
        const row = make('div', 'form-check form-switch compete-settings__row');
        const input = make('input', 'form-check-input');
        input.type = 'checkbox';
        input.id = `compete-setting-${name}`;
        input.setAttribute('role', 'switch');
        input.checked = settingOn(storage, name);
        input.addEventListener('change', () => saveSetting(storage, name, input.checked === true));
        const texts = switchTexts(name);
        const label = make('label', 'form-check-label fw-semibold');
        label.htmlFor = input.id;
        label.textContent = texts.label;
        const help = make('div', 'form-text compete-settings__help');
        help.id = `${input.id}-help`;
        help.textContent = texts.help;
        input.setAttribute('aria-describedby', help.id);
        row.append(input, label, help);

        return row;
    };

    const build = () => {
        const card = make('section', 'compete-settings');
        card.setAttribute('aria-labelledby', 'compete-settings-title');

        const toggle = make('button', 'btn btn-outline-primary compete-settings__toggle');
        toggle.type = 'button';
        toggle.textContent = context.t('settings_change');
        toggle.setAttribute('aria-controls', 'compete-settings-body');
        toggle.addEventListener('click', () => {
            open = !open;
            draw();
        });

        const body = make('div', 'compete-settings__body');
        body.id = 'compete-settings-body';
        const title = make('h2', 'compete-settings__title');
        title.id = 'compete-settings-title';
        title.textContent = context.t('settings_title');
        const intro = make('p', 'compete-settings__intro');
        intro.textContent = context.t('settings_intro');
        body.append(title, intro, ...SWITCHES.map(switchRow));

        const micBox = make('div', 'compete-settings__mic');
        const micButton = make('button', 'btn btn-outline-primary btn-sm compete-settings__mic-button');
        micButton.type = 'button';
        micButton.addEventListener('click', () => (test === null ? startTest() : stopTest()));
        const level = make('div', 'compete-level');
        level.setAttribute('aria-hidden', 'true');
        const bar = make('span', 'compete-level__bar');
        level.append(bar);
        const note = make('p', 'compete-settings__mic-note');
        note.setAttribute('role', 'status');
        micBox.append(micButton, level, note);
        body.append(micBox);

        card.append(toggle, body);
        element.replaceChildren(card);

        return { card, toggle, body, micButton, level, bar, note };
    };

    const showLevel = (value) => {
        if (parts === null) {
            return;
        }

        const percent = Math.round(Math.max(0, Math.min(1, value)) * 100);
        parts.bar.style.width = `${percent}%`;
    };

    const startTest = () => {
        if (test !== null) {
            return;
        }

        heard = 0;
        measured = false;
        showLevel(0);
        micNote = context.t('settings_mic_listening');
        const handle = mic({
            onLevel: (value) => {
                heard = Math.max(heard, value);
                measured = true;
                showLevel(value);
                draw();
            },
            onEnd: (how) => {
                test = null;

                if (how === 'denied') {
                    micNote = context?.t('settings_mic_denied') ?? '';
                } else if (how === 'failed') {
                    micNote = context?.t('settings_mic_failed') ?? '';
                } else {
                    // Without a level (no AudioContext) the microphone opening is the answer - never "we heard nothing"
                    micNote = !measured || heard >= HEARD_LEVEL ? (context?.t('settings_mic_ok') ?? '') : (context?.t('settings_mic_silent') ?? '');
                }

                draw();
            },
            ...(timers === null ? {} : { timers }),
        });
        // It may have ended already (no getUserMedia at all): its onEnd ran before this line - never keep a dead handle
        test = handle?.isOpen?.() === false ? null : handle;
        draw();
    };

    const stopTest = () => {
        test?.stop();
        test = null;
    };

    // The page hidden or left: the microphone closes, a tap opens it again
    const pageGone = (event) => {
        if (test === null || (event?.type === 'visibilitychange' && element?.ownerDocument?.visibilityState !== 'hidden')) {
            return;
        }

        const handle = test;
        test = null;
        handle.stop();
        micNote = '';
        draw();
    };

    const listenToPage = () => {
        const doc = element?.ownerDocument ?? null;
        const win = doc?.defaultView ?? null;
        doc?.addEventListener?.('visibilitychange', pageGone);
        win?.addEventListener?.('pagehide', pageGone);
        pageListeners = { doc, win };
    };

    const stopListeningToPage = () => {
        pageListeners?.doc?.removeEventListener?.('visibilitychange', pageGone);
        pageListeners?.win?.removeEventListener?.('pagehide', pageGone);
        pageListeners = null;
    };

    const draw = () => {
        if (element === null || parts === null) {
            return;
        }

        // Folded on Get ready too (2026-12-21): the defaults are right for nearly everyone, and four controls more on the
        // most stressful screen only hid "I'm ready"
        const folded = SCREENS.includes(screen);
        parts.toggle.hidden = !folded;
        parts.toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        parts.body.hidden = folded && !open;
        parts.card.classList.toggle('is-folded', folded);
        parts.micButton.textContent = test === null ? context.t('settings_mic_test') : context.t('settings_mic_stop');
        parts.level.hidden = test === null || !measured;
        parts.note.textContent = micNote;
        parts.note.hidden = micNote === '';
    };

    const clear = () => {
        stopTest();
        element?.replaceChildren();
        parts = null;
    };

    return {
        name: 'settings',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            open = false;
            micNote = '';
            listenToPage();
        },

        update(state, { screen: shown }) {
            if (element === null) {
                return;
            }

            const changedScreen = shown !== screen;
            screen = shown;
            const device = typeof context.device === 'function' ? context.device() : null;

            if (!showsSettings(device)) {
                clear();

                return;
            }

            if (parts === null) {
                parts = build();
            }

            // Each screen starts folded every time it comes - a test still listening closes with it
            if (changedScreen) {
                open = false;
                stopTest();
            }

            draw();
        },

        unmount() {
            clear();
            stopListeningToPage();
            element = null;
            context = null;
            screen = null;
            open = false;
        },
    };
}

export default register(createSettingsPanel());
