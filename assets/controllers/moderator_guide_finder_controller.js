import { Controller } from '@hotwired/stimulus';

/**
 * "Find your situation" on the moderator guide (templates/moderators/guide.html.twig): typing filters the situations by
 * their words (diacritics and case ignored, every typed word must match) and hides groups left empty; following a link
 * - or arriving with one in the address - opens the situation it points to. Without JavaScript the whole list shows
 * and the links still jump to the situations.
 */
export default class extends Controller {
    static targets = ['input', 'item', 'group', 'empty'];

    connect() {
        this.onHashChange = () => this.openFromHash();
        window.addEventListener('hashchange', this.onHashChange);

        if (document.readyState === 'complete') {
            this.openFromHash();
        } else {
            window.addEventListener('load', () => this.openFromHash(), { once: true });
        }
    }

    disconnect() {
        window.removeEventListener('hashchange', this.onHashChange);
    }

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
            group.hidden = group.querySelector('li:not([hidden])') === null;
        });

        this.emptyTarget.hidden = shown > 0;
    }

    open(event) {
        this.openSituation(event.currentTarget.getAttribute('href').slice(1));
    }

    openFromHash() {
        if (window.location.hash.length < 2) {
            return;
        }

        const target = this.openSituation(decodeURIComponent(window.location.hash.slice(1)));
        // The browser jumped before the situation opened and the page settled - jump again
        if (target !== null) {
            requestAnimationFrame(() => target.scrollIntoView());
        }
    }

    openSituation(id) {
        const target = document.getElementById(id);
        if (!(target instanceof HTMLDetailsElement)) {
            return null;
        }
        target.open = true;

        return target;
    }

    fold(text) {
        return text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    }
}
