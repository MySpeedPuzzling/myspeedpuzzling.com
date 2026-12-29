import { Controller } from '@hotwired/stimulus'

const controllers = new WeakMap()
let observer = null

// All of a page's texts in one go: first every height is read, then the toggles change. One after the other, each reading
// laid the whole page out again after the change before it: Back to a very long list of open rows took 20 seconds
const measure = (entries) => {
    const measured = entries.map(({ target }) => controllers.get(target)).filter(Boolean).map((controller) => [controller, controller.isWhole()])

    measured.forEach(([controller, whole]) => controller.toggle(whole))
}

/** "Show more" under a text cut to its first lines (.cut-text: collections/_item_comment.html.twig, puzzle-report/_waiting_values.html.twig): there only when something is cut */
export default class extends Controller {
    static targets = ['text', 'toggle']

    connect() {
        // The observer comes by itself before the first picture of the page, and again when the text gets a size: a window's
        // content connects before the window shows, and then nothing has a height
        observer ??= new ResizeObserver(measure)
        this.observed = this.textTarget
        controllers.set(this.observed, this)
        observer.observe(this.observed)
    }

    disconnect() {
        observer.unobserve(this.observed)
        controllers.delete(this.observed)
    }

    isWhole() {
        // A page from the cache may come back with the text open: nothing is cut then, and "Show less" stays
        const open = this.toggleTarget.querySelector('details')?.open

        return !open && this.textTarget.scrollHeight <= this.textTarget.clientHeight
    }

    toggle(whole) {
        if (this.toggleTarget.hidden !== whole) {
            this.toggleTarget.hidden = whole
        }
    }
}
