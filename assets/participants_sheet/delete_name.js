/**
 * "Delete name…" of the participants sheet (docs/features/competitions-management/hidden-names.md "Deleting a name") - only
 * for an admin, on the person's formal request: the page has the two addresses only then.
 *
 * - canDeleteName(urls): whether the page offers it;
 * - requestPlacesOfName(endpoint, participantId): every place the name was found in, asked before anything is deleted;
 * - requestDeleteName(endpoint, participantId, refs): the deletion. Both resolve, never reject;
 * - placesHtml(found, say): the list to tick;
 * - askDeleteName(host, …): the dialog, resolving to the ticked refs, or null.
 *
 * Pinned by tests/participants-sheet-people/delete-name.mjs.
 */

import { officialResultsRequest } from '../official_results_api.js';
import { windowEndHtml, windowHtml } from '../window_html.js';

const PARTICIPANT = '__PARTICIPANT__';

export function canDeleteName(urls) {
    return typeof urls?.placesOfName === 'string' && typeof urls?.deleteName === 'string';
}

function refused(answer) {
    return { ok: false, message: typeof answer.data?.message === 'string' ? answer.data.message : null };
}

/**
 * @returns {Promise<{ok: true, places: {ref: string, name: string, where: string, theirs: boolean}[], accounts: {name: string, url: string}[], inPageText: boolean, oneWord: boolean}|{ok: false, message: string|null}>}
 */
export async function requestPlacesOfName({ url, request = officialResultsRequest }, participantId) {
    const answer = await request(url.replace(PARTICIPANT, encodeURIComponent(participantId)), {});

    if (answer.kind !== 'ok' || !Array.isArray(answer.data?.places)) {
        return refused(answer);
    }

    return { ok: true, places: answer.data.places, accounts: answer.data.accounts ?? [], inPageText: answer.data.inPageText === true, oneWord: answer.data.oneWord === true };
}

/**
 * @returns {Promise<{ok: true}|{ok: false, message: string|null}>}
 */
export async function requestDeleteName({ url, csrfToken, request = officialResultsRequest }, participantId, refs) {
    const answer = await request(url, { method: 'POST', body: { participant: participantId, places: refs }, csrfToken });

    return answer.kind === 'ok' ? { ok: true } : refused(answer);
}

function escape(text) {
    return String(text ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#39;');
}

/**
 * Everything ticked: a place left behind by mistake is worse than one asked about twice. Not so a name of one word
 * ("Anna"), which is many people's: only what is certainly the person's is ticked, and that cannot be unticked.
 */
export function placesHtml({ places, accounts, inPageText, oneWord = false }, say, id = 'delete-name') {
    const rows = places.map((place, index) => `<div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" id="${id}-${index}" value="${escape(place.ref)}"${place.theirs || !oneWord ? ' checked' : ''}${place.theirs ? ' disabled' : ''} data-delete-name-place>
            <label class="form-check-label" for="${id}-${index}">${escape(place.name)}<span class="d-block small text-body-secondary">${escape(place.where)}</span></label>
        </div>`).join('');
    const notes = [
        ...accounts.map((account) => `<li>${escape(say('delete_name_account'))} <a href="${escape(account.url)}" target="_blank" rel="noopener">${escape(account.name)}</a></li>`),
        ...(inPageText ? [`<li>${escape(say('delete_name_page_text'))}</li>`] : []),
    ];

    return `${rows}${notes.length > 0 ? `<h3 class="form-label mt-3">${escape(say('delete_name_by_hand'))}</h3><ul class="small mb-0" data-delete-name-notes>${notes.join('')}</ul>` : ''}`;
}

/**
 * @returns {Promise<null|string[]>} the refs of the ticked places, null = not deleted
 */
export function askDeleteName(host, { found, say, cancelLabel, closeLabel }) {
    return new Promise((resolve) => {
        const dialog = host.ownerDocument.createElement('dialog');
        const returnTo = host.ownerDocument.activeElement;
        dialog.className = 'modal sheet-confirm';
        dialog.setAttribute('aria-labelledby', 'delete-name-title');
        dialog.setAttribute('aria-describedby', 'delete-name-text');
        dialog.innerHTML = windowHtml({
            form: true,
            long: true,
            titleId: 'delete-name-title',
            title: say('delete_name_title'),
            closeLabel,
            closeAttributes: 'data-delete-name-cancel',
            body: `<p id="delete-name-text">${escape(say(found.oneWord ? 'delete_name_text_one_word' : 'delete_name_text'))}</p>${placesHtml(found, say)}`,
            end: windowEndHtml({
                main: { words: say('delete_name_confirm'), attributes: 'type="submit" data-delete-name-ok', remove: true },
                cancel: { words: cancelLabel, attributes: 'data-delete-name-cancel' },
            }),
        });
        host.append(dialog);

        let settled = false;
        const finish = (value) => {
            if (settled) {
                return;
            }

            settled = true;

            if (dialog.open && typeof dialog.close === 'function') {
                dialog.close();
            }

            dialog.remove();
            returnTo?.focus?.({ preventScroll: true });
            resolve(value);
        };

        dialog.querySelector('form').addEventListener('submit', (event) => {
            event.preventDefault();
            finish([...dialog.querySelectorAll('[data-delete-name-place]:checked')].map((box) => box.value));
        });
        dialog.querySelectorAll('[data-delete-name-cancel]').forEach((button) => button.addEventListener('click', () => finish(null)));
        // The sheet has keys of its own (Undo, Delete, letters)
        dialog.addEventListener('keydown', (event) => event.stopPropagation());
        dialog.addEventListener('cancel', (event) => {
            event.preventDefault();
            finish(null);
        });
        dialog.addEventListener('close', () => finish(null));

        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        } else {
            dialog.setAttribute('open', '');
        }

        // On the way out: this cannot be undone
        dialog.querySelector('.form-end [data-delete-name-cancel]').focus();
    });
}
