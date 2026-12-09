import { Controller } from '@hotwired/stimulus';

/**
 * Puzzled 2026: the story engine (docs/features/puzzled-2026.md "The story page", templates/puzzled/story.html.twig).
 * Registered by its own entry (assets/puzzled_story.js) - the site's bundle never sees it.
 *
 * - progress bars, one per slide; a slide plays for `duration` seconds, then the next one comes;
 * - tap the left 30 % = back, the rest = next; hold = pause; horizontal swipe; keys ← / → / Space; the arrows beside
 *   the frame on desktop; a visible Pause/Play button (WCAG 2.2.2);
 * - a waiting slide (`data-wait`: the guess, the last piece) stops the timer until its own controller reports
 *   `puzzled:resolved`. Next on it (tap, swipe, →, the arrow) never skips its payoff: the first Next asks the slide to
 *   resolve itself (`puzzled:resolve` - the guess shows the true number, the last piece snaps in and reveals the
 *   personality), only the next one moves on. A resolved slide stays resolved when you come back - only Watch again
 *   plays it again (`puzzled:reset`);
 * - pause: the Pause/Play button (and Space) pauses until Play, across slides; a hold pauses only while held and its
 *   release never resumes a story paused with the button; a hidden tab pauses and resumes the same way;
 * - focus never stays inside a slide that turns inert: it moves to the new slide;
 * - numbers count up (`data-count`) - the server already wrote the final number, so without JavaScript or with reduced
 *   motion it simply stays;
 * - pictures of later slides carry `data-src` / `data-href`: the current and the next slide's are loaded while the
 *   current one plays, nothing earlier;
 * - `prefers-reduced-motion`: every slide finished and still (the stylesheet), no auto-advance.
 *
 * Never touches the history (no pushState, no hash): Back closes the story - in the apps the shell's modal, on the web
 * the previous page.
 */
export default class extends Controller {
    static targets = ['frame', 'slide', 'bar', 'status', 'pause', 'prev', 'next'];

    static values = {
        duration: { type: Number, default: 6.5 },
        // "Slide %current% of %total%" with the placeholders as written
        statusText: String,
        pauseLabel: String,
        playLabel: String,
    };

    connect() {
        this.reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        this.current = -1;
        this.paused = false;
        // Why the story is paused: 'button' (Pause/Play, Space) - only Play resumes; 'hold' / 'hidden' - resumed by
        // the release / the tab coming back, never over a button pause
        this.pauseReason = null;
        this.holdTimer = null;
        this.held = false;
        this.down = null;

        this.onKey = this.onKey.bind(this);
        this.onVisibility = this.onVisibility.bind(this);
        document.addEventListener('keydown', this.onKey);
        document.addEventListener('visibilitychange', this.onVisibility);

        this.frameTarget.classList.add('pz-ready');
        this.show(0);
    }

    disconnect() {
        document.removeEventListener('keydown', this.onKey);
        document.removeEventListener('visibilitychange', this.onVisibility);
        clearTimeout(this.holdTimer);
    }

    next() {
        const slide = this.slideTargets[this.current];

        // An unresolved waiting slide resolves first - its payoff is never skipped
        if (slide && slide.hasAttribute('data-wait') && slide.dataset.resolved !== '1' && slide.dataset.resolving !== '1') {
            slide.dataset.resolving = '1';
            slide.dispatchEvent(new CustomEvent('puzzled:resolve'));

            return;
        }

        this.show(this.current + 1);
    }

    prev() {
        this.show(this.current - 1);
    }

    // Watch again: the games are played again too (Jan 2026-12-09: the guess remembered the answer) - every waiting
    // slide forgets that it was resolved and its own controller puts it back as the server drew it (`puzzled:reset`)
    replay() {
        this.slideTargets.forEach((slide) => {
            if (!slide.hasAttribute('data-wait')) {
                return;
            }

            delete slide.dataset.resolved;
            delete slide.dataset.resolving;
            slide.dispatchEvent(new CustomEvent('puzzled:reset'));
        });

        this.show(0);
    }

