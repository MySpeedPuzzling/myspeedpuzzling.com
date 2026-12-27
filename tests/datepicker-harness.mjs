// Runs assets/datepicker_locale.js (the date picker's first day of the week and weekday display) for what
// tests/DatePickerScriptTest.php hands over on stdin, and prints the results as JSON. `pickers` builds the real
// flatpickr (the project's node_modules) in jsdom with the options datepicker_controller.js hands it. The test runs
// this under several TZ values: flatpickr works on the browser's own wall time.

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { typedClockTime } from '../assets/typed_clock_time.js';
import { addClearButton, firstDayOfWeek, fitDeviceInput, formatShown, isTouchFirst, keepGivenValue, labelShownInput, openOverWindow, pickerOptions, regionFirstDay, startOnOwnDay } from '../assets/datepicker_locale.js';

const require = createRequire(import.meta.url);
const input = JSON.parse(readFileSync(0, 'utf8'));

// A browser without week info on Intl.Locale (Firefox): both ways of asking are taken away while `run` runs
function withoutWeekInfo(run) {
    const proto = Intl.Locale.prototype;
    const saved = ['getWeekInfo', 'weekInfo'].map((name) => [name, Object.getOwnPropertyDescriptor(proto, name)]);

    for (const [name, descriptor] of saved) {
        if (descriptor) {
            delete proto[name];
        }
    }

    try {
        return run();
    } finally {
        for (const [name, descriptor] of saved) {
            if (descriptor) {
                Object.defineProperty(proto, name, descriptor);
            }
        }
    }
}

const firstDay = ({ visitor, page, noWeekInfo }) => (noWeekInfo
    ? withoutWeekInfo(() => firstDayOfWeek(visitor, page))
    : firstDayOfWeek(visitor, page));

// Every region the engine knows: its own CLDR first day against the table used without week info
function regionMismatches() {
    const letters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    const mismatches = [];

    for (const a of letters) {
        for (const b of letters) {
            const region = a + b;
            let engine;

            try {
                engine = new Intl.Locale(`und-${region}`).getWeekInfo().firstDay % 7;
            } catch {
                continue;
            }

            const table = withoutWeekInfo(() => firstDayOfWeek(`und-${region}`, 'en'));

            if (engine !== table) {
                mismatches.push(`${region}: CLDR ${engine}, table ${table}`);
            }
        }
    }

    return mismatches;
}

// "2026-10-05" (+ "18:45") as flatpickr holds it: a Date at that wall time in the process's zone
function wallTime(day, time) {
    const [year, month, date] = day.split('-').map(Number);
    const [hours, minutes] = (time || '00:00').split(':').map(Number);

    return new Date(year, month - 1, date, hours, minutes);
}

function setupDom(lang) {
    const { JSDOM } = require('jsdom');
    const dom = new JSDOM(`<!doctype html><html lang="${lang}"><body><label for="field">Starting</label><input type="text" id="field" class="date-picker" aria-describedby="field_help"><p class="form-end-wrong"><a href="#field">Go there</a></p></body></html>`, { pretendToBeVisual: true });

    for (const name of ['window', 'document', 'HTMLElement', 'Node', 'Event', 'MouseEvent', 'KeyboardEvent', 'FocusEvent', 'CustomEvent']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? dom.window : (name === 'document' ? dom.window.document : dom.window[name]), configurable: true, writable: true });
    }

    return dom;
}

const L10N = { cs: 'Czech', de: 'German', es: 'Spanish', fr: 'French', ja: 'Japanese' };

