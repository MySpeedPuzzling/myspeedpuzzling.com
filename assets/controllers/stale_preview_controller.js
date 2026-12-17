/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * A preview with its own "Create" button under the answers it was made of (templates/event_wizard/series_dates.html.twig):
 * once an answer (the form `answers`) is another one, the button would create something the answers no longer say, so what
 * is marked `fresh` makes way for what is marked `stale` - until the answers are the previewed ones again. Without
 * JavaScript the button creates what the preview shows. The league wizard's nights: league_places_controller.js.
 *
 *   <div data-controller="stale-preview" data-action="input->stale-preview#check change->stale-preview#check click->stale-preview#checkSoon">
 */
export default class extends Controller {
    static targets = ['answers', 'fresh', 'stale'];

    // Kept on the element: Back brings the page from Turbo's cache with the changed answers in it
    connect() {
        this.element.dataset.previewed ??= this.answers();
        this.check();
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    answers() {
        return new URLSearchParams(new FormData(this.answersTarget)).toString();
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
}