    togglePause() {
        this.setPause(!this.paused, 'button');
    }

    show(index) {
        const slides = this.slideTargets;
        const i = Math.max(0, Math.min(slides.length - 1, index));

        if (i === this.current) {
            return;
        }

        const first = this.current === -1;
        this.current = i;
        const slide = slides[i];
        const active = document.activeElement;
        const focusWasInside = active instanceof Element && slides.some((other, j) => j !== i && other.contains(active));

        slides.forEach((other, j) => {
            if (j !== i) {
                other.classList.remove('pz-on');
                other.inert = true;
                other.setAttribute('aria-hidden', 'true');
            }
        });

        slide.inert = false;
        slide.removeAttribute('aria-hidden');

        if (focusWasInside) {
            slide.focus({ preventScroll: true });
        }

        // The first slide is already playing from the server's markup (`pz-on`): never restart it, no blink
        if (!(first && slide.classList.contains('pz-on'))) {
            slide.classList.remove('pz-on');
            void slide.offsetWidth;
            slide.classList.add('pz-on');
        }

        this.element.dataset.current = slide.dataset.slide || '';
        this.frameTarget.classList.toggle('pz-ink-on', slide.classList.contains('pz-ink'));
        this.element.style.setProperty('--pz-g1', slide.dataset.g1 || '#fe696a');
        this.element.style.setProperty('--pz-g2', slide.dataset.g2 || '#4e54c8');

        slide.querySelectorAll('[data-count]').forEach((element) => {
            if (!element.closest('.pz-reveal') || slide.classList.contains('pz-answered')) {
                this.countUp(element);
            }
        });

        this.load(slide);
        if (slides[i + 1]) {
            this.load(slides[i + 1]);
        }

        this.restartBar(i, this.isWaiting(slide) ? 0 : this.durationValue);

        if (this.hasStatusTarget && this.statusTextValue) {
            this.statusTarget.textContent = this.statusTextValue
                .replace('%current%', String(i + 1))
                .replace('%total%', String(slides.length));
        }

        if (this.hasPrevTarget) {
            this.prevTarget.disabled = i === 0;
        }
        if (this.hasNextTarget) {
            this.nextTarget.disabled = i === slides.length - 1;
        }

        this.dispatch('shown', { detail: { slide: slide.dataset.slide, index: i } });
    }

    // A waiting slide's own controller (guess, last piece) is done: the timer runs again
    resolved(event) {
        const slide = event.target.closest('[data-puzzled-story-target~="slide"]');

        if (!slide) {
            return;
        }

        slide.dataset.resolved = '1';

        if (this.slideTargets.indexOf(slide) === this.current) {
            slide.querySelectorAll('.pz-reveal [data-count]').forEach((element) => this.countUp(element));
            this.restartBar(this.current, this.durationValue);
        }
    }

    barEnded(event) {
        const bar = this.barTargets[this.current];

        if (!bar || !bar.contains(event.target) || this.paused) {
            return;
        }

        if (this.current < this.slideTargets.length - 1) {
            this.next();
        }
    }

    pointerDown(event) {
        if (this.isControl(event.target) || event.button > 0) {
            this.down = null;

            return;
        }

        this.down = { x: event.clientX, y: event.clientY };
        this.held = false;
        clearTimeout(this.holdTimer);
        this.holdTimer = setTimeout(() => {
            this.held = true;

            if (!this.paused) {
                this.setPause(true, 'hold');
            }
        }, 220);
    }

    pointerUp(event) {
        clearTimeout(this.holdTimer);

        if (this.down === null || this.isControl(event.target)) {
            return;
        }

        const down = this.down;
        this.down = null;

        if (this.held) {
            this.endHold();

            return;
        }

        const dx = event.clientX - down.x;
        const dy = event.clientY - down.y;

        if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) {
            if (dx < 0) {
                this.next();
            } else {
                this.prev();
            }

            return;
        }

        if (Math.abs(dx) + Math.abs(dy) > 24) {
            return;
        }

        const rect = this.frameTarget.getBoundingClientRect();

