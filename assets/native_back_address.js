// Back in the apps opens a list at the address it was left with: filters, a search and "Show more" change the address
// without telling Turbo or the shell.
//
// - Android asks for the address the screen was opened with, so the filters were gone.
// - Turbo files its copy of the page under that address too (native_page_cache.js): the same list opened twice came back
//   with the filters of the later one.
//
// Not on the web: there the browser knows the address, and no copy is kept.

export function installNativeBackAddress({ history, navigator, view }, win = window) {
    const { document: doc } = win;
    const left = new Map();
    // The entry of the page on the screen, as in kept_rows.js: once Turbo stands on another one, the address is not this page's
    let here = null;

    const remember = () => {
        // The pages of online events stay as they are until after 28 February 2027 (docs/TODO.md)
        if (here === null || here !== history.restorationIdentifier || doc.body.classList.contains('links-as-before')) {
            return;
        }

        left.set(here, win.location.href);
        view.lastRenderedLocation = new URL(win.location.href);
    };

    doc.addEventListener('turbo:load', () => {
        here = history.restorationIdentifier;
    });
    // The shell asks for a copy when a screen only disappears (a tab switch)
    doc.addEventListener('turbo:before-cache', remember);

    // Every visit starts here, Back included. `turbo:visit` is too late: the address is the next page's by then
    const startVisit = navigator.startVisit;

    navigator.startVisit = function (location, entry, options) {
        remember();
        const address = options?.action === 'restore' ? left.get(entry) : undefined;

        return startVisit.call(this, address ?? location, entry, options);
    };
}
