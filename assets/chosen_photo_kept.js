// A photo is never lost by looking: whoever opens the window of files again and leaves it keeps the photo chosen before.
//
// The Android app's WebView and older browsers empty the field then and say `input` and `change`, as if the photo had been taken
// out; a browser of today says `cancel` and leaves the field alone. Here the photo goes back into the field before anybody else
// hears of it (docs/features/photo-uploads/README.md "4. Failure modes").
//
// Of the photo drop areas (.file-drop-input); the row of a result's photos keeps them itself (result_photos_controller.js). Only the
// field whose window was opened last, only while it held something, and only what the browser itself says: a script that empties a
// field means it. Nothing is copied, the files themselves are kept in mind.

const FIELD = '.file-drop-input:not(.result-photos-input)';

// {input, files, back}: the field whose window is open and what it holds. `back`: they were put back, the second event of the two is
// on its way
let opened = null;

/**
 * For a script that changes a field without an event: the copy read into memory or the shrunk photo in the place of the picked one
 * is the photo to put back, should the window of the field be open just then, and one taken out as unreadable stays out
 */
export function photoReplaced(input) {
    if (opened !== null && opened.input === input) {
        opened = holding(input);
    }
}

function holding(input) {
    const files = [...(input.files ?? [])];

    return files.length > 0 ? { input, files, back: false } : null;
}

/** `isTheBrowser`: for the tests, where no event is the browser's own */
export function installChosenPhotoKept(isTheBrowser = (event) => event.isTrusted) {
    const forget = () => {
        opened = null;
    };

    // The button of the area calls input.click(), which is an event here as well
    document.addEventListener('click', (event) => {
        if (!(event.target instanceof HTMLInputElement) || !event.target.matches(FIELD)) {
            return;
        }

        opened = holding(event.target);
    }, true);

    const heard = (event) => {
        if (opened === null || event.target !== opened.input) {
            return;
        }

        const { input, files } = opened;
        const empty = !(input.files?.length > 0);

        // Turned or cropped while the window was opening: that one is the photo now
        if (!isTheBrowser(event)) {
            opened = holding(input);

            return;
        }

        if (!empty && !opened.back) {
            // Another photo always wins
            forget();

            return;
        }

        if (empty && !putBack(input, files)) {
            // Empty, as it was without this file
            forget();

            return;
        }

        if (event.type === 'change') {
            forget();
        } else {
            opened.back = true;
        }

        // The very same photo: nothing has happened, its upload goes on. A browser that hands out another object for it is heard as
        // if the photo had been picked just now, or the form would no longer know it
        if (files.every((file, place) => input.files[place] === file)) {
            event.stopImmediatePropagation();
        }
    };

    document.addEventListener('input', heard, true);
    document.addEventListener('change', heard, true);

    ['cancel', 'submit', 'hidden.bs.modal', 'turbo:before-render', 'turbo:before-cache'].forEach((name) => document.addEventListener(name, forget, true));
    window.addEventListener('pagehide', forget);
}

/** false where the browser does not take them: the field stays empty */
function putBack(input, files) {
    try {
        const transfer = new DataTransfer();
        files.forEach((file) => transfer.items.add(file));
        input.files = transfer.files;
    } catch (error) {
        return false;
    }

    return (input.files?.length ?? 0) === files.length;
}
