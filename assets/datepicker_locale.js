// How the date picker (controllers/datepicker_controller.js) fits the visitor - pure functions, pinned by
// tests/DatePickerScriptTest.php under node (with the real flatpickr in jsdom).
//
// - The calendar starts the week on the VISITOR's first day, from their browser's locale: an American organiser
//   reads Sunday first, and on a Monday-first grid clicked one column too far right - a Monday bar night was saved as
//   Tuesday. Czech pages keep Monday.
// - The field shows the picked day with its weekday in the page's language, like the events pages ("Mon, 5 Oct 2026",
//   "po 5. 10. 2026", "2026年10月5日(月)"; ICU skeleton yMMMEd, English as en-GB). Only the shown text changes: the
//   submitted value keeps the form's own format (`dateFormat`), so the server reads it exactly as before.
// - On a touch-first device (phones, the iOS and Android apps) the field is the device's own date picker instead
//   (flatpickr's mobile mode: a native date / datetime-local / time input next to the hidden original, written back in
//   the form's format) - the iOS wheel or calendar sheet, Android's Material dialog. With a mouse the calendar above.
//   Jan 2026-12-12: native where people tap, our calendar where they click.

import { dateLocale } from './date_locale.js';
import { readAsMorning, typedClockTime } from './typed_clock_time.js';

// CLDR weekData `firstDay` (ICU 78 / CLDR 48) for browsers without week info on Intl.Locale (Firefox): the regions
// whose week starts on Sunday, Saturday or Friday - every other region starts it on Monday
const SUNDAY_FIRST = new Set([
    'AG', 'AS', 'BD', 'BR', 'BS', 'BT', 'BW', 'BZ', 'CA', 'CO', 'DM', 'DO', 'ET', 'GT', 'GU', 'HK', 'HN', 'ID', 'IL',
    'IN', 'IS', 'JM', 'JP', 'KE', 'KH', 'KR', 'LA', 'MH', 'MM', 'MO', 'MT', 'MX', 'MZ', 'NI', 'NP', 'PA', 'PE', 'PH',
    'PK', 'PR', 'PT', 'PY', 'SA', 'SG', 'SV', 'TH', 'TT', 'TW', 'UM', 'US', 'VE', 'VI', 'WS', 'YE', 'ZA', 'ZW',
]);
const SATURDAY_FIRST = new Set(['AF', 'BH', 'DJ', 'DZ', 'EG', 'IQ', 'IR', 'JO', 'KW', 'LY', 'OM', 'QA', 'SD', 'SY']);
const FRIDAY_FIRST = new Set(['MV']);

const MONDAY = 1;

/**
 * The region's first day of the week as flatpickr counts it (0 = Sunday … 6 = Saturday), from the CLDR table above.
 */
export function regionFirstDay(region) {
    const code = String(region || '').toUpperCase();

    if (SUNDAY_FIRST.has(code)) {
        return 0;
    }

    if (SATURDAY_FIRST.has(code)) {
        return 6;
    }

    return FRIDAY_FIRST.has(code) ? 5 : MONDAY;
}

/**
 * flatpickr's `firstDayOfWeek` (0 = Sunday … 6 = Saturday) for a visitor whose browser speaks `visitorLocale`
 * (navigator.language: "en-US", "en", "cs-CZ") on a page in `pageLang` (<html lang>). Czech pages keep Monday.
 * The browser's own week info first (Intl.Locale getWeekInfo(), older engines the `weekInfo` getter; firstDay
 * 1 = Monday … 7 = Sunday), else the locale's region - written or likely ("en" = US) - in the CLDR table; Monday when
 * nothing answers.
 */
export function firstDayOfWeek(visitorLocale, pageLang) {
    if (String(pageLang || '').toLowerCase() === 'cs') {
        return MONDAY;
    }

    try {
        const locale = new Intl.Locale(visitorLocale || 'en');
        const info = typeof locale.getWeekInfo === 'function' ? locale.getWeekInfo() : locale.weekInfo;
        const firstDay = info?.firstDay;

        if (Number.isInteger(firstDay) && firstDay >= 1 && firstDay <= 7) {
            return firstDay % 7;
        }

        return regionFirstDay(locale.region ?? locale.maximize().region);
    } catch {
        return MONDAY;
    }
}

