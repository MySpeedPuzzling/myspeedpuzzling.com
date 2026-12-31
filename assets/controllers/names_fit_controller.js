import { Controller } from '@hotwired/stimulus';

/**
 * Names on at most two lines (templates/stopwatch_people/_with.html.twig). The server says the same thing in ready texts, from all
 * the names to the first one "and 5 more"; the first that fits is shown. One long name alone takes the lines it needs. With large
 * letters there are more lines (--names-lines).
 *
 * Measured again when the width or the letters change (a turned phone, a fold that opens, the web font).
 */
export default class extends Controller {
    static values = { texts: Array };

    connect() {
        this.measured = '';
        this.observer = new ResizeObserver(() => this.fit());
        this.observer.observe(this.element);
        document.fonts?.ready.then(() => {
            if (!this.element.isConnected) return;
            this.measured = '';
            this.fit();
        });
        this.fit();
    }

    disconnect() {
        this.observer.disconnect();
    }

    fit() {
        const style = getComputedStyle(this.element);
        const lines = parseInt(style.getPropertyValue('--names-lines'), 10) || 2;
        const measured = `${this.element.clientWidth} ${style.lineHeight} ${document.documentElement.style.getPropertyValue('--letters')}`;

        // Closed in a fold there is nothing to measure; our own change of the text comes back here too
        if (this.element.clientWidth === 0 || measured === this.measured) return;

        this.measured = measured;
        this.element.classList.remove('is-fitted');
        // One line as it is drawn: in the apps the words are larger than the style says
        this.element.textContent = 'x';
        const line = this.element.scrollHeight;

        for (const text of this.textsValue) {
            this.element.textContent = text;
            if (this.element.scrollHeight <= line * lines + 2) break;
        }

        this.element.classList.add('is-fitted');
    }
}
