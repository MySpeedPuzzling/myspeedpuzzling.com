import { Controller } from '@hotwired/stimulus';
import TomSelect from 'tom-select';
import { filterOptionRow } from '../filter_option_row.js';

export default class extends Controller {
    static values = {
        // 'brand' or 'artist', and what the options' `count` counts (filter_option_row.js)
        kind: String,
        count: Object,
    };

    connect() {
        // The empty option ("any") stays in the field. Tom Select puts back the options it was built from when the page
        // is left, and the apps show that copy on Back: without an empty option the browser takes the first brand there,
        // and Live sends it as the player's choice
        const emptyOption = this.element.querySelector('option[value=""]');

        this.tomSelect = new TomSelect(this.element, {
            placeholder: emptyOption ? emptyOption.textContent.trim() : '',
            plugins: { clear_button: { title: '' } },
            // Every option has {name, count, logo} in its data-data
            dataAttr: 'data',
            render: {
                option: (data, escape) => filterOptionRow(this.kindValue, data, this.countValue, escape) ?? `<div>${escape(data.text)}</div>`,
            },
        });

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
