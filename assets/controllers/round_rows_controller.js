/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Rounds as compact rows - the series' "Dates and rounds" (templates/event_wizard/series_dates.html.twig): the "Rounds
 * on each date" template and every date of the list. "+ Add a round" copies the last row (or the template row when the
 * list is empty) under a fresh index; × removes a row; a row switched to Teams shows its team size field (when it has a
 * visible one). The add and remove buttons start `hidden` - without JavaScript the rows the server rendered are sent
 * as they are.
 *
 *   <div data-controller="round-rows" data-round-rows-prefix-value="date_rounds[2027-01-16]" data-round-rows-max-value="6">
 *     <div data-round-rows-target="list">
 *       <div data-round-row>… <select data-field="category" name="…"> … <button data-action="round-rows#remove" data-round-rows-target="remove" hidden>×</button></div>
 *     </div>
 *     <template data-round-rows-target="template">a row whose fields carry data-field and no name</template>
 *     <button type="button" data-action="round-rows#add" data-round-rows-target="add" hidden>+ Add a round</button>
 *   </div>
 */
export default class extends Controller {
    static targets = ['list', 'template', 'add', 'remove'];
    static values = { prefix: String, max: Number };

    connect() {
        this.removeTargets.forEach((button) => { button.hidden = false; });
        this.element.querySelectorAll('[data-round-row]').forEach((row) => this.showTeamSize(row));
        this.refresh();
    }

    add() {
        if (this.rows().length >= this.maxValue) {
            return;
        }

        const fragment = this.templateTarget.content.cloneNode(true);
        const row = fragment.querySelector('[data-round-row]');
        const rows = this.rows();
        const last = rows[rows.length - 1];
        const index = `${Date.now()}${Math.floor(Math.random() * 1000)}`;

        row.querySelectorAll('[data-field]').forEach((field) => {
            const name = field.dataset.field;
            field.name = `${this.prefixValue}[${index}][${name}]`;
            field.id = `${this.prefixValue.replace(/[^\w-]/g, '_')}_${index}_${name}`;
            const previous = last?.querySelector(`[data-field="${name}"]`);

            // The next round is most often like the last one, a little later - the organiser changes what differs
            if (previous && name !== 'startTime') {
                field.value = previous.value;
            }
        });
        row.querySelectorAll('label[data-for-field]').forEach((label) => {
            label.htmlFor = `${this.prefixValue.replace(/[^\w-]/g, '_')}_${index}_${label.dataset.forField}`;
        });
        row.querySelectorAll('[data-round-rows-target="remove"]').forEach((button) => { button.hidden = false; });

        this.listTarget.appendChild(fragment);
        this.showTeamSize(row);
        row.querySelector('[data-field="startTime"]')?.focus();
        this.refresh();
    }

    remove(event) {
        event.currentTarget.closest('[data-round-row]')?.remove();
        this.refresh();
        this.dispatch('changed', { prefix: false });
    }

    category(event) {
        this.showTeamSize(event.target.closest('[data-round-row]'));
    }

    showTeamSize(row) {
        const category = row?.querySelector('[data-field="category"]');
        const teamSize = row?.querySelector('[data-team-size]');

        if (category && teamSize) {
            teamSize.hidden = category.value !== 'team';
        }
    }

    refresh() {
        const full = this.rows().length >= this.maxValue;
        this.addTargets.forEach((button) => { button.hidden = full; });
    }

    rows() {
        return Array.from(this.listTarget.querySelectorAll(':scope > [data-round-row]'));
    }
}
