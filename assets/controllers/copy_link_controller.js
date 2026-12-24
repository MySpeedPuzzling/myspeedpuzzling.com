/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * "Copy link": the Clipboard API first; where it is missing or refused (the in-app browser of Instagram on an iPhone),
 * the URL field is selected so the system's own copy menu takes over. The button says "Link copied" for a moment and
 * then its own words and sign again - also after a second click in that moment, and in the copy of the page Turbo keeps
 * for Back.
 */
export default class extends Controller {
    static targets = ['button', 'field'];

    static values = {
        url: String,
        copied: String,
    };

    connect() {
        this.onBeforeCache = () => this.putBack();
        document.addEventListener('turbo:before-cache', this.onBeforeCache);
    }

    disconnect() {
        document.removeEventListener('turbo:before-cache', this.onBeforeCache);
        this.putBack();
    }

    async copy() {
        try {
            await navigator.clipboard.writeText(this.urlValue);
            this.confirm();
        } catch (e) {
            this.fieldTarget.hidden = false;
            this.fieldTarget.focus();
            this.fieldTarget.select();
        }
    }

    confirm() {
        this.putBack();

        const label = this.buttonTarget.querySelector('span') ?? this.buttonTarget;

        this.own = { label, nodes: [...label.childNodes] };
        label.textContent = this.copiedValue;
        this.timer = window.setTimeout(() => this.putBack(), 2500);
    }

    /** The button's own words again, and no timer left */
    putBack() {
        window.clearTimeout(this.timer);
        this.own?.label.replaceChildren(...this.own.nodes);
        this.own = null;
    }
}
