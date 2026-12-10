/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * The join page's form (templates/online_join/page.html.twig, docs/features/online-competitions/join-link.md §3.4):
 * - "Add teammate" shows the next hidden partner field (a team without a set size: up to 19 partners);
 * - a co-puzzler picked for a partner (D5) fills the name field with what the joiner saw and locks it - the server
 *   takes the pick's name anyway; clearing the pick unlocks the field. The pick lists are TomSelect-enhanced (search)
 *   when the library loads, plain selects otherwise.
 * Without JavaScript the form still works: every field the server rendered is there, the extra ones stay hidden.
 */
export default class extends Controller {
    static targets = ['partner', 'partnerName', 'pick', 'add'];

    connect() {
        if (this.hasAddTarget) {
            this.addTarget.hidden = this.nextHidden() === null;
        }

        this.pickTargets.forEach((select) => this.apply(select));

        if (this.pickTargets.length > 0) {
            import('tom-select').then(({ default: TomSelect }) => {
                if (!this.element.isConnected) {
                    return;
                }

                this.tomSelects = this.pickTargets.map((select) => new TomSelect(select, {
                    allowEmptyOption: true,
                    maxOptions: 200,
                    onChange: () => this.apply(select),
                }));
            }).catch(() => {});
        }
    }

    disconnect() {
        (this.tomSelects ?? []).forEach((tomSelect) => tomSelect.destroy());
        this.tomSelects = [];
    }

    addTeammate() {
        const next = this.nextHidden();

        if (next !== null) {
            next.hidden = false;
            next.querySelector('input')?.focus();
        }

        this.addTarget.hidden = this.nextHidden() === null;
    }

    picked(event) {
        this.apply(event.target);
    }

    apply(select) {
        const name = select.closest('[data-online-join-target="partner"]')?.querySelector('[data-online-join-target="partnerName"]');

        if (!name) {
            return;
        }

        const option = select.options[select.selectedIndex];

        if (select.value !== '' && option) {
            name.value = option.text.trim();
            name.readOnly = true;
        } else if (name.readOnly) {
            name.value = '';
            name.readOnly = false;
        }
    }

    nextHidden() {
        return this.partnerTargets.find((partner) => partner.hidden) ?? null;
    }
}
