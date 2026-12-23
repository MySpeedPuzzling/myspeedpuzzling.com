import { Controller } from '@hotwired/stimulus';

/*
 * The collection form (templates/collections/_form_fields.html.twig, docs/features/collections/types-and-look.md):
 * - a type brings its icon and colour until the member picks their own (then a type change leaves them alone);
 * - the preview card follows the name, type, icon, colour and "who can see it";
 * - "Only people I choose" draws the player search from its <template> - so TomSelect (lazy) loads only then;
 * - only a collection of own puzzles can be the default: the switch hides for the other types.
 * Without JavaScript the form still works: the radios are real radios, the people can be chosen on the sharing page.
 */
export default class extends Controller {
    static targets = ['type', 'typeName', 'icon', 'color', 'visibility', 'visibilityName', 'preview', 'previewTile',
        'previewName', 'previewMeta', 'name', 'people', 'peopleTemplate', 'defaultRow'];

    static values = {
        shared: String,
        ownIcon: Boolean,
        ownColor: Boolean,
    };

    connect() {
        this.update();
    }

    typeChanged(event) {
        const type = event.target;

        if (!this.ownIconValue) {
            this._check(this.iconTargets, type.dataset.icon);
        }

        if (!this.ownColorValue) {
            this._check(this.colorTargets, type.dataset.color);
        }

        this.update();
    }

    iconPicked() {
        this.ownIconValue = true;
        this.update();
    }

    colorPicked() {
        this.ownColorValue = true;
        this.update();
    }

    visibilityChanged() {
        const checked = this.visibilityTargets.find((radio) => radio.checked);

        if (checked && checked.value === this.sharedValue && this.hasPeopleTemplateTarget && this.hasPeopleTarget
            && this.peopleTarget.childElementCount === 0) {
            this.peopleTarget.append(this.peopleTemplateTarget.content.cloneNode(true));
        }

        if (this.hasPeopleTarget) {
            this.peopleTarget.hidden = !checked || checked.value !== this.sharedValue;
            // Hidden = not sent, so the people stay as they are (CreateCollectionController::peopleSent())
            this.peopleTarget.querySelectorAll('input, select').forEach((field) => {
                field.disabled = this.peopleTarget.hidden;
            });
        }

        this.update();
    }

    update() {
        const type = this.typeTargets.find((radio) => radio.checked);
        const icon = this.iconTargets.find((radio) => radio.checked);
        const color = this.colorTargets.find((radio) => radio.checked);
        const visibility = this.visibilityTargets.find((radio) => radio.checked);

        if (this.hasDefaultRowTarget && type) {
            this.defaultRowTarget.hidden = type.dataset.owned !== 'true';
        }

        if (!this.hasPreviewTarget) {
            return;
        }

        if (color) {
            this.previewTarget.style.setProperty('--collection-color', color.dataset.hex);
        }

        if (icon && this.hasPreviewTileTarget) {
            this.previewTileTarget.firstElementChild.className = `bi bi-${icon.value}`;
        }

        if (this.hasPreviewNameTarget && this.hasNameTarget) {
            this.previewNameTarget.textContent = this.nameTarget.value.trim() || this.previewNameTarget.dataset.placeholder;
        }

        if (this.hasPreviewMetaTarget) {
            const parts = [];

            if (type) {
                parts.push(this._text(type.closest('label')?.querySelector('[data-collection-form-target="typeName"]')));
            }

            if (visibility) {
                parts.push(this._text(visibility.closest('label')?.querySelector('[data-collection-form-target="visibilityName"]')));
            }

            // An organization's collection: no type to pick, whose it is comes last - a long name is what gets cut, never
            // who can see it
            parts.push(this.previewMetaTarget.dataset.organization ?? '');

            this.previewMetaTarget.textContent = parts.filter(Boolean).join(' · ');
        }
    }

    _check(radios, value) {
        const radio = radios.find((candidate) => candidate.value === value);

        if (radio) {
            radio.checked = true;
        }
    }

    _text(element) {
        return element ? element.textContent.trim() : '';
    }
}