const DAY = { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' };
// 24 hours, two-digit, like the pickers' `time_24hr` and the events pages' times
const TIME = { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' };
const SECONDS = { second: '2-digit' };

/**
 * The text the field shows for a picked `date` (a Date at the browser's own wall time, as flatpickr makes them, so no
 * zone is applied): "Mon, 5 Oct 2026", with `withTime` "Mon, 5 Oct 2026, 18:45", with `withSeconds` too
 * "Mon, 5 Oct 2026, 18:45:30".
 */
export function formatShown(date, pageLang, withTime = false, withSeconds = false) {
    const parts = withTime ? { ...DAY, ...TIME, ...(withSeconds ? SECONDS : {}) } : DAY;

    return new Intl.DateTimeFormat(dateLocale(pageLang), parts).format(date);
}

/**
 * Whether the visitor's main input is a finger: no hover and a coarse pointer (phones, tablets without a mouse, the
 * apps). A laptop with a touch screen still has a fine pointer that hovers - it keeps the calendar.
 */
export function isTouchFirst(win = globalThis) {
    try {
        return Boolean(win.matchMedia?.('(hover: none) and (pointer: coarse)').matches);
    } catch {
        return false;
    }
}

/**
 * The visible input of a field with `altInput` (or the device's own input on a phone) gets the field's accessible
 * name: its <label for> points at the hidden original, so the shown input is labelled by that label (given an id when
 * it has none) and described like the original (help, errors). A label wrapped around the field labels the shown
 * input by itself. With `retarget` (the device's own input) the label's `for` moves to it, so tapping the label opens
 * the picker. "Go to the first one" of a refused form (form/_end.html.twig) leads to it as well: nothing can go to a
 * hidden input. A field that came back wrong has its red edge on the input that is seen. Nothing changes for an input
 * without a second input.
 */
export function labelShownInput(original, shownInput, { retarget = false } = {}) {
    if (!original || !shownInput || !original.id) {
        return;
    }

    const doc = original.ownerDocument;
    // Also a label that pointed at the shown input of a picker built before (a form that was set aside and came back)
    const label = [...doc.querySelectorAll('label[for]')]
        .find((candidate) => candidate.htmlFor === original.id || candidate.htmlFor === `${original.id}-native`);

    if (label && retarget) {
        if (!shownInput.id) {
            shownInput.id = `${original.id}-native`;
        }

        label.htmlFor = shownInput.id;
    }

    if (label) {
        if (!label.id) {
            label.id = `${original.id}-label`;
        }

        shownInput.setAttribute('aria-labelledby', label.id);
    }

    for (const link of doc.querySelectorAll('.form-end-wrong a')) {
        if ([`#${original.id}`, `#${original.id}-native`, `#${original.id}-shown`].includes(link.getAttribute('href'))) {
            if (!shownInput.id) {
                shownInput.id = `${original.id}-shown`;
            }

            link.setAttribute('href', `#${shownInput.id}`);
        }
    }

    if (original.classList.contains('is-invalid')) {
        shownInput.classList.add('is-invalid');
        shownInput.setAttribute('aria-invalid', 'true');
    }

    const describedBy = original.getAttribute('aria-describedby');

    if (describedBy) {
        shownInput.setAttribute('aria-describedby', describedBy);
    }
}

/**
 * A calendar over a window (`.modal`) lies on <body>, so the window knows nothing about it. While it is open it goes along
 * when the window scrolls, and Escape closes only the calendar: the window's own Escape would take the whole form away.
 * Call it once the picker is made. A calendar kept inside its field (`static`) scrolls by itself.
 */
export function openOverWindow(instance) {
    const opened = instance.element.closest('.modal');

    if (!opened || !instance.calendarContainer || instance.config.inline) {
        return;
    }

    const view = opened.ownerDocument.defaultView;
    let listening = null;
    const stop = () => listening?.abort();
    const start = () => {
        stop();
        listening = new view.AbortController();
        const { signal } = listening;

        opened.addEventListener('scroll', () => instance.config.static || instance._positionCalendar(), { capture: true, passive: true, signal });
        // Before anybody else hears the key
        view.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopImmediatePropagation();
                instance.close();
            }
        }, { capture: true, signal });
    };

    instance.config.onOpen.push(start);
    instance.config.onClose.push(stop);
    instance.config.onDestroy.push(stop);
}

