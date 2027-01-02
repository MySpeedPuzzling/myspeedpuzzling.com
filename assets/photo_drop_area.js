// A photo drop area (.file-drop-area - photo_stash/_photo_drop_area.html.twig, admin/_puzzle_record_image.html.twig)
// in a form that offers images to choose from as well: whether it holds a photo - a chosen file or one kept from a
// refused submit (FormPhotoStash) - and emptying it again when another image is picked instead.

import { photoReplaced } from './chosen_photo_kept.js';
import { createNotice } from './notice.js';
import { photoInMemory } from './photo_readability.js';

export function hasPhoto(area) {
    const input = area.querySelector('.file-drop-input');
    const token = area.querySelector('[data-kept-photo-target="token"]');

    return Boolean(input && input.files && input.files.length > 0) || Boolean(token && token.value);
}

/**
 * A photo just picked in an area that asks for it (`data-photo-read`, _photo_drop_area.html.twig): read whole into memory,
 * and the copy takes its place in the field - the form is sent minutes later, when the phone's file may be gone or changed
 * (photoInMemory). A photo that cannot be read leaves the field with a note above the area (`data-photo-unreadable-text`;
 * without the text it stays, as before). The add form reads its photos itself (submit_prevention_controller.js).
 */
export async function readPickedPhoto(area, input) {
    area.parentElement.querySelectorAll(':scope > [data-photo-unreadable]').forEach((note) => note.remove());

    const file = input.files && input.files[0];

    if (!file || area.dataset.photoRead === undefined) {
        return;
    }

    const read = await photoInMemory(file);

    // Another photo chosen, or this one taken out meanwhile
    if (!input.files || input.files[0] !== file) {
        return;
    }

    if (read.unreadable !== null) {
        const text = area.dataset.photoUnreadableText;

        if (!text) {
            return;
        }

        input.value = '';
        // The area and whoever else follows the field see it empty
        input.dispatchEvent(new Event('change', { bubbles: true }));

        const note = createNotice('waiting', text);
        note.classList.add('mb-2');
        note.setAttribute('data-photo-unreadable', '');
        note.setAttribute('role', 'alert');
        area.before(note);

        return;
    }

    if (read.file !== file) {
        try {
            const transfer = new DataTransfer();
            transfer.items.add(read.file);
            input.files = transfer.files;
            photoReplaced(input);
        } catch (error) {
            // As before: the photo goes as it was picked
        }
    }
}

// What stands above the words of a drop area: the cloud while it is empty, or a sign for a file that has no picture
export function showDropIcon(icon, glyph = 'bi-cloud-arrow-up') {
    icon.className = 'file-drop-icon';
    icon.innerHTML = `<i class="bi ${glyph}" aria-hidden="true"></i>`;
}

// The words of an empty drop area. With words for a device without a mouse (data-touch-words) both stand there and the
// styles show the one that fits (.drop-words-mouse / .drop-words-touch)
export function showDropWords(message, text) {
    message.textContent = text || '';

    if (!message.dataset.touchWords) {
        return;
    }

    message.replaceChildren(...[['mouse', text || ''], ['touch', message.dataset.touchWords]].map(([kind, words]) => {
        const span = document.createElement('span');
        span.className = `drop-words-${kind}`;
        span.textContent = words;

        return span;
    }));
}

// Back to an empty drop area: no file, no kept photo, no crop button
export function clearPhoto(area, dropText) {
    if (!hasPhoto(area)) {
        return;
    }

    const icon = area.querySelector('[data-role="drop-icon"]');
    const token = area.querySelector('[data-kept-photo-target="token"]');

    area.querySelector('.file-drop-input').value = '';

    if (token) {
        token.value = '';
    }

    area.querySelector('[data-kept-photo-target="note"]')?.remove();
    area.querySelector('.file-drop-edit-btn')?.remove();

    if (icon) {
        showDropIcon(icon);
    }

    showDropWords(area.querySelector('.file-drop-message'), dropText);
}
