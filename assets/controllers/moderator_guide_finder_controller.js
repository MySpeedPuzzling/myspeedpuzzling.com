import { Controller } from '@hotwired/stimulus';

/**
 * "Find your situation" on the moderator guide (templates/moderators/guide.html.twig): typing filters the situations by
 * their words (diacritics and case ignored, every typed word must match), hides groups left empty and opens the others, on a
 * phone they are folds (_fold.html.twig). The situation a link points to is opened by fold_controller.js. Without JavaScript
 * the whole list is there and the links still jump.
 */
export default class extends Controller {
    static targets = ['input', 'item', 'group', 'empty'];

    filter() {
        const words = this.fold(this.inputTarget.value).split(/\s+/).filter(Boolean);
        let shown = 0;

        this.itemTargets.forEach((item) => {
            const text = this.fold(item.textContent + ' ' + (item.dataset.keywords || ''));
            const match = words.every((word) => text.includes(word));
            item.hidden = !match;
            if (match) {
                shown++;
            }
        });

        this.groupTargets.forEach((group) => {
            const matching = group.querySelectorAll('li:not([hidden])').length;
            group.hidden = matching === 0;
            group.open = words.length > 0 && matching > 0;
            group.querySelector('[data-moderator-guide-finder-target="count"]').textContent = matching;
        });

        this.emptyTarget.hidden = shown > 0;
    }

    fold(text) {
        return text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    }
}
