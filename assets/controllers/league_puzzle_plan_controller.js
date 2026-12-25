import { Controller } from '@hotwired/stimulus';
import { scrollBehavior } from '../reduced_motion.js';

/*
 * A league's puzzle plan (templates/league_manage/puzzle_plan.html.twig, docs/features/leagues/puzzle-plan.md). The
 * controller sits outside the page's Turbo frame, so what the organiser looks at - the phone's week, the open "Change" -
 * stays when a change brings the plan back new. Every change is a plain form of the page; here only:
 *
 * - the week bar of phones (the one column that shows),
 * - the picker: one <dialog> per set, told whose place it is, which puzzles the team has on other nights and how many
 *   copies that night uses,
 * - "Same for all" and the two ways of keeping sets.
 */
export default class extends Controller {
    static targets = ['week', 'plan', 'picker', 'shuffle', 'setsForm', 'setsShown', 'setsToggle', 'mode', 'copies'];

    static values = { week: String };

    disconnect() {
        this.close();
    }

    // The frame's new content: the server chose a week for a first look, the organiser's own wins
    restore() {
        this.weekValueChanged();
    }

    showWeek(event) {
        this.weekValue = event.currentTarget.dataset.week;
    }

    weekValueChanged() {
        if (this.weekTargets.some((button) => button.dataset.week === this.weekValue) === false) {
            return;
        }

        for (const button of this.weekTargets) {
            const active = button.dataset.week === this.weekValue;
            button.setAttribute('aria-pressed', active ? 'true' : 'false');

            if (active) {
                // Into the middle of its line; not scrollIntoView(), which can scroll the page as well
                const line = button.parentElement;
                const offset = button.getBoundingClientRect().left - line.getBoundingClientRect().left;
                line.scrollLeft += offset - (line.clientWidth - button.offsetWidth) / 2;
            }
        }

        for (const cell of this.element.querySelectorAll('.lpp-cell')) {
            cell.classList.toggle('is-active', cell.dataset.week === this.weekValue);
        }
    }

    pick(event) {
        const place = event.currentTarget;
        const picker = this.pickerTargets.find((dialog) => dialog.dataset.set === place.dataset.set);

        if (!picker) {
            return;
        }

        const form = picker.querySelector('form');
        form.elements.team.value = place.dataset.team;
        form.elements.night.value = place.dataset.night;
        picker.querySelector('[data-role="title"]').textContent = place.dataset.teamName;
        picker.querySelector('[data-role="week"]').textContent = place.dataset.weekLabel;
        picker.querySelector('[data-role="empty"]').hidden = place.dataset.letter === '';

        const used = JSON.parse(this.planTarget.dataset.used)[`${place.dataset.set}|${place.dataset.night}`] ?? {};
        const others = otherNights(place);

        for (const option of picker.querySelectorAll('[data-letter]')) {
            const { letter, copies } = option.dataset;
            const weeks = others.get(letter) ?? [];
            const current = letter === place.dataset.letter;
            const count = option.querySelector('[data-role="count"]');

            option.classList.toggle('is-current', current);
            option.classList.toggle('is-had', weeks.length > 0);
            option.querySelector('[data-role="note"]').textContent = weeks.length > 0 ? this.planTarget.dataset.already.replace('%week%', weeks.join(', ')) : '';
            // A missed night's make-up has its own evening - that night's copies say nothing about it
            count.textContent = place.dataset.missed === '1' ? '' : `${used[letter] ?? 0}/${copies}`;
            count.classList.toggle('is-full', (used[letter] ?? 0) >= Number(copies));
        }

        open(picker);
    }

    openShuffle() {
        open(this.shuffleTarget);
    }

    close() {
        for (const dialog of [...this.pickerTargets, ...this.shuffleTargets]) {
            if (dialog.open) {
                dialog.close();
            }
        }
    }

    toggleSets() {
        const show = this.setsFormTarget.hidden;
        this.setsFormTarget.hidden = !show;
        this.setsShownTarget.hidden = show;
        this.setsToggleTarget.setAttribute('aria-expanded', show ? 'true' : 'false');
    }

    // Undone by organizer-edit-form: the way of keeping sets goes back with its radio
    cancelSets() {
        const chosen = this.setsFormTarget.querySelector('[name=mode]:checked');

        if (chosen) {
            this.mode({ currentTarget: chosen });
        }

        this.setsFormTarget.querySelectorAll('[data-league-plan-same]').forEach((input) => { input.value = ''; });
        // The buttons beside the numbers hear it like a typed one
        this.copiesTargets.forEach((input) => input.dispatchEvent(new Event('input', { bubbles: false })));

        if (!this.setsFormTarget.hidden) {
            this.toggleSets();
        }

        this.setsToggleTarget.focus({ preventScroll: true });
    }

    // A division without puzzles: the form with "One set for the whole league" chosen - nothing is saved yet
    useOneSet() {
        const league = this.setsFormTarget.querySelector('[name=mode][value=league]');

        if (this.setsFormTarget.hidden) {
            this.toggleSets();
        }

        if (!league.checked) {
            league.checked = true;
            league.dispatchEvent(new Event('input', { bubbles: true }));
            league.dispatchEvent(new Event('change', { bubbles: true }));
            this.mode({ currentTarget: league });
        }

        this.setsFormTarget.scrollIntoView({ block: 'nearest', behavior: scrollBehavior() });
        league.focus({ preventScroll: true });
    }

    mode(event) {
        for (const fieldset of this.modeTargets) {
            const active = fieldset.dataset.mode === event.currentTarget.value;
            fieldset.hidden = !active;
            // A fieldset out of use posts nothing
            fieldset.disabled = !active;
        }
    }

    // Every puzzle in the set gets the number - one left out (0) stays out
    sameForAll(event) {
        const copies = Number.parseInt(event.currentTarget.value, 10);

        if (!Number.isInteger(copies) || copies < 1) {
            return;
        }

        const set = event.currentTarget.closest('[data-league-puzzle-plan-target="set"]');

        for (const input of this.copiesTargets.filter((target) => set.contains(target) && target.value !== '0')) {
            input.value = String(Math.min(copies, Number(input.max)));
            input.dispatchEvent(new Event('input', { bubbles: false }));
        }
    }
}

/**
 * The puzzles of the place's team on its other nights: letter => the weeks' names.
 */
export function otherNights(place) {
    const weeks = new Map();

    for (const chip of place.closest('tr').querySelectorAll('[data-letter]')) {
        if (chip !== place && chip.dataset.letter !== '') {
            weeks.set(chip.dataset.letter, [...(weeks.get(chip.dataset.letter) ?? []), chip.dataset.weekLabel]);
        }
    }

    return weeks;
}

function open(dialog) {
    dialog.showModal();
    // A click beside the dialog closes it, like every sheet
    dialog.onclick = (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    };
}