// The alt input's "formats": not flatpickr tokens, only recognised by the formatDate hook below
export const SHOWN_DAY = '[shown-day]';
export const SHOWN_DAY_TIME = '[shown-day-time]';
export const SHOWN_DAY_TIME_SECONDS = '[shown-day-time-seconds]';
const SHOWN = [SHOWN_DAY, SHOWN_DAY_TIME, SHOWN_DAY_TIME_SECONDS];

/**
 * flatpickr takes a value equal to the placeholder for the placeholder itself (browsers without placeholders once put it
 * there) and empties the field: 19:00 in a field whose example is 19:00 was lost on a page shown again. The example has
 * done its work in a field that holds a value.
 */
export function keepGivenValue(element) {
    if (element.value !== '' && element.value === element.placeholder) {
        element.placeholder = '';
    }
}

const FORM_DAY = /^(\d{2})\.(\d{2})\.(\d{4})$/;

/**
 * A new result starts with today, and only the device knows which day that is for the player: the server guesses from
 * the stored time zone (none = UTC), so an evening in Los Angeles got tomorrow - which the calendar does not allow, so the
 * field looked empty and still sent it. `data-starts-today` = the day the server put in (d.m.Y); the add form gives it
 * to a fresh form only. Called before flatpickr takes the field, the calendar and the device's own input both start right.
 *
 * Only an untouched field: its value is still that day and nothing changed it (a change takes the mark away, also from a
 * copy of the page that Back shows). More than a day apart no zone explains - the device's clock is wrong and the
 * server's day stays. Any fault leaves the field as the server filled it.
 *
 * Returns the last day the calendar has to allow when that is the server's (a clock that runs behind), else null.
 */
export function startOnOwnDay(field, now = new Date()) {
    try {
        const given = field.dataset.startsToday;
        const parts = FORM_DAY.exec(given ?? '');

        if (parts === null || field.value !== given) {
            return null;
        }

        const own = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate());
        const server = Date.UTC(Number(parts[3]), Number(parts[2]) - 1, Number(parts[1]));
        const days = Math.round((own - server) / 86400000);
        let latest = null;

        if (Math.abs(days) === 1) {
            const day = `${String(now.getDate()).padStart(2, '0')}.${String(now.getMonth() + 1).padStart(2, '0')}.${now.getFullYear()}`;
            field.value = day;
            // The form's checks that read the day (first try, the event's date) may have asked with the other one
            field.dispatchEvent(new Event('change', { bubbles: true }));
            // After it: in a form that came back (form_set_aside.js) the listener below is there already
            field.dataset.startsToday = day;
        } else if (days < 0) {
            latest = given;
        }

        field.addEventListener('change', () => delete field.dataset.startsToday, { once: true });

        return latest;
    } catch {
        return null;
    }
}

/**
 * flatpickr options of one `.date-picker` input: its `data-datepicker-options` (`userOptions`) with the visitor's
 * first day of the week on the page language's names (`l10n`: a flatpickr locale object, empty for English), and -
 * for a field with a calendar shown in a second input (`altInput`) - the weekday display. `defaultFormat` is
 * flatpickr.formatDate: every other format (the submitted value, aria labels) stays flatpickr's own. `touchFirst`
 * (isTouchFirst()) lets flatpickr hand the field to the device's own picker - flatpickr does so on phone and tablet
 * browsers (its user-agent check), never on a desktop one; a field may still refuse it with `disableMobile`.
 */
