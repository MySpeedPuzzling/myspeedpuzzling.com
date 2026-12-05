import { Controller } from '@hotwired/stimulus';

/**
 * The photo drop areas (.file-drop-area): "Choose file" opens the picker, a chosen image shows as the preview.
 * On <body> it wires every area of the page at load; content loaded later (a form in the modal) puts the controller
 * on a wrapper of its own areas. Each area is wired once.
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

            button.addEventListener('click', function() {
                input.click();
            });

            input.addEventListener('change', function() {
                if (input.files && input.files[0]) {
                    let reader = new FileReader();
                    reader.onload = (e) => {
                        // Taken out again meanwhile: a photo the phone cannot read (submit_prevention_controller.js)
                        if (!input.files || !input.files[0]) {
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
                                if (!input.files || !input.files[0]) {
                                    return;
                                }

                                icon.className = 'file-drop-preview img-thumbnail rounded';
                                const preview = document.createElement('img');
                                preview.src = image.src;
                                preview.alt = fileName;
                                icon.replaceChildren(preview);

                                // Add edit button if not exists
                                let editBtn = fileArea[i].querySelector('.file-drop-edit-btn');
                                // Only where the image editor is around to open it, never in the modal (no modal on a modal)
                                if (!editBtn && fileArea[i].closest('[data-controller~="image-editor"]') && !fileArea[i].closest('#modal-frame')) {
                                    // Get translation from image-editor controller if available
                                    const imageEditorEl = fileArea[i].closest('[data-image-editor-edit-value]');
                                    const editLabel = imageEditorEl ? imageEditorEl.dataset.imageEditorEditValue : 'Edit';

                                    editBtn = document.createElement('button');
                                    editBtn.type = 'button';
                                    editBtn.className = 'file-drop-edit-btn btn btn-sm btn-outline-secondary';
                                    editBtn.innerHTML = '<i class="bi bi-crop me-1"></i> ' + editLabel;
                                    editBtn.setAttribute('data-action', 'click->image-editor#openEditor');

                                    const chooseBtn = fileArea[i].querySelector('.file-drop-btn');
                                    chooseBtn.parentNode.insertBefore(editBtn, chooseBtn.nextSibling);
                                }
                            }

                        } else if (fileData.startsWith('data:video')) {
                            icon.innerHTML = '';
                            icon.className = '';
                            icon.className = 'file-drop-icon ci-video';
                            removeEditButton(fileArea[i]);

                        } else {
                            icon.innerHTML = '';
                            icon.className = '';
                            icon.className = 'file-drop-icon ci-document';
                            removeEditButton(fileArea[i]);
                        }
                    }
                    reader.readAsDataURL(input.files[0]);
                }

            });
        }

        function removeEditButton(area) {
            const editBtn = area.querySelector('.file-drop-edit-btn');
            if (editBtn) {
                editBtn.remove();
            }
        }
    }
}
