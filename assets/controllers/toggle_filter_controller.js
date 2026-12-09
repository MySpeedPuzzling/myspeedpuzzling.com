import { Controller } from '@hotwired/stimulus';
import { pageScrollY, scrollPageTo } from '../page_scroller.js';
import { visit } from '@hotwired/turbo';

export default class extends Controller {
    static targets = ["checkbox"];

    update() {
        // Save the current scroll position
        const scrollPosition = pageScrollY();

        const url = this.checkboxTarget.dataset.toggleFilterUrl;

        visit(url);

        document.addEventListener(
            'turbo:load',
            () => {
                scrollPageTo(scrollPosition);
            },
            { once: true } // Ensure the event listener is only triggered once
        );
    }
}
