import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { disposeBootstrapInstance } from '../left_page_release.js';

/*
 * Edit profile (settings/edit_profile.html.twig, docs/features/settings.md): typed text waits for Save, so the page says
 * when something is not saved yet.
 * - Changed = a field differs from what the page came with. Save then sticks to the bottom of the screen, with Discard.
 *   A time zone or country guessed by a script is no change (their `msp:settled`).
 * - Leaving with changes asks "Leave without saving?" - a Turbo visit and the browser's Back by the page's own dialog,
 *   anything else (a reload, closing) by the browser. The apps' Me tab asks the `beforeunload` guard too
 *   (native_unsaved_work.js).
 * - The card "How others see you" follows what is typed (a computer only).
 */
export default class extends Controller {
    static targets = [
        'form', 'bar', 'state', 'discard', 'dialog', 'photo', 'avatar',
        'name', 'city', 'bio', 'social', 'previewName', 'previewPlace', 'previewBio', 'previewSocial',
    ];
    // refused: the server sent the form back with errors - nothing of it is saved. code: "#EMMA", shown without a name
    static values = { refused: Boolean, code: String };

    connect() {
        this.saving = false;
        this.leaving = null;
        this.before = this.state();
        this.avatars = this.avatarTargets.map((avatar) => avatar.innerHTML);
        this.photoUrl = null;
        this.photoFile = null;
        this.dirty = false;

        this.onInput = () => this.refresh();
        this.onSettled = () => {
            // A script filled a field: only while the player changed nothing, else their change would count as saved
            if (!this.dirty) {
                this.before = this.state();
            }
            this.preview();
        };
        this.onSubmitStart = () => { this.saving = true; };
        this.onSubmitEnd = (event) => {
            this.saving = event.detail?.success === true;
        };
        this.onVisit = (event) => this.askBeforeVisit(event);
        this.path = window.location.pathname;
        this.steppingBackIn = false;
        this.onPopState = (event) => this.askBeforeBack(event);
        this.onUnload = (event) => {
            if (this.isUnsaved()) {
                event.preventDefault();
                event.returnValue = '';
            }
        };

        this.element.addEventListener('input', this.onInput);
        this.element.addEventListener('change', this.onInput);
        this.element.addEventListener('msp:settled', this.onSettled);
        this.formTarget.addEventListener('turbo:submit-start', this.onSubmitStart);
        this.formTarget.addEventListener('turbo:submit-end', this.onSubmitEnd);
        document.addEventListener('turbo:before-visit', this.onVisit);
        if (!window.isNativeApp) {
            window.addEventListener('popstate', this.onPopState);
            // Browsers call the window's listeners in the order they were added (capture or not): Turbo's goes after ours
            const turboHistory = window.Turbo?.session?.history;
            turboHistory?.stop?.();
            turboHistory?.start?.();
        }
        window.addEventListener('beforeunload', this.onUnload);
        this.refresh();
    }

    disconnect() {
        this.element.removeEventListener('input', this.onInput);
        this.element.removeEventListener('change', this.onInput);
        this.element.removeEventListener('msp:settled', this.onSettled);
        document.removeEventListener('turbo:before-visit', this.onVisit);
        window.removeEventListener('popstate', this.onPopState);
        window.removeEventListener('beforeunload', this.onUnload);

        if (this.hasDialogTarget) {
            disposeBootstrapInstance(Modal.getInstance(this.dialogTarget));
        }
        this.forgetPhoto();
    }

    // The form's own fields; TomSelect's search box has no name
    fields() {
        return [...this.formTarget.elements].filter((field) => field.name !== '' && field.type !== 'hidden' && field.type !== 'submit');
    }

    state() {
        return new Map(this.fields().map((field) => [field, field.type === 'file' ? (field.files?.length ?? 0) : field.value]));
    }

    refresh() {
        const now = this.state();
        this.dirty = this.refusedValue || [...now].some(([field, value]) => this.before.get(field) !== value);
        this.barTarget.classList.toggle('is-stuck', this.dirty);
        this.discardTarget.hidden = !this.dirty;

        const said = this.dirty ? this.stateTarget.dataset.text : '';
        if (this.stateTarget.textContent !== said) {
            this.stateTarget.textContent = said;
        }

        this.previewPhoto();
        this.preview();
    }

