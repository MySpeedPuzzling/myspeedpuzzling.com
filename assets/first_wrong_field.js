import { giveFocus } from './give_focus.js';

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
    giveFocus(input);
    settings.openOnFocus = openOnFocus;
}

/**
 * A refused form came back: its first wrong field is scrolled to and takes the focus, a fold it stands in opens. Gives back
 * false when no field is marked. `notice` = what says on top that nothing is saved: on a short form it stays on the screen with
 * the field. `shut` = no calendar and no list opens over the words, whatever kind of picker it is. (wizard_step_controller.js,
 * organizer_landing_controller.js)
 */
export function showFirstWrongField(root, { behavior = 'instant', notice = null, shut = false } = {}) {
    const problem = problemsIn(root)[0];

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

function problemsIn(root) {
    return [...root.querySelectorAll(PROBLEM)]
        // A picked date keeps its own input hidden, what is seen has no name. The line at the end of a form is no field
        .filter(element => !element.matches('.form-end-wrong') && !element.closest('[hidden], [type="hidden"], template, .d-none') && (element.matches('.is-invalid') || element.textContent.trim() !== ''));
}

// From the top of the notice to the end of the field, under the page's header
function fitsWith(notice, place) {
    const above = parseFloat(window.getComputedStyle(notice).scrollMarginTop) || 0;

    return above + place.getBoundingClientRect().bottom - notice.getBoundingClientRect().top <= window.innerHeight - 16;
}

const FIELD = 'input:not([type="hidden"]), select, textarea';

/**
 * "Go there" at the end of a refused form (form/_end.html.twig, jump_link_controller.js `field`): shows the field with this id,
 * its name above it in sight, and puts the focus into it. `link` tells which form or window is meant: the page under a window
 * may have a field of the same id. What cannot be seen (a part of another mode, an id that is not there) gives way to the
 * first mistake that can, that one to the form's first field. No list and no calendar opens over the words.
 */
export function showField(id, link) {
    const root = link.closest('.modal, dialog, form') ?? document;
    const named = [...root.querySelectorAll('[id]')].find(element => element.id === id) ?? document.getElementById(id);

    for (let fold = named?.closest('details:not([open])'); fold; fold = fold.parentElement.closest('details:not([open])')) {
        fold.open = true;
    }

    const found = [named, ...problemsIn(root), ...root.querySelectorAll(FIELD)].map(seenPlaceOf).find(Boolean);

    if (found) {
        bringIntoSight(found);
    }
}

/** The same for a field a script has just found wrong itself (the add form without a brand). Its message stands there already */
export function showThisField(field) {
    bringIntoSight(seenPlaceOf(field) ?? { field, place: field.tomselect?.wrapper ?? field });
}

/** The field got another value: its marks go, with the last mistake in `root` the line at the end of the form too */
export function takeMistakeOff(place, root) {
    const messages = [...place.querySelectorAll('.invalid-feedback')];
    const gone = messages.map(message => message.id);

    for (const field of place.querySelectorAll('.is-invalid, [aria-invalid]')) {
        const others = (field.getAttribute('aria-describedby') ?? '').split(' ').filter(id => id !== '' && !gone.includes(id)).join(' ');

        field.classList.remove('is-invalid');
        field.removeAttribute('aria-invalid');
        others === '' ? field.removeAttribute('aria-describedby') : field.setAttribute('aria-describedby', others);
    }

    messages.forEach(message => message.remove());

    const line = root.querySelector('.form-end-wrong');
    const next = problemsIn(root)[0];

    if (!next) {
        line?.remove();
    } else if (next.id !== '') {
        line?.querySelector('a')?.setAttribute('href', `#${next.id}`);
    }
}

function bringIntoSight({ field, place }) {
    // A place much taller than its field (several fields in one): the field, with room for the name above it
    const isShort = !field || fitsAboveKeyboard(place, field);

    scrollBelowHeader(isShort ? place : field, isShort ? '1rem' : '3.5rem');

    if (!field || !takesFocus(field)) {
        // Locked ("Choose brand first"), or the device's own picker: no keyboard comes, what stands above it is seen too
        isShort && scrollBelowHeader(place, '1rem', 'center');
        place.tabIndex = -1;
        place.dataset.wrongPlace = '';
        giveFocus(place);
    }
}

/** What is seen of an element and where the field in it is: null when nothing of it is seen */
function seenPlaceOf(element) {
    const box = element?.tomselect?.wrapper ?? element;
    const place = box?.closest(PLACE) ?? box;

    if (!place || !isSeen(place)) {
        // A photo's own field is hidden: the part of the form with its title, unless that is half a page
        const part = place?.closest('.field-group');

        return part && isSeen(part) && fitsAboveKeyboard(part) ? { field: null, place: part } : null;
    }

    if (element.tomselect) {
        return { field: element, place };
    }

    if (element.matches(FIELD) && isSeen(element)) {
        return { field: element, place };
    }

    // A group of choices, a message, a date whose own field is hidden
    const fields = [...(element.querySelector(FIELD) ? element : place).querySelectorAll(FIELD)].filter(field => field.tomselect || isSeen(field));

    return { field: fields.find(field => field.checked) ?? fields[0] ?? null, place };
}

const fitsAboveKeyboard = (place, end = place) => end.getBoundingClientRect().bottom - place.getBoundingClientRect().top <= window.innerHeight / 2;
const isSeen = (element) => element.getClientRects().length > 0;

function takesFocus(field) {
    if (field.tomselect) {
        focusWithListShut(field.tomselect);

        return document.activeElement === field.tomselect.control_input;
    }

    // The device's own day picker would open over the page
    if (field.matches('.flatpickr-mobile')) {
        return false;
    }

    // flatpickr opens its calendar on every focus. This one it does not hear
    const unheard = (event) => event.stopImmediatePropagation();
    const isDay = field.matches('.date-picker, .flatpickr-alt');

    isDay && window.addEventListener('focus', unheard, true);
    giveFocus(field);
    isDay && window.removeEventListener('focus', unheard, true);

    return document.activeElement === field;
}

export function scrollBelowHeader(element, room, block = 'start') {
    const before = element.style.scrollMarginTop;
    const root = document.documentElement;
    const glide = root.style.scrollBehavior;

    element.style.scrollMarginTop = element.closest('.modal, dialog') ? room : `calc(var(--header-height, 101px) + var(--compact-bar-height, 0px) + ${room})`;
    // At once, `behavior: 'instant'` is not known to every browser this site supports
    root.style.scrollBehavior = 'auto';
    element.scrollIntoView({ block });
    root.style.scrollBehavior = glide;
    element.style.scrollMarginTop = before;
}
