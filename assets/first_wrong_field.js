const PROBLEM = '.is-invalid, .invalid-feedback, .mng-field-error, [data-wizard-step-problem]';
const PLACE = '.mb-3, .field, fieldset, .wz-table-row, [data-round-row], .wz-q, .rr-setting';

/**
 * The cursor goes into a picker, its list stays shut until a tap or a key: open, it would cover the words that say what is
 * missing. The page is not moved.
 */
export function focusWithListShut(tomSelect) {
    const { settings, control_input: input } = tomSelect;
    const { openOnFocus } = settings;
    settings.openOnFocus = false;
    input.focus({ preventScroll: true });
    settings.openOnFocus = openOnFocus;
}

/**
 * A refused form came back: its first wrong field is scrolled to and takes the focus, a fold it stands in opens. Gives back
 * false when no field is marked. `notice` = what says on top that nothing is saved: on a short form it stays on the screen with
 * the field. `shut` = no calendar and no list opens over the words, whatever kind of picker it is. (wizard_step_controller.js,
 * organizer_landing_controller.js)
 */
export function showFirstWrongField(root, { behavior = 'instant', notice = null, shut = false } = {}) {
    const problem = [...root.querySelectorAll(PROBLEM)]
        // A picked date keeps its own input hidden, what is seen has no name
        .find(element => !element.closest('[hidden], [type="hidden"], template, .d-none') && (element.matches('.is-invalid') || element.textContent.trim() !== ''));

    if (!problem) {
        return false;
    }

    for (let fold = problem.closest('details:not([open])'); fold; fold = fold.parentElement.closest('details:not([open])')) {
        fold.open = true;
    }

    const place = problem.closest(PLACE) ?? problem;

    if (notice && fitsWith(notice, place)) {
        notice.scrollIntoView({ block: 'start', behavior });
    } else {
        place.scrollIntoView({ block: place.getBoundingClientRect().height < window.innerHeight / 2 ? 'center' : 'start', behavior });
    }

    const field = problem.matches('input, select, textarea') ? problem : place.querySelector('input:not([type="hidden"]), select, textarea');

    // flatpickr's own second input has only the class it was given (datepicker_controller.js names it)
    if (field?.matches(shut ? '.date-picker, .flatpickr-alt' : '.date-picker')) {
        // A focused picker opens its calendar over the words that say what is missing
        place.tabIndex = -1;
        place.dataset.wrongPlace = '';
        place.focus({ preventScroll: true });
    } else if (shut && field?.tomselect) {
        focusWithListShut(field.tomselect);
    } else {
        (field?.tomselect?.control_input ?? field)?.focus({ preventScroll: true });
    }

    return true;
}

// From the top of the notice to the end of the field, under the page's header
function fitsWith(notice, place) {
    const above = parseFloat(window.getComputedStyle(notice).scrollMarginTop) || 0;

    return above + place.getBoundingClientRect().bottom - notice.getBoundingClientRect().top <= window.innerHeight - 16;
}