    discard() {
        if (this.refusedValue) {
            // What was saved is not on this page
            this.leave(window.location.pathname);

            return;
        }

        this.before.forEach((value, field) => {
            if (field.tomselect) {
                field.tomselect.setValue(value, true);
            }
            field.value = field.type === 'file' ? '' : value;
        });
        this.refresh();
        // The fields are as they were (native_unsaved_work.js)
        this.formTarget.dispatchEvent(new CustomEvent('msp:settled', { bubbles: true }));
    }

    isUnsaved() {
        return this.dirty && !this.saving;
    }

    askBeforeVisit(event) {
        if (!this.isUnsaved()) {
            return;
        }

        event.preventDefault();
        const to = event.detail.url;
        this.ask(() => this.leave(to, 'advance'));
    }

    // The browser's Back (and Forward) changes the address first and Turbo starts to fetch the other page at once, so the
    // question of the browser would come too late: Turbo never hears of it, the address comes back, then the page asks.
    // In the apps Back belongs to the shell.
    askBeforeBack(event) {
        if (this.steppingBackIn) {
            this.steppingBackIn = false;
            event.stopImmediatePropagation();

            return;
        }

        // The same address = an entry of an open window (dynamic_modal_controller.js)
        if (!this.isUnsaved() || window.location.pathname === this.path) {
            return;
        }

        event.stopImmediatePropagation();
        const here = window.Turbo?.session?.history?.currentIndex;
        const there = event.state?.turbo?.restorationIndex;
        const steps = Number.isInteger(here) && Number.isInteger(there) && here !== there ? there - here : -1;

        this.steppingBackIn = true;
        window.history.go(-steps);
        this.ask(() => {
            this.saving = true;
            window.history.go(steps);
        });
    }

    ask(leave) {
        this.leaving = leave;
        const question = () => Modal.getOrCreateInstance(this.dialogTarget).show();
        // A link inside an open window (the members' one): the question would stand behind it
        const open = [...document.querySelectorAll('.modal.show')].find((modal) => modal !== this.dialogTarget);
        const instance = open ? Modal.getInstance(open) : null;

        if (instance) {
            open.addEventListener('hidden.bs.modal', question, { once: true });
            instance.hide();
        } else {
            question();
        }
    }

    // "Keep editing"
    yes() {
        this.leaving = null;
        Modal.getInstance(this.dialogTarget)?.hide();
    }

    // "Discard" in the dialog
    no() {
        const leave = this.leaving;
        this.leaving = null;
        Modal.getInstance(this.dialogTarget)?.hide();
        leave?.();
    }

    leave(to, action = 'replace') {
        this.saving = true;
        window.Turbo.visit(to, { action });
    }

    // --- How others see you ---------------------------------------------------------------------------------------

    preview() {
        if (!this.hasPreviewNameTarget) {
            return;
        }

        const country = this.formTarget.querySelector('[data-profile-country-target="select"]');
        const countryName = country && country.value !== '' ? country.options[country.selectedIndex]?.textContent.trim() : '';

        this.previewNameTarget.textContent = this.nameTarget.value.trim() || this.codeValue;
        this.previewPlaceTarget.textContent = [countryName, this.cityTarget.value.trim()].filter(Boolean).join(' · ');
        this.previewBioTarget.textContent = this.bioTarget.value.trim();
        this.previewSocialTarget.replaceChildren(...this.socialTargets.filter((field) => field.value.trim() !== '').map((field) => {
            const icon = document.createElement('i');
            icon.className = `bi ${field.dataset.icon}`;

            return icon;
        }));
    }

    previewPhoto() {
        const file = this.hasPhotoTarget ? this.photoTarget.files?.[0] ?? null : null;

        if (file === this.photoFile) {
            return;
        }

        this.forgetPhoto();
        this.photoFile = file;
        this.avatarTargets.forEach((avatar, index) => { avatar.innerHTML = this.avatars[index]; });

        if (file === null) {
            return;
        }

        this.photoUrl = URL.createObjectURL(file);
        this.avatarTargets.forEach((avatar) => {
            const picture = document.createElement('img');
            picture.className = 'lb-avatar-img';
            picture.alt = '';
            // Not readable by this browser (a HEIC photo): the old picture stays, the server can read it
            picture.onload = () => avatar.querySelector('.lb-avatar')?.replaceChildren(picture);
            picture.src = this.photoUrl;
        });
    }

    forgetPhoto() {
        if (this.photoUrl) {
            URL.revokeObjectURL(this.photoUrl);
            this.photoUrl = null;
        }
    }
}
