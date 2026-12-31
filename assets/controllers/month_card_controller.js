/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { renderLetters } from '../result_picture/carousel.js';
import { fonts, load, palette } from '../result_picture/engine.js';
import { onMonthShared } from '../result_picture/joined.js';
import { say } from '../floating_message.js';

/**
 * The month recap's card on Home and the own profile (templates/month_recap/_card.html.twig): the letters of the month out of
 * the player's puzzles once the lazy part is there, and the ×. Whatever does not come is left out - the title and the link
 * are in the page.
 */
export default class extends Controller {
    static targets = ['letters'];

    static values = { month: String, url: String, token: String, hiddenText: String, failedText: String };

    /** Shared in the editor over this page: the card has done its work */
    connect() {
        this.stop = onMonthShared(this.monthValue, () => this.leave());
    }

    disconnect() {
        this.stop();
    }

    /** With the offer to be told of the next month under it (notifications/_quiet_notice_offer.html.twig) */
    leave() {
        document.getElementById('quiet-notice-month_ready')?.remove();
        this.element.remove();
    }

    async lettersTargetConnected(canvas) {
        const { word, pictures, colours } = canvas.dataset;
        const there = (address) => load(address).catch(() => null);
        const [found, ground] = await Promise.all([
            Promise.all(JSON.parse(pictures).map(there)),
            colours ? there(colours) : null,
            fonts(word),
        ]);

        if (!canvas.isConnected) {
            return;
        }

        let colour = getComputedStyle(this.element).color;

        if (ground) {
            const { pale, deep } = palette(ground);
            this.element.style.setProperty('--month-card-ground', pale);
            this.element.style.setProperty('--month-card-ink', deep);
            colour = deep;
        }

        renderLetters(canvas, word, found.filter(Boolean), colour, canvas.clientWidth * Math.min(2, window.devicePixelRatio || 1));
        canvas.classList.add('is-drawn');
    }

    /** The lazy part did not come: the title alone is a whole card */
    without(event) {
        event.preventDefault();
        event.target.remove();
    }

    async hide() {
        const body = new FormData();
        body.append('_token', this.tokenValue);
        this.element.hidden = true;

        try {
            const response = await fetch(this.urlValue, { method: 'POST', body, credentials: 'same-origin' });

            if (!response.ok) {
                throw new Error(`Answered ${response.status}`);
            }

            say(this.hiddenTextValue, 'info');
            this.leave();
        } catch {
            // Not kept, so it would be back on the next page anyway
            this.element.hidden = false;
            say(this.failedTextValue, 'danger');
        }
    }
}