// One .date-picker input as the page renders it (value = what the server put in, e.g. on a 422 re-render), its
// picker built like datepicker_controller.js does, then optionally a click on a day of the open month
function picker({ lang, visitor, options, value, click, refused = false }) {
    const dom = setupDom(lang);
    const flatpickr = require('flatpickr');
    const l10n = L10N[lang] ? require(`flatpickr/dist/l10n/${lang}.js`)[L10N[lang]] : {};
    const element = dom.window.document.querySelector('input');
    element.value = value;
    element.classList.toggle('is-invalid', refused);

    const instance = flatpickr(element, pickerOptions(options, { pageLang: lang, visitorLocale: visitor, l10n, defaultFormat: flatpickr.formatDate }));
    labelShownInput(element, instance.altInput);
    const labelledBy = instance.altInput ? instance.altInput.getAttribute('aria-labelledby') : null;
    const days = () => [...instance.daysContainer.querySelectorAll('.flatpickr-day')];
    const result = {
        weekdays: instance.weekdayContainer ? [...instance.weekdayContainer.querySelectorAll('.flatpickr-weekday')].map((day) => day.textContent.trim()) : [],
        value: element.value,
        shown: instance.altInput ? instance.altInput.value : null,
        shownClass: instance.altInput ? instance.altInput.className : null,
        // The visible input's accessible name (its aria-labelledby's text) and description
        shownName: labelledBy ? dom.window.document.getElementById(labelledBy)?.textContent ?? null : null,
        shownInvalid: instance.altInput ? instance.altInput.getAttribute('aria-invalid') : null,
        shownDescribedBy: instance.altInput ? instance.altInput.getAttribute('aria-describedby') : null,
        // Where "Go there" of a refused form leads: never to the hidden original
        goesToShown: dom.window.document.querySelector(dom.window.document.querySelector('.form-end-wrong a').getAttribute('href')) === (instance.altInput ?? element),
        // The column (0 = first) of every day of the open month, by its aria label ("October 5, 2026")
        columns: instance.daysContainer ? Object.fromEntries(days().filter((day) => !day.classList.contains('prevMonthDay') && !day.classList.contains('nextMonthDay')).map((day) => [day.getAttribute('aria-label'), days().indexOf(day) % 7])) : {},
    };

    if (click) {
        const day = days().find((cell) => cell.getAttribute('aria-label') === click);
        day.dispatchEvent(new dom.window.MouseEvent('click', { bubbles: true }));
        result.clickedValue = element.value;
        result.clickedShown = instance.altInput ? instance.altInput.value : null;
    }

    instance.destroy();
    dom.window.close();

    return result;
}

const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Hotwire Native iOS';
const DESKTOP = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

// One field on a device: `userAgent` (phone / desktop) and `touchFirst` (what isTouchFirst() said), built like
// datepicker_controller.js does. Then what the player does on the device's own input (`nativeValue`, its change event)
// or a script's setDate (`setDate`: [value, format]) - with what the form's field holds and which events it fired.
function device({ userAgent, touchFirst, options, value, nativeValue, setDate, label = true, required = true, group = false, icon = false }) {
    const dom = setupDom('en');
    const doc = dom.window.document;
    Object.defineProperty(globalThis, 'navigator', { value: { userAgent: userAgent === 'phone' ? PHONE : DESKTOP, language: 'en-GB' }, configurable: true, writable: true });

    if (!label) {
        doc.querySelector('label').remove();
        doc.querySelector('.form-end-wrong').remove();
    }

    if (group) {
        const wrapper = doc.createElement('div');
        wrapper.className = group === true ? 'input-group' : group;
        doc.querySelector('input').before(wrapper);
        wrapper.append(doc.querySelector('input'));

        if (icon) {
            wrapper.insertAdjacentHTML('beforeend', '<i class="ci-calendar position-absolute top-50 end-0 translate-middle-y me-3"></i>');
        }
    }

    const flatpickr = require('flatpickr');
    const element = doc.querySelector('input');
    element.value = value ?? '';
    element.required = required;
    const fired = [];
    element.addEventListener('change', () => fired.push('change'));
    element.addEventListener('input', () => fired.push('input'));

    const instance = flatpickr(element, pickerOptions(options, { pageLang: 'en', visitorLocale: 'en-GB', defaultFormat: flatpickr.formatDate, touchFirst }));
    const native = instance.mobileInput ?? null;

    if (native) {
        fitDeviceInput(instance);
        labelShownInput(element, native, { retarget: true });
    } else {
        addClearButton(instance, 'Clear', doc);
    }
    const clear = instance.datePickerClear ?? null;

    const result = {
        native: native !== null,
        nativeType: native?.type ?? null,
        nativeValue: native?.value ?? null,
        nativeMin: native?.min || null,
        nativeMax: native?.max || null,
        nativeRequired: native?.required ?? null,
        nativeTabindex: native?.getAttribute('tabindex') ?? null,
        nativeIsField: native ? native.classList.contains('date-picker') && native.classList.contains('flatpickr-mobile') : null,
        labelFor: doc.querySelector('label')?.htmlFor ?? null,
        nativeId: native?.id || null,
        goesTo: doc.querySelector('.form-end-wrong a')?.getAttribute('href') ?? null,
        fieldType: element.type,
        value: element.value,
    };

    if (nativeValue !== undefined && native) {
        native.value = nativeValue;
        native.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
        result.afterNative = element.value;
    }

    if (setDate) {
        instance.setDate(setDate[0], true, setDate[1]);
        result.afterSetDate = element.value;
        result.nativeAfterSetDate = native?.value ?? null;
    }

    if (clear) {
        result.clearShownAtStart = !clear.button.hidden;
        result.clearInBox = clear.box !== null && clear.box.contains(instance.altInput ?? element);
        result.clearClasses = clear.button.className;
        result.clearAfterShown = clear.button.previousElementSibling === (instance.altInput ?? element);
        clear.button.click();
        result.afterClear = element.value;
        result.clearShownAfterClear = !clear.button.hidden;
    }

    result.fired = fired;
    result.hasClear = clear !== null;
    instance.destroy();
    result.leftAfterDestroy = doc.querySelectorAll('.date-picker-box, .date-picker-clear').length;
    dom.window.close();

    return result;
}

