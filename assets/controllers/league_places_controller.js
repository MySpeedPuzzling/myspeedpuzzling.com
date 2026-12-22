/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

const SEASON_DELAY_MS = 250;
const SIDE_PICKS = 4;

/**
 * The league wizard's "Where and when do you play?" (templates/league_wizard/places.html.twig) - every part of it works
 * without this script once "Show the nights" is pressed, the script only answers sooner:
 * - the season's weeks (target `season`, a turbo frame) are read again from the server for the answers so far whenever
 *   the first night, the number of weeks, a weekday or a skipped week changes - the calendar is never counted here;
 * - the awards night follows the season (a week after its last night) until the organiser picks another day;
 * - "Plays for": the sides typed at the other places are one tap away, and while only one side has a place the
 *   page says which place is missing, next to the button that adds it;
 * - "Each place has its own ranking" is asked once two places have a name;
 * - "Create the nights" writes what the preview above the form shows: with an answer changed since, it makes way for
 *   "Show the nights again" ([data-league-wizard-stale]) until the answers are the previewed ones again.
 */
export default class extends Controller {
    static targets = ['season', 'place', 'side', 'picks', 'addPlace', 'oneSide', 'awardsDate', 'rankedApart'];

    connect() {
        this.awardsDefault = this.seasonAwardsDefault();
        this.rememberPreviewed();
        this.updateSides();
    }

    disconnect() {
        clearTimeout(this.seasonTimer);
    }

    changed(event) {
        if (/\[(firstNight|weeks|weekday)\]$|\[skippedWeeks\]/.test(event.target.name ?? '')) {
            this.readSeasonSoon();
        }

        if (event.target.name?.endsWith('[awardsNight]')) {
            this.followAwards();
        }

        this.updateSides();
        this.updatePreview();
    }

    rowsChanged() {
        this.readSeasonSoon();
        this.updateSides();
        this.updatePreview();
    }

    answers() {
        return new URLSearchParams(new FormData(this.element)).toString();
    }

    createForm() {
        return document.querySelector('[data-league-wizard-create-nights]');
    }

    // Kept on the element: Back brings the page from Turbo's cache with the changed answers in it
    rememberPreviewed() {
        const create = this.createForm();

        if (create && create.dataset.previewed === undefined) {
            create.dataset.previewed = this.answers();
        }
    }

    updatePreview() {
        const create = this.createForm();

        if (create) {
            const changed = this.answers() !== create.dataset.previewed;
            create.hidden = changed;
            document.querySelector('[data-league-wizard-stale]').hidden = !changed;
        }
    }

    readSeasonSoon() {
        clearTimeout(this.seasonTimer);
        this.seasonTimer = setTimeout(() => {
            this.focusedId = this.seasonTarget.contains(document.activeElement) ? document.activeElement.id : null;
            this.seasonTarget.src = `${this.element.getAttribute('action')}?${new URLSearchParams(new FormData(this.element))}`;
        }, SEASON_DELAY_MS);
    }

    seasonLoaded(event) {
        if (event.target !== this.seasonTarget) {
            return;
        }

        // A week ticked with the keyboard keeps the focus
        if (this.focusedId) {
            document.getElementById(this.focusedId)?.focus({ preventScroll: true });
            this.focusedId = null;
        }

        this.followAwards();
        this.updatePreview();
    }

    seasonAwardsDefault() {
        return this.seasonTarget.querySelector('[data-awards-default]')?.dataset.awardsDefault ?? '';
    }

    // The proposed day until another one is picked
    followAwards() {
        const proposed = this.seasonAwardsDefault();
        const field = this.awardsDateTarget;

        if (field.value === '' || field.value === this.awardsDefault) {
            if (field._flatpickr) {
                field._flatpickr.setDate(proposed, false, 'Y-m-d');
            } else {
                field.value = proposed;
            }
        }

        this.awardsDefault = proposed;
    }

    updateSides() {
        const places = this.placeTargets.map((place) => ({
            side: place.querySelector('[data-league-places-target~="side"]'),
            picks: place.querySelector('[data-league-places-target~="picks"]'),
            filled: (place.querySelector('input[name$="[name]"]')?.value.trim() ?? '') !== '',
        }));
        const venues = new Set(this.placeTargets.map((place) => (place.querySelector('input[name$="[name]"]')?.value.trim().replace(/\s+/g, ' ') ?? '').toLowerCase()).filter((name) => name !== ''));

        if (this.hasRankedApartTarget) {
            this.rankedApartTarget.hidden = venues.size < 2;
        }

        const sides = new Map();

        for (const { side } of places) {
            const name = side.value.trim();

            if (name !== '' && !sides.has(name.toLowerCase())) {
                sides.set(name.toLowerCase(), name);
            }
        }

        for (const { side, picks } of places) {
            const names = side.value.trim() === '' ? [...sides.values()].slice(0, SIDE_PICKS) : [];
            picks.replaceChildren(...names.map((name) => this.pickButton(name, side)));
            picks.hidden = names.length === 0;
        }

        const competing = this.element.querySelector('input[name$="[sides]"]:checked')?.value === '1';
        const withPlace = new Set(places.filter(({ side, filled }) => filled && side.value.trim() !== '').map(({ side }) => side.value.trim().toLowerCase()));
        const missing = competing && withPlace.size === 1;

        if (missing) {
            this.oneSideTarget.textContent = this.oneSideTarget.dataset.text.replace('%side%', sides.get([...withPlace][0]));
        }

        this.oneSideTarget.hidden = !missing;
        this.addPlaceTarget.classList.toggle('is-missing-side', missing);
    }

    pickButton(name, input) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm btn-outline-secondary';
        button.textContent = name;
        button.addEventListener('click', () => {
            input.value = name;
            this.updateSides();
            this.updatePreview();
        });

        return button;
    }
}
