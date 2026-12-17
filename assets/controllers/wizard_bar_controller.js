import { Controller } from '@hotwired/stimulus';

/**
 * The bars of a wizard's step (`.wz-bar`, on the frame templates/event_wizard/_page.html.twig): a bar that stands at its own
 * place at the end of the step gets `is-in-place` and is plain there - a card holds content, never only buttons. While it
 * floats over the content it keeps its ground. Only the looks change, never the size or the place (_organizer-wizard.scss).
 *
 * The place is read from the page itself, not from the window's height, which a phone's browser changes as its own bars come
 * and go. Not lazy: a short step is plain from the start. Without JavaScript every bar keeps its ground.
 */
export default class extends Controller {
    connect() {
        this.places = new Map();
        this.onScroll = () => this.mark();
        window.addEventListener('scroll', this.onScroll, { passive: true });
        this.observer = new ResizeObserver(() => this.measure());
        this.observer.observe(this.element);
        this.measure();
    }

    disconnect() {
        window.removeEventListener('scroll', this.onScroll);
        this.observer.disconnect();
    }

    /** How far below its parent's top each bar stands when it does not float - anew whenever the step's height changes */
    measure() {
        this.places = new Map([...this.element.querySelectorAll('.wz-bar')].map((bar) => {
            bar.style.position = 'static';
            const place = bar.getBoundingClientRect().top - bar.parentElement.getBoundingClientRect().top;
            bar.style.position = '';

            return [bar, place];
        }));
        this.mark();
    }

    mark() {
        this.places.forEach((place, bar) => {
            const top = bar.getBoundingClientRect().top - bar.parentElement.getBoundingClientRect().top;
            bar.classList.toggle('is-in-place', Math.abs(place - top) < 1);
        });
    }
}
