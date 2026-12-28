// The page's name as the app's bar shows it (native_page_name_controller.js), read from the heading and from nowhere else:
// what a private player's heading masks is masked here too.

const NOT_SEEN = '.visually-hidden, [aria-hidden="true"], [hidden]';
// Labels beside the name say a state or a kind ("In progress", "Pairs"), and a picture's letter is no word
const NOT_THE_NAME = `${NOT_SEEN}, .label-pill, .label-state, .label-count, .label-link, .mng-pill, .badge, .lb-avatar`;
// A window's own heading is not the page's
const OVER_THE_PAGE = '.modal, .offcanvas, dialog';

/**
 * @returns {HTMLElement|null} the first heading of the page that can be seen
 */
export function pageHeading(root = document) {
    return [...root.querySelectorAll('h1')].find((heading) => heading.getClientRects().length > 0
        && heading.closest(`${NOT_SEEN}, ${OVER_THE_PAGE}`) === null
        && headingName(heading) !== '') ?? null;
}

/**
 * The heading's words on one line, not cut
 */
export function headingName(heading) {
    return words(heading).replace(/\s+/g, ' ').trim();
}

function words(node) {
    if (node.nodeType === Node.TEXT_NODE) {
        return node.data;
    }

    if (node.nodeType !== Node.ELEMENT_NODE) {
        return '';
    }

    const inside = [...node.childNodes].map((child) => (child.nodeType === Node.ELEMENT_NODE && child.matches(NOT_THE_NAME) ? '' : words(child))).join('');
    const { display } = getComputedStyle(node);

    if (display === 'none') {
        return '';
    }

    // Parts that stand on lines of their own have no space between them in the markup
    return node.localName === 'br' || display !== 'inline' ? ` ${inside} ` : inside;
}
