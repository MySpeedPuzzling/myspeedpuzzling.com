import { Controller } from '@hotwired/stimulus';

/**
 * Puzzled 2026: "Quick guess" before the pieces of the year (templates/puzzled/slides/_pieces.html.twig). Three "about"
 * answers; the right one grows, the number counts up (the story controller, on `puzzled:resolved`) and pieces rain to
 * the floor. Any answer resolves the waiting slide, and its line says how the choice relates to the truth - written by
 * the server on each option (`data-message`, StoryPlan::guess() feedback): "Spot on!", "Even more than that!",
 * "A little less than that!" - never a fail.
 *
 * Next without an answer (`puzzled:resolve` from the story) reveals the true number with the neutral line the reveal
 * already carries.
 */
export default class extends Controller {
    static targets = ['option', 'message', 'rain'];

    connect() {
        this.answered = false;
        this.timer = null;
        this.line = this.hasMessageTarget ? this.messageTarget.textContent : '';
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    // Watch again (`puzzled:reset` from the story): the question as the server drew it, ready to be answered again
    reset() {
        clearTimeout(this.timer);
        this.answered = false;
        delete this.element.dataset.resolving;
        this.element.classList.remove('pz-answered');

        this.optionTargets.forEach((option) => {
            option.classList.remove('pz-right', 'pz-wrong');
            option.removeAttribute('aria-pressed');
        });

        if (this.hasMessageTarget) {
            this.messageTarget.textContent = this.line;
        }

        if (this.hasRainTarget) {
            this.rainTarget.replaceChildren();
        }
    }

    answer(event) {
        this.resolve(event.currentTarget);
    }

    // The story's Next on the unanswered guess
    reveal() {
        this.resolve(null);
    }

    /**
     * @param {null|HTMLElement} chosen the option picked, null = revealed without an answer
     */
    resolve(chosen) {
        if (this.answered) {
            return;
        }

        this.answered = true;
        this.element.dataset.resolving = '1';
        const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        this.optionTargets.forEach((option) => {
            option.classList.add(option.dataset.correct === '1' ? 'pz-right' : 'pz-wrong');
            option.setAttribute('aria-pressed', String(option === chosen));
        });

        this.timer = setTimeout(() => {
            this.element.classList.add('pz-answered');

            // The line is the live region: it gets its words once it is shown, and focus (the options are gone)
            if (this.hasMessageTarget) {
                if (chosen !== null && chosen.dataset.message) {
                    this.messageTarget.textContent = chosen.dataset.message;
                }

                this.messageTarget.focus({ preventScroll: true });
            }

            this.element.dispatchEvent(new CustomEvent('puzzled:resolved', { bubbles: true }));

            if (!reduce) {
                this.rain();
            }
        }, reduce || chosen === null ? 0 : 650);
    }

    rain() {
        if (!this.hasRainTarget) {
            return;
        }

        const colours = ['#ffc857', '#fe696a', '#ffffff', '#42d697', '#a3a7ff'];
        const target = this.rainTarget;
        target.replaceChildren();

        // They fall into the rain box below the text (the stylesheet) and pile up on its floor
        for (let k = 0; k < 34; k++) {
            const piece = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            piece.setAttribute('viewBox', '0 0 100 100');
            piece.setAttribute('aria-hidden', 'true');
            const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
            use.setAttribute('href', '#pz-pc');
            use.setAttribute('fill', colours[k % colours.length]);
            piece.appendChild(use);
            piece.style.left = (Math.random() * 92) + '%';
            piece.style.bottom = (Math.floor(k / 9) * 6 + Math.random() * 3) + 'cqw';
            target.appendChild(piece);

            piece.animate([
                { opacity: 0, transform: `translateY(-70cqw) rotate(${Math.random() * 360}deg)` },
                { opacity: 1, offset: 0.15 },
                { opacity: 1, transform: `translateY(0) rotate(${Math.random() * 80 - 40}deg)` },
            ], { duration: 900 + Math.random() * 500, delay: k * 45, easing: 'cubic-bezier(.4,0,.6,1.3)', fill: 'both' });
        }
    }
}
