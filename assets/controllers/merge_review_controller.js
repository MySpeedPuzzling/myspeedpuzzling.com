import { Controller } from '@hotwired/stimulus';
import { clearPhoto, hasPhoto } from '../photo_drop_area.js';

// The review of a merge request: which reported puzzle keeps its address (the survivor - its card is highlighted and
// the summary above the approve button says what happens to the others), and one-click choices that copy a reported
// puzzle's value into a field of the merged puzzle (the choice in use is shown pressed).
// A choice carries data-input (the field's name) and data-value - read as strings, never type-cast.
// A new photo in the image card's drop area (chosen, or kept from a refused submit) is used instead of the puzzles'
// images: none of them stays picked and they are dimmed. Picking one again drops the photo; removing a kept photo
// picks the image picked before it (or the survivor's).
// "Keep the other one as the box picture" (admin/_merge_box_picture.html.twig): a row for every image that is not the main
// picture - all of them beside a new photo - with the result as a small picture, at most one ticked. With two images the
// tick means "the other one" and stays when the main picture is switched; with more it belongs to its image and goes when
// that one becomes the main picture. What it says about the box picture of now depends on the survivor.
export default class extends Controller {
    static targets = ['card', 'summary', 'choice', 'survivor', 'imageOption', 'imageRadio', 'photoArea', 'boxOffer', 'boxRow', 'ofSurvivor'];
    static values = {
        dropText: String,
    };

    connect() {
        this.survivorChanged();
        this.refreshChoices();
        this.refreshImage();
    }

    survivorChanged() {
        const checked = this.survivorTargets.find((radio) => radio.checked);
        const survivorId = checked ? checked.value : null;

        this.cardTargets.forEach((card) => {
            const isSurvivor = card.dataset.puzzleId === survivorId;
            card.classList.toggle('border-success', isSurvivor);
            card.classList.toggle('border-2', isSurvivor);
            card.querySelectorAll('[data-role="survivor-badge"]').forEach((badge) => {
                badge.classList.toggle('d-none', !isSurvivor);
            });
        });

        this.summaryTargets.forEach((summary) => {
            summary.classList.toggle('d-none', summary.dataset.puzzleId !== survivorId);
        });

        this.ofSurvivorTargets.forEach((element) => {
            element.classList.toggle('d-none', element.dataset.puzzleId !== survivorId);
        });
    }

    disconnect() {
        this.forgetPhotoUrl();
    }

    use(event) {
        const { input, value } = event.currentTarget.dataset;
        const field = this.fieldOf(input);

        if (!field) {
            return;
        }

        // The brand select is a TomSelect - set it through TomSelect so its control shows the value too
        if (field.tomselect) {
            field.tomselect.setValue(value, true);
        } else {
            field.value = value;
        }

        this.refreshChoices();
    }

    refreshChoices() {
        this.choiceTargets.forEach((choice) => {
            const field = this.fieldOf(choice.dataset.input);
            const active = Boolean(field) && field.value.trim() === choice.dataset.value.trim();

            choice.classList.toggle('active', active);
            choice.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
    }

    imageChosen(event) {
        const ticked = this.tickedBoxRow();
        const photo = this.hasPhotoAreaTarget && hasPhoto(this.photoAreaTarget);

        if (ticked && !photo && this.boxRowTargets.length === 2 && ticked.dataset.puzzleId === event.target.value) {
            this.boxRowTargets.forEach((row) => {
                this.tickOf(row).checked = row !== ticked;
            });
        }

        if (this.hasPhotoAreaTarget) {
            clearPhoto(this.photoAreaTarget, this.dropTextValue);
        }

        this.pickedImage = event.target.value;
        this.refreshImage();
    }

    photoRemoved() {
        const survivor = this.survivorTargets.find((radio) => radio.checked);
        const picked = this.imageRadioTargets.find((radio) => radio.value === this.pickedImage)
            || this.imageRadioTargets.find((radio) => survivor && radio.value === survivor.value)
            || this.imageRadioTargets[0];

        if (picked) {
            picked.checked = true;
        }

        this.refreshImage();
    }

    refreshImage() {
        const photo = this.hasPhotoAreaTarget && hasPhoto(this.photoAreaTarget);

        if (photo) {
            this.imageRadioTargets.filter((radio) => radio.checked).forEach((radio) => {
                this.pickedImage = radio.value;
                radio.checked = false;
            });
        }

        this.imageOptionTargets.forEach((option) => option.classList.toggle('opacity-50', photo));
        this.refreshBoxOffer(photo);
    }

    boxPictureChosen(event) {
        if (!event.target.checked) {
            return;
        }

        this.boxRowTargets.map((row) => this.tickOf(row)).filter((tick) => tick !== event.target).forEach((tick) => {
            tick.checked = false;
        });
    }

    refreshBoxOffer(photo) {
        if (!this.hasBoxOfferTarget) {
            return;
        }

        const rows = this.boxRowTargets;
        const rowOf = (puzzleId) => rows.find((row) => row.dataset.puzzleId === puzzleId);
        // The only image has no radio - it is the main picture as long as there is no photo
        const mainRow = photo ? null : (rowOf(this.imageRadioTargets.find((radio) => radio.checked)?.value)
            || rowOf(this.survivorTargets.find((radio) => radio.checked)?.value)
            || rows[0]);
        const offered = rows.filter((row) => row !== mainRow);
        const mainPicture = photo ? this.photoUrl() : mainRow?.dataset.picture;
        const words = JSON.parse(this.boxOfferTarget.dataset.words);

        this.forgetPhotoUrl(mainPicture);
        this.boxOfferTarget.classList.toggle('d-none', offered.length === 0);

        rows.forEach((row) => {
            const tick = this.tickOf(row);
            const isOffered = offered.includes(row);

            row.classList.toggle('d-none', !isOffered);
            tick.disabled = !isOffered;
            tick.checked = tick.checked && isOffered;
            row.querySelector('[data-role="main"]').style.backgroundImage = mainPicture ? `url("${mainPicture}")` : '';
            row.querySelector('[data-role="words"]').textContent = offered.length > 1 ? words.this : (rows.length === 1 ? words.old : words.other);
        });
    }

    tickedBoxRow() {
        return this.boxRowTargets.find((row) => this.tickOf(row).checked);
    }

    tickOf(row) {
        return row.querySelector('input[type="checkbox"]');
    }

    // The new photo: the chosen file, or the preview of the one kept from a refused submit
    photoUrl() {
        const [file] = this.photoAreaTarget.querySelector('.file-drop-input').files;

        if (!file) {
            return this.photoAreaTarget.querySelector('[data-role="drop-icon"] img')?.src;
        }

        if (file !== this.shownFile) {
            this.forgetPhotoUrl();
            this.shownFile = file;
            this.shownFileUrl = URL.createObjectURL(file);
        }

        return this.shownFileUrl;
    }

    forgetPhotoUrl(stillShown = null) {
        if (this.shownFileUrl && this.shownFileUrl !== stillShown) {
            URL.revokeObjectURL(this.shownFileUrl);
            this.shownFile = null;
            this.shownFileUrl = null;
        }
    }

    fieldOf(name) {
        return this.element.querySelector(`[name="${name}"]`);
    }
}
