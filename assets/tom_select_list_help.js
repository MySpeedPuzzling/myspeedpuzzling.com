// The add form's explanation of its brand and puzzle pickers stands at the foot of the open list, where it is needed (Jan,
// 2026-12-26: under the fields it pushed the time off a phone's first screen). The words come from the input's
// `data-list-help` (the form type); a picker without them stays as it is. "Add as a new …" says the same, so the line goes
// while that card is in the list (_tom-select.scss).
// A screen reader hears the words on the field itself: the help under it is only out of sight, and Tom Select's own input
// does not take `aria-describedby` over from the one it replaces. The line in the list would be the same words twice.
export const showListHelp = (tomSelect) => {
    const input = tomSelect?.input;
    const words = input?.dataset.listHelp;

    if (!words || tomSelect.dropdown.querySelector('.ts-list-help')) {
        return;
    }

    const line = document.createElement('div');
    line.className = 'form-text ts-list-help';
    line.setAttribute('aria-hidden', 'true');
    line.textContent = words;
    tomSelect.dropdown.append(line);

    const describedBy = input.getAttribute('aria-describedby');

    if (describedBy) {
        tomSelect.control_input.setAttribute('aria-describedby', describedBy);
    }
};
