// After a time is saved in the apps, the add form that comes back - Back from the recap, a re-tap of the Add tab - opens
// at the top: it is a fresh, empty form, but Turbo's restore visit put it where the form was scrolled at Save (the
// Save button, mid-page). Only that load: any other Back keeps its place (a list stays where the player left it).
// The mark lives in the WebView's sessionStorage (the Add tab's own stack); nothing breaks without storage.
// docs/features/mobile-apps/native-chrome.md "Tab re-tap and the 'Me' tab".

const MARK = 'msp-add-form-saved';
// The add page's time form (puzzle_add.html.twig marks its wrapper in the apps) - never the edit form, the edit modal
// or My data's row form, which share the partial (_solving_time_form.html.twig)
const ADD_FORM = '[data-native-add-form] form[data-first-try-check-url-value]';

function read(storage) {
    try {
        return storage.getItem(MARK) === '1';
    } catch {
        return false;
    }
}

function write(storage, saved) {
    try {
        if (saved) {
            storage.setItem(MARK, '1');
        } else {
            storage.removeItem(MARK);
        }
    } catch {
        // Storage refused: the form keeps Turbo's scroll position, as before
    }
}

export function installNativeAddFormScroll(doc = document, win = window) {
    let storage;
    try {
        storage = win.sessionStorage;
    } catch {
        return;
    }
    if (!storage) {
        return;
    }

    // A saved time: the form's submission answered with the next page (a refused one answers 422 - success false)
    doc.addEventListener('turbo:submit-end', (event) => {
        const form = event.target;
        if (event.detail?.success && form instanceof win.HTMLFormElement && form.matches(ADD_FORM)) {
            write(storage, true);
        }
    });

    // The first add form shown after it starts at the top. turbo:load comes right after Turbo restored the scroll
    // position, in the same task - nothing is drawn in between
    doc.addEventListener('turbo:load', () => {
        if (!read(storage) || !doc.querySelector(ADD_FORM)) {
            return;
        }
        write(storage, false);
        win.scrollTo(0, 0);
    });
}