export function pickerOptions(userOptions, { pageLang, visitorLocale, l10n = {}, defaultFormat, touchFirst = false }) {
    const options = {
        disableMobile: !touchFirst,
        ...userOptions,
        locale: { ...l10n, firstDayOfWeek: firstDayOfWeek(visitorLocale, pageLang) },
    };
    // flatpickr takes its flags as booleans or "true"
    const on = (flag) => flag === true || flag === 'true';

    // A time field people may type in (`allowInput`): "1800" and "6 pm" are read too, and written back as HH:MM
    if (on(options.noCalendar) && on(options.allowInput)) {
        options.parseDate = (typed) => {
            const time = typedClockTime(typed);

            // Today, as flatpickr itself does: another year would rebuild a month switch a time field does not have
            return time === null ? undefined : new Date(new Date().setHours(...time.split(':').map(Number), 0, 0));
        };
        // What it cannot read is never wiped: flatpickr empties the field, the typed text comes back marked invalid
        // and goes to the server as typed, which refuses it on the field - an empty time is only one she emptied
        options.onReady = [...[options.onReady ?? []].flat(), (selected, text, instance) => keepUnreadableTime(instance)];
    }

    if (on(options.altInput) && !on(options.noCalendar)) {
        const seconds = on(options.enableTime) && on(options.enableSeconds);
        options.altFormat = seconds ? SHOWN_DAY_TIME_SECONDS : (on(options.enableTime) ? SHOWN_DAY_TIME : SHOWN_DAY);
        options.formatDate = (date, format, locale) => {
            if (SHOWN.includes(format)) {
                try {
                    return formatShown(date, pageLang, format !== SHOWN_DAY, format === SHOWN_DAY_TIME_SECONDS);
                } catch {
                    const fallback = { [SHOWN_DAY]: 'd.m.Y', [SHOWN_DAY_TIME]: 'd.m.Y H:i', [SHOWN_DAY_TIME_SECONDS]: 'd.m.Y H:i:S' };

                    return defaultFormat(date, fallback[format], locale);
                }
            }

            return defaultFormat(date, format, locale);
        };
    }

    return options;
}

/**
 * A typed time field (`allowInput`, no calendar): the text flatpickr could not read (parseDate() = undefined, so it
 * empties the field on leaving it) is put back and the field marked `is-invalid` (`aria-invalid`), with the field's
 * `data-datepicker-unreadable` text in a line after it; a time it reads, or an emptied field, takes the mark away.
 * The form is never stopped - the server reads the same text (TypedClockTime) and refuses it on the field.
 * A bare hour read as a morning ("7" = 07:00, readAsMorning()) is said in a line after it with the field's
 * `data-datepicker-morning` text (%time% = as read, %evening% = 12 hours later) - a heads-up, the value stays.
 */
export function keepUnreadableTime(instance) {
    const input = instance.input;
    let typed = input.value;

    // (defined below; an emptied field is fine as it is - flatpickr sees no change to make there)
    let mark = () => {};

    // Typed since the last change: only what was typed is said as a morning, a time picked in the spinner is meant
    let fresh = false;
    let saidMorning = null;

    input.addEventListener('input', () => {
        typed = input.value;
        fresh = true;

        if (typed.trim() === '') {
            mark(false);
        }
    });

    // Emptied on purpose (the × button, clear()) is empty - flatpickr's own clear(false) inside setDate() is the wipe
    const clear = instance.clear;
    instance.clear = (triggerChange, ...rest) => {
        if (triggerChange !== false) {
            typed = '';
        }

        return clear(triggerChange, ...rest);
    };

    mark = (unreadable) => {
        input.classList.toggle('is-invalid', unreadable);

        if (unreadable) {
            input.setAttribute('aria-invalid', 'true');
        } else {
            input.removeAttribute('aria-invalid');
        }

        const text = input.dataset.datepickerUnreadable;
        let line = input.nextElementSibling?.matches?.('[data-datepicker-unreadable-line]') ? input.nextElementSibling : null;

        if (unreadable && text && line === null) {
            line = input.ownerDocument.createElement('span');
            line.className = 'invalid-feedback d-block';
            line.dataset.datepickerUnreadableLine = '';
            line.textContent = text;
            input.after(line);
        }

        if (line !== null) {
            line.hidden = !unreadable;
        }
    };

    // A page shown again with what could not be read (the server refused it): flatpickr emptied it on setting up
    const given = (input.getAttribute('value') ?? '').trim();

    if (given !== '' && input.value === '' && typedClockTime(given) === null) {
        typed = given;
        input.value = given;
        mark(true);
    }

    const morning = (read) => {
        const text = input.dataset.datepickerMorning;
        let line = input.parentElement?.querySelector(':scope > [data-datepicker-morning-line]') ?? null;

        if (read !== null && text && line === null) {
            line = input.ownerDocument.createElement('span');
            line.className = 'form-text d-block';
            line.dataset.datepickerMorningLine = '';
            line.setAttribute('role', 'status');
            (input.nextElementSibling?.matches?.('[data-datepicker-unreadable-line]') ? input.nextElementSibling : input).after(line);
        }

        if (line !== null) {
            const evening = read === null ? '' : `${String(Number(read.slice(0, 2)) + 12).padStart(2, '0')}${read.slice(2)}`;
            line.textContent = read === null ? '' : text.replace('%time%', read).replace('%evening%', evening);
            line.hidden = read === null;
        }
    };

    instance.config.onChange.push((selected) => {
        const kept = typed.trim();

        if (selected.length === 0 && kept !== '' && typedClockTime(kept) === null) {
            input.value = kept;
            mark(true);
            morning(null);

            return;
        }

        if (fresh || input.value !== saidMorning) {
            saidMorning = fresh && selected.length > 0 && readAsMorning(kept) ? typedClockTime(kept) : null;
            morning(saidMorning);
        }

        fresh = false;
        typed = input.value;
        mark(false);
    });
}

