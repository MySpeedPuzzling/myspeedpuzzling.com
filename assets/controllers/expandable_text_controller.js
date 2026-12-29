import { Controller } from '@hotwired/stimulus'

const TEXTS = '[data-controller~="expandable-text"]'

const measured = new WeakSet()
let observer = null

// All texts in one go: first every height is read, then the toggles change. One after the other, each reading laid the
// whole page out again after the change before it: Back to a very long list of open rows took 20 seconds
const measure = (elements) => {
    elements
        .map((element) => [element.querySelector('[data-expandable-text-target="text"]'), element.querySelector('[data-expandable-text-target="toggle"]')])
        .filter(([text, toggle]) => text !== null && toggle !== null)
        // A page from the cache may come back with the text open: nothing is cut then, and "Show less" stays
        .map(([text, toggle]) => [toggle, toggle.querySelector('details')?.open !== true && text.scrollHeight <= text.clientHeight])
        .forEach(([toggle, whole]) => {
            if (toggle.hidden !== whole) {
                toggle.hidden = whole
            }
        })
}

/** "Show more" under a text cut to its first lines (.cut-text: collections/_item_comment.html.twig, puzzle-report/_waiting_values.html.twig): there only when something is cut */
export default class extends Controller {
    static targets = ['text']

    connect() {
        // The first text of a page measures all of them, in the same turn: right after it Back puts the page where it was
        // scrolled, and every toggle that went later moved the rows away from there
        if (!measured.has(this.element)) {
            const all = [...document.querySelectorAll(TEXTS)].filter((element) => !measured.has(element))
            all.forEach((element) => measured.add(element))
            measure(all)
        }

        // Again when the text gets another size: a window's content connects before the window shows and has no height yet, a
        // row waits behind "Show more", a phone is turned
        observer ??= new ResizeObserver((entries) => measure(entries.map(({ target }) => target.closest(TEXTS)).filter((element) => element !== null)))
        this.observed = this.textTarget
        observer.observe(this.observed)
    }

    disconnect() {
        observer.unobserve(this.observed)
    }
}
