import { Controller } from '@hotwired/stimulus';

/**
 * "Choose people…" (templates/insights/line_up/_chooser_people.html.twig, docs/features/pair-team-predictions/README.md D7):
 * - the filter field narrows the rows by name (accents and case ignored) - both tabs, and "Show all your pairs and teams" of
 *   "Estimates for" (_estimates_for_rows.html.twig), where a row's name is everybody in it;
 * - Team tab: the ticked people show as chips after "You" (a tap on a chip unticks), the button at the bottom says what
 *   it shows - "Show for your team (3)" - and turns on from 2 people (a team = 3+ with the viewer); past the most a
 *   line-up may have, the rest of the boxes turn off. The ticked codes travel as one comma-separated value;
 * - "Choose people…" of "Estimates for" (_estimates_for_people.html.twig) is one such list for both: on from 1 person, "Show
 *   for you two" (`min`, `submitPairLabel`).
 */
export default class extends Controller {
    static targets = ['check', 'submit', 'codes', 'chips', 'row', 'noMatch'];
    static values = { max: Number, submitLabel: String, submitPairLabel: String, pickMoreLabel: String, min: { type: Number, default: 2 }, toTop: Boolean, intoSight: Boolean };

    connect() {
        // It took the place of a list whose LAST row was tapped: from the end of that one to the top of this one
        if (this.toTopValue) {
            this.element.scrollIntoView({ block: 'start' });
        }

        // The row that was tapped, back from where it led
        if (this.intoSightValue) {
            this.element.scrollIntoView({ block: 'nearest' });
        }

        // Android's system Back leads to the list first (open_overlays.js)
        document.dispatchEvent(new CustomEvent('msp:overlay-changed'));

        if (this.hasSubmitTarget) {
            this.changed();
        }
    }

    disconnect() {
        document.dispatchEvent(new CustomEvent('msp:overlay-changed'));
    }

    changed(event) {
        const row = event?.target;
        const before = row?.getBoundingClientRect().top;
        const ticked = this.checkTargets.filter((check) => check.checked);

        this.checkTargets.forEach((check) => {
            check.disabled = !check.checked && ticked.length >= this.maxValue;
        });

        if (this.hasCodesTarget) {
            this.codesTarget.value = ticked.map((check) => check.value).join(',');
        }

        if (this.hasSubmitTarget) {
            const enough = ticked.length >= this.minValue;
            const label = ticked.length === 1 ? this.submitPairLabelValue : this.submitLabelValue;
            this.submitTarget.disabled = !enough;
            this.submitTarget.textContent = enough ? label.replace('%count%', String(ticked.length + 1)) : this.pickMoreLabelValue;
        }

        if (this.hasChipsTarget) {
            this.renderChips(ticked);
        }

        // The chips took a line more or less: the row stays under the finger, else the next tap hits somebody else
        if (row) {
            const moved = row.getBoundingClientRect().top - before;

            if (moved !== 0) {
                scrollerOf(this.element).scrollTop += moved;
            }
        }
    }

    renderChips(ticked) {
        this.chipsTarget.querySelectorAll('[data-code]').forEach((chip) => chip.remove());

        ticked.forEach((check) => {
            const chip = document.createElement('button');
            chip.type = 'button';
            chip.className = 'lu-people__chip';
            chip.dataset.code = check.value;
            chip.textContent = check.dataset.label ?? check.value;
            chip.addEventListener('click', () => {
                check.checked = false;
                this.changed();
            });
            this.chipsTarget.append(chip);
        });
    }

    filter(event) {
        const query = normalise(event.target.value);
        let shown = 0;

        // A shorter list would make the sheet lower, and the field would run away from who types in it
        if (this.element.style.minHeight === '') {
            const inSight = window.innerHeight - Math.max(0, this.element.getBoundingClientRect().top);
            this.element.style.minHeight = `${Math.round(Math.min(this.element.offsetHeight, inSight))}px`;
        }

        // A team with its own name says who is in it while somebody is looked for (_estimates.scss)
        this.element.classList.toggle('is-finding', query !== '');

        this.rowTargets.forEach((row) => {
            const match = query === '' || normalise(row.dataset.name ?? '').includes(query);
            row.hidden = !match;
            shown += match ? 1 : 0;
        });

        if (this.hasNoMatchTarget) {
            this.noMatchTarget.hidden = shown > 0;
        }
    }
}

function scrollerOf(element) {
    for (let parent = element.parentElement; parent !== null && parent !== document.body; parent = parent.parentElement) {
        if (parent.scrollHeight > parent.clientHeight && ['auto', 'scroll'].includes(getComputedStyle(parent).overflowY)) {
            return parent;
        }
    }

    return document.scrollingElement;
}

function normalise(text) {
    return text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
}
