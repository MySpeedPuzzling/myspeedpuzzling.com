import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['collection', 'newCollection'];
    static values = {
        systemId: String,
        // The window comes with its list open. On a touch screen without the focus: that brings the keyboard, which waits for a tap
        openList: Boolean,
        // Collection with this puzzle => the box it misses something of (docs/features/multi-box/README.md "part 4")
        restOfBox: Object,
    }

    uuidRegex = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

    connect() {
        // Only set up if collection target exists (it may not exist when puzzle is already in collection for non-members)
        if (this.hasCollectionTarget) {
            // Another answer than the suggested one came with the page (a form sent back): the player's own
            const checked = this.element.querySelector('input[type="radio"][name="box"]:checked');
            this.boxChosen = checked !== null && checked.value !== (this.restOfBoxValue[this.collectionTarget.value] ?? '');

            this.collectionTarget.addEventListener('autocomplete:pre-connect', this._onAutocompleteConnect.bind(this));

            // Handle existing tomselect instance after re-render
            if (this.collectionTarget.tomselect) {
                this._configureExistingTomselect();
            }
        }
    }

    disconnect() {
        if (this.hasCollectionTarget) {
            this.collectionTarget.removeEventListener('autocomplete:pre-connect', this._onAutocompleteConnect.bind(this));
        }
    }

    _onAutocompleteConnect(event) {
        this._configureTomselect(event.detail.options);
    }

    _configureTomselect(options) {
        // The "create new" row comes from the input's data-create-label (assets/tom_select_create_option.js)

        // Handle value changes to show/hide new collection fields
        options.onChange = (value) => {
            this._handleCollectionChange(value);
        };

        // Handle initial value when tomselect initializes
        options.onInitialize = () => {
            this._handleInitialValue();
            window.setTimeout(() => this._showList());
        };
    }

    _configureExistingTomselect() {
        const tomselect = this.collectionTarget.tomselect;
        
        // Set up change handler for existing instance
        tomselect.on('change', (value) => {
            this._handleCollectionChange(value);
        });

        // Handle initial value
        this._handleInitialValue();
    }

    _showList() {
        const tomselect = this.hasCollectionTarget ? this.collectionTarget.tomselect : null;

        if (!this.openListValue || !tomselect || this.collectionTarget.value) {
            return;
        }

        if (!window.matchMedia('(hover: none) and (pointer: coarse)').matches) {
            tomselect.focus();

            return;
        }

        // Tom Select gives the field the focus with its list, and the focus brings the keyboard
        tomselect.focus = () => {};
        tomselect.refreshOptions(false);
        tomselect.open();
        delete tomselect.focus;

        // It takes a tap into a field with an open list for the wish to close it. This first one is the wish to type
        const typing = (event) => {
            event.stopPropagation();
            tomselect.focus();
        };
        tomselect.control.addEventListener('click', typing, { capture: true, once: true });
        tomselect.on('dropdown_close', () => tomselect.control.removeEventListener('click', typing, { capture: true }));
    }

    // "Just this puzzle / The whole box" follows the picked collection until the player chooses: where this puzzle is
    // already, the rest of its box is meant - anywhere else only this puzzle
    _suggestBox(value) {
        const radios = [...this.element.querySelectorAll('input[type="radio"][name="box"]')];

        if (radios.length === 0 || this.boxChosen) {
            return;
        }

        const wanted = this.restOfBoxValue[value] ?? '';
        radios.forEach((radio) => {
            radio.checked = radio.value === wanted;
        });
    }

    boxPicked() {
        this.boxChosen = true;
    }

    _handleCollectionChange(value) {
        this._suggestBox(value);

        if (!this.hasNewCollectionTarget) {
            return;
        }

        if (value) {
            if (this.uuidRegex.test(value) || value === this.systemIdValue) {
                // Existing collection selected (UUID or system collection) - hide new collection fields
                this.newCollectionTarget.classList.add('d-none');
            } else {
                // New collection name entered - show new collection fields
                this.newCollectionTarget.classList.remove('d-none');
            }
        } else {
            // No selection - hide new collection fields
            this.newCollectionTarget.classList.add('d-none');
        }

        // Blur the tomselect to close dropdown
        if (this.hasCollectionTarget && this.collectionTarget.tomselect) {
            this.collectionTarget.tomselect.blur();
        }
    }

    _handleInitialValue() {
        if (!this.hasCollectionTarget || !this.hasNewCollectionTarget) {
            return;
        }

        const tomselect = this.collectionTarget.tomselect;

        // Auto-select if only one option is available and nothing is selected
        if (tomselect && !this.collectionTarget.value) {
            const optionKeys = Object.keys(tomselect.options);
            if (optionKeys.length === 1) {
                tomselect.setValue(optionKeys[0]);
                return; // Value is now set, no need for further checks
            }
        }

        const currentValue = this.collectionTarget.value;
        if (currentValue && !this.uuidRegex.test(currentValue) && currentValue !== this.systemIdValue) {
            // If there's an initial value that's not a UUID or system collection, show new collection fields
            this.newCollectionTarget.classList.remove('d-none');
        } else {
            this.newCollectionTarget.classList.add('d-none');
        }
    }
}
