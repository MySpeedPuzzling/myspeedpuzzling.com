import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { photoMetadataFor, rememberPhotoMetadata } from '../photo_metadata.js';
import { rememberInMemory } from '../photo_readability.js';

export default class extends Controller {
    static values = {
        title: { type: String, default: 'Edit Image' },
        rotateLeft: { type: String, default: 'Rotate Left' },
        rotateRight: { type: String, default: 'Rotate Right' },
        cancel: { type: String, default: 'Cancel' },
        apply: { type: String, default: 'Apply' },
        edit: { type: String, default: 'Edit' },
        close: { type: String, default: 'Close' },
    };

    CropperClass = null;
    cropper = null;
    boxObserver = null;
    originalFile = null;
    currentFileInput = null;
    modalElement = null;
    modalInstance = null;
    imageElement = null;
    // A photo handed in by `image-editor:edit` (the add form's photo row): the edited photo goes back to its callback
    onApply = null;
    // All editors of a page share one window: only the one that opened it answers its buttons
    opened = false;
    // One photo per opened window: a second tap on "Apply" - before the picture is made, or while the window fades - does nothing
    applying = false;

    connect() {
        this.createModal();

        this.onEditRequested = (event) => this.editFile(event);
        this.element.addEventListener('image-editor:edit', this.onEditRequested);
    }

    disconnect() {
        this.element.removeEventListener('image-editor:edit', this.onEditRequested);
        this.destroyCropper();
        if (this.modalElement) {
            this.modalElement.remove();
        }
    }

    async openEditor(event) {
        event.preventDefault();

        const fileDropArea = event.currentTarget.closest('.file-drop-area');
        const fileInput = fileDropArea.querySelector('.file-drop-input');

        if (!fileInput.files || !fileInput.files[0]) {
            return;
        }

        if (!this.CropperClass) {
            const [{ default: Cropper }] = await Promise.all([
                import('cropperjs'),
                import('cropperjs/dist/cropper.min.css'),
            ]);
            this.CropperClass = Cropper;
        }

        this.originalFile = fileInput.files[0];
        this.currentFileInput = fileInput;
        this.onApply = null;

        const reader = new FileReader();
        reader.onload = (e) => {
            this.imageElement.src = e.target.result;
            this.showModal();
        };
        reader.readAsDataURL(this.originalFile);
    }

    /**
     * `image-editor:edit` with `detail: {file, apply(editedFile)}` - a photo that is in no file input of its own (the
     * photo row of the add/edit-time form, result_photos_controller.js)
     */
    async editFile(event) {
        const file = event.detail?.file;
        const apply = event.detail?.apply;

        if (!(file instanceof Blob) || typeof apply !== 'function') {
            return;
        }

        event.stopPropagation();

        if (!this.CropperClass) {
            const [{ default: Cropper }] = await Promise.all([
                import('cropperjs'),
                import('cropperjs/dist/cropper.min.css'),
            ]);
            this.CropperClass = Cropper;
        }

        this.originalFile = file;
        this.currentFileInput = null;
        this.onApply = apply;

        const reader = new FileReader();
        reader.onload = (e) => {
            this.imageElement.src = e.target.result;
            this.showModal();
        };
        reader.readAsDataURL(file);
    }

    createModal() {
        if (document.getElementById('imageEditorModal')) {
            this.modalElement = document.getElementById('imageEditorModal');
            this.imageElement = this.modalElement.querySelector('.image-editor-image');
            this.bindModalEvents();
            return;
        }

        const modalHtml = `
            <div class="modal fade image-editor-window" id="imageEditorModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-centered">
                    <div class="modal-content">
                        <div class="modal-header border-0">
                            <h5 class="modal-title">${this.titleValue}</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="${this.closeValue}"></button>
                        </div>
                        <div class="modal-body p-0">
                            <div class="image-editor-frame">
                                <div class="image-editor-container">
                                    <img class="image-editor-image" alt="">
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer border-0 justify-content-between">
                            <div class="btn-group">
                                <button type="button" class="btn btn-outline-secondary js-rotate-left" title="${this.rotateLeftValue}" aria-label="${this.rotateLeftValue}">
                                    <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
                                </button>
                                <button type="button" class="btn btn-outline-secondary js-rotate-right" title="${this.rotateRightValue}" aria-label="${this.rotateRightValue}">
                                    <i class="bi bi-arrow-clockwise" aria-hidden="true"></i>
                                </button>
                            </div>
                            <div class="image-editor-answers">
                                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                                    ${this.cancelValue}
                                </button>
                                <button type="button" class="btn btn-primary js-apply">
                                    ${this.applyValue}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        `;

        document.body.insertAdjacentHTML('beforeend', modalHtml);
        this.modalElement = document.getElementById('imageEditorModal');
        this.imageElement = this.modalElement.querySelector('.image-editor-image');

        this.bindModalEvents();
    }

