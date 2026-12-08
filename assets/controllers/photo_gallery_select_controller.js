import { Controller } from '@hotwired/stimulus';

/*
 * The bulk picker of finishes (docs/features/galleries.md §6.4 `photos_select` / `gallery_pick`,
 * templates/gallery/select.html.twig): each tile's checkbox is a `results[]` value of the form; the sticky bar shows how
 * many are picked and turns its button on from the first one. The form itself does the rest - into the "Add to gallery"
 * modal (`photos_select`, a GET into modal-frame) or straight into the gallery (`gallery_pick`). Without this
 * controller the form works as it is (the bar just counts nothing).
 */
export default class extends Controller {
    static targets = ['checkbox', 'count', 'submit'];

    connect() {
        this.count();
    }

    count() {
        const picked = this.checkboxTargets.filter((checkbox) => checkbox.checked && !checkbox.disabled).length;

        if (this.hasCountTarget) {
            this.countTarget.textContent = String(picked);
        }

        if (this.hasSubmitTarget) {
            this.submitTarget.disabled = picked === 0;
        }

        this.element.classList.toggle('is-selecting', picked > 0);
    }
}
