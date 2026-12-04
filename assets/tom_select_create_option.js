// The "add it as new" row of the brand and puzzle pickers, Tom Select's `option_create`. A card of its own - it used to
// be a grey line that read like a hint, and players searched for a way to add a puzzle right past it. The brand and
// puzzle pickers list it below the real matches (realMatchesFirst). `label` is "Add as a new puzzle" / "Add as a new
// brand", `input` what the player typed (escaped here).
export const renderCreateOption = (label, input, escape) => `<div class="create create--new">`
    + `<span class="create__icon" aria-hidden="true"><i class="bi bi-plus-lg"></i></span>`
    + `<span class="create__text"><span class="create__label">${escape(label)}</span>`
    + `<span class="create__name">${escape(input)}</span></span>`
    + `</div>`;

// Fields built by Symfony UX Autocomplete with `create` get the same card from a `data-create-label` attribute on the
// input (set in the form type) - runs after the field's own controllers, so the attribute is the last word.
export const installCreateOptionLabels = (root = document) => {
    root.addEventListener('autocomplete:pre-connect', (event) => {
        const label = event.target?.dataset?.createLabel;
        const render = event.detail?.options?.render;

        if (label && render) {
            render.option_create = (data, escape) => renderCreateOption(label, data.input, escape);
        }
    });
};

// The brand and puzzle pickers (Jan, 2026-12-04): the real matches first, the first of them highlighted, so a tap at the
// top or Enter picks an existing puzzle; "Add as a new …" is the last row - on top it was the easy tap that created a
// duplicate. Without any match it stays the only row (and so the highlighted one). Tom Select always puts the row first
// and highlights the row after it (`addPrecedence` false); this moves it to the end once the list is built, nothing
// else - the create flow itself is untouched.
// The list also follows every keystroke at once (`refreshThrottle` 0, like the co-puzzler picker): with Tom Select's
// 300 ms a quick "flower⏎" met the list of what was there before the typing and picked its first puzzle.
// Covered by tests/TomSelectCreateOptionScriptTest.php.
export const realMatchesFirst = (tomSelect) => {
    if (!tomSelect || tomSelect.realMatchesFirst === true) {
        return;
    }

    tomSelect.realMatchesFirst = true;
    tomSelect.settings.refreshThrottle = 0;

    tomSelect.hook('after', 'refreshOptions', () => {
        const content = tomSelect.dropdown_content;
        const create = Array.from(content.children).find((row) => row.classList.contains('create'));

        if (!create || content.lastElementChild === create) {
            return;
        }

        const hasMatch = Array.from(content.querySelectorAll('[data-selectable]')).some((row) => row !== create);

        if (hasMatch) {
            content.append(create);
        }
    });
};
