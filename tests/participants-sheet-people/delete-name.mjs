// "Delete name…" (assets/participants_sheet/delete_name.js, hidden-names.md "Deleting a name"): only where the page has
// its addresses (admins), the places asked first, what stays ticked sent, nothing of it left to undo.
import assert from 'node:assert/strict';
import { person } from '../participants-sheet-core/fixture.mjs';
import { setup } from './view.mjs';
import { canDeleteName, placesHtml, requestDeleteName, requestPlacesOfName } from '../../assets/participants_sheet/delete_name.js';

const URLS = { placesOfName: '/places/__PARTICIPANT__', deleteName: '/delete-name' };
const FOUND = {
    places: [
        { ref: 'participant:p-ana', name: 'Ana Example', where: 'Participant of Cup', theirs: true },
        { ref: 'partner:m-1', name: 'Ana <Example>', where: 'Partner on 2 results of Jo', theirs: false },
    ],
    accounts: [{ name: 'Ana Example', url: '/en/player-profile/1' }],
    inPageText: true,
};

const wait = () => new Promise((resolve) => setTimeout(resolve, 5));

async function opened({ found = FOUND, deleteStatus = 200, pending = false } = {}) {
    const setUp = await setup({ confirm: true });
    const { context } = setUp;
    const calls = [];
    const undone = [];
    let refetched = 0;
    Object.assign(context.urls, URLS);
    context.undo = { clear: () => undone.push(true) };
    context.queue.refetch = async () => { refetched++; };
    globalThis.fetch = async (url, options) => {
        calls.push({ url, method: options.method, body: options.body ? JSON.parse(options.body) : undefined });
        const status = options.method === 'POST' ? deleteStatus : 200;

        return {
            type: 'basic',
            status,
            ok: status === 200,
            headers: { get: (name) => (name === 'Content-Type' ? 'application/json' : null) },
            json: async () => (options.method === 'POST' ? (status === 200 ? { deleted: 1 } : { error: 'participant_not_found', message: 'Not there' }) : found),
        };
    };

    if (pending) {
        setUp.model.hasPending = () => true;
    }

    const pick = async () => {
        setUp.view.rowAction('p-ana', 'menu', null);
        [...document.querySelectorAll('.sheet-cell-menu [role="menuitem"]')].find((item) => item.textContent.startsWith('row_delete_name')).click();
        await wait();
    };

    return { ...setUp, calls, undone, pick, refetched: () => refetched };
}

const submit = () => document.querySelector('dialog.sheet-confirm form').dispatchEvent(new window.Event('submit', { cancelable: true, bubbles: true }));

