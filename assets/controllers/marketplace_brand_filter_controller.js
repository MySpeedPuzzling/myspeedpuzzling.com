import { Controller } from '@hotwired/stimulus';
import TomSelect from 'tom-select';

export default class extends Controller {
    connect() {
        // The empty option ("any") stays in the field. Tom Select puts back the options it was built from when the page
        // is left, and the apps show that copy on Back: without an empty option the browser takes the first brand there,
        // and Live sends it as the player's choice
        const emptyOption = this.element.querySelector('option[value=""]');

        this.tomSelect = new TomSelect(this.element, {
            placeholder: emptyOption ? emptyOption.textContent.trim() : '',
            plugins: { clear_button: { title: '' } },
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
