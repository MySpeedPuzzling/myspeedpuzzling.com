import { Controller } from '@hotwired/stimulus';
import { clearPhoto, hasPhoto } from '../photo_drop_area.js';

// A puzzle's record in the moderators' forms - the review of a change request and the direct edit: every field is
// editable, and each is marked by what saving does with it - the player's proposal, the moderator's own edit, or the
// current value kept although something was proposed - and the summary above the save button lists it, so an edit
// is never mistaken for the proposal. A field carries data-current (and data-proposed when the player proposed it)
// as raw form values; the direct edit has no proposal, so only edits are marked there.
// The image field's value is "keep" / "proposed" (radios) or "upload" - a photo in its drop area (chosen, or kept
// from a refused submit) is used instead of either, and picking keep / proposed again drops that photo.
// The names card (data-names, admin/_puzzle_record_names.html.twig) holds the names editor: its value is every name with
// its language in order, data-current / data-proposed hold the names as JSON ({name, nameLanguage, alternativeNames}).
// A code card (data-codes - the EANs, the brand codes) has one input per code (optional_rows_controller.js): its value
// is the codes typed, in order, data-current / data-proposed hold them as a JSON list.
// The artists' card (data-artists - artist_picker_controller.js) holds a multiple <select>: its value is the picked
// values in order, data-current holds the artists as JSON [{value, text}].
// A puzzle of a box (data-tile - puzzle-report/_same_box_tile.html.twig) is ticked or not, with its number: data-current /
// data-proposed hold {label, whole} as JSON, null = not in the box. Its badge says "Added" / "Removed", the summary
// "+ Name" / "− Name"; the card around the tiles (target group) is marked by all of them. data-choice: radios with a plain
// file input beside them (the picture of a box).
// On a suggested change of a box (value nothingGoesIn) the save button is off while no suggested part goes in: any other
// value than the current one counts, as in PuzzleBoxProposal::wentIn() - the server refuses it too.
export default class extends Controller {
    static targets = ['field', 'summary', 'group', 'save'];
    static values = {
        proposedLabel: String,
        editLabel: String,
        keptLabel: String,
        changesHeading: String,
        keptHeading: String,
        noChanges: String,
        nothingGoesIn: String,
    };

    // Proposed = orange, the moderator's edit = indigo (the theme's primary is too close to orange to tell apart)
    static badgeClasses = {
        proposed: ['bg-warning', 'text-dark'],
        edit: ['bg-accent'],
        kept: ['bg-secondary', 'text-dark'],
    };

    static borderClasses = {
        proposed: 'border-warning',
        edit: 'border-accent',
    };

    connect() {
        this.update();
    }

    update() {
        const changes = [];
        const kept = [];

        this.fieldTargets.forEach((field) => {
            const state = this.stateOf(field);
            this.mark(field, state);

            if (state === 'proposed' || state === 'edit') {
                changes.push({ label: this.labelOf(field), state });
            } else if (state === 'kept') {
                kept.push(this.labelOf(field, this.proposedOf(field)));
            }
        });

        this.groupTargets.forEach((group) => this.markGroup(group));

        const nothingGoesIn = this.nothingGoesIn();
        this.saveTargets.forEach((button) => {
            button.disabled = nothingGoesIn;
        });
        this.renderSummary(changes, kept, nothingGoesIn);
    }

    useProposed(event) {
        const field = this.fieldOf(event.target);
        this.setValue(field, field.dataset.proposed);
        this.update();
    }

    useCurrent(event) {
        const field = this.fieldOf(event.target);
        this.setValue(field, field.dataset.current);
        this.update();
    }

    // Picking an image is a choice against the uploaded photo - a click too: tapping the one already picked changes nothing,
    // so the browser sends no change
    imageChosen(event) {
        this.clearUpload(this.fieldOf(event.target));
        this.update();
    }

    // proposed: the proposal goes in · edit: the moderator's own value · kept: proposed, but the current value stays
    stateOf(field) {
        const value = this.valueOf(field);
        const current = this.currentOf(field);

        if ('proposed' in field.dataset && value === this.proposedOf(field)) {
            return value === current ? 'unchanged' : 'proposed';
        }

        // The proposed picture goes in too when it becomes the box picture, or the old one does
        if (field.dataset.proposedOtherWays?.split(' ').includes(value)) {
            return 'proposed';
        }

        if (value === current) {
            return 'proposed' in field.dataset ? 'kept' : 'unchanged';
        }

        return 'edit';
    }

