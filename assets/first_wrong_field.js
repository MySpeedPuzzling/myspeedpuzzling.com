import { giveFocus } from './give_focus.js';
import { endOfBars } from './keep_place.js';

const PROBLEM = '.is-invalid, .invalid-feedback, .mng-field-error, [data-wizard-step-problem]';
const FOLDED = 'details:not([open])';
const PLACE = '.mb-3, .field, fieldset, .photo-pair, .wz-table-row, [data-round-row], .rr-setting';

export const wordsOf = (element) => element.textContent.replace(/\s+/g, ' ').trim();

/** The sentences about a whole form (form/fields.html.twig) or about what took its place, as far as they are seen */
export const sentencesIn = (root) => [...root.querySelectorAll('.alert-danger, [role="alert"]')]
    .filter(sentence => sentence.closest('[hidden], .d-none') === null && wordsOf(sentence) !== '');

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
    const problem = topmostFirst(problemsIn(root))[0];

    if (!problem) {
        return false;
    }

    openFoldsOf(problem);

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

export const hasMistake = (root) => problemsIn(root).length > 0;

/** As they are seen, not as they stand in the code. What is folded stands where its fold is */
function topmostFirst(elements) {
    return elements
        .map((element) => {
            let seen = element.closest(PLACE) ?? element;

            for (let fold = element.closest(FOLDED); fold; fold = fold.parentElement.closest(FOLDED)) {
                seen = fold;
            }

            return { element, top: seen.getBoundingClientRect().top };
        })
        .sort((one, other) => one.top - other.top)
        .map(({ element }) => element);
}

function openFoldsOf(element) {
    for (let fold = element?.closest(FOLDED); fold; fold = fold.parentElement.closest(FOLDED)) {
        fold.open = true;
    }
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

    openFoldsOf(named);

    const found = [named, ...topmostFirst(problemsIn(root)), ...root.querySelectorAll(FIELD)].map(seenPlaceOf).find(Boolean);

    if (found) {
        bringIntoSight(found);
    }
}

// The place of the mistake shown last. Not held: it goes with its page
let shown = null;

/** The topmost mistake is shown in `root` already: whoever else looks after the scroll and the focus there leaves them alone */
export const showsMistake = (root) => root.contains(shown?.deref() ?? null);

/**
 * A refused form came back (refused_form.js): the topmost mistake that can be seen, a fold it stands in opens. `about` = the
 * sentences about the whole form. What is in sight already is not moved. `focus`: 'field' = into the field, 'place' = around it,
 * so that no keyboard comes up over the other mistakes, null = only moved. The focus stays where the page itself has put it.
 * Gives back its place, null without a mistake to see.
 */
export function showTopmostMistake(root, { about = [], focus = null } = {}) {
    const fields = problemsIn(root);
    // A field may read its sentence out by itself (`role="alert"`)
    const whole = about.filter(sentence => !fields.some(field => field.contains(sentence) || sentence.contains(field)));

    for (const mistake of topmostFirst([...fields, ...whole])) {
        openFoldsOf(mistake);
        const found = whole.includes(mistake) ? (isSeen(mistake) ? { field: null, place: mistake } : null) : seenPlaceOf(mistake);

        if (found) {
            isInSight(found.place) || (whole.includes(mistake) && toTopOfWindow(found.place)) || moveTo(found);
            focus !== null && !hasFocus(root, found.place) && (focus === 'field' && found.field && takesFocus(found.field) || focusPlace(found.place));
            shown = new WeakRef(found.place);

            return found.place;
        }
    }

    return null;
}

/** A sentence that is the first thing in its window: the window goes to its very top, so that its name and its × stay in sight too */
function toTopOfWindow(place) {
    const body = place.closest('.modal-body');
    const view = place.closest('.modal');

    if (body === null || view === null) {
        return false;
    }

    for (let part = place; part !== body; part = part.parentElement) {
        for (let above = part.previousElementSibling; above; above = above.previousElementSibling) {
            if (isSeen(above) && above.getBoundingClientRect().height > 0) {
                return false;
            }
        }
    }

    // Which part of a window scrolls depends on its shape (_window.scss)
    for (let part = body; part !== view.parentElement; part = part.parentElement) {
        part.scrollTop = 0;
    }

    return true;
}

// Given by the page (`autofocus`), by the window, or by the first of two looks
function hasFocus(root, place) {
    const focused = document.activeElement;

    return place.contains(focused) || (root.contains(focused) && focused.matches('[autofocus]'));
}

function isInSight(place) {
    // The buttons of a window stand over its end, a browser says nothing of that
    if (place.closest('.modal, dialog')) {
        return false;
    }

    const { top, bottom } = place.getBoundingClientRect();

    return top >= endOfBars(window) && bottom <= window.innerHeight - 16;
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

        return;
    }

    if (next.id !== '') {
        line?.querySelector('a')?.setAttribute('href', `#${next.id}`);
    }

    // A field may have said two sentences: form_name_error1, form_name_error2
    line && countDown(line, new Set(gone.map(id => id.replace(/_error\d+$/, ''))).size);
}

/** "3 fields need another look" with one of them corrected. The sentences are the page's (form/_end.html.twig): plural forms differ */
function countDown(line, corrected) {
    const fewer = JSON.parse(line.dataset.fewer ?? '[]');
    // There is a mistake left, or the line would be gone
    const left = Math.max(1, fewer.length + 1 - corrected);
    const words = fewer[left - 1];

    if (!words) {
        return;
    }

    const link = line.querySelector('a');
    link.textContent = words[1];
    line.replaceChildren(`${words[0]} `, link);
    line.dataset.fewer = JSON.stringify(fewer.slice(0, left - 1));
}

/** What a script has just refused stands here: a name that was not added, a photo that is too large. The focus is the caller's */
export function moveIntoSight(place) {
    scrollBelowHeader(place, '1rem', 'center');
}

function bringIntoSight({ field, place }) {
    const isShort = moveTo({ field, place });

    if (!field || !takesFocus(field)) {
        // Locked ("Choose brand first"), or the device's own picker: no keyboard comes, what stands above it is seen too
        isShort && scrollBelowHeader(place, '1rem', 'center');
        focusPlace(place);
    }
}

function moveTo({ field, place }) {
    // A place much taller than its field (several fields in one): the field, with room for the name above it
    const isShort = !field || fitsAboveKeyboard(place, field);

    scrollBelowHeader(isShort ? place : field, isShort ? '1rem' : '3.5rem');

    return isShort;
}

function focusPlace(place) {
    place.tabIndex = -1;
    place.dataset.wrongPlace = '';
    giveFocus(place);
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
