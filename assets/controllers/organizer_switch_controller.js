/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * One of several parts of a page at a time (a league's table per division): the n-th `button` shows the n-th `panel`.
 * Without JavaScript all of them stand under each other.
 */
export default class extends Controller {
    static targets = ['button', 'panel'];

    show({ currentTarget }) {
        const chosen = this.buttonTargets.indexOf(currentTarget);

        this.buttonTargets.forEach((button, index) => button.setAttribute('aria-pressed', String(index === chosen)));
        this.panelTargets.forEach((panel, index) => { panel.style.display = index === chosen ? '' : 'none'; });
    }
}
