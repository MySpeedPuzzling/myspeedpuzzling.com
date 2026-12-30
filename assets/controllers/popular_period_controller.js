import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

// native_page_refresh.js QUIET_RENDER (not imported: that module is the apps' own bundle part)
const QUIET = 'data-msp-quiet-render';
// A render whose answer is this late (a hung request) gives the loading state back
const QUIET_CAP_MS = 10000;

/**
 * A window of the puzzle database's starting view (docs/features/puzzle-overview/popular-puzzles.md "UI"): the switch's
 * This week | This month | All time, "Browse all puzzles" and the empty window's offer. The element is a real link (it
 * works before this script, crawlers follow it); a tap instead runs the PuzzleSearch component's `changePeriod` action -
 * one cached read, no page load.
 *
 * No loading state for it (no spinner, no "Searching…"): the component's root carries `data-msp-quiet-render` - the mark
 * the apps' background refresh uses (`_native-app.scss`) - until the render (or its error) is done, at most 10 s. The
 * tapped segment is marked at once; the switch is `data-skip-morph`, so the server's render replaces that mark.
 */
export default class extends Controller {
    select(event) {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button > 0) {
            return; // a new tab or window: the link as it is
        }

        const root = this.element.closest('[data-controller~="live"]');
        const period = this.element.dataset.period;
        if (root === null || !period) {
            return;
        }

        event.preventDefault();

        if (this.element.getAttribute('aria-current') === 'true') {
            return;
        }

        // "Browse all puzzles" (the list's end) and the empty window's offer: the new list starts at "Popular"
        const fromTheSwitch = this.element.closest('.popular-switch') !== null;
        this.markSelected();

        getComponent(root).then((component) => {
            // By a tap: "Remember my filters" writes it down, unlike the apps' own refresh (remembered_list_controller.js)
            root.setAttribute(QUIET, 'tapped');
            let cap = null;
            const done = (rendered) => {
                clearTimeout(cap);
                root.removeAttribute(QUIET);
                component.off('render:finished', done);
                component.off('response:error', done);
                if (rendered === component && !fromTheSwitch) {
                    root.querySelector('#puzzle-search-popular-head')?.scrollIntoView({ block: 'start' });
                }
            };
            cap = setTimeout(done, QUIET_CAP_MS);
            component.on('render:finished', done);
            component.on('response:error', done);
            component.action('changePeriod', { period });
        }).catch(() => {
            window.location.href = this.element.href;
        });
    }

    // The switch shows the pick before the answer is back (a switch's segments only; "Browse all puzzles" has none)
    markSelected() {
        const group = this.element.closest('.popular-switch');
        if (group === null) {
            return;
        }

        group.querySelectorAll('.popular-switch-option').forEach((option) => {
            const selected = option === this.element;
            option.classList.toggle('active', selected);
            if (selected) {
                option.setAttribute('aria-current', 'true');
            } else {
                option.removeAttribute('aria-current');
            }
        });
    }
}
