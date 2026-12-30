import { Controller } from '@hotwired/stimulus';
import { clearPhoto, hasPhoto } from '../photo_drop_area.js';

/*
 * "Photo of the box" beside "Use my picture as this photo" (unlisted_puzzles/_add_to_catalogue_form.html.twig): only one of the
 * two is sent, and what is sent is what is seen. A photo picked takes the tick away. The tick empties the photo field, but the
 * photo is only put aside: without the tick it is back.
 * Without scripts both can arrive: the form then asks which one (UnlistedCatalogueProposalFormType).
 */
export default class extends Controller {
    static targets = ['tick'];
    static values = {
        dropText: String,
    };

    changed(event) {
        if (!this.hasTickTarget) {
            return;
        }

        if (event.target !== this.tickTarget) {
            if (event.target.files?.length > 0) {
                this.bringBack = null;
                this.tickTarget.checked = false;
            }

            return;
        }

        if (this.tickTarget.checked) {
            this.putAside(this.element.querySelector('.file-drop-area'));
        } else {
            this.bringBack?.();
            this.bringBack = null;
        }
    }

    putAside(area) {
        if (!hasPhoto(area)) {
            return;
        }

        const input = area.querySelector('.file-drop-input');
        this.bringBack = input.files.length > 0 ? this.chosenAgain(input, input.files[0]) : this.keptAgain(area);
        clearPhoto(area, this.dropTextValue);
    }

    // Like a newly chosen one: the preview and its tools follow the input's own event
    chosenAgain(input, file) {
        return () => {
            const files = new DataTransfer();
            files.items.add(file);
            input.files = files.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        };
    }

    // A photo kept from a refused submit is a token, with its preview and its note (_kept_photo_input.html.twig)
    keptAgain(area) {
        const token = area.querySelector('[data-kept-photo-target="token"]');
        const note = area.querySelector('[data-kept-photo-target="note"]');
        const icon = area.querySelector('[data-role="drop-icon"]');
        const message = area.querySelector('.file-drop-message');
        const seen = { token: token.value, look: icon.className, preview: [...icon.childNodes], name: message.textContent };

        return () => {
            token.value = seen.token;
            icon.className = seen.look;
            icon.replaceChildren(...seen.preview);
            message.textContent = seen.name;

            if (note) {
                token.after(note);
            }
        };
    }
}
