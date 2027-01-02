import { Controller } from '@hotwired/stimulus';
import { readPickedPhoto, showDropIcon, showDropWords } from '../photo_drop_area.js';

/**
 * The photo drop areas (.file-drop-area): "Choose file" opens the picker, a chosen image shows as the preview.
 * On <body> it wires every area of the page at load; content loaded later (a form in the modal) puts the controller
 * on a wrapper of its own areas. Each area is wired once.
 *
 * What the area shows is what the form sends: a field that was emptied has an empty area too. Its window opened again and left
 * without a choice empties none (assets/chosen_photo_kept.js).
 */
export default class extends Controller {
    connect() {
        const fileArea = Array.from(this.element.querySelectorAll('.file-drop-area'))
            .filter(area => area.dataset.fileDropWired === undefined);

        for (let i = 0; i < fileArea.length; i++) {
            fileArea[i].dataset.fileDropWired = '';

            let input = fileArea[i].querySelector('.file-drop-input'),
                message = fileArea[i].querySelector('.file-drop-message'),
                icon = fileArea[i].querySelector('.file-drop-icon'),
                button = fileArea[i].querySelector('.file-drop-btn');

            // What an empty area shows. A picture stored before (the edit form, an avatar) belongs to it, a photo kept from a
            // refused submit does not: it goes together with its token (kept_photo_controller.js)
            const keptPhotoWords = fileArea[i].dataset.keptPhotoDropTextValue,
                // Of the words for a mouse and for a finger the first: showDropWords() puts both back
                emptyWords = keptPhotoWords ?? (message.querySelector('.drop-words-mouse') ?? message).textContent,
                emptyIcon = keptPhotoWords === undefined ? Array.from(icon.childNodes) : null;
            let choices = 0;

            button.addEventListener('click', function() {
                input.click();
            });

            input.addEventListener('change', function() {
                // A large photo read slower than the one chosen after it must not show in its place
                const choice = ++choices;

                readPickedPhoto(fileArea[i], input);

                if (!input.files || !input.files[0]) {
                    showDropIcon(icon);

                    if (emptyIcon !== null) {
                        icon.replaceChildren(...emptyIcon);
                    }

                    showDropWords(message, emptyWords);
                    removeEditButton(fileArea[i]);
                } else {
                    let reader = new FileReader();
                    reader.onload = (e) => {
                        // Taken out again meanwhile: a photo the phone cannot read (submit_prevention_controller.js)
                        if (choice !== choices || !input.files || !input.files[0]) {
                            return;
                        }

                        let fileData = e.target.result;
                        let fileName = input.files[0].name;
                        // The file's own name, as text - a crafted name must not become markup
                        message.textContent = fileName;

                        if (fileData.startsWith('data:image')) {

                            let image = new Image();
                            image.src = fileData;

                            image.onload = function() {
                                // Taken out while the preview was decoding - nothing to show
                                if (choice !== choices || !input.files || !input.files[0]) {
                                    return;
                                }

                                icon.className = 'file-drop-preview img-thumbnail rounded';
                                const preview = document.createElement('img');
                                preview.src = image.src;
                                preview.alt = fileName;
                                icon.replaceChildren(preview);

                                addPhotoTools(fileArea[i], input);
                            }

                        } else {
                            showDropIcon(icon, 'bi-file-earmark-text');
                            removeEditButton(fileArea[i]);
                        }
                    }
                    reader.readAsDataURL(input.files[0]);
                }

            });
        }

        // Rotate for every photo; Edit (crop) only where the image editor is around to open it, never in the modal (no
        // modal on a modal)
        function addPhotoTools(area, input) {
            if (area.querySelector('.file-drop-edit-btn')) {
                return;
            }

            const tools = document.createElement('span');
            tools.className = 'file-drop-edit-btn';

            if (area.closest('[data-controller~="image-editor"]') && !area.closest('#modal-frame')) {
                // Get translation from image-editor controller if available
                const imageEditorEl = area.closest('[data-image-editor-edit-value]');
                const editLabel = imageEditorEl ? imageEditorEl.dataset.imageEditorEditValue : 'Edit';

                const editBtn = document.createElement('button');
                editBtn.type = 'button';
                editBtn.className = 'btn btn-sm btn-outline-secondary';
                editBtn.innerHTML = '<i class="bi bi-crop me-1"></i> ' + editLabel;
                editBtn.setAttribute('data-action', 'click->image-editor#openEditor');
                tools.append(editBtn);
            }

            const turnLabel = area.dataset.photoTurnLabel || 'Rotate';
            const turnBtn = document.createElement('button');
            turnBtn.type = 'button';
            turnBtn.className = 'btn btn-sm btn-outline-secondary';
            turnBtn.setAttribute('aria-label', turnLabel);
            turnBtn.setAttribute('title', turnLabel);
            turnBtn.setAttribute('data-photo-turn', '');
            turnBtn.append(Object.assign(document.createElement('i'), { className: 'bi bi-arrow-clockwise' }));
            turnBtn.firstChild.setAttribute('aria-hidden', 'true');
            turnBtn.addEventListener('click', () => turn(input, turnBtn));
            tools.append(turnBtn);

            area.querySelector('.file-drop-btn').after(tools);
        }

        // The turned photo goes into the input like a newly chosen one, so everything that follows a choice (preview,
        // shrinking, the background upload) follows it too. A photo that cannot be turned stays as it is
        async function turn(input, button) {
            const file = input.files && input.files[0];

            if (!file || button.disabled) {
                return;
            }

            button.disabled = true;

            try {
                const { turnedPhoto } = await import('../photo_turn.js');
                const turned = await turnedPhoto(file);

                // Another photo chosen (or this one taken out) meanwhile
                if (!input.files || input.files[0] !== file) {
                    return;
                }

                const transfer = new DataTransfer();
                transfer.items.add(turned);
                input.files = transfer.files;
                input.dispatchEvent(new Event('change', { bubbles: true }));
            } catch (error) {
                console.warn('The photo could not be turned', error);
            } finally {
                button.disabled = false;
            }
        }

        function removeEditButton(area) {
            const editBtn = area.querySelector('.file-drop-edit-btn');
            if (editBtn) {
                editBtn.remove();
            }
        }
    }
}
