/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { chooseTranslation } from '../translation_choice.js';

/**
 * The rounds of the registration settings (templates/event_manage/_registration_rounds.html.twig). Nothing is saved until Save.
 * - "Same number for every round" writes one number into every round's field that counts people - a number of people never
 *   becomes a number of teams. Its button waits for a number, so an empty field never takes every limit away.
 * - "One person registers the whole pair or team": the number counts teams from then on. It is worked out at once, the same way
 *   the server does it (Value/WholeTeamPlaces), and a sentence says so; ticked off again the number typed before is back.
 *   An empty number stays empty.
 */
export default class extends Controller {
    static targets = ['same', 'number', 'fill', 'place', 'round'];
    static values = { texts: Object };

    connect() {
        // Typed numbers of a round before its tick changed them: {people, teams}
        this.before = new WeakMap();

        if (this.hasSameTarget) {
            this.sameTarget.hidden = false;
            this.allWords = this.fillTarget.textContent;
            this.ready();
        }
    }

    ready() {
        const places = this.peoplePlaces();

        if (this.hasRoundTarget) {
            this.sameTarget.hidden = places.length < 2;
            this.fillTarget.textContent = places.length === this.placeTargets.length ? this.allWords : this.counted('same', places.length);
        }

        this.fillTarget.disabled = this.numberTarget.value.trim() === '';
    }

    fill() {
        if (this.fillTarget.disabled) {
            return;
        }

        const places = this.peoplePlaces();

        for (const place of places) {
            place.value = this.numberTarget.value;
        }

        // organizer-edit-form counts what is not saved by the form's events
        places[0]?.dispatchEvent(new Event('input', { bubbles: true }));
        places[0]?.dispatchEvent(new Event('change', { bubbles: true }));
    }

    count({ target }) {
        const round = target.closest('[data-round-places-target="round"]');
        const place = this.placeOf(round);
        const size = Number(round.dataset.size);
        const typed = /^\d+$/.test(place.value.trim()) ? Number(place.value) : null;
        const before = this.before.get(round);
        let numbers = null;

        if (typed !== null && typed > 0) {
            if (target.checked) {
                numbers = { people: typed, teams: before?.people === typed ? before.teams : Math.max(1, Math.floor(typed / size)) };
            } else {
                numbers = { people: before?.teams === typed ? before.people : Math.min(Number(place.max), typed * size), teams: typed };
            }

            this.before.set(round, numbers);
            place.value = target.checked ? numbers.teams : numbers.people;
        }

        this.show(round, target.checked);
        round.querySelector('[data-round-places-said]').textContent = numbers === null ? '' : this.changed(round, numbers, target.checked);
        place.dispatchEvent(new Event('input', { bubbles: true }));
    }

    /** Undo or Cancel put the fields back: the words follow */
    restored() {
        for (const round of this.roundTargets) {
            const whole = round.querySelector('[data-round-places-whole]');

            if (whole !== null && !whole.disabled) {
                this.before.delete(round);
                this.show(round, whole.checked);
                round.querySelector('[data-round-places-said]').textContent = '';
            }
        }
    }

    show(round, teams) {
        const place = this.placeOf(round);
        const unit = round.querySelector('[data-round-places-unit]');
        round.dataset.unit = teams ? round.dataset.category : 'people';
        round.querySelector('[data-round-places-counts]').value = teams ? 'teams' : 'people';
        unit.textContent = teams ? unit.dataset.teams : unit.dataset.people;
        place.setAttribute('aria-label', teams ? place.dataset.labelTeams : place.dataset.labelPeople);

        if (this.hasSameTarget) {
            this.ready();
        }
    }

    /** A number and its word stay on one line: "20 pairs" */
    changed(round, { people, teams }, toTeams) {
        const together = (key, count) => this.counted(key, count).replaceAll(' ', '\u00a0');

        return this.counted(toTeams ? 'toTeams' : 'toPeople', toTeams ? people : teams)
            .replaceAll('%people%', together('people', people))
            .replaceAll('%teams%', together(round.dataset.category, teams));
    }

    counted(key, count) {
        const text = this.textsValue[key];

        return (chooseTranslation(text.message, count, text.locale) ?? text.message).replaceAll('%count%', String(count));
    }

    placeOf(round) {
        return round.querySelector('[data-round-places-target="place"]');
    }

    peoplePlaces() {
        return this.placeTargets.filter((place) => (place.closest('[data-round-places-target="round"]')?.dataset.unit ?? 'people') === 'people');
    }
}
