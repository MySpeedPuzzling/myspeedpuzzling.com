// A reload in a browser is the same entry of the history. Turbo gives it a new identifier, and what a list remembers for the
// entry was not found any more: after "Show all" it came back with its first 50 rows, and the browser, which goes back to
// the old place by itself, stopped at the footer. Read by rows_in_steps.js, far_rows.js, kept_for_back.js and
// puzzle_load_more_controller.js. A list that asks the server for its opened rows (kept_rows.js) does so on Back alone.
//
// Not in the apps: a page loaded again starts at its top there (native_scroll_restoration.js).

const KEY = 'msp-entry-left';

export function keepEntryOverReload(history, win = window) {
    try {
        const left = JSON.parse(win.sessionStorage.getItem(KEY));

        if (left?.address === win.location.href && win.performance.getEntriesByType('navigation')[0]?.type === 'reload') {
            history.replace(new URL(left.address), left.entry);
        }
    } catch {
        // Blocked storage: the first rows
    }

    win.addEventListener('pagehide', () => {
        try {
            win.sessionStorage.setItem(KEY, JSON.stringify({ entry: history.restorationIdentifier, address: win.location.href }));
        } catch {
            // The same
        }
    });
}