// What an organiser types into a time field with `allowInput`, then leaves it: what the form's field holds
// (`marks`: " !" after a value the field marks unreadable, with its line's text when it shows one)
function typedInPicker({ options, typed, given = '', placeholder = '', marks = false, unreadable = '', morning = '' }) {
    const dom = setupDom('en');
    const flatpickr = require('flatpickr');
    const element = dom.window.document.querySelector('input');
    element.placeholder = placeholder;
    element.value = given;
    element.dataset.datepickerUnreadable = unreadable;
    element.dataset.datepickerMorning = morning;
    keepGivenValue(element);
    const instance = flatpickr(element, pickerOptions(options, { pageLang: 'en', visitorLocale: 'en-US', defaultFormat: flatpickr.formatDate }));
    const values = typed.map((text) => {
        // null = left as the page gave it
        if (text === null) {
            return element.value;
        }

        element.focus();
        element.value = text;
        element.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
        element.blur();

        if (!marks) {
            return element.value;
        }

        const line = element.nextElementSibling?.matches('[data-datepicker-unreadable-line]') && !element.nextElementSibling.hidden ? ` (${element.nextElementSibling.textContent})` : '';

        const said = element.parentElement.querySelector('[data-datepicker-morning-line]');
        const morningLine = said && !said.hidden ? ` = ${said.textContent}` : '';

        return element.value + (element.classList.contains('is-invalid') && element.getAttribute('aria-invalid') === 'true' ? ` !${line}` : '') + morningLine;
    });

    instance.destroy();
    dom.window.close();

    return values;
}

// A field in a window (`.modal`): what Escape and scrolling do while its calendar is open, after it is closed, and when the
// form is taken away with the calendar open
function overWindow() {
    const dom = setupDom('en');
    const doc = dom.window.document;
    const flatpickr = require('flatpickr');
    const element = doc.querySelector('input');
    const modal = doc.createElement('div');
    modal.className = 'modal';
    modal.innerHTML = '<div class="modal-body"></div>';
    element.before(modal);
    modal.firstChild.append(element);
    const make = () => {
        const made = flatpickr(element, pickerOptions({ altInput: true, dateFormat: 'd.m.Y' }, { pageLang: 'en', visitorLocale: 'en-GB', defaultFormat: flatpickr.formatDate }));
        openOverWindow(made);
        return made;
    };
    let instance = make();
    let windowHeard = 0;
    doc.addEventListener('keydown', (event) => { windowHeard += event.key === 'Escape' ? 1 : 0; });
    const escape = () => (instance.altInput ?? doc.body).dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    let placed = 0;
    const count = () => {
        const place = instance._positionCalendar;
        instance._positionCalendar = (...given) => { placed += 1; return place(...given); };
    };
    const scrolls = () => {
        placed = 0;
        modal.firstChild.dispatchEvent(new dom.window.Event('scroll'));
        return placed;
    };

    count();
    instance.open();
    const result = { opened: instance.isOpen, placedOnScroll: scrolls() };
    escape();
    result.openAfterEscape = instance.isOpen;
    result.windowHeardFirst = windowHeard;
    result.placedWhenClosed = scrolls();
    escape();
    result.windowHeardSecond = windowHeard;

    instance.open();
    instance.destroy();
    result.calendarsLeft = doc.querySelectorAll('.flatpickr-calendar').length;
    doc.body.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    result.windowHeardThird = windowHeard;
    dom.window.close();

    return result;
}