/**
 * The device's own input flatpickr made on a phone (`instance.mobileInput`): in the normal tab order (flatpickr gives it
 * tabindex 1) and a date-time field's min with its time (flatpickr writes the day only, which the browser ignores
 * there); its max = the end of the max's day ("today" as a moment would be midnight and refuse the rest of the day).
 */
export function fitDeviceInput(instance) {
    const input = instance?.mobileInput;

    if (!input) {
        return;
    }

    input.removeAttribute('tabindex');

    if (input.type === 'datetime-local' && instance.config.minDate) {
        input.min = instance.formatDate(instance.config.minDate, 'Y-m-d\\TH:i');
    }

    if (input.type === 'datetime-local' && instance.config.maxDate) {
        input.max = `${instance.formatDate(instance.config.maxDate, 'Y-m-d')}T23:59`;
    }
}

/**
 * An optional field (not `required`) can be emptied again: a small × after the day our calendar shows (flatpickr's
 * inputs are read-only, a click on the chosen day keeps it). Not on a phone - the device's picker has its own Clear /
 * Reset - nor for many days at once. A field with its own icon at the end (`pe-5` + an `i.position-absolute.end-0` next
 * to it) keeps the icon and gets the × just before it, never over it. Else inside an `.input-group` it is the group's
 * last button, elsewhere it sits over the input's end in a `.date-picker-box`. `clear()` fires change + input on the
 * field (Live models, forms' scripts).
 * Kept on the instance as `datePickerClear` (the apps' refresh keeps what belongs to a living field) and taken away
 * with it on destroy.
 */
export function addClearButton(instance, label, doc = globalThis.document) {
    const field = instance?.input;

    if (!field || instance.mobileInput || instance.config.mode !== 'single' || field.required || field.disabled || !label) {
        return null;
    }

    const shown = instance.altInput ?? field;
    const button = doc.createElement('button');
    button.type = 'button';
    button.className = 'date-picker-clear';
    button.setAttribute('aria-label', label);
    button.setAttribute('title', label);
    button.innerHTML = '<i class="bi bi-x-lg" aria-hidden="true"></i>';

    let box = null;
    const hasEndIcon = [...(shown.parentElement?.children ?? [])]
        .some((sibling) => sibling.matches('i.position-absolute.end-0'));

    if (hasEndIcon) {
        button.classList.add('date-picker-clear--before-icon');
        shown.after(button);
    } else if (shown.parentElement?.classList.contains('input-group')) {
        button.classList.add('btn', 'btn-outline-secondary');
        shown.after(button);
    } else {
        box = doc.createElement('span');
        box.className = 'date-picker-box';
        shown.before(box);
        box.append(shown, button);
    }

    const sync = () => {
        button.hidden = instance.selectedDates.length === 0;
    };
    sync();

    button.addEventListener('click', () => {
        instance.clear();
        shown.focus();
    });
    instance.config.onChange.push(sync);
    instance.config.onValueUpdate.push(sync);
    instance.config.onDestroy.push(() => {
        button.remove();

        if (box !== null && box.isConnected) {
            box.replaceWith(...box.childNodes);
        }
    });
    instance.datePickerClear = { button, box };

    return instance.datePickerClear;
}