    // proposed as soon as one of its tiles is, so the card says there is something of the player's in it
    markGroup(group) {
        const states = this.fieldTargets.filter((field) => group.contains(field)).map((field) => this.stateOf(field));
        const state = ['proposed', 'edit', 'kept'].find((one) => states.includes(one)) || 'unchanged';
        this.markBadge(group.querySelector('[data-role="group-badge"]'), state);
        this.markBorder(group, state);
    }

    markBadge(badge, state, words = {}, proposedClass = null) {
        const labels = { proposed: this.proposedLabelValue, edit: this.editLabelValue, kept: this.keptLabelValue };
        const classes = state === 'proposed' && proposedClass ? [proposedClass] : this.constructor.badgeClasses[state];

        badge.classList.remove(...Object.values(this.constructor.badgeClasses).flat(), ...(proposedClass ? [proposedClass] : []));
        badge.classList.toggle('d-none', state === 'unchanged');
        badge.textContent = words[state] || labels[state] || '';

        if (state !== 'unchanged') {
            badge.classList.add(...classes);
        }
    }

    markBorder(card, state) {
        card.classList.remove('border-2', ...Object.values(this.constructor.borderClasses));

        if (this.constructor.borderClasses[state]) {
            card.classList.add('border-2', this.constructor.borderClasses[state]);
        }
    }

    mark(field, state) {
        this.markBadge(
            field.querySelector('[data-role="badge"]'),
            state,
            { proposed: field.dataset.proposedWords, kept: field.dataset.keptWords },
            field.dataset.proposedClass,
        );

        if (!this.isTile(field)) {
            this.markBorder(field, state);
        }

        const value = this.valueOf(field);

        // A proposal that is not going in is struck through
        field.querySelectorAll('[data-role~="proposed-value"]').forEach((element) => {
            element.classList.toggle('text-decoration-line-through', state === 'kept');
            element.classList.toggle('opacity-50', state === 'kept');
        });

        // An uploaded photo is used instead of the image options
        field.querySelectorAll('[data-role~="image-option"]').forEach((element) => {
            element.classList.toggle('opacity-50', value === 'upload');
        });

        // The way back to the proposal - not while it goes in another way (data-proposed-other-ways): it would change the pick
        this.toggleRole(field, 'use-proposed', 'proposed' in field.dataset && (state === 'kept' || state === 'edit'));
        this.toggleRole(field, 'use-current', value !== this.currentOf(field));
        this.toggleRole(field, 'current-hint', state === 'edit');
    }

    // Something is suggested and nothing of it is in what would be saved
    nothingGoesIn() {
        const proposed = this.hasNothingGoesInValue ? this.fieldTargets.filter((field) => 'proposed' in field.dataset) : [];

        return proposed.length > 0 && !proposed.some((field) => this.goesIn(field));
    }

    goesIn(field) {
        if (this.isTile(field)) {
            return (this.valueOf(field) !== '') === (this.proposedOf(field) !== '');
        }

        if (this.isNames(field)) {
            const [name, language, others] = JSON.parse(this.valueOf(field));
            const [currentName, currentLanguage, currentOthers] = JSON.parse(this.currentOf(field));
            const parts = (field.dataset.proposes || '').split(' ');

            return (parts.includes('main') && name !== currentName)
                || (parts.includes('others') && JSON.stringify([language, others]) !== JSON.stringify([currentLanguage, currentOthers]));
        }

        return this.valueOf(field) !== this.currentOf(field);
    }

    // A tile is named by what happens to the puzzle, any other field by its name
    labelOf(field, value = this.valueOf(field)) {
        if (!this.isTile(field)) {
            return field.dataset.label;
        }

        const sign = (value === '') === (this.currentOf(field) === '') ? '' : (value === '' ? '− ' : '+ ');

        return sign + field.dataset.label;
    }

