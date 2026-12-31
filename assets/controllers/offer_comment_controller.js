import { Controller } from '@hotwired/stimulus'

// _offer-card.scss: from here on the comment is one line that the browser cuts. Below it nothing is cut
const ONE_LINE = '(min-width: 768px)'

const comments = new Map()
let observer = null

// All comments in one go: every change that measuring needs, then every width is read, then the links change. One after the
// other, each reading made the browser work out the styles and places of the whole page again, for every card of the list
const measure = (controllers) => {
    // An opened comment is no line: its "Show less" stays
    const lines = controllers.filter(({ element }) => element.classList.contains('offer-comment-line'))

    // Without the link: with it there is less room, and a comment that fits would never lose it again
    lines.filter(({ link }) => link && !link.hidden).forEach(({ link }) => { link.hidden = true })

    if (!window.matchMedia(ONE_LINE).matches) {
        return
    }

    const texts = lines.map(({ element }) => element.querySelector('q'))
    texts.forEach(text => { text.style.flex = 'none' })

    // Its own width against the line's, in fractions of a pixel: half a pixel too much already draws the "…", and
    // scrollWidth rounds it away
    const cut = lines.map(({ element }, at) => texts[at].getBoundingClientRect().width > element.getBoundingClientRect().width)

    texts.forEach(text => { text.style.flex = '' })
    lines.filter((line, at) => cut[at]).forEach(line => line.showLink())
}

/*
 * A short comment on an offer's card (templates/marketplace/_offer_comment.html.twig). Where cards stand side by side the
 * stylesheet keeps it on one line; when it does not fit, "Show more" follows it, and opening it may make the card taller.
 * On a phone nothing is cut: no link, and nothing is measured.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = { more: String, less: String }

    connect() {
        if (observer === null) {
            // It tells of all cards that came together at once, and again when their width changes
            observer = new ResizeObserver(entries => measure(entries.map(({ target }) => comments.get(target)).filter(Boolean)))
            // A web font that arrives later changes the text's width, not the line's
            document.fonts?.addEventListener('loadingdone', () => measure([...comments.values()]))
        }

        comments.set(this.element, this)
        observer.observe(this.element)
    }

    disconnect() {
        observer.unobserve(this.element)
        comments.delete(this.element)
    }

    get link() {
        return this.element.querySelector('a')
    }

    showLink() {
        if (this.link) {
            this.link.hidden = false

            return
        }

        const link = document.createElement('a')
        link.href = '#'
        link.textContent = this.moreValue
        link.dataset.action = 'offer-comment#toggle'
        this.element.append(' ', link)
    }

    toggle(event) {
        event.preventDefault()
        const isLine = this.element.classList.toggle('offer-comment-line')
        this.link.textContent = isLine ? this.moreValue : this.lessValue
    }
}
