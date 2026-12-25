// Back on the web brings a long list back as far as it was opened: the request of the page says how many rows were shown,
// so the first answer is complete and Turbo finds the old place in it (src/Services/RequestedKeptRows.php). A list that was
// opened further says so on its element, `data-kept-rows` (src/Value/KeptRows.php); it is kept per history entry.
//
// Behind the switch of back_in_place.js and not in the apps (docs/features/feature_flags.md "Back on the web").

const HEADER = 'X-Kept-Rows';
const LONGEST = 4000;

export function installKeptRows({ history, navigator }, win = window) {
    const { document: doc } = win;
    // The entry of the page on the screen: Turbo has moved on to the next one when `turbo:visit` says so
    let here = null;

    const key = (entry) => `msp-kept-rows:${entry}`;
    const keep = () => {
        const lists = [...doc.querySelectorAll('[data-kept-rows]')].map((list) => list.dataset.keptRows);

        try {
            if (here !== null && lists.length > 0) {
                win.sessionStorage.setItem(key(here), `[${lists.join(',')}]`);
            } else if (here !== null) {
                win.sessionStorage.removeItem(key(here));
            }
        } catch {
            // Blocked or full storage: Back shows the first rows
        }
    };

    doc.addEventListener('turbo:load', () => {
        here = history.restorationIdentifier;
    });
    doc.addEventListener('turbo:visit', keep);
    win.addEventListener('pagehide', keep);

    doc.addEventListener('turbo:before-fetch-request', ({ target, detail }) => {
        const visit = navigator.currentVisit;

        // The page itself, not a frame or a form in it
        if (target !== doc.documentElement || visit?.action !== 'restore') {
            return;
        }

        let kept = null;

        try {
            kept = win.sessionStorage.getItem(key(visit.restorationIdentifier));
        } catch {
            return;
        }

        const value = kept === null ? '' : encodeURIComponent(kept);

        if (value !== '' && value.length <= LONGEST) {
            detail.fetchOptions.headers[HEADER] = value;
        }
    });
}
