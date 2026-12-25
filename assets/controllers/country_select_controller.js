import { Controller } from '@hotwired/stimulus';
import TomSelect from 'tom-select';

export default class extends Controller {
    connect() {
        this.tomSelect = new TomSelect(this.element, {
            allowEmptyOption: true,
            placeholder: this.element.dataset.searchHint || null,
            render: {
                option: function(data, escape) {
                    const icon = data.$option ? data.$option.getAttribute('data-icon') : null;
                    return `<div>${icon ? `<i class="${escape(icon)} shadow-custom me-1"></i> ` : ''}${escape(data.text)}</div>`;
                },
                item: function(data, escape) {
                    const icon = data.$option ? data.$option.getAttribute('data-icon') : null;
                    return `<div>${icon ? `<i class="${escape(icon)} shadow-custom me-1 flex-shrink-0"></i> ` : ''}${escape(data.text)}</div>`;
                }
            }
        });

        // In a filter sheet the chosen country steps aside while the list is open: the empty field says what it is for.
        // Tom Select leaves the hint out as soon as something is chosen, so it is allowed only while the field is in use
        if (this.element.dataset.searchHint) {
            const allowHint = (allowed) => {
                this.tomSelect.settings.hidePlaceholder = !allowed;
                this.tomSelect.inputState();
            };

            this.tomSelect.on('focus', () => allowHint(true));
            this.tomSelect.on('blur', () => allowHint(false));
        }

        this.tomSelect.on('change', () => {
            this.tomSelect.blur();
        });
    }

    disconnect() {
        if (this.tomSelect) {
            this.tomSelect.destroy();
        }
    }
}
