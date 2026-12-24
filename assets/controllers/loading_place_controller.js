import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

/**
 * A place whose content comes after the page (templates/_loading.html.twig, DESIGN.md "The Loading Rule"). The waiting is
 * the stylesheet's (_loading.scss); this is for a load that fails: the shapes go and "This did not load. Try again" stands
 * there at once. Eager on purpose: a frame can fail before a lazily loaded controller would be connected.
 *
 * The element is
 * - a Turbo Frame: `turbo:frame-missing` (an error page, or an expired session's sign-in page: prevented, so Turbo never
 *   pastes "Content missing") and `turbo:fetch-request-error` (no connection). Again = the shapes and `src` anew;
 * - inside a deferred Live component (`live` value): its first render failed. Again = the render;
 * - a box a script fills, or a frame whose `src` a script takes away after a failure: the script dispatches
 *   `loading-place:failed` on it, hears `loading-place:again` and loads again. One that loads again by itself (the bell at
 *   its next opening) says `loading-place:waiting`: the words give way to the shapes.
 *
 * A place that is filled already is left alone: whoever failed then says it in its own way.
 */
export default class extends Controller {
    static targets = ['shapes'];

    static values = { live: Boolean };

    connect() {
        this.frame = this.element.tagName === 'TURBO-FRAME';
        this.placeholder = null;
        this.missing = (event) => {
            if (event.target === this.element && this.hasShapesTarget) {
                event.preventDefault();
                this.failed();
            }
        };
        this.failed = this.failed.bind(this);
        this.wait = this.wait.bind(this);
        this.element.addEventListener('turbo:frame-missing', this.missing);
        this.element.addEventListener('turbo:fetch-request-error', this.failed);
        this.element.addEventListener('loading-place:failed', this.failed);
        this.element.addEventListener('loading-place:waiting', this.wait);

        if (this.liveValue) {
            this.watchComponent();
        }
    }

    disconnect() {
        this.element.removeEventListener('turbo:frame-missing', this.missing);
        this.element.removeEventListener('turbo:fetch-request-error', this.failed);
        this.element.removeEventListener('loading-place:failed', this.failed);
        this.element.removeEventListener('loading-place:waiting', this.wait);
        this.component?.off('response:error', this.refused);
        this.component?.off('render:started', this.arrived);
        this.component = null;
    }

    // As late as possible: a script may put the shapes in after this controller was connected
    keepShapes() {
        if (this.hasShapesTarget) {
            this.placeholder = this.element.innerHTML;
        }
    }

    failed() {
        this.keepShapes();
        // The first place says it aloud, the others of the same frame only show it. The role comes with the message: words
        // that only wait in the page's markup are no alert
        this.shapesTargets.forEach((shapes, index) => {
            const words = shapes.querySelector('template').content.firstElementChild.cloneNode(true);

            if (index === 0) {
                words.setAttribute('role', 'alert');
            }

            // A screen reader may keep quiet about whatever is still busy
            const busy = shapes.closest('[aria-busy="true"]');

            if (this.element.contains(busy)) {
                busy.setAttribute('aria-busy', 'false');
            }

            shapes.replaceWith(words);
        });
    }

    wait() {
        // A page kept for Back may hold only the words: they stay until the answer comes
        if (this.placeholder !== null && this.element.querySelector('.ls-words') !== null) {
            this.element.innerHTML = this.placeholder;
        }
    }

    retry() {
        this.keepShapes();
        this.wait();
        this.element.classList.add('ls-asked-again');
        // The tapped button is gone: the focus stays in this place (a `display: contents` frame cannot hold it)
        this.holdFocus(window.getComputedStyle(this.element).display === 'contents' ? this.element.parentElement : this.element);

        if (this.frame && this.element.hasAttribute('src')) {
            // A request still on its way is cancelled by this, so two answers never race. The new one a task later: the
            // cancelled one takes the frame's `busy` away as it ends, and without `busy` the words of a slow load never come
            const src = this.element.getAttribute('src');
            this.element.removeAttribute('src');
            setTimeout(() => {
                if (this.element.isConnected && !this.element.hasAttribute('src')) {
                    this.element.setAttribute('src', src);
                }
            });
        } else if (this.component) {
            this.element.setAttribute('aria-busy', 'true');
            this.render();
        } else {
            this.dispatch('again');
        }
    }

    holdFocus(element) {
        element.setAttribute('tabindex', '-1');
        element.setAttribute('data-loading-place-asked', '');
        element.focus({ preventScroll: true });
    }

    async watchComponent() {
        const component = await getComponent(this.element.closest('[data-controller~="live"]'));

        if (!this.element.isConnected) {
            return;
        }

        this.component = component;
        this.refused = (response, controls) => {
            controls.displayError = false;
            this.failed();
        };
        // Shapes put back by "Try again" are a script's own elements: the library would keep them beside the content
        this.arrived = () => {
            if (this.element.contains(document.activeElement)) {
                const settled = () => {
                    component.off('render:finished', settled);
                    this.holdFocus(component.element);
                };
                component.on('render:finished', settled);
            }

            this.element.remove();
        };
        component.on('response:error', this.refused);
        component.on('render:started', this.arrived);
        this.watchRequest();
    }

    render() {
        this.component.backendRequest = null;
        this.component.render();
        this.watchRequest();
    }

    // The library never clears a request whose fetch rejected and would ignore every later render
    watchRequest() {
        const { component } = this;
        const request = component.backendRequest;

        request?.promise.catch(() => {
            if (component.backendRequest === request) {
                component.backendRequest = null;
            }

            this.failed();
        });
    }
}
