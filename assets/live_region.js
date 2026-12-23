/**
 * Says a sentence to a screen reader without moving anything on the page (WCAG 4.1.3): one polite live region for the whole
 * page, made at the first use. A region that comes with its text is not read, so it stays and only the text changes.
 */
// The name is known to native_page_cache.js: a copy kept for Back never says it again
const ID = 'leaderboard-window-live';

let timer = null;

export function announce(text) {
    let region = document.getElementById(ID);

    if (region === null) {
        region = document.createElement('div');
        region.id = ID;
        region.className = 'visually-hidden';
        region.setAttribute('role', 'status');
        region.setAttribute('aria-live', 'polite');
        document.body.appendChild(region);
    }

    region.textContent = '';
    clearTimeout(timer);

    // A changed text is announced; after a focus move, so both are read
    timer = setTimeout(() => {
        region.textContent = text;
    }, 100);
}
