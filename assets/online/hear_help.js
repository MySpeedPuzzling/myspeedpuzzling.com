/**
 * "?" and "Can't hear?" beside "Ida is talking" (docs/features/online-competitions/venue-parts.md §2 "As built: four short
 * things"): what to try - silent mode first on an iPhone, the volume, Bluetooth headphones - and the test sound
 * (sound_check.js). Server-rendered (templates/compete/_hear_help.html.twig); the buttons that open it carry
 * `data-hear-open` and stand wherever the page says who speaks.
 *
 * - **While puzzling Finished is never covered**: there the help stands at the top, over the picture, at most down to the
 *   button, and the page under it stays alive. Elsewhere it is a sheet from the bottom with the page behind it quiet
 *   (page_quiet.js), like "More options".
 * - **After the test sound** the same question as on Get ready: "I hear it" closes the help, "I hear nothing" brings back
 *   what to try.
 * - **How long the second screen's button stays**: LINGER_MS after the last word, so it does not come and go with every
 *   pause. In the hosts' row (hosts_voice.js) "?" stands as long as the row says who talks.
 * - **It closes** by its button, a tap beside it, Escape, Android's Back (native_overlay_controller.js closes
 *   `dialog[open]`), the iOS back swipe (the leave guard) - and by itself when the screen changes, so a countdown is
 *   never behind it.
 *
 * No DOM at import (tests/online-ready-todos-harness.mjs).
 */

import { PageQuiet } from './page_quiet.js';
import { paintHearingHelp } from './sound_check.js';

export const LINGER_MS = 10_000;
// Between the help and Finished
const FINISH_GAP_PX = 8;
// So much room left of Finished: the help stands there
const BESIDE_FROM_PX = 240;
const FINISH = '.compete-finish';
const CLOCK = '.compete-clock';

export class HearHelp {
    /**
     * @param {object} options
     * @param {Element} options.root     the page (`.compete`)
     * @param {object} options.sound     TestSound (sound_check.js)
     * @param {function(boolean)} [options.saveHeard]   "I hear it" / "I hear nothing"
     */
    constructor({ root, sound, saveHeard = () => {}, help = undefined, now = () => Date.now() }) {
        this.root = root;
        this.sound = sound;
        this.saveHeard = saveHeard;
        this.now = now;
        this.dialog = root.querySelector('[data-hear-help]');
        this.backdrop = root.querySelector('[data-hear-backdrop]');
        this.guard = root.querySelector('[data-hear-guard]');
        this.pageQuiet = new PageQuiet();
        this.screen = null;
        this.spokeAt = null;
        this.openedBy = null;

        if (this.dialog === null) {
            return;
        }

        this.steps = [...this.dialog.querySelectorAll('[data-sound-step]')];
        this.onClick = (event) => this.click(event);
        this.onClose = () => this.closed();
        this.onKey = (event) => this.key(event);
        this.onGuard = () => this.closeHelp();
        root.addEventListener('click', this.onClick);
        this.dialog.addEventListener('close', this.onClose);
        this.guard?.addEventListener('native-leave-guard:back', this.onGuard);
        paintHearingHelp(this.dialog, help);
    }

    close() {
        if (this.dialog === null) {
            return;
        }

        this.closeHelp();
        this.sound.stop();
        this.root.removeEventListener('click', this.onClick);
        this.dialog.removeEventListener('close', this.onClose);
        this.guard?.removeEventListener('native-leave-guard:back', this.onGuard);
    }

    /**
     * On every render.
     *
     * @param {string} screen      the screen shown
     * @param {boolean} speaking   a host's voice plays on this page now
     */
    update(screen, speaking) {
        if (this.dialog === null) {
            return;
        }

        if (speaking) {
            this.spokeAt = this.now();
        }

        const offered = this.spokeAt !== null && this.now() - this.spokeAt < LINGER_MS;
        const mark = offered ? '1' : '0';

        if (this.root.dataset.cantHear !== mark) {
            this.root.dataset.cantHear = mark;
        }

        if (screen !== this.screen) {
            this.screen = screen;
            this.closeHelp();
        }
    }

    isOpen() {
        return this.dialog?.hasAttribute('open') === true;
    }

    /** The test sound is over (TestSound `done`) */
    played() {
        if (this.isOpen()) {
            this.step('question');
            this.focus(this.dialog.querySelector('[data-hear-answer="yes"]'));
        }
    }

    // ---- internals