export default function (test) {
    test('an organiser is not offered it: the page has no addresses for them', async () => {
        assert.equal(canDeleteName({}), false);
        assert.equal(canDeleteName(URLS), true);

        const { view, editor } = await setup();
        view.rowAction('p-ana', 'menu', null);
        assert.ok(![...document.querySelectorAll('.sheet-cell-menu [role="menuitem"]')].some((item) => item.textContent.startsWith('row_delete_name')));
        const panel = editor();
        panel.open('p-ana', {});
        assert.equal(panel.dialog.querySelector('[data-delete-name]'), null);
    });

    test('the places are asked for by the person; anything but a list is a refusal', async () => {
        const calls = [];
        const request = (answer) => async (url, options) => {
            calls.push({ url, ...options });

            return answer;
        };
        const found = await requestPlacesOfName({ url: URLS.placesOfName, request: request({ kind: 'ok', data: FOUND }) }, 'p-ana');
        assert.equal(calls[0].url, '/places/p-ana');
        assert.equal(found.places.length, 2);
        assert.deepEqual(await requestPlacesOfName({ url: URLS.placesOfName, request: request({ kind: 'ok', data: {} }) }, 'p-ana'), { ok: false, message: null });
        assert.deepEqual(await requestPlacesOfName({ url: URLS.placesOfName, request: request({ kind: 'offline' }) }, 'p-ana'), { ok: false, message: null });
        assert.deepEqual(await requestDeleteName({ url: URLS.deleteName, csrfToken: 't', request: request({ kind: 'client', data: { message: 'No' } }) }, 'p-ana', []), { ok: false, message: 'No' });
    });

    test('everything is ticked, what is certainly theirs can not be unticked, names are escaped, what is left to a person is listed', () => {
        const html = placesHtml(FOUND, (key) => key);
        assert.equal(html.match(/ checked/g).length, 2);
        assert.equal(html.match(/ disabled/g).length, 1);
        assert.ok(html.includes('Ana &lt;Example&gt;'));
        assert.ok(html.includes('delete_name_account') && html.includes('delete_name_page_text'));
        assert.ok(!placesHtml({ places: FOUND.places, accounts: [], inPageText: false }, (key) => key).includes('delete_name_by_hand'));
    });

    test('a name of one word: only what is certainly theirs is ticked, and the window says why', async () => {
        const found = { ...FOUND, oneWord: true };
        const html = placesHtml(found, (key) => key);
        assert.equal(html.match(/ checked/g).length, 1);
        assert.ok(/value="participant:p-ana" checked disabled/.test(html), html);

        const { calls, pick } = await opened({ found });
        await pick();
        assert.equal(document.querySelector('#delete-name-text').textContent, 'delete_name_text_one_word');
        submit();
        await wait();
        assert.deepEqual(calls[1].body.places, ['participant:p-ana']);
    });

    test('the ticked places are sent, the undo steps go and the sheet is read again', async () => {
        const { calls, undone, pick, refetched, shown, acted } = await opened();
        await pick();
        assert.equal(calls.length, 1, 'nothing is deleted before the answer');
        assert.equal(document.activeElement?.matches('[data-delete-name-cancel]'), true, 'the focus starts on the way out');
        document.querySelectorAll('[data-delete-name-place]')[1].checked = false;
        submit();
        await wait();

        assert.deepEqual(calls[1], { url: '/delete-name', method: 'POST', body: { participant: 'p-ana', places: ['participant:p-ana'] } });
        assert.equal(undone.length, 1);
        assert.equal(refetched(), 1);
        assert.equal(acted.length, 0, 'never one of the sheet\'s own changes');
        assert.equal(shown.at(-1).text, 'delete_name_done');
        assert.equal(document.querySelector('dialog.sheet-confirm'), null);
    });

    test('Cancel deletes nothing; a refusal is said', async () => {
        const first = await opened();
        await first.pick();
        document.querySelector('.form-end [data-delete-name-cancel]').click();
        await wait();
        assert.equal(first.calls.length, 1);
        assert.equal(first.undone.length, 0);

        const second = await opened({ deleteStatus: 404 });
        await second.pick();
        submit();
        await wait();
        assert.deepEqual([second.shown.at(-1).text, second.shown.at(-1).kind], ['Not there', 'error']);
        assert.equal(second.undone.length, 0);
    });

    test('not while something is still being saved', async () => {
        const { calls, pick, shown } = await opened({ pending: true });
        await pick();
        assert.equal(calls.length, 0);
        assert.equal(shown.at(-1).text, 'delete_name_unsaved');
    });

    test('a deleted name has nothing to show again', async () => {
        const { smallState } = await import('../participants-sheet-core/fixture.mjs');
        const state = smallState();
        state.people.push(person('p-gone', 'Hidden Puzzler 4F2A', { nameHidden: 'yes', nameDeleted: true }));
        const { view, editor } = await setup({ state });
        view.rowAction('p-gone', 'menu', null);
        const items = [...document.querySelectorAll('.sheet-cell-menu [role="menuitem"]')].map((item) => item.textContent);
        assert.ok(!items.some((text) => text.startsWith('row_show_name') || text.startsWith('row_hide_name')), items.join());
        const panel = editor();
        panel.open('p-gone', {});
        assert.equal(panel.dialog.querySelector('[data-hide-name]'), null);
    });
}