    renderSummary(changes, kept, nothingGoesIn = false) {
        if (!this.hasSummaryTarget) {
            return;
        }

        const summary = this.summaryTarget;
        summary.replaceChildren();

        if (nothingGoesIn) {
            const decline = document.createElement('p');
            decline.className = 'mb-0';
            decline.dataset.role = 'nothing-goes-in';
            decline.textContent = this.nothingGoesInValue;
            summary.append(decline);

            return;
        }

        if (changes.length === 0) {
            const nothing = document.createElement('p');
            nothing.className = 'text-muted mb-0';
            nothing.textContent = this.noChangesValue;
            summary.append(nothing);
        } else {
            const heading = document.createElement('div');
            heading.className = 'fw-semibold mb-1';
            heading.textContent = this.changesHeadingValue;

            const list = document.createElement('ul');
            list.className = 'list-unstyled d-flex flex-wrap gap-2 mb-0';

            changes.forEach(({ label, state }) => {
                const item = document.createElement('li');
                item.className = 'd-flex align-items-center gap-1 border rounded px-2 py-1';
                item.append(label);

                const badge = document.createElement('span');
                badge.className = ['badge', ...this.constructor.badgeClasses[state]].join(' ');
                badge.textContent = state === 'proposed' ? this.proposedLabelValue : this.editLabelValue;
                item.append(badge);

                list.append(item);
            });

            summary.append(heading, list);
        }

        if (kept.length > 0) {
            const keptLine = document.createElement('p');
            keptLine.className = 'text-muted mt-2 mb-0';
            keptLine.textContent = `${this.keptHeadingValue} ${kept.join(', ')}`;
            summary.append(keptLine);
        }
    }

    valueOf(field) {
        if (this.isTile(field)) {
            return this.checkboxOf(field).checked
                ? this.tileKey({ label: this.numberOf(field).value, whole: field.querySelector('[data-role="whole"] input').checked })
                : '';
        }

        if (this.isChoice(field)) {
            return field.querySelector('input[type="file"]').files.length > 0 ? 'upload' : this.checkedImage(field);
        }

        if (this.isNames(field)) {
            return this.namesKey(this.namesEditorState(field));
        }

        if (this.isCodes(field)) {
            return this.codesKey(Array.from(field.querySelectorAll('[data-optional-rows-target="row"] input')).map((input) => input.value));
        }

        if (this.isArtists(field)) {
            const select = field.querySelector('select[multiple]');
            const values = select.tomselect ? select.tomselect.items : Array.from(select.selectedOptions).map((option) => option.value);

            return JSON.stringify(values);
        }

        if (this.uploadOf(field)) {
            return this.hasUpload(field) ? 'upload' : this.checkedImage(field);
        }

        const input = this.inputOf(field);

        // A checkbox ("no barcode on the box"): '1' ticked, '' not - like its data-current / data-proposed
        if (input.type === 'checkbox') {
            return input.checked ? '1' : '';
        }

        return (input.value || '').trim();
    }

    currentOf(field) {
        return this.comparable(field, field.dataset.current);
    }

    proposedOf(field) {
        return this.comparable(field, field.dataset.proposed);
    }

    comparable(field, value) {
        if (this.isTile(field)) {
            return this.tileKey(JSON.parse(value || 'null'));
        }

        if (this.isCodes(field)) {
            return this.codesKey(JSON.parse(value || '[]'));
        }

        // The artists' card holds [{value, text}] - compared by the values in order
        if (this.isArtists(field)) {
            return JSON.stringify(JSON.parse(value || '[]').map((artist) => artist.value));
        }

        return this.isNames(field) ? this.namesKey(JSON.parse(value || '{}')) : (value || '').trim();
    }

