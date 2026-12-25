import { Controller } from '@hotwired/stimulus';
import { sayNothingFound } from '../nothing_found.js';
import { foldSearchText } from '../search_fold.js';

// The organizations directory's filter box (docs/features/organizations/README.md "Directory"): every typed word must be
// in an item's `data-search` (folded on the server with |search_fold - name, short name, region, country in the page's
// language and in English); the browser folds only what was typed (assets/search_fold.js), like the events page's
// country sheet. Without JavaScript the box stays hidden and the whole list shows.
export default class extends Controller {
    static targets = ['input', 'item', 'empty', 'box'];

    connect() {
        if (this.hasBoxTarget) {
            this.boxTarget.hidden = false;
        }

        this.filter();
    }

    filter() {
        const typed = this.hasInputTarget ? this.inputTarget.value.trim() : '';
        const tokens = foldSearchText(typed).split(' ').filter((token) => token !== '');
        let shown = 0;

        this.itemTargets.forEach((item) => {
            const text = item.dataset.search ?? '';
            const show = tokens.every((token) => text.includes(token));
            item.hidden = !show;
            shown += show ? 1 : 0;
        });

        if (this.hasEmptyTarget) {
            sayNothingFound(this.emptyTarget, { query: typed });
            this.emptyTarget.hidden = shown > 0;
        }
    }

    clear(event) {
        if (!this.hasInputTarget || this.inputTarget.value === '') {
            return;
        }

        event.preventDefault();
        this.inputTarget.value = '';
        this.filter();
    }
}
