import { Controller } from '@hotwired/stimulus';

/**
 * "Choose people…" (templates/insights/line_up/_chooser_people.html.twig, docs/features/pair-team-predictions/README.md D7):
 * - the filter field narrows the rows by name (accents and case ignored) - both tabs;
 * - Team tab: the ticked people show as chips after "You" (a tap on a chip unticks), the button at the bottom says what
 *   it shows - "Show for your team (3)" - and turns on from 2 people (a team = 3+ with the viewer); past the most a
 *   line-up may have, the rest of the boxes turn off. The ticked codes travel as one comma-separated value.
 */
export default class extends Controller {
    static targets = ['check', 'submit', 'codes', 'chips', 'row', 'noMatch'];
    static values = { max: Number, submitLabel: String, pickMoreLabel: String };

    connect() {
        if (this.hasSubmitTarget) {
            this.changed();
        }
    }

    changed() {
        const ticked = this.checkTargets.filter((check) => check.checked);

        this.checkTargets.forEach((check) => {
            check.disabled = !check.checked && ticked.length >= this.maxValue;
        });

        if (this.hasCodesTarget) {
            this.codesTarget.value = ticked.map((check) => check.value).join(',');
        }

        if (this.hasSubmitTarget) {
            const enough = ticked.length >= 2;
            this.submitTarget.disabled = !enough;
            this.submitTarget.textContent = enough
                ? this.submitLabelValue.replace('%count%', String(ticked.length + 1))
                : this.pickMoreLabelValue;
        }

        if (this.hasChipsTarget) {
            this.renderChips(ticked);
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

function normalise(text) {
    return text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
}