const dayText = (date) => [date.getDate(), date.getMonth() + 1].map((part) => String(part).padStart(2, '0')).join('.') + `.${date.getFullYear()}`;

// The add form's date in a fresh form: the server's day, `now` = the device's clock
function startingDay({ now, server, value = server, broken = false }) {
    const dom = setupDom('en');
    const element = dom.window.document.querySelector('input');
    const changes = [];
    element.value = value;

    if (server !== null) {
        element.dataset.startsToday = server;
    }

    element.addEventListener('change', () => changes.push(element.value));
    const latest = startOnOwnDay(element, broken ? null : new Date(now));
    const result = { value: element.value, mark: element.dataset.startsToday ?? null, latest, changes };
    dom.window.close();

    return result;
}

// The same through the real flatpickr, its calendar and the device's own input. `offset` = how many days the server's day
// is from the device's today (flatpickr's "today" is the real one)
function startingDayInField({ offset, touchFirst }) {
    const dom = setupDom('en');
    const doc = dom.window.document;
    Object.defineProperty(globalThis, 'navigator', { value: { userAgent: touchFirst ? PHONE : DESKTOP, language: 'en-GB' }, configurable: true, writable: true });
    const flatpickr = require('flatpickr');
    const element = doc.querySelector('input');
    const server = new Date();
    server.setDate(server.getDate() + offset);
    element.value = dayText(server);
    element.dataset.startsToday = element.value;
    const make = () => {
        const options = { altInput: true, dateFormat: 'd.m.Y', maxDate: 'today' };
        const latest = startOnOwnDay(element);

        if (latest !== null) {
            options.maxDate = latest;
        }

        return flatpickr(element, pickerOptions(options, { pageLang: 'en', visitorLocale: 'en-GB', defaultFormat: flatpickr.formatDate, touchFirst }));
    };
    let instance = make();
    const state = () => ({
        sent: element.value,
        seen: instance.mobileInput ? instance.mobileInput.value : instance.altInput.value,
        chosen: instance.selectedDates.length,
        marked: element.dataset.startsToday !== undefined,
    });
    const result = { native: instance.mobileInput !== undefined, today: dayText(new Date()), server: dayText(server), fresh: state() };

    // "When was it?" and the player's own pick: a day set with its change event is theirs, also once the field is set up again
    const typed = new Date();
    typed.setDate(typed.getDate() - 1);

    if (instance.mobileInput) {
        instance.mobileInput.value = `${typed.getFullYear()}-${String(typed.getMonth() + 1).padStart(2, '0')}-${String(typed.getDate()).padStart(2, '0')}`;
        instance.mobileInput.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    } else {
        instance.setDate(dayText(typed), true, 'd.m.Y');
    }

    result.typed = dayText(typed);
    result.picked = state();
    instance.destroy();
    instance = make();
    result.again = state();
    instance.destroy();
    dom.window.close();

    return result;
}

// isTouchFirst() for a window whose matchMedia answers `touch` for "(hover: none) and (pointer: coarse)"
const touchFirstOf = ({ touch, broken }) => isTouchFirst(broken ? { matchMedia: () => { throw new Error('no'); } } : {
    matchMedia: (query) => ({ matches: query === '(hover: none) and (pointer: coarse)' ? touch : false }),
});

process.stdout.write(JSON.stringify({
    startingDays: (input.startingDays ?? []).map(startingDay),
    startingDaysInField: (input.startingDaysInField ?? []).map(startingDayInField),
    clockTimes: (input.clockTimes ?? []).map(typedClockTime),
    overWindow: input.overWindow ? overWindow() : null,
    typedInPicker: (input.typedInPicker ?? []).map(typedInPicker),
    devices: (input.devices ?? []).map(device),
    touchFirst: (input.touchFirst ?? []).map(touchFirstOf),
    firstDays: (input.firstDays ?? []).map(firstDay),
    regions: (input.regions ?? []).map((region) => regionFirstDay(region)),
    mismatches: input.parity ? regionMismatches() : [],
    shown: (input.shown ?? []).map(({ day, time, lang }) => formatShown(wallTime(day, time), lang, Boolean(time))),
    pickers: (input.pickers ?? []).map(picker),
}));
