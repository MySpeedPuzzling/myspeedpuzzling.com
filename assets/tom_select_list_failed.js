// "This brand's puzzles could not be loaded. Try again" of the add and edit form's puzzle picker. Without it a list that
// failed looks like a brand without the puzzle, and the player adds it a second time. The words come from the input's
// `data-list-failed`, `-again` and `-loading` (the form types); a picker without them stays as it is.
// Twice, as only one place is in sight at a time (_tom-select.scss): at the top of the open list, above "Add as a new …",
// and under the field for somebody who has left it. The one under the field is the real one for a keyboard and a screen
// reader - Tab leaves the list, so the one inside it is for a tap only.
const line = (words, again, busy) => {
    const box = document.createElement('div');
    box.className = 'field-question ts-list-failed';

    const sentence = document.createElement('span');
    sentence.textContent = words.listFailed;
    box.append(sentence);

    if (busy) {
        const sign = document.createElement('span');
        sign.className = 'spinner-border spinner-border-sm text-secondary';
        sign.setAttribute('role', 'status');
        const says = document.createElement('span');
        says.className = 'visually-hidden';
        says.textContent = words.listLoading ?? '';
        sign.append(says);
        box.append(sign);

        return box;
    }

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'field-question-yes';
    button.textContent = words.listAgain ?? '';
    button.addEventListener('click', again);
    box.append(button);

    return box;
};

export const hideListFailed = (tomSelect) => {
    tomSelect?.dropdown.querySelector('.ts-list-failed')?.remove();
    tomSelect?.wrapper.parentElement?.querySelector(':scope > .ts-list-failed')?.remove();
};

/**
 * `busy`: asked for again, no answer yet - the line under the field stays with a loading sign, the list has its own
 */
export const showListFailed = (tomSelect, again, busy = false) => {
    const words = tomSelect?.input.dataset;

    if (!words?.listFailed) {
        return;
    }

    hideListFailed(tomSelect);

    const underField = line(words, again, busy);
    underField.dataset.testid = 'list-failed';

    if (!busy) {
        underField.setAttribute('role', 'alert');

        const inList = line(words, again, false);
        inList.setAttribute('aria-hidden', 'true');
        inList.querySelector('button').tabIndex = -1;
        tomSelect.dropdown.prepend(inList);
    }

    tomSelect.wrapper.after(underField);
};
