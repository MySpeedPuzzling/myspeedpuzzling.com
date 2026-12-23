import { Controller } from '@hotwired/stimulus'

/*
 * A short comment on an offer's card (templates/marketplace/_offer_comment.html.twig). Where cards stand side by side the
 * stylesheet keeps it on one line; when it does not fit, "Show more" follows it, and opening it may make the card taller.
 * On a phone nothing is cut, so no link appears.
 */
/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = { more: String, less: String }

    connect() {
        this.observer = new ResizeObserver(() => this.measure())
        this.observer.observe(this.element)
        // A web font that arrives later changes the text's width, not the line's
        document.fonts?.ready.then(() => this.measure())
    }

    disconnect() {
        this.observer?.disconnect()
        this.observer = null
    }

    measure() {
        if (!this.observer || !this.element.classList.contains('offer-comment-line')) {
            return
        }

        // Without the link: with it there is less room, and a comment that fits would never lose it again
        if (this.link) {
            this.link.hidden = true
        }

        // Its own width against the line's, in fractions of a pixel: half a pixel too much already draws the "…", and
        // scrollWidth rounds it away
        const text = this.element.querySelector('q')
        text.style.flex = 'none'
        const isCut = text.getBoundingClientRect().width > this.element.getBoundingClientRect().width
        text.style.flex = ''

        if (isCut && !this.link) {
            this.addLink()
        }

        if (this.link) {
            this.link.hidden = !isCut
        }
    }

    get link() {
        return this.element.querySelector('a')
    }

    addLink() {
        const link = document.createElement('a')
        link.href = '#'
        link.className = 'text-primary'
        link.textContent = this.moreValue
        link.addEventListener('click', event => this.toggle(event))
        this.element.append(' ', link)
    }

    toggle(event) {
        event.preventDefault()
        const isLine = this.element.classList.toggle('offer-comment-line')
        this.link.textContent = isLine ? this.moreValue : this.lessValue
    }
}
