/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

const plain = text => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

/**
 * Find in a long list of an organiser page: `input` searches the text of each `item` (data-organizer-filter-text, else all
 * of it), one `chip` at a time keeps the items wearing its tag (data-organizer-filter-tags, separated by spaces). `none` is
 * told when nothing is left. While something is typed the element carries `data-typed`: items that stand elsewhere on the
 * page as well can wait for it (CSS). A chip with an id can be linked to ("#id" of the address, or a link of the page
 * through organizer-landing:shown->organizer-filter#choose).
 */
export default class extends Controller {
    static targets = ['input', 'chip', 'item', 'none'];

    connect() {
        const linked = this.chipTargets.find(chip => chip.id !== '' && `#${chip.id}` === window.location.hash);

        if (linked) {
            this.choose({ currentTarget: linked });

            return;
        }

        this.filter();
    }

    choose({ currentTarget }) {
        this.chipTargets.forEach(chip => chip.setAttribute('aria-pressed', String(chip === currentTarget)));
        this.filter();
    }

    // Enter has nothing to send
    keep(event) {
        event.preventDefault();
    }

    filter() {
        const words = plain(this.hasInputTarget ? this.inputTarget.value : '').split(/\s+/).filter(word => word !== '');
        const tag = this.chipTargets.find(chip => chip.getAttribute('aria-pressed') === 'true')?.dataset.organizerFilterTag ?? '';
        let left = 0;

        this.element.toggleAttribute('data-typed', words.length > 0);

        this.itemTargets.forEach(item => {
            const text = plain(item.dataset.organizerFilterText ?? item.textContent);
            const shown = words.every(word => text.includes(word)) && (tag === '' || (item.dataset.organizerFilterTags ?? '').split(' ').includes(tag));

            item.hidden = !shown;
            left += shown ? 1 : 0;
        });

        if (this.hasNoneTarget) {
            this.noneTarget.hidden = left > 0;
        }
    }
}