    bindModalEvents() {
        // Init cropper after modal is fully shown (fixes viewport size issue)
        this.modalElement.addEventListener('shown.bs.modal', () => {
            if (this.opened) {
                this.initCropper();
            }
        });

        // Destroy cropper when modal is hidden
        this.modalElement.addEventListener('hidden.bs.modal', () => {
            this.opened = false;
            this.destroyCropper();
        });

        // Button event listeners (manual binding since modal is outside controller scope)
        this.modalElement.querySelector('.js-rotate-left').addEventListener('click', () => {
            this.rotateLeft();
        });

        this.modalElement.querySelector('.js-rotate-right').addEventListener('click', () => {
            this.rotateRight();
        });

        this.modalElement.querySelector('.js-apply').addEventListener('click', () => {
            this.apply();
        });
    }

    initCropper() {
        this.destroyCropper();
        this.applying = false;

        this.cropper = new this.CropperClass(this.imageElement, {
            viewMode: 0,
            dragMode: 'crop',
            autoCropArea: 1,
            // Its own way measures while the phone turns, before the window has its new size
            responsive: false,
            restore: false,
            guides: true,
            center: true,
            highlight: true,
            cropBoxMovable: true,
            cropBoxResizable: true,
            toggleDragModeOnDblclick: false,
            minContainerWidth: 200,
            // On a low phone and with large letters the picture gives way to the buttons (_image-editor.scss)
            minContainerHeight: 120,
        });

        this.boxObserver = new ResizeObserver(() => {
            // Not built yet: it measures its box then
            if (this.cropper?.ready) {
                this.cropper.resize();
            }
        });
        this.boxObserver.observe(this.imageElement.parentElement);
    }

    destroyCropper() {
        this.boxObserver?.disconnect();
        this.boxObserver = null;

        if (this.cropper) {
            this.cropper.destroy();
            this.cropper = null;
        }
    }

    rotateLeft() {
        this.rotate(-90);
    }

    rotateRight() {
        this.rotate(90);
    }

    rotate(degrees) {
        if (!this.cropper) {
            return;
        }

        this.cropper.rotate(degrees);
        setTimeout(() => this.centerImageAndFitCropBox(), 50);
    }

    centerImageAndFitCropBox() {
        const containerData = this.cropper.getContainerData();
        const turnedData = this.cropper.getCanvasData();

        // A turned photo keeps its size: a portrait photo fitted to the height comes out wider than the container once
        // turned, and the crop box (kept inside the container) would cut its sides off on Apply. Fit it in again first
        const scale = Math.min(containerData.width / turnedData.width, containerData.height / turnedData.height);
        this.cropper.setCanvasData({ width: turnedData.width * scale });

        const canvasData = this.cropper.getCanvasData();
        const left = (containerData.width - canvasData.width) / 2;
        const top = (containerData.height - canvasData.height) / 2;

        this.cropper.setCanvasData({ left, top });

        const newCanvasData = this.cropper.getCanvasData();
        this.cropper.setCropBoxData({
            left: newCanvasData.left,
            top: newCanvasData.top,
            width: newCanvasData.width,
            height: newCanvasData.height
        });
    }

    apply() {
        const cropper = this.cropper;

        if (!cropper || this.applying) {
            return;
        }

        const canvas = cropper.getCroppedCanvas({
            maxWidth: 2048,
            maxHeight: 2048,
            imageSmoothingEnabled: true,
            imageSmoothingQuality: 'high',
        });

        // The photo is still being loaded into the window
        if (!canvas) {
            return;
        }

        this.applying = true;

        const original = this.originalFile;
        const input = this.currentFileInput;
        const onApply = this.onApply;

        canvas.toBlob(async (blob) => {
            // Closed meanwhile: the photo stays as it was
            if (this.cropper !== cropper) {
                return;
            }

            // A picture too large for the browser: the window stays open, "Apply" can be tapped again
            if (blob === null) {
                this.applying = false;

                return;
            }

            const fileName = (original.name || 'photo.jpg').replace(/\.[^.]+$/, '.jpg');
            const file = rememberInMemory(new File([blob], fileName, {
                type: 'image/jpeg',
                lastModified: Date.now()
            }));

            // A cropped or turned photo is still the photo it was made from - its EXIF (capture time, ...) is read from
            // that one, since the canvas drops it (docs/features/upload-image-metadata.md). Never fails
            rememberPhotoMetadata(file, await photoMetadataFor(original));

            if (this.cropper !== cropper) {
                return;
            }

            if (onApply) {
                onApply(file);
            } else {
                const dataTransfer = new DataTransfer();
                dataTransfer.items.add(file);
                input.files = dataTransfer.files;

                input.dispatchEvent(new Event('change', { bubbles: true }));
            }

            this.hideModal();
        }, 'image/jpeg', 0.92);
    }

    showModal() {
        this.opened = true;
        this.modalInstance = Modal.getOrCreateInstance(this.modalElement);
        this.modalInstance.show();
    }

    hideModal() {
        if (this.modalInstance) {
            this.modalInstance.hide();
        }
    }
}