        if (event.clientX - rect.left < rect.width * 0.3) {
            this.prev();
        } else {
            this.next();
        }
    }

    pointerCancel() {
        clearTimeout(this.holdTimer);
        this.down = null;

        if (this.held) {
            this.endHold();
        }
    }

    // A hold ends: it resumes only what the hold itself paused - never a story paused with the button
    endHold() {
        this.held = false;

        if (this.paused && this.pauseReason === 'hold') {
            this.setPause(false);
        }
    }

    onKey(event) {
        if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }

        const onControl = event.target instanceof Element && event.target.closest('button, a, input, textarea, select');

        // A radio group (the share step's card styles) moves its choice with the arrow keys - not the story
        if ((event.key === 'ArrowRight' || event.key === 'ArrowLeft') && event.target instanceof Element && event.target.closest('input[type=radio], [role=radiogroup]')) {
            return;
        }

        if (event.key === 'ArrowRight') {
            event.preventDefault();
            this.next();
        } else if (event.key === 'ArrowLeft') {
            event.preventDefault();
            this.prev();
        } else if (event.key === ' ' && !onControl) {
            event.preventDefault();
            this.togglePause();
        }
    }

    onVisibility() {
        if (document.hidden && !this.paused) {
            this.setPause(true, 'hidden');
        } else if (!document.hidden && this.paused && this.pauseReason === 'hidden') {
            this.setPause(false);
        }
    }

    /**
     * @param {boolean} paused
     * @param {null|'button'|'hold'|'hidden'} reason why it pauses (ignored when it plays)
     */
    setPause(paused, reason = null) {
        this.paused = paused;
        this.pauseReason = paused ? reason : null;
        this.frameTarget.classList.toggle('pz-paused', paused);

        if (this.hasPauseTarget) {
            this.pauseTarget.setAttribute('aria-pressed', String(paused));
            this.pauseTarget.setAttribute('aria-label', paused ? this.playLabelValue : this.pauseLabelValue);
        }
    }

    restartBar(index, duration) {
        this.barTargets.forEach((bar, j) => {
            bar.classList.toggle('pz-done', j < index);
            bar.classList.remove('pz-run');
        });

        const bar = this.barTargets[index];

        if (!bar) {
            return;
        }

        // Reduced motion: no auto-advance - the bar shows where you are
        if (this.reduce) {
            bar.classList.add('pz-done');

            return;
        }

        if (duration > 0) {
            bar.style.setProperty('--dur', duration + 's');
            void bar.offsetWidth;
            bar.classList.add('pz-run');
        }
    }

    isWaiting(slide) {
        return slide.hasAttribute('data-wait') && slide.dataset.resolved !== '1';
    }

    isControl(target) {
        return target instanceof Element && target.closest('button, a, [data-pz-no-tap]') !== null;
    }

    load(slide) {
        slide.querySelectorAll('[data-src]').forEach((element) => {
            element.setAttribute('src', element.dataset.src);
            element.removeAttribute('data-src');
        });
        slide.querySelectorAll('[data-href]').forEach((element) => {
            element.setAttribute('href', element.dataset.href);
            element.removeAttribute('data-href');
        });
    }

    countUp(element) {
        const to = Number(element.dataset.count);
        const intl = new Intl.NumberFormat(document.documentElement.lang || undefined);
        // The figure macro's grouping: a narrow or thin space (fr) becomes a no-break space, widened by the CSS
        const format = { format: (value) => intl.format(value).replace(/[\u202F\u2009]/g, '\u00A0') };

        if (this.reduce || !Number.isFinite(to)) {
            return;
        }

        const duration = 1800;
        let start = null;
        const step = (now) => {
            start ??= now;
            const progress = Math.max(0, Math.min(1, (now - start) / duration));
            const eased = 1 - Math.pow(1 - progress, 4);
            element.textContent = format.format(Math.round(to * eased));

            if (progress < 1 && element.isConnected) {
                requestAnimationFrame(step);
            }
        };

        element.textContent = format.format(0);
        requestAnimationFrame(step);
    }
}
