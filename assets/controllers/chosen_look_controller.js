/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { chosenAppearance } from '../native_appearance.js';

/*
 * Shows the look chosen on this phone (cookie `msp_look`): the mark on the page Appearance and the word on the lines that
 * lead there. The server draws both; this reads the cookie again whenever the page is shown, because Back brings a page kept
 * from before the choice. The apps' menu stays loaded behind the page and visible to itself: the shell tells it when it
 * starts to show (`msp:menu-opened`, docs/features/mobile-apps/native-chrome.md "Told that it is shown").
 */
export default class extends Controller {
    static targets = ['choice', 'word'];

    connect() {
        this.events = new AbortController();
        const { signal } = this.events;
        const show = () => this.show();

        document.addEventListener('visibilitychange', show, { signal });
        document.addEventListener('msp:menu-opened', show, { signal });
        window.addEventListener('pageshow', show, { signal });
        this.show();
    }

    disconnect() {
        this.events.abort();
    }

    show() {
        const chosen = chosenAppearance(document.cookie);

        this.choiceTargets.forEach((choice) => choice.setAttribute('aria-pressed', String(choice.value === chosen)));
        this.wordTargets.forEach((word) => { word.hidden = word.dataset.look !== chosen; });
    }
}
