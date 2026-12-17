/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * A preview with its own "Create" button under the answers it was made of (templates/event_wizard/series_dates.html.twig):
 * once an answer (the form `answers`) is another one, the button would create something the answers no longer say, so what
 * is marked `fresh` makes way for what is marked `stale` - until the answers are the previewed ones again. Without
 * JavaScript the button creates what the preview shows. The league wizard's nights: league_places_controller.js.
 * The preview is then made again with the new answers, and what was changed by hand on it goes along (`keep`, the query key
 * `kept`): a typed name, a tick that is not the proposed one, a day's own rounds - for every `item`, by its day.
 *
 *   <div data-controller="stale-preview" data-action="input->stale-preview#check change->stale-preview#check click->stale-preview#checkSoon formdata->stale-preview#keep">
 */
export default class extends Controller {
    static targets = ['answers', 'fresh', 'stale', 'item'];

    // Kept on the element: Back brings the page from Turbo's cache with the changed answers in it
    connect() {
        this.element.dataset.previewed ??= this.answers();
        this.itemTargets.forEach((item) => { item.dataset.previewedRounds ??= JSON.stringify(this.rounds(item)); });
        this.check();
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    answers() {
        this.reading = true;
        const answers = new URLSearchParams(new FormData(this.answersTarget)).toString();
        this.reading = false;

        return answers;
    }

    check() {
        const changed = this.answers() !== this.element.dataset.previewed;
        this.freshTargets.forEach((part) => { part.hidden = changed; });
        this.staleTargets.forEach((part) => { part.hidden = !changed; });
    }

    // A row added or removed by its button
    checkSoon() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.check());
    }

    // The answers are on their way ("formdata" is also what answers() raises)
    keep({ target, formData }) {
        if (target !== this.answersTarget || this.reading) {
            return;
        }

        this.itemTargets.forEach((item) => {
            const day = item.dataset.datesItem;
            const name = item.querySelector('[data-pattern-name]');
            const tick = item.querySelector('[data-proposed]');
            const rounds = this.rounds(item);

            if (name && name.value.trim() !== '' && name.value.trim() !== name.dataset.patternName.trim()) {
                formData.append(`kept[names][${day}]`, name.value.trim());
            }

            if (tick && tick.checked !== (tick.dataset.proposed === '1')) {
                formData.append(`kept[ticks][${day}]`, tick.checked ? '1' : '0');
            }

            if (rounds !== null && (item.hasAttribute('data-own-rounds') || JSON.stringify(rounds) !== item.dataset.previewedRounds)) {
                // None left is an answer too
                if (rounds.length === 0) {
                    formData.append(`kept[rounds][${day}]`, '');
                }

                rounds.forEach((row, index) => Object.entries(row).forEach(([field, value]) => formData.append(`kept[rounds][${day}][${index}][${field}]`, value)));
            }
        });
    }

    rounds(item) {
        const list = item.querySelector('[data-date-rounds] [data-round-rows-target="list"]');

        return list && [...list.querySelectorAll('[data-round-row]')].map((row) => Object.fromEntries([...row.querySelectorAll('[data-field]')].map((field) => [field.dataset.field, field.value])));
    }
}