    click(event) {
        const target = event.target;

        if (target?.closest?.('[data-hear-open]')) {
            this.open(target.closest('[data-hear-open]'));
        } else if (target?.closest?.('[data-hear-play]')) {
            this.step('playing');
            this.sound.play();
        } else if (target?.closest?.('[data-hear-answer]')) {
            this.answer(target.closest('[data-hear-answer]').dataset.hearAnswer === 'yes');
        } else if (target?.closest?.('[data-hear-close]') || target === this.backdrop) {
            this.closeHelp();
        }
    }

    /** 'help' (what to try) | 'playing' | 'question' */
    step(name) {
        for (const step of this.steps) {
            step.hidden = step.dataset.soundStep !== name;
        }
    }

    /** The button under the tips: "Play a test sound", after "I hear nothing" "Try again" */
    again(on) {
        for (const [part, hidden] of [['[data-hear-first]', on], ['[data-hear-again]', !on]]) {
            const words = this.dialog.querySelector(part);

            if (words !== null) {
                words.hidden = hidden;
            }
        }
    }

    answer(heard) {
        this.saveHeard(heard);

        if (heard) {
            this.closeHelp();
        } else {
            // Nobody is told, so nothing is promised: the same three things to try, and the sound once more
            this.again(true);
            this.step('help');
            this.focus(this.dialog.querySelector('[data-hear-title]'));
        }
    }

    open(button) {
        if (this.isOpen()) {
            return;
        }

        const overPicture = this.screen === 'running';
        this.openedBy = button;
        this.again(false);
        this.step('help');
        this.dialog.dataset.place = overPicture ? 'top' : 'sheet';
        this.dialog.style.maxHeight = '';
        this.dialog.style.removeProperty('--compete-hear-room');

        if (overPicture) {
            this.keepClearOfFinish();
        }

        if (typeof this.dialog.show === 'function') {
            this.dialog.show();
        } else {
            this.dialog.setAttribute('open', '');
        }

        this.backdrop.hidden = overPicture;
        this.toggled();
        this.guard?.setAttribute('data-native-leave-guard-held-value', 'true');
        this.root.ownerDocument.addEventListener('keydown', this.onKey);

        if (!overPicture) {
            this.pageQuiet.on(this.dialog, this.backdrop);
        }

        this.focus(this.dialog.querySelector('[data-hear-title]'));
    }

    /** Under the picture: the help ends above the clock and Finished. Beside it (a phone on its side, a computer): left of them */
    keepClearOfFinish() {
        const running = this.root.querySelector('[data-compete-screen="running"]');
        const finish = running?.querySelector(FINISH)?.getBoundingClientRect?.();

        if (finish === undefined || finish.height === 0) {
            return;
        }

        // Beside first: a phone on its side has the picture there, and more height than above the button
        if (finish.left >= BESIDE_FROM_PX) {
            this.dialog.style.setProperty('--compete-hear-room', `${Math.round(finish.left - FINISH_GAP_PX)}px`);
        } else {
            const clock = running.querySelector(CLOCK)?.getBoundingClientRect?.();
            const top = clock !== undefined && clock.height > 0 ? Math.min(clock.top, finish.top) : finish.top;
            this.dialog.style.maxHeight = `${Math.round(top - FINISH_GAP_PX)}px`;
        }
    }

    closeHelp() {
        if (!this.isOpen()) {
            return;
        }

        if (typeof this.dialog.close === 'function' && this.dialog.open === true) {
            // Fires `close` → closed()
            this.dialog.close();
        } else {
            this.dialog.removeAttribute('open');
            this.closed();
        }
    }

    closed() {
        this.sound.stop();
        this.backdrop.hidden = true;
        this.guard?.setAttribute('data-native-leave-guard-held-value', 'false');
        this.root.ownerDocument.removeEventListener('keydown', this.onKey);
        this.pageQuiet.off();
        const back = this.openedBy;
        this.openedBy = null;
        this.focus(back);
    }

    key(event) {
        if (event.key !== 'Escape' || event.defaultPrevented) {
            return;
        }

        const open = [...this.root.ownerDocument.querySelectorAll('dialog[open]')];

        // Only when nothing stands over it
        if (open[open.length - 1] === this.dialog) {
            event.preventDefault();
            this.closeHelp();
        }
    }

    /** An older WebView has no toggle event of the dialog's own (native_overlay_controller.js listens for it) */
    toggled() {
        this.dialog.dispatchEvent(new (this.root.ownerDocument.defaultView?.Event ?? Event)('toggle'));
    }

    focus(node) {
        try {
            node?.focus?.({ preventScroll: true });
        } catch (e) {
            // Only where it shows
        }
    }
}
