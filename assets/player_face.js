import { ownIconHtml } from './own_icon.js';

/**
 * The small round face beside a name in a picker, the same as _player_avatar.html.twig draws: the photo, without one the
 * flag of the country, without either the first letter on the colour that the player has on every page. A private player
 * hidden from the viewer is a hat and glasses, nothing that tells who it is; somebody without an account a grey figure.
 *
 * @param {{avatar?: ?string, country?: ?string, code?: ?string, label?: ?string, id?: ?string, guest?: boolean, hidden?: boolean}} person
 *   `id` = the player's id, for the colour of the letter
 * @param {string} classes more classes for the face
 * @param {boolean} large a face of 32 px and more: the finer hat and glasses, whose lines run together in a smaller one
 */
export function playerFaceHtml(person, classes = '', large = false) {
    const face = `copuzzler-avatar${classes === '' ? '' : ` ${classes}`}`;

    if (person.hidden || person.guest || !person.code) {
        // A page from the cache that does not bring the drawing yet: the figure of before
        const hat = person.hidden ? (large ? ownIconHtml('private') : ownIconHtml('privatesmall')) : '';
        const sign = hat || `<i class="bi ${person.hidden ? 'bi-person-circle' : 'bi-person'}"></i>`;

        return `<span class="${face} copuzzler-avatar--icon" aria-hidden="true">${sign}</span>`;
    }

    if (person.avatar) {
        return `<img class="${face}" src="${escapeHtml(person.avatar)}" alt="" loading="lazy">`;
    }

    const country = String(person.country ?? '').toLowerCase().replace(/[^a-z]/g, '');

    if (country !== '') {
        return `<span class="${face} copuzzler-avatar--icon" aria-hidden="true"><span class="fi fis fi-${country}"></span></span>`;
    }

    const tint = /[0-9a-f]$/.exec(String(person.id ?? ''))?.[0] ?? 'guest';
    const letter = (Array.from(String(person.label || person.code).replace(/^#+/, ''))[0] ?? '').toUpperCase();

    return `<span class="${face} copuzzler-avatar--letter lb-tint-${tint}" aria-hidden="true">${escapeHtml(letter)}</span>`;
}

/** The same as an element, for a picker that is put together from elements */
export function playerFace(person, classes = '') {
    const template = globalThis.document.createElement('template');
    template.innerHTML = playerFaceHtml(person, classes);

    return template.content.firstElementChild;
}

function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
}
