/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { placeOf, putBack } from '../keep_place.js';

/**
 * On a <turbo-frame> whose form is sent at every change: the control, the scrolling boxes and the focus stay where they were
 * (keep_place.js). Put back in the same step as the new content, so nothing jumps on the screen.
 */
export default class extends Controller {
    connect() {
        this.changed = null;
        this.onChange = (event) => {
            this.changed = event.target.id || null;
        };
        this.onBeforeRender = (event) => {
            if (event.target !== this.element || !event.detail?.render) {
                return;
            }

            const { render } = event.detail;

            event.detail.render = (current, next) => {
                const place = placeOf(this.element, this.changed);

                this.changed = null;
                render(current, next);
                putBack(this.element, place);
            };
        };

        this.element.addEventListener('change', this.onChange);
        this.element.addEventListener('turbo:before-frame-render', this.onBeforeRender);
    }

    disconnect() {
        this.element.removeEventListener('change', this.onChange);
        this.element.removeEventListener('turbo:before-frame-render', this.onBeforeRender);
    }
}
