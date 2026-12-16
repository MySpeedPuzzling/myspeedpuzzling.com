import { Controller } from '@hotwired/stimulus';

// Edit profile: the short profile link follows the code as it is typed (docs/features/profile-link.md)
export default class extends Controller {
    static targets = ['code'];

    update(event) {
        const code = event.target.value.trim().toLowerCase();

        if (this.hasCodeTarget && /^[0-9a-z]{3,8}$/.test(code)) {
            this.codeTarget.textContent = `@${code}`;
        }
    }
}
