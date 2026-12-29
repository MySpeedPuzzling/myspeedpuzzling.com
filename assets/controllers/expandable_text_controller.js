import { Controller } from '@hotwired/stimulus'

/** "Show more" under a text cut to its first lines (.cut-text: collections/_item_comment.html.twig, puzzle-report/_waiting_values.html.twig): there only when something is cut */
export default class extends Controller {
    static targets = ['text', 'toggle']

    connect() {
        // A page from the cache may come back with the comment open: nothing is cut then, and "Show less" stays
        const open = this.toggleTarget.querySelector('details')?.open

        this.toggleTarget.hidden = !open && this.textTarget.scrollHeight <= this.textTarget.clientHeight
    }
}
