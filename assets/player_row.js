import { pickRow } from './pick_row.js';
import { playerFaceHtml } from './player_face.js';

/**
 * A found player in the list under a field, the same everywhere (docs/design-system/forms.md "The list under a field"): the face, the
 * name, under it the code and what else tells two people of one name apart. A private player hidden from the viewer has the hat and
 * glasses in the face's place (`hidden`); what else of them may be told the server decides. Somebody without an account has no code.
 *
 * @param {{label?: ?string, code?: ?string, hidden?: boolean}} person  plain values, all of player_face.js's too
 * @param {{facts?: string[], after?: string}} more  HTML: facts after the code (a town), what stands beside the name (the favourite's star)
 */
export function playerRow(person, { facts = [], after = '' } = {}) {
    const code = person.code ? `#${person.code.toUpperCase()}` : '';
    const name = person.label || code;

    return `<div>${pickRow({
        kind: 'player',
        picture: playerFaceHtml(person, '', true),
        name: escapeHtml(name),
        after,
        lines: [[name === code ? '' : escapeHtml(code), ...facts]],
    })}</div>`;
}

function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
}
