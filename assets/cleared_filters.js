/**
 * "Clear all" in an empty place (templates/_nothing_found.html.twig) goes away with the empty place, and the focus would fall
 * back to the start of the page: it goes to the first link or button of the list that came back instead, for every list -
 * drawn again by the server, filtered in the browser, or a page of its own (docs/design-system/filters.md).
 *
 * Only the focus moves: nothing scrolls, and it is never a field, so no keyboard comes up on a phone. Whoever pressed
 * something else meanwhile, or whose focus stands somewhere, keeps it.
 */
const CLEAR = '[data-clears-filters]';
// Not what chooses between lists: a pill, a switch
const STOPS = 'a[href]:not([tabindex="-1"], .filter-pill, .seg-switch-option), button:not([disabled], [tabindex="-1"], .filter-pill, .seg-switch-option)';

const isShown = (element) => element.isConnected && element.getClientRects().length > 0;

export function installClearedFilters(doc = document) {
    const win = doc.defaultView;
    // An address: the same list comes back as another page
    let visiting = false;
    let stop = () => {};

    const focusIsLost = () => {
        const active = doc.activeElement;

        return active === null || active === doc.body || !isShown(active);
    };

    // A page may have a row of pills of its own above the filters
    const filtersOf = (list) => list.querySelector('.filter-place') ?? list.querySelector('.filter-bar');
    const stopsAfter = (list, filters) => [...list.querySelectorAll(STOPS)]
        .filter((element) => (filters.compareDocumentPosition(element) & win.Node.DOCUMENT_POSITION_FOLLOWING) !== 0 && !filters.contains(element));

    // known: what stood between the filters and the empty place already - a button of the page, not of the list
    const focusList = (list, known = []) => {
        const filters = filtersOf(list);

        if (filters === null || !focusIsLost()) {
            return;
        }

        // What is folded away or hidden does not take the focus: the next one
        stopsAfter(list, filters).filter((element) => !known.includes(element) && isShown(element)).some((element) => {
            element.focus({ preventScroll: true });

            return doc.activeElement === element;
        });
    };

    const waitFor = (button) => {
        const list = button.closest('[data-controller~="live"]') ?? doc.querySelector('main') ?? doc.body;
        const filters = filtersOf(list);
        const known = filters === null ? [] : stopsAfter(list, filters).filter((element) => (button.compareDocumentPosition(element) & win.Node.DOCUMENT_POSITION_PRECEDING) !== 0 && isShown(element));

        const observer = new win.MutationObserver(() => {
            if (!isShown(button)) {
                stop();
                focusList(list, known);
            }
        });

        stop = () => {
            observer.disconnect();
            stop = () => {};
        };

        observer.observe(doc.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'hidden'] });
    };

    doc.addEventListener('pointerdown', () => stop(), true);
    doc.addEventListener('keydown', () => stop(), true);

    doc.addEventListener('click', (event) => {
        const button = event.target instanceof win.Element ? event.target.closest(CLEAR) : null;

        stop();
        visiting = false;

        if (button === null) {
            return;
        }

        if (button.matches('a[href]')) {
            visiting = !event.metaKey && !event.ctrlKey && !event.shiftKey;
        } else {
            waitFor(button);
        }
    }, true);

    doc.addEventListener('turbo:load', () => {
        stop();

        if (visiting) {
            visiting = false;
            focusList(doc.querySelector('main') ?? doc.body);
        }
    });
}
