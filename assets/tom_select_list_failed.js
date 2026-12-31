// "This brand's puzzles could not be loaded. Try again" of the add and edit form's puzzle picker. Without it a list that
// failed looks like a brand without the puzzle, and the player adds it a second time. The words come from the input's
// `data-list-failed`, `-again` and `-loading` (the form types); a picker without them stays as it is.
// Twice, as only one place is in sight at a time (_tom-select.scss): at the top of the open list, above "Add as a new …",
// and under the field for somebody who has left it. The one under the field is the real one for a keyboard and a screen
// reader - Tab leaves the list, so the one inside it is for a tap only.
const line = (words, again, asked) => {
    const box = document.createElement('div');
    box.className = 'field-question ts-list-failed';

    const sentence = document.createElement('span');
    sentence.textContent = {
        loading: words.listLoading,
        slow: document.getElementById('toast-container')?.dataset.slowText,
    }[asked] ?? (asked === '' ? words.listFailed : '');
    box.append(sentence);

    if (asked === 'loading') {
        return box;
    }

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'field-question-yes';
    button.textContent = words.listAgain ?? '';
    // An iPhone takes the cursor out of the field somebody is in when a button is pressed, and closes the keyboard
    button.addEventListener('mousedown', (event) => event.preventDefault());
    button.addEventListener('click', again);
    box.append(button);

    return box;
};

const inTheList = (tomSelect) => tomSelect.dropdown.querySelector('.ts-list-failed');
const underTheField = (tomSelect) => Array.from(tomSelect.wrapper.parentElement?.children ?? [])
    .find((element) => element.classList.contains('ts-list-failed'));

export const isListFailedShown = (tomSelect) => Boolean(inTheList(tomSelect) ?? underTheField(tomSelect));

export const hideListFailed = (tomSelect) => {
    if (!tomSelect) {
        return;
    }

    inTheList(tomSelect)?.remove();
    underTheField(tomSelect)?.remove();
};

/**
 * `asked`: asked for again, no answer yet - 'loading': both lines say "Loading" and keep their height, in the list "Add as a new …"
 * would else move up under the finger that has just tapped "Try again". 'slow': "This takes longer than usual", and the button again
 */
export const showListFailed = (tomSelect, again, asked = '') => {
    const words = tomSelect?.input.dataset;

    if (!words?.listFailed) {
        return;
    }

    // Says so already: never drawn anew, Tab may be on its way to the button (leaving the field creates the typed puzzle)
    if (underTheField(tomSelect)?.dataset.asked === asked) {
        return;
    }

    const before = [underTheField(tomSelect), inTheList(tomSelect)].map((box) => box?.offsetHeight ?? 0);
    hideListFailed(tomSelect);

    const underField = line(words, again, asked);
    const inList = line(words, again, asked);

    if (asked === 'loading') {
        // 0 = was not in sight (the list was shut)
        [underField, inList].forEach((box, i) => { box.style.minHeight = before[i] > 0 ? `${before[i]}px` : ''; });
    }

    underField.dataset.testid = 'list-failed';
    underField.dataset.asked = asked;
    underField.setAttribute('role', asked === '' ? 'alert' : 'status');

    inList.setAttribute('aria-hidden', 'true');
    inList.querySelector('button')?.setAttribute('tabindex', '-1');
    tomSelect.dropdown.prepend(inList);
    tomSelect.wrapper.after(underField);
};
