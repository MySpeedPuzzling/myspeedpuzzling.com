import { session } from '@hotwired/turbo';
import { backReturnsToPlace } from './back_in_place.js';

// What a script has opened on a page that has every row already (a year of past events), kept for the history entry: Back
// loads the page anew, and without it the old place is not there. Rows from the server: kept_rows.js.

const keyOf = (name) => `msp-kept:${session.restorationIdentifier}:${name}`;

/** What was kept for this visit of the page, null = nothing, or Back is a full page load (the switch) */
export function keptForBack(name) {
    try {
        return backReturnsToPlace() ? JSON.parse(sessionStorage.getItem(keyOf(name))) : null;
    } catch {
        return null;
    }
}

export function keepForBack(name, value) {
    if (!backReturnsToPlace()) {
        return;
    }

    try {
        sessionStorage.setItem(keyOf(name), JSON.stringify(value));
    } catch {
        // Blocked or full storage: Back shows the page as it starts
    }
}
