/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

const REMOVE = '[data-testid="comparison-chip-remove"]';

/**
 * Sits on the compare page's live component root (docs/features/player-comparison.md). The URL is the page's state:
 * the server normalizes it on the first render (members-only filters of a free player, subjects this viewer may not
 * see, defaults), and Live Component only rewrites the URL after its own re-renders - so the first one is taken over
 * here, without a new history entry.
 *
 * Somebody left the line-up, or came back with Undo (docs/features/undo.md): the button that was tapped is gone, so the focus
 * goes to the next one of the line-up, or to who is back - never to the top of the page.
 */
export default class extends Controller {
    static values = {
        url: String,
    };

    connect() {
        this.takeOverAddress();

        this.component = null;
        this.remember = () => {
            this.before = this.lineUp();
            this.focused = this.element.contains(document.activeElement) ? document.activeElement : null;
        };
        this.keepFocus = () => this.focusWhoIsNear();

        getComponent(this.element)
            .then((component) => {
                if (this.element.isConnected && this.component === null) {
                    this.component = component;
                    component.on('render:started', this.remember);
                    component.on('render:finished', this.keepFocus);
                }
            })
            .catch(() => {});
    }

    disconnect() {
        this.component?.off('render:started', this.remember);
        this.component?.off('render:finished', this.keepFocus);
        this.component = null;
        this.focused = null;
    }

    lineUp() {
        return [...this.element.querySelectorAll(REMOVE)].map((button) => button.id);
    }

    focusWhoIsNear() {
        const wasHere = this.focused;
        this.focused = null;
        const now = this.lineUp();
        const isLost = document.activeElement === null || document.activeElement === document.body;
        const back = now.find((id) => this.before.includes(id) === false);

        if (isLost === false || (wasHere === null && back === undefined)) {
            return;
        }

        const at = this.before.indexOf(wasHere?.id);
        const near = at === -1 ? undefined : [...this.before.slice(at + 1), ...this.before.slice(0, at).reverse()].find((id) => now.includes(id));
        const target = document.getElementById(back ?? near) ?? this.element.querySelector('[data-testid="comparison-add"]');

        target?.focus({ preventScroll: true });
    }

    takeOverAddress() {
        if (!this.hasUrlValue || this.urlValue === '') {
            return;
        }

        const target = new URL(this.urlValue, window.location.origin);
        const current = new URL(window.location.href);

        if (target.pathname + target.search === current.pathname + current.search) {
            return;
        }

        history.replaceState(history.state, '', target.pathname + target.search + current.hash);
    }
}
