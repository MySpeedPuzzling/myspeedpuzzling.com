/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Puzzled 2026: "Quick guess" before the pieces of the year (templates/puzzled/slides/_pieces.html.twig). Three "about"
 * answers; the right one grows, the number counts up (the story controller, on `puzzled:resolved`) and pieces rain to
 * the floor. Any answer resolves the waiting slide - wrong is "Close!", never a fail.
 */
export default class extends Controller {
    static targets = ['option', 'message', 'rain'];

    static values = {
        rightText: String,
        closeText: String,
    };

    answer(event) {
        if (this.element.classList.contains('pz-answered') || this.answered) {
            return;
        }

        this.answered = true;
        const chosen = event.currentTarget;
        const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        this.optionTargets.forEach((option) => {
            option.classList.add(option.dataset.correct === '1' ? 'pz-right' : 'pz-wrong');
            option.setAttribute('aria-pressed', String(option === chosen));
        });

        if (this.hasMessageTarget) {
            this.messageTarget.textContent = chosen.dataset.correct === '1' ? this.rightTextValue : this.closeTextValue;
        }

        setTimeout(() => {
            this.element.classList.add('pz-answered');
            this.element.dispatchEvent(new CustomEvent('puzzled:resolved', { bubbles: true }));

            if (!reduce) {
                this.rain();
            }
        }, reduce ? 0 : 650);
    }

    rain() {
        if (!this.hasRainTarget) {
            return;
        }

        const colours = ['#ffc857', '#fe696a', '#ffffff', '#42d697', '#a3a7ff'];
        const target = this.rainTarget;
        target.replaceChildren();

        for (let k = 0; k < 34; k++) {
            const piece = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            piece.setAttribute('viewBox', '0 0 100 100');
            piece.setAttribute('aria-hidden', 'true');
            const use = document.createElementNS('http://www.w3.org/2000/svg', 'use');
            use.setAttribute('href', '#pz-pc');
            use.setAttribute('fill', colours[k % colours.length]);
            piece.appendChild(use);
            piece.style.left = (Math.random() * 92) + 'cqw';
            piece.style.top = '0';
            target.appendChild(piece);

            const endY = 48 - (Math.floor(k / 9) * 7) - Math.random() * 4;
            piece.animate([
                { opacity: 1, transform: `translateY(-90cqw) rotate(${Math.random() * 360}deg)` },
                { opacity: 1, transform: `translateY(${endY}cqw) rotate(${Math.random() * 80 - 40}deg)` },
            ], { duration: 900 + Math.random() * 500, delay: k * 45, easing: 'cubic-bezier(.4,0,.6,1.3)', fill: 'both' });
        }
    }
}
