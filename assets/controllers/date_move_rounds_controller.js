/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { dateLocale } from '../date_locale.js';

/**
 * "Move the rounds too" on the edit event form (templates/edit_competition.html.twig, docs/features/competitions-management/
 * README.md "Moving an event's date"): asked only once the start date differs from the saved one (smart forms - a
 * question that changes nothing is not asked). Without JavaScript the checkbox is simply visible. The date picker
 * (flatpickr) writes the original input and fires its change event, which bubbles here.
 *
 * Under the checkbox, the concrete effect: "The start moves from 15.06.2027 to 22.06.2027 - …" (the `effect` value,
 * translated, with %from% and %to%) - Jan did not understand the bare checkbox. Rounds that have to stay say why instead
 * (the same `option` target).
 *
 * The end date follows, while it still shows the saved end (or the one this controller put there), by the same number of
 * days: always where the rounds move along (`moves`), else only an event of one day or an end that would lie before the new
 * start. The line `followed` says it, the organiser can change it; the server saves what was submitted.
 *
 * A date of a series whose name ends with its day ("Puzzle Night 4 February 2027"): `rename` offers the name with the new day
 * once the date changes and while the name field is untouched - the server applies it under the same two conditions.
 */
export default class extends Controller {
    static targets = ['date', 'end', 'option', 'effect', 'followed', 'rename', 'renameEffect'];

    static values = {
        original: String,
        originalEnd: String,
        effect: String,
        moves: Boolean,
        name: String,
        nameBase: String,
        nameLocale: String,
        nameField: String,
        nameEffect: String,
    };

    connect() {
        this.followedEnd = this.originalEndValue;
        this.update();
        this.connected = true;
    }

    update() {
        if (!this.hasDateTarget) {
            return;
        }

        const start = this.dateTarget.value.trim();

        if (this.hasOptionTarget) {
            const hidden = this.optionTarget.hidden;
            this.optionTarget.hidden = start === this.originalValue || start === '';

            // It comes under the calendar or the save bar: nobody saves without having seen it
            if (hidden && !this.optionTarget.hidden && this.connected) {
                requestAnimationFrame(() => this.optionTarget.scrollIntoView({ block: 'nearest' }));
            }
        }

        this.showEffect(start);
        this.offerName(start);
        this.followEnd(start);

        if (this.hasFollowedTarget) {
            this.followedTarget.hidden = this.endTarget.value.trim() === this.originalEndValue || this.endTarget.value.trim() !== this.followedEnd;
        }
    }

    showEffect(start) {
        if (!this.hasEffectTarget) {
            return;
        }

        const days = daysBetween(this.originalValue, start);

        if (days === null || days === 0 || this.effectValue === '') {
            this.effectTarget.hidden = true;

            return;
        }

        this.effectTarget.textContent = this.effectValue.replace('%from%', inWords(this.originalValue)).replace('%to%', inWords(start));
        this.effectTarget.hidden = false;
    }

    offerName(start) {
        if (!this.hasRenameTarget) {
            return;
        }

        const days = daysBetween(this.originalValue, start);
        const typed = document.querySelector(this.nameFieldValue)?.value.trim();

        this.renameTarget.hidden = days === null || days === 0 || typed !== this.nameValue;

        if (this.renameTarget.hidden) {
            return;
        }

        this.renameEffectTarget.textContent = this.nameEffectValue.replace('%name%', () => this.nameBaseValue + inWords(start, this.nameLocaleValue));
        this.renameEffectTarget.hidden = false;
    }

    followEnd(start) {
        if (!this.hasEndTarget || this.originalEndValue === '' || this.endTarget.value.trim() !== this.followedEnd) {
            return;
        }

        const days = daysBetween(this.originalValue, start);

        if (days === null) {
            return;
        }

        const follows = this.movesValue || this.originalEndValue === this.originalValue || parseDay(this.originalEndValue) < parseDay(start);
        const end = follows ? addDays(this.originalEndValue, days) : this.originalEndValue;

        if (end === null || end === this.endTarget.value.trim()) {
            return;
        }

        this.followedEnd = end;

        if (this.endTarget._flatpickr) {
            // false: no change event - the end date's own listeners have nothing to do with it
            this.endTarget._flatpickr.setDate(end, false, 'd.m.Y');
        } else {
            this.endTarget.value = end;
        }
    }
}

// d.m.Y (the form's format) → UTC midnight in ms, null when unreadable
function parseDay(value) {
    const match = /^(\d{1,2})\.(\d{1,2})\.(\d{4})$/.exec(value);

    return match ? Date.UTC(Number(match[3]), Number(match[2]) - 1, Number(match[1])) : null;
}

// "28 March 2027" in the page's language
function inWords(value, locale = document.documentElement.lang) {
    const day = parseDay(value);

    return day === null ? value : new Intl.DateTimeFormat(dateLocale(locale), { dateStyle: 'long', timeZone: 'UTC' }).format(day);
}

function daysBetween(from, to) {
    const a = parseDay(from);
    const b = parseDay(to);

    return a === null || b === null ? null : Math.round((b - a) / 86400000);
}

function addDays(value, days) {
    const day = parseDay(value);

    if (day === null) {
        return null;
    }

    const moved = new Date(day + days * 86400000);
    const pad = (n) => String(n).padStart(2, '0');

    return `${pad(moved.getUTCDate())}.${pad(moved.getUTCMonth() + 1)}.${moved.getUTCFullYear()}`;
}
