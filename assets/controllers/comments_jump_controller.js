import { Controller } from '@hotwired/stimulus';

/**
 * The 💬 on the result detail jumps to the thread on the same page (result_social/_comments_entry.html.twig). A plain
 * "#comments-<time>" link must not be followed: inside the site modal Turbo resolves it against the page under the
 * modal, loads that into the modal frame and the modal closes (Jan 2026-12-11). Scroll the thread into view instead -
 * in the modal's own scroll box or the page alike - and leave the URL alone.
 */
export default class extends Controller {
    jump(event) {
        const href = this.element.getAttribute('href') || '';

        if (!href.startsWith('#')) {
            return;
        }

        event.preventDefault();
        const target = document.getElementById(href.slice(1));

        if (target === null) {
            return;
        }

        const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        target.scrollIntoView({ block: 'start', behavior: reduced ? 'auto' : 'smooth' });
    }
}