    setValue(field, value) {
        if (this.isTile(field)) {
            const place = JSON.parse(value || 'null');

            if (place !== null) {
                this.numberOf(field).value = place.label;
                field.querySelector('[data-role="whole"] input').checked = place.whole;
            }

            this.checkboxOf(field).checked = place !== null;
            // same_box_controller.js says which puzzle may be all of them as one picture
            this.checkboxOf(field).dispatchEvent(new Event('change', { bubbles: true }));
            return;
        }

        if (this.isChoice(field)) {
            field.querySelector('input[type="file"]').value = '';
            field.querySelectorAll('input[type="radio"]').forEach((radio) => {
                radio.checked = radio.value === value;
            });
            return;
        }

        if (this.isNames(field)) {
            const editor = field.querySelector('[data-controller~="names-editor"]');
            this.application.getControllerForElementAndIdentifier(editor, 'names-editor')?.load(JSON.parse(value || '{}'));
            return;
        }

        if (this.isCodes(field)) {
            this.application.getControllerForElementAndIdentifier(field, 'optional-rows')?.load(JSON.parse(value || '[]'));
            return;
        }

        if (this.isArtists(field)) {
            const picker = field.querySelector('[data-controller~="artist-picker"]');
            this.application.getControllerForElementAndIdentifier(picker, 'artist-picker')?.load(JSON.parse(value || '[]'));
            return;
        }

        if (this.uploadOf(field)) {
            this.clearUpload(field);
            field.querySelectorAll('input[type="radio"]').forEach((radio) => {
                radio.checked = radio.value === value;
            });
            return;
        }

        const input = this.inputOf(field);

        if (input.type === 'checkbox') {
            input.checked = value === '1';
            return;
        }

        // The brand select is a TomSelect - set it through TomSelect so its control shows the value too
        if (input.tomselect) {
            input.tomselect.setValue(value || '', true);
        } else {
            input.value = value || '';
        }
    }

    isTile(field) {
        return 'tile' in field.dataset;
    }

    isChoice(field) {
        return 'choice' in field.dataset;
    }

    checkboxOf(field) {
        return field.querySelector('label > input[type="checkbox"]');
    }

    numberOf(field) {
        return field.querySelector('[data-role="number"]');
    }

    // '' = not in the box
    tileKey(place) {
        return place === null ? '' : JSON.stringify([(place.label || '').trim(), Boolean(place.whole)]);
    }

    isNames(field) {
        return 'names' in field.dataset;
    }

    isCodes(field) {
        return 'codes' in field.dataset;
    }

    // The artists (artist_picker_controller.js): data-current / data-proposed hold [{value, text}] as JSON
    isArtists(field) {
        return 'artists' in field.dataset;
    }

    // One string for comparing code lists: trimmed, empty inputs left out - like the server saves them
    codesKey(codes) {
        return JSON.stringify(codes.map((code) => (code || '').trim()).filter((code) => code !== ''));
    }

    // The names as the editor shows them - read from its inputs, so it works before the editor's controller loaded
    namesEditorState(field) {
        const value = (selector, root = field) => root.querySelector(selector)?.value || '';

        return {
            name: value('[data-names-editor-target="main"]'),
            nameLanguage: value('[data-names-editor-target="mainLanguageSelect"]'),
            alternativeNames: Array.from(field.querySelectorAll('[data-names-editor-target="row"]')).map((row) => ({
                name: value('[data-role="name"]', row),
                language: value('[data-role="language"]', row),
            })),
        };
    }

    // One string for comparing names: trimmed, rows without a name left out - like the server saves them
    namesKey(names) {
        return JSON.stringify([
            (names.name || '').trim(),
            names.nameLanguage || '',
            (names.alternativeNames || [])
                .filter((alternative) => (alternative.name || '').trim() !== '')
                .map((alternative) => [alternative.name.trim(), alternative.language || '']),
        ]);
    }

    checkedImage(field) {
        const checked = field.querySelector('input[type="radio"]:checked');
        return checked ? checked.value : 'keep';
    }

    uploadOf(field) {
        return field.querySelector('.file-drop-input');
    }

    hasUpload(field) {
        return hasPhoto(field.querySelector('.file-drop-area'));
    }

    clearUpload(field) {
        const area = field.querySelector('.file-drop-area');
        clearPhoto(area, area.dataset.dropText);
    }

    inputOf(field) {
        return field.querySelector('select[name], textarea[name], input[name]:not([type="file"])');
    }

    fieldOf(element) {
        return element.closest('[data-puzzle-record-target="field"]');
    }

    toggleRole(field, role, visible) {
        field.querySelectorAll(`[data-role~="${role}"]`).forEach((element) => {
            element.classList.toggle('d-none', !visible);
        });
    }
}
