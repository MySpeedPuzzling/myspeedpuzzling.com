// The People tab's views in jsdom on the real model, grid and preview dialog (assets/participants_sheet/views/
// people_view.js, person_editor.js, people_list_view.js): review E's reproductions (M1 a paste on the selection column,
// M2 the editor's round switch, m1 the event changing under the view, m3, the NITs) and the business review's People
// items (BR3 "and put them into", BR4 filters + sorting, BR9 doubtful names, BR12 renames previewed, BR13 bulk
// registration, BR17 `?filter=`, E-3, every refusal shown through `context.notify`).
import assert from 'node:assert/strict';
import { setupDom, tick } from '../participants-sheet-core/dom.mjs';
import { person, place, smallState } from '../participants-sheet-core/fixture.mjs';
import { matchesFilter } from '../../assets/participants_sheet/views/people_view.js';

const BASE_URL = 'https://example.test/en/participants-sheet/c1';

/** Texts answering their key and their parameters (plural ones: key, count, parameters). */
const TEXTS = {
    t: (key, params = {}) => (Object.keys(params).length > 0 ? `${key} ${JSON.stringify(params)}` : key),
    tc: (key, count, params = {}) => `${key} ${count}${Object.keys(params).length > 0 ? ` ${JSON.stringify(params)}` : ''}`,
    has: () => true,
};

const applied = (groups) => ({
    kind: 'ok',
    data: { groups: groups.map((group) => ({ id: group.id, status: 'applied', changes: group.changes.map((change, index) => ({ index, status: 'applied' })), warnings: [] })) },
});

/**
 * A People tab on a page: `confirm` = every acted group is saved at once (the model's base moves on - like a quick
 * server), else they stay pending. `dryRun(groups)` = the server's dry run answer.
 */
export async function setup({ state = smallState(), url = BASE_URL, dryRun = applied, confirm = false, phone = false } = {}) {
    setupDom({ url });
    const proto = window.HTMLDialogElement.prototype;

    if (typeof proto.show !== 'function') {
        proto.show = function () {
            this.setAttribute('open', '');
        };
    }

    const { SheetModel } = await import('../../assets/participants_sheet/sheet_model.js');
    const { SheetGrid } = await import('../../assets/participants_sheet/sheet_grid.js');
    const { PreviewDialog } = await import('../../assets/participants_sheet/preview_dialog.js');
    const { PeopleView } = await import('../../assets/participants_sheet/views/people_view.js');
    const { PeopleListView } = await import('../../assets/participants_sheet/views/people_list_view.js');
    const { PersonEditor } = await import('../../assets/participants_sheet/views/person_editor.js');
    const model = new SheetModel(state, { now: () => 0 });
    const acted = [];
    const announced = [];
    const shown = [];
    const previews = [];
    const listeners = new Set();
    const queue = {
        preview: async (groups) => {
            previews.push(groups);

            return dryRun(groups);
        },
        problems: () => [],
        flushNow: () => {},
        subscribe: (listener) => {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
        emit: (event) => [...listeners].forEach((listener) => listener(event)),
    };
    const root = document.getElementById('root');
    const context = {
        root,
        model,
        queue,
        texts: { core: TEXTS, people: TEXTS, round: TEXTS },
        errorText: (error) => error.reason,
        countries: { us: 'United States', ca: 'Canada', cz: 'Czechia' },
        countryCodes: new Set(['us', 'ca', 'cz']),
        locale: 'en',
        urls: { playerSearch: '/players', registration: '/registration' },
        csrfToken: 'tok',
        act: (action) => {
            acted.push(action);
            model.applyLocalMany(action.groups);

            if (confirm) {
                model.confirmMany(action.groups.map((group) => ({ groupId: group.id, deletedTeams: [] })));
            }

            return { performed: action.groups.length > 0, errors: action.errors };
        },
        announce: (text) => announced.push(text),
        notify: (text, options = {}) => shown.push({ text, ...options }),
        reasonText: (code) => code,
        markerFor: () => null,
        openPersonEditor: () => true,
        switchTab: () => {},
        createGrid: (options) => new SheetGrid({ texts: TEXTS, announce: (text) => announced.push(text), ...options }),
        preview: (options) => new PreviewDialog({ host: document.body, texts: TEXTS, ...options }).open(),
    };
    const View = phone ? PeopleListView : PeopleView;
    const view = new View(context);
    model.subscribe((delta) => view.update(delta));
    view.render();
    const editor = () => {
        const instance = new PersonEditor(context);
        model.subscribe((delta) => instance.update(delta));

        return instance;
    };
    const changes = (from = 0) => acted.slice(from).flatMap((action) => action.groups.flatMap((group) => group.changes.map((change) => {
        const { _player, ...wire } = change;

        return wire;
    })));

    return { model, view, context, acted, announced, shown, previews, queue, editor, changes };
}

const openDialog = (selector = 'dialog.sheet-preview') => [...document.querySelectorAll(selector)].find((dialog) => dialog.hasAttribute('open')) ?? null;
const submit = (dialog) => dialog.querySelector('form').dispatchEvent(new window.Event('submit', { cancelable: true }));
export const fire = (element, type) => element.dispatchEvent(new window.Event(type, { bubbles: true }));
const lineOf = (dialog, text) => [...dialog.querySelectorAll('.sheet-preview-line')].find((line) => line.textContent.includes(text)) ?? null;

function managed(state, capacity = 20) {
    state.competition = { ...state.competition, registrationManaged: true, capacity };
    state.people = state.people.map((row) => ({ ...row, registration: row.registration ?? { status: 'reserved', registeredAt: null, paidAt: null, checkedInAt: null } }));

    return state;
}

/** fetch() answering the registration endpoint (one at a time, recording how many were on their way at once). */
function registrationServer(model, answer = () => ({ ok: true })) {
    const server = { calls: [], inFlight: 0, maxInFlight: 0 };
    globalThis.fetch = async (url, init) => {
        const body = JSON.parse(init.body);
        server.calls.push(body);
        server.inFlight++;
        server.maxInFlight = Math.max(server.maxInFlight, server.inFlight);
        await new Promise((resolve) => setTimeout(resolve, 2));
        server.inFlight--;
        const data = answer(body);
        const row = model.person(body.participant);
        const status = { markPaid: 'paid', promote: 'reserved', checkIn: row.registration.status }[body.action] ?? row.registration.status;

        return {
            type: 'basic',
            status: data.status ?? 200,
            ok: (data.status ?? 200) < 300,
            headers: { get: (name) => (name === 'Content-Type' ? 'application/json' : null) },
            json: async () => (data.ok === false ? data.body : { ok: true, version: 'v9', person: { ...row, registration: { ...row.registration, status, checkedInAt: body.action === 'checkIn' ? '2026-10-08T09:00:00+00:00' : row.registration.checkedInAt } } }),
        };
    };

    return server;
}

export default function (test) {
    test('a phone number: a column and a field in the panel where the event asks for one, nothing anywhere else', async () => {
        const without = await setup();
        assert.ok(!without.view.buildColumns().some((column) => column.key === 'phone'));
        assert.doesNotMatch(without.view.columnsMenuHtml(), /data-column="phone"/);

        const state = smallState();
        state.people = [person('g1', 'Robin Reed', { phone: '012 <b>345</b>' }), person('g2', 'Kim Quist', { phone: null })];
        const { view } = await setup({ state });
        assert.ok(view.buildColumns().some((column) => column.key === 'phone'), 'on by default: the organiser asked for it');
        assert.match(view.columnsMenuHtml(), /aria-checked="true" data-column="phone"/);
        assert.deepEqual(['g1', 'g2'].map((id) => view.cell(id, 'phone').text), ['012 <b>345</b>', '']);
        assert.equal(view.cell('g1', 'phone').html, undefined, 'shown as text, never as markup');

        const panel = (await setup({ state })).editor();
        panel.open('g1', {});
        assert.equal(panel.dialog.querySelector('[data-phone-field]').hidden, false);
        const phone = panel.dialog.querySelector('[data-field="phone"]');
        assert.equal(phone.value, '012 <b>345</b>');
        const described = () => phone.getAttribute('aria-describedby').split(' ').map((id) => id.replace(/^.*-(phone-\w+)$/, '$1'));
        assert.deepEqual(described(), ['phone-help']);
        panel.showError('phone', 'not a number');
        assert.deepEqual(described(), ['phone-error', 'phone-help']);
        panel.showError('phone', null);
        assert.deepEqual(described(), ['phone-help']);
        const other = (await setup()).editor();
        other.open('p-ana', {});
        assert.equal(other.dialog.querySelector('[data-phone-field]').hidden, true);
    });

    test('registered without an account: the panel and the column say so, with the address they confirmed - never as text of the page', async () => {
        const state = smallState();
        state.people = [
            person('g1', 'Robin Reed', { source: 'self_joined', email: 'desk@example.com', guestEmail: 'robin&<b>@example.com' }),
            person('g2', 'Kim Quist', { source: 'self_joined' }),
        ];
        const { view, model, editor } = await setup({ state });
        const guest = editor().statusHtml(model.person('g1'));
        assert.match(guest, /source_guest/);
        assert.doesNotMatch(guest, /people_badge_joined/);
        assert.match(guest, /data-guest-email>[^<]*robin&amp;&lt;b&gt;@example\.com/);
        assert.doesNotMatch(guest, /desk@example/);
        assert.match(editor().statusHtml(model.person('g2')), /people_badge_joined/);
        assert.doesNotMatch(editor().statusHtml(model.person('g2')), /data-guest-email/);
        assert.match(view.cell('g1', 'name').html, /sheet-fact-joined">.*badge_guest/);
        assert.deepEqual(['g1', 'g2'].map((id) => view.cell(id, 'source').text), ['source_guest', 'source_self_joined']);
    });

    test('participant linking L1a: the profile cell says in grey how the link was made - nothing for the organiser\'s own', async () => {
        const state = smallState();
        const profile = (id) => ({ id, visible: true, name: `Name ${id}`, code: id, country: null, avatar: null, profileUrl: null });
        state.people = [
            person('l1', 'Self Joined', { player: profile('a1'), linkedVia: 'self_join' }),
            person('l2', 'Claimed', { player: profile('a2'), linkedVia: 'claim' }),
            person('l3', 'Imported', { player: profile('a3'), linkedVia: 'import' }),
            person('l4', 'Online', { player: profile('a4'), linkedVia: 'online_link' }),
            person('l5', 'Organiser', { player: profile('a5'), linkedVia: 'organiser' }),
            person('l6', 'Old Link', { player: profile('a6') }),
            person('l7', 'Hidden', { player: { id: 'a7', visible: false, name: null, code: null, country: null, avatar: null, profileUrl: null }, linkedVia: 'import' }),
        ];
        const { view, model, editor } = await setup({ state });
        const personEditor = editor();
        assert.match(personEditor.playerHtml(model.person('l3')), /sheet-linked-via">· people_linked_import</);
        assert.doesNotMatch(personEditor.playerHtml(model.person('l5')), /sheet-linked-via/);
        const suffix = (id) => {
            const html = view.playerCell(model.person(id)).html;
            const match = html.match(/sheet-linked-via">· ([^<]*)</);

            return match ? match[1] : null;
        };

        assert.equal(suffix('l1'), 'people_linked_by_themselves');
        assert.equal(suffix('l2'), 'people_linked_by_themselves');
        assert.equal(suffix('l3'), 'people_linked_import');
        assert.equal(suffix('l4'), 'people_linked_online_link');
        assert.equal(suffix('l5'), null);
        assert.equal(suffix('l6'), null);
        assert.equal(suffix('l7'), 'people_linked_import');

        // The organiser links somebody else in the sheet: their own link, no suffix until the state says otherwise
        model.applyLocalMany([{ id: 'g1', changes: [{ op: 'player', participant: 'l1', from: 'a1', to: 'a9', _player: profile('a9') }] }]);
        assert.equal(model.person('l1').linkedVia, 'organiser');
        assert.equal(suffix('l1'), null);

        model.applyLocalMany([{ id: 'g2', changes: [{ op: 'player', participant: 'l3', from: 'a3', to: null }] }]);
        assert.equal(model.person('l3').linkedVia, null);
    });

    test('participant linking L2a: a request chip with Approve / Decline, "Not this person", a decline never undone', async () => {
        const state = smallState();
        state.requests = [
            { id: 'r1', participantId: 'p-ana', kind: 'claim', playerId: 'pl-x', playerName: 'Xena Claimer', playerCode: 'xena', createdAt: '2026-10-08T08:00:00+00:00' },
            { id: 'r2', participantId: 'p-jo', kind: 'claim', playerId: 'pl-y', playerName: 'Yan', playerCode: 'yan', createdAt: '2026-10-08T08:00:00+00:00' },
        ];
        const { view, model, changes, editor, acted } = await setup({ state });
        const cell = view.playerCell(model.person('p-ana'));
        assert.match(cell.html, /sheet-request-chip/);
        assert.match(cell.html, /data-row-action="approve:r1"/);
        assert.match(cell.html, /data-row-action="decline:r1"/);
        assert.match(cell.text, /link_request_asks/);

        view.rowAction('p-ana', 'approve:r1', null);
        assert.deepEqual(changes(), [{ op: 'player', participant: 'p-ana', from: null, to: 'pl-x' }]);
        assert.equal(model.request('r1').status, 'approved');
        assert.doesNotMatch(view.playerCell(model.person('p-ana')).html, /sheet-request-chip/);

        // Decline asks first - cancelled = nothing sent
        const before = acted.length;
        const answered = () => new Promise((resolve) => setTimeout(resolve, 5));
        window.confirm = () => false;
        view.rowAction('p-jo', 'decline:r2', null);
        await answered();
        assert.equal(acted.length, before);
        window.confirm = () => true;
        view.rowAction('p-jo', 'decline:r2', null);
        await answered();
        assert.deepEqual(changes(before), [{ op: 'declineLinkRequest', request: 'r2', from: 'pending' }]);
        assert.equal(acted[acted.length - 1].irreversible, true);
        assert.equal(acted[acted.length - 1].inverse.length, 0);

        // "Not this person" in the person editor: the unlink with notThem
        const personEditor = editor();
        assert.match(personEditor.playerHtml(model.person('p-kim')), /data-not-them/);
        await view.notThisPerson('p-kim');
        assert.deepEqual(changes().at(-1), { op: 'player', participant: 'p-kim', from: 'pl-kim', to: null, notThem: true });
        // Never undone: the refused pair stays on the record
        assert.equal(acted[acted.length - 1].irreversible, true);
    });

    test('"Not this person" acts only on the profile it asked about: linked to another one meanwhile = nothing', async () => {
        const { view, model, acted } = await setup();
        window.confirm = () => {
            model.applyLocal('live', [{ op: 'player', participant: 'p-kim', from: 'pl-kim', to: 'pl-other', _player: { id: 'pl-other', visible: true, name: 'Other' } }]);

            return true;
        };
        await view.notThisPerson('p-kim');
        assert.equal(acted.length, 0);
        assert.equal(model.person('p-kim').player.id, 'pl-other');
    });

    test('participant linking L2a: an irreversible step says so on undo and is gone', async () => {
        const { SheetUndo } = await import('../../assets/participants_sheet/sheet_undo.js');
        const undo = new SheetUndo({ newId: () => 'id' });
        undo.record({ label: { key: 'link' }, groups: [{ id: 'g1', changes: [] }], inverse: [{ id: 'i1', inverseOf: 'g1', changes: [{ op: 'player', participant: 'p', from: 'x', to: null }] }] });
        undo.record({ label: { key: 'decline' }, groups: [{ id: 'g2', changes: [] }], inverse: [], irreversible: true });

        const first = undo.undo({ isRemoved: () => false, scratch: () => ({ applyGroup: () => [], lastAutoDeleted: [] }), now: () => 0 });
        assert.equal(first.irreversible, true);
        assert.equal(first.groups.length, 0);
        assert.equal(undo.peekUndo().label.key, 'link');
    });

    test('M1: a block pasted on the selection column lands on the names - renamed only through the preview, nothing on the selection', async () => {
        const { view, acted, changes } = await setup();
        view.paste({ row: 'p-ana', col: 'select' }, [['Zed Newperson', 'cz'], ['Yan Other', 'us']], [{ row: 'p-ana', col: 'select' }]);
        await tick();
        assert.equal(acted.length, 0, 'renames are never applied without the preview (BR12)');
        const dialog = openDialog();
        assert.ok(dialog, 'the preview is open');
        assert.ok(lineOf(dialog, 'people_change_name'), 'the rename is listed');

        submit(dialog);
        await tick();
        assert.deepEqual(changes().map((change) => [change.participant, change.field, change.to]), [
            ['p-ana', 'name', 'Zed Newperson'],
            ['p-jo', 'name', 'Yan Other'],
            ['p-ana', 'country', 'cz'],
            ['p-jo', 'country', 'us'],
        ]);
        assert.equal(acted.length, 1, 'one undo step');
    });

    test('M1: one value pasted over a selection that includes the selection column - that column is listed as left out', async () => {
        const { view, acted } = await setup();
        view.paste({ row: 'p-ana', col: 'country' }, [['cz']], [{ row: 'p-ana', col: 'select' }, { row: 'p-ana', col: 'country' }, { row: 'p-jo', col: 'select' }, { row: 'p-jo', col: 'country' }]);
        await tick();
        const dialog = openDialog();
        assert.ok(dialog, 'something left out = previewed');
        assert.ok(lineOf(dialog, 'paste_select_skipped 2'));
        submit(dialog);
        await tick();
        assert.deepEqual(acted[0].groups.map((group) => [group.changes[0].participant, group.changes[0].field]), [['p-ana', 'country'], ['p-jo', 'country']]);
    });

    test('BR12: a rename of one row is previewed; a country of one row is applied at once', async () => {
        const { view, acted } = await setup();
        view.paste({ row: 'p-kim', col: 'name' }, [['Kimberly Example']], [{ row: 'p-kim', col: 'name' }]);
        await tick();
        assert.equal(acted.length, 0);
        const dialog = openDialog();
        assert.ok(dialog);
        dialog.querySelector('[data-preview-cancel]').click();
        await tick();
        assert.equal(acted.length, 0, 'cancelled - nothing renamed');

        view.paste({ row: 'p-kim', col: 'country' }, [['cz']], [{ row: 'p-kim', col: 'country' }]);
        assert.equal(acted.length, 1, 'no rename, a few rows: applied at once');
        assert.equal(openDialog(), null);
    });

    test('BR3 + BR9: names pasted on the new row - doubtful ones unticked, "And put them into ▾ Solo" places everybody, one Confirm, one undo step', async () => {
        const { view, acted, previews, changes, announced } = await setup();
        view.paste({ row: '__new', col: 'name' }, [['Robin Sampler', 'cz'], ['Kim Exampel'], ['Ana Example'], ['Pat Sample'], ['robin@example.com']], [{ row: '__new', col: 'name' }]);
        await tick();
        const dialog = openDialog();
        assert.ok(dialog);
        assert.ok(dialog.textContent.includes('paste_names_intro'));

        // BR9: "Did you mean Kim Example?" and an e-mail address - not ticked
        const kim = lineOf(dialog, 'Kim Exampel');
        assert.ok(kim.textContent.includes('paste_close {"name":"Kim Example"}'), kim.textContent);
        assert.equal(kim.querySelector('[data-tick]').checked, false);
        assert.equal(lineOf(dialog, 'robin@example.com').querySelector('[data-tick]').checked, false);
        assert.equal(lineOf(dialog, 'Robin Sampler').querySelector('[data-tick]').checked, true);
        assert.ok(dialog.textContent.includes('paste_count_unsure 2'));

        // BR3: only solo rounds are offered; choosing one checks again with the server
        const select = dialog.querySelector('[data-paste-round]');
        assert.deepEqual([...select.options].map((option) => option.value), ['', 'r-solo']);
        select.value = 'r-solo';
        fire(select, 'change');
        await tick();
        assert.equal(previews.length, 2, 'the dry run again, with the round');
        assert.ok(lineOf(dialog, 'Ana Example').textContent.includes('paste_existing_into'), 'Ana is on the list - she goes into Solo');
        assert.ok(lineOf(dialog, 'Pat Sample').textContent.includes('paste_existing_already'), 'Pat is in Solo already');
        assert.ok(lineOf(dialog, 'Robin Sampler').textContent.includes('paste_line_into'));
        assert.ok(dialog.querySelector('[data-paste-round]') === select, 'the select is not drawn again (the focus stays)');

        submit(dialog);
        await tick();
        assert.equal(acted.length, 1, 'one Confirm, one action = one undo step');
        const sent = changes();
        assert.equal(sent.length, 3, 'Kim Exampel and the e-mail address stayed unticked');
        assert.deepEqual([sent[0].op, sent[0].name, sent[0].country], ['newParticipant', 'Robin Sampler', 'cz']);
        assert.deepEqual(sent[1], { op: 'place', participant: sent[0].id, round: 'r-solo', from: 'out', to: 'in' });
        assert.deepEqual(sent[2], { op: 'place', participant: 'p-ana', round: 'r-solo', from: 'out', to: 'in' });
        assert.equal(acted[0].groups.length, 2, 'the new person and their place in one group, Ana in her own');
        assert.ok(announced.at(-1).includes('paste_round_done 2'), announced.at(-1));
    });

    test('M2: the editor\'s round switch sends the place it SHOWS - a tap without a focus after another organiser\'s change', async () => {
        const { model, editor, acted, changes } = await setup({ confirm: true });
        const panel = editor();
        panel.open('p-ana', {});
        let control = panel.dialog.querySelector('[data-round-switch="r-solo"]');
        control.checked = true;
        fire(control, 'change');
        assert.equal(model.placeValue('p-ana', 'r-solo'), 'in');

        // The organiser moves on; another organiser takes Ana out of Solo (a fetched state)
        panel.dialog.querySelector('[data-field="note"]').focus();
        model.replaceState(smallState({ version: 'v2' }));
        control = panel.dialog.querySelector('[data-round-switch="r-solo"]');
        assert.equal(control.checked, false);
        assert.equal(control.dataset.shown, 'out');

        // A tap (no focusin on Safari/iOS) puts her in again - from what the switch showed
        const before = acted.length;
        control.checked = true;
        fire(control, 'change');
        assert.deepEqual(changes(before), [{ op: 'place', participant: 'p-ana', round: 'r-solo', from: 'out', to: 'in' }]);
        assert.equal(model.placeValue('p-ana', 'r-solo'), 'in');
        panel.destroy();
    });

    test('M2: a focused pair picker that a live change could not redraw sends what it shows (the server answers a conflict)', async () => {
        const { model, editor, changes } = await setup();
        const panel = editor();
        panel.open('p-kim', {});
        const picker = panel.dialog.querySelector('[data-round-team="r-pairs"]');
        picker.focus();
        assert.equal(picker.dataset.shown, 'team:t-corners');

        const moved = smallState({ version: 'v2' });
        moved.places = moved.places.map((row) => (row.id === 'e-kim-pairs' ? { ...row, teamId: 't-corners2' } : row));
        model.replaceState(moved);
        assert.ok(picker.isConnected, 'not pulled away while used');
        assert.equal(picker.dataset.shown, 'team:t-corners');

        picker.value = 'in';
        fire(picker, 'change');
        assert.deepEqual(changes(), [{ op: 'place', participant: 'p-kim', round: 'r-pairs', from: 'team:t-corners', to: 'in' }]);

        // The section is drawn again from its source string - the next update with nothing new keeps the same elements
        const section = panel.dialog.querySelector('[data-section="rounds"]');
        const control = section.querySelector('[data-round-switch="r-solo"]');
        panel.update();
        assert.equal(section.querySelector('[data-round-switch="r-solo"]'), control);
        panel.destroy();
    });

    test('NIT: "Make a pair" refused by the dry run cannot be confirmed - also after a try', async () => {
        const refused = (groups) => ({ kind: 'ok', data: { groups: groups.map((group) => ({ id: group.id, status: 'refused', changes: [{ index: 0, status: 'refused', message: 'Corners holds a result.' }], warnings: [] })) } });
        const { view, acted } = await setup({ dryRun: refused });
        const done = view.makeTeam(['p-kim', 'p-lee'], 'r-pairs');
        await tick();
        const dialog = openDialog();
        const confirmButton = dialog.querySelector('[data-preview-confirm]');
        assert.equal(confirmButton.disabled, true);
        assert.ok(dialog.textContent.includes('Corners holds a result.'));

        submit(dialog);
        await tick();
        assert.ok(dialog.isConnected, 'still open');
        assert.ok(dialog.querySelector('[data-preview-message]').textContent.includes('make_team_blocked'));
        assert.equal(confirmButton.isConnected ? confirmButton.disabled : dialog.querySelector('[data-preview-confirm]').disabled, true, 'still disabled after drawing the message');

        dialog.querySelector('[data-preview-cancel]').click();
        await done;
        assert.equal(acted.length, 0);
    });

    test('the preview: closed by Android\'s system Back (`close` without a `cancel`) it is answered as Cancel, nothing left in the page', async () => {
        const { view, acted, announced } = await setup();
        const done = view.makeTeam(['p-ana', 'p-pat'], 'r-pairs');
        await tick();
        openDialog().close();
        await done;
        await tick();
        assert.equal(document.querySelector('dialog.sheet-preview'), null);
        assert.equal(acted.length, 0);
        assert.equal(announced.at(-1), 'make_team_cancelled');
    });

    test('the preview opens at its top: on a phone on its side the focused button stands after the list', async () => {
        const { view } = await setup();
        const asked = [];
        const focus = window.HTMLElement.prototype.focus;
        window.HTMLElement.prototype.focus = function (options) {
            asked.push([this.matches('[data-preview-confirm]'), options?.preventScroll]);
            focus.call(this, options);
        };

        try {
            view.makeTeam(['p-ana', 'p-pat'], 'r-pairs');
            await tick();
            assert.ok(document.activeElement.matches('[data-preview-confirm]'));
            assert.deepEqual(asked.filter(([confirm]) => confirm), [[true, true]]);
        } finally {
            window.HTMLElement.prototype.focus = focus;
        }
        openDialog().querySelector('.btn-close').click();
    });

    test('the preview of a paste is a long window: below a strip of the page on a phone\'s web, the whole screen with × first in the Android app; a new pair is as high as its few lines', async () => {
        const paste = (view) => view.paste({ row: '__new', col: 'name' }, [['Robin Sampler', 'cz']], [{ row: '__new', col: 'name' }]);
        const pair = (view) => view.makeTeam(['p-ana', 'p-pat'], 'r-pairs');

        for (const [open, app, tall, screen, first] of [
            [paste, '', true, false, 'H2'],
            [paste, 'native-app', false, false, 'H2'],
            [paste, 'native-app platform-android', false, true, 'BUTTON'],
            [pair, '', false, false, 'H2'],
            [pair, 'native-app platform-android', false, false, 'H2'],
        ]) {
            const { view } = await setup();
            document.documentElement.className = app;
            open(view);
            await tick();
            const dialog = openDialog();
            const frame = dialog.querySelector('.modal-dialog').classList;
            assert.deepEqual([frame.contains('modal-sheet-sm-down'), frame.contains('modal-fullscreen')], [tall, screen], app);
            assert.equal(dialog.querySelector('.modal-header').firstElementChild.tagName, first, app);
            assert.ok(dialog.querySelector('.modal-footer [data-preview-confirm]'));
            dialog.querySelector('.btn-close').click();
            await tick();
            assert.equal(document.querySelector('dialog.sheet-preview'), null, app);
        }
    });

    test('NIT: the large-removal check counts who really goes (refused people left out), says it, takes full-width digits', async () => {
        const state = smallState();
        state.people.push(person('p-x1', 'Xia One'), person('p-x2', 'Xia Two'), person('p-x3', 'Xia Three'));
        const { view, acted, shown } = await setup({ state });
        // Kim and the Flat team's members hold a recorded result - refused; ten others go
        const ids = ['p-kim', 'p-t4', 'p-ana', 'p-jo', 'p-lee', 'p-max', 'p-pat', 'p-t1', 'p-t2', 'p-t3', 'p-x1', 'p-x2'];
        const done = view.removeWithCheck(ids);
        await tick();
        const dialog = openDialog('dialog.sheet-confirm');
        assert.ok(dialog, 'more than a quarter (and 10+): type the number');
        assert.ok(dialog.querySelector('label').textContent.includes('remove_many_prompt {"count":10}'), 'Kim (a recorded result) is not counted');
        const described = document.getElementById(dialog.getAttribute('aria-describedby'));
        assert.ok(described?.textContent.includes('remove_many_text'), 'the dialog is described by its text');

        const input = dialog.querySelector('[data-confirm-input]');
        input.value = '１０';
        fire(input, 'input');
        assert.equal(dialog.querySelector('[data-confirm-ok]').disabled, false, 'full-width digits are the same number');
        submit(dialog);
        await done;
        assert.equal(acted.at(-1).groups.length, 10);
        assert.ok(shown.some((entry) => entry.text.startsWith('bulk_refused 2') && entry.kind === 'error'), 'the refusals are shown');
    });

    test('the number to type: Android\'s system Back closes the <dialog> itself - answered as Cancel, nobody removed, nothing left in the page', async () => {
        const state = smallState();
        state.people.push(person('p-x1', 'Xia One'), person('p-x2', 'Xia Two'), person('p-x3', 'Xia Three'));
        const { view, acted, announced } = await setup({ state });
        const done = view.removeWithCheck(['p-ana', 'p-jo', 'p-lee', 'p-max', 'p-pat', 'p-t1', 'p-t2', 'p-t3', 'p-x1', 'p-x2']);
        await tick();
        openDialog('dialog.sheet-confirm').close();
        await done;
        assert.equal(document.querySelector('dialog.sheet-confirm'), null);
        assert.equal(acted.length, 0);
        assert.equal(announced.at(-1), 'remove_cancelled');
    });

    test('m1: the view follows the event - a capacity changed by another organiser, registration management switched on', async () => {
        const state = managed(smallState(), 12);
        const { view, model, queue } = await setup({ state });
        assert.ok(view.registrationElement.textContent.includes('"capacity":12'));

        const raised = managed(smallState({ version: 'v2' }), 20);
        model.replaceState(raised);
        queue.emit({ type: 'state', state: raised, kind: 'ok' });
        await tick();
        assert.ok(view.registrationElement.textContent.includes('"capacity":20'), view.registrationElement.textContent);

        // The other way round: an event without management gets it
        const plain = await setup();
        assert.ok(!plain.view.columns.some((column) => column.key === 'registration'));
        assert.ok(plain.view.registrationElement.hidden);
        const switched = managed(smallState({ version: 'v2' }));
        plain.model.replaceState(switched);
        plain.queue.emit({ type: 'state', state: switched, kind: 'ok' });
        await tick();
        assert.ok(plain.view.columns.some((column) => column.key === 'registration'), 'the Registration column (on by default)');
        assert.ok(!plain.view.registrationElement.hidden);
        assert.ok(plain.view.filtersElement.querySelector('[data-filter="waitlist"]'));
        assert.ok(plain.view.columnsMenu.querySelector('[data-column="registered"]'));
    });

    test('m3 + m2: a cancelled paid registration says "paid on …, before the registration was cancelled"; the Paid filter', async () => {
        const state = managed(smallState());
        state.people = state.people.map((row) => {
            if (row.id === 'p-ola') {
                return { ...row, registration: { status: 'paid', registeredAt: null, paidAt: '2026-09-01T09:00:00+00:00', checkedInAt: null } };
            }

            return row.id === 'p-jo' ? { ...row, registration: { status: 'paid', registeredAt: null, paidAt: '2026-09-02T09:00:00+00:00', checkedInAt: null } } : row;
        });
        const { view, editor } = await setup({ state });
        view.setFilter('removed');
        const cell = view.grid.cellElement('p-ola', 'registration');
        assert.ok(cell.textContent.includes('paid_before'), cell.textContent);
        assert.ok(!cell.textContent.includes('status_paid'));

        const panel = editor();
        panel.open('p-ola', {});
        const section = panel.dialog.querySelector('[data-section="registration"]');
        assert.ok(section.textContent.includes('paid_before'));
        assert.ok(!section.querySelector('.sheet-reg'), 'no status chip on a cancelled registration');
        panel.destroy();

        view.setFilter('paid');
        assert.deepEqual(view.grid.rows.filter((row) => row !== '__new'), ['p-jo']);
    });

    test('BR4: a header click sorts (A→Z, again Z→A), aria-sort, remembered for the event; Enter on it is not the grid\'s', async () => {
        const { view } = await setup();
        const button = () => view.gridRoot.querySelector('[data-sort="name"]');
        const th = () => button().closest('th');
        assert.equal(th().hasAttribute('aria-sort'), false);

        button().click();
        assert.equal(th().getAttribute('aria-sort'), 'ascending');
        button().click();
        assert.equal(th().getAttribute('aria-sort'), 'descending');
        assert.equal(view.grid.rows[0], 'p-t7', 'Xan Seven first');
        assert.deepEqual(JSON.parse(window.localStorage.getItem('participants-sheet:people-sort:c1')), { key: 'name', dir: 'desc' });

        view.gridRoot.querySelector('[data-sort="country"]').click();
        assert.deepEqual(view.grid.rows.slice(0, 2), ['p-pat', 'p-kim'], 'Canada, United States, then nobody\'s country');
        assert.equal(th().hasAttribute('aria-sort'), false, 'one sorted column at a time');

        const event = new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
        button().dispatchEvent(event);
        assert.equal(view.grid.isEditing(), false, 'the grid never opens an editor for the header button');
    });

    test('BR4: a row the organiser works on never jumps away when its sorted place changes; it goes there once they leave', async () => {
        const { view, model, context } = await setup();
        view.gridRoot.querySelector('[data-sort="name"]').click();
        const { setField } = await import('../../assets/participants_sheet/sheet_changes.js');
        view.grid.focusCell('p-kim', 'name');
        const index = view.grid.rows.indexOf('p-kim');
        context.act(setField(model, 'p-kim', 'name', 'Aaron Example'));
        assert.equal(view.grid.rows.indexOf('p-kim'), index, 'stays where it was while focused');

        view.searchInput.focus();
        context.act(setField(model, 'p-jo', 'note', 'later'));
        assert.equal(view.grid.rows[0], 'p-kim', 'sorted once the organiser left the grid');
    });

    test('BR4: "In no solo round", the round select, stored sort by a column the event lacks is no sort', async () => {
        const { view } = await setup();
        const noSolo = view.filtersElement.querySelector('[data-filter="no_solo"]');
        assert.ok(noSolo, 'offered: a solo round and team rounds');
        noSolo.click();
        assert.ok(!view.grid.rows.includes('p-kim') && view.grid.rows.includes('p-jo'));

        view.setFilter('all');
        view.roundSelect.value = 'out:r-pairs';
        fire(view.roundSelect, 'change');
        assert.ok(!view.grid.rows.includes('p-jo'), 'Jo is in Pairs (without a pair)');
        assert.ok(view.grid.rows.includes('p-ana'));
        assert.ok(view.filtersElement.textContent.length > 0);
        assert.deepEqual([...view.roundSelect.options].map((option) => option.value).slice(0, 3), ['', 'in:r-solo', 'out:r-solo']);

        view.sort = { key: 'registered', dir: 'asc' };
        assert.equal(view.sortActive(), false, 'no registration on this event');
    });

    test('BR13: Mark paid for the selected people - the confirmation says how many e-mails go out, sent one by one, summed up once', async () => {
        const state = managed(smallState());
        state.people = state.people.map((row) => {
            if (row.id === 'p-jo') {
                return { ...row, registration: { ...row.registration, status: 'paid', paidAt: '2026-09-02T09:00:00+00:00' } };
            }

            return row.id === 'p-ana' ? { ...row, player: { id: 'pl-ana', visible: true, name: 'Ana', code: 'ana1' } } : row;
        });
        const { view, model, shown } = await setup({ state });
        const server = registrationServer(model, (body) => (body.participant === 'p-pat' ? { ok: false, status: 409, body: { error: 'participant_removed', message: 'Removed meanwhile.' } } : { ok: true }));
        view.setSelected(['p-ana', 'p-jo', 'p-kim', 'p-pat'], true);
        view.bulkElement.querySelector('[data-bulk="markPaid"]').click();
        await tick();
        const dialog = openDialog('dialog.sheet-run');
        assert.ok(dialog);
        // Ana (linked) and Kim (linked) and Pat get marked; Jo is paid already
        assert.ok(dialog.querySelector('h2').textContent.includes('bulk_reg_title_markPaid 3'));
        assert.ok(dialog.textContent.includes('bulk_reg_emails 2'), dialog.textContent);
        assert.ok(dialog.textContent.includes('bulk_reg_skipped 1'));
        assert.equal(server.calls.length, 0, 'nothing sent before the confirmation');

        submit(dialog);
        for (let i = 0; i < 20 && dialog.isConnected; i++) {
            await new Promise((resolve) => setTimeout(resolve, 5));
        }

        assert.equal(dialog.isConnected, false);
        assert.deepEqual(server.calls.map((call) => [call.participant, call.action]), [['p-ana', 'markPaid'], ['p-kim', 'markPaid'], ['p-pat', 'markPaid']]);
        assert.equal(server.maxInFlight, 1, 'never two at once');
        assert.equal(model.person('p-ana').registration.status, 'paid');
        const summary = shown.at(-1);
        assert.ok(summary.text.includes('bulk_reg_done_markPaid 2') && summary.text.includes('bulk_reg_failed 1'), summary.text);
        assert.equal(summary.kind, 'error');
    });

    test('BR13: nobody the action applies to - said, nothing asked; a check-in sends no e-mail', async () => {
        const state = managed(smallState());
        const { view, shown } = await setup({ state });
        state.people.forEach(() => {});
        view.setSelected(['p-ana'], true);
        view.bulkElement.querySelector('[data-bulk="checkIn"]').click();
        await tick();
        const dialog = openDialog('dialog.sheet-run');
        assert.ok(dialog.textContent.includes('bulk_reg_no_emails'));
        dialog.querySelector('[data-run-cancel]').click();
        await tick();
        assert.equal(openDialog('dialog.sheet-run'), null);

        const result = await view.bulkRegistration(['p-ola'], 'markPaid');
        assert.equal(result, null);
        assert.equal(shown.at(-1).text, 'bulk_reg_none_markPaid');
    });

    test('BR13: while it runs, Stop, the × and Escape all do the same: the one on its way is waited for, the rest is not sent and it is said', async () => {
        const ways = {
            stop: (dialog) => dialog.querySelectorAll('[data-run-cancel]')[1].click(),
            cross: (dialog) => dialog.querySelector('.btn-close').click(),
            escape: (dialog) => dialog.dispatchEvent(new window.Event('cancel', { cancelable: true })),
        };

        for (const [way, stop] of Object.entries(ways)) {
            const { view, model, shown } = await setup({ state: managed(smallState()) });
            const server = registrationServer(model);
            view.setSelected(['p-ana', 'p-kim', 'p-pat'], true);
            view.bulkElement.querySelector('[data-bulk="markPaid"]').click();
            await tick();
            const dialog = openDialog('dialog.sheet-run');
            submit(dialog);
            assert.equal(dialog.querySelectorAll('[data-run-cancel]')[1].textContent, 'bulk_reg_stop', way);
            assert.equal(document.activeElement, dialog.querySelectorAll('[data-run-cancel]')[1], `${way}: the focus stands on Stop`);
            stop(dialog);
            assert.ok(dialog.isConnected, `${way}: it stays until the answer is there`);

            for (let i = 0; i < 20 && dialog.isConnected; i++) {
                await new Promise((resolve) => setTimeout(resolve, 5));
            }

            assert.equal(dialog.isConnected, false, way);
            assert.equal(server.calls.length, 1, `${way}: the rest is not sent`);
            assert.ok(shown.at(-1).text.includes('bulk_reg_stopped_by_you 2'), `${way}: ${shown.at(-1).text}`);
        }
    });

    test('BR13: Android\'s system Back closes the <dialog> itself: Cancel before it starts, Stop while it runs - never a run going on behind it', async () => {
        const { view, model, shown, announced } = await setup({ state: managed(smallState()) });
        const server = registrationServer(model);
        const open = async () => {
            view.bulkElement.querySelector('[data-bulk="markPaid"]').click();
            await tick();

            return openDialog('dialog.sheet-run');
        };
        view.setSelected(['p-ana', 'p-kim', 'p-pat'], true);

        (await open()).close();
        await tick();
        assert.equal(document.querySelector('dialog.sheet-run'), null);
        assert.equal(server.calls.length, 0);
        assert.equal(announced.at(-1), 'make_team_cancelled');

        const dialog = await open();
        submit(dialog);
        dialog.close();

        for (let i = 0; i < 20 && dialog.isConnected; i++) {
            await new Promise((resolve) => setTimeout(resolve, 5));
        }

        assert.equal(dialog.isConnected, false);
        assert.equal(server.calls.length, 1, 'the rest is not sent');
        assert.ok(shown.at(-1).text.includes('bulk_reg_stopped_by_you 2'), shown.at(-1).text);
    });

    test('BR17: ?filter=waitlist opens the tab with the filter on - read once, taken out of the URL', async () => {
        const state = managed(smallState());
        state.people = state.people.map((row) => (row.id === 'p-kim' ? { ...row, registration: { ...row.registration, status: 'waitlisted', waitlistPosition: 1 } } : row));
        const { view } = await setup({ state, url: `${BASE_URL}?tab=people&filter=waitlist` });
        assert.equal(view.filter, 'waitlist');
        assert.equal(view.filtersElement.querySelector('[data-filter="waitlist"]').getAttribute('aria-pressed'), 'true');
        assert.deepEqual(view.grid.rows, ['p-kim', '__new']);
        assert.equal(new URL(window.location.href).searchParams.get('filter'), null);
        assert.equal(new URL(window.location.href).searchParams.get('tab'), 'people');
        assert.ok(view.grid.cellElement('p-kim', 'registration').textContent.includes('status_waitlisted_position {"position":1}'));

        const unknown = await setup({ url: `${BASE_URL}?filter=nonsense` });
        assert.equal(unknown.view.filter, 'all');
        const round = await setup({ url: `${BASE_URL}?filter=in:r-pairs` });
        assert.equal(round.view.roundFilter, 'in:r-pairs');

        const phone = await setup({ state: managed(smallState()), url: `${BASE_URL}?tab=people&filter=not_paid`, phone: true });
        assert.equal(phone.view.filter, 'not_paid');
        assert.equal(phone.view.filterSelect.value, 'not_paid');
        assert.ok(!phone.view.roundSelect.hidden);
    });

    test('E-3 + NIT: "Give a spot" is readable, says an e-mail goes out and keeps the focus when the hint moves on', async () => {
        const state = managed(smallState(), 20);
        state.people = state.people.map((row) => {
            const waiting = { 'p-kim': 1, 'p-lee': 2 };

            return row.id in waiting ? { ...row, registration: { ...row.registration, status: 'waitlisted', waitlistPosition: waiting[row.id] } } : row;
        });
        const { view, model } = await setup({ state });
        registrationServer(model);
        await tick();
        const button = view.registrationElement.querySelector('[data-promote]');
        assert.equal(button.dataset.promote, 'p-kim');
        assert.ok(button.classList.contains('sheet-btn-success') && !button.classList.contains('btn-success'));
        assert.ok(document.getElementById(button.getAttribute('aria-describedby')).textContent.includes('first_in_line_email'));

        button.focus();
        button.click();
        for (let i = 0; i < 20 && model.person('p-kim').registration.status === 'waitlisted'; i++) {
            await new Promise((resolve) => setTimeout(resolve, 5));
        }

        await tick();
        const next = view.registrationElement.querySelector('[data-promote]');
        assert.equal(next?.dataset.promote, 'p-lee', 'Lee is first in line now');
        assert.equal(document.activeElement, next, 'the focus stays on the hint\'s button');
    });

    test('refusals and "nothing happened" are shown (context.notify), with the cell they are about', async () => {
        const { view, shown } = await setup();
        view.clear([{ row: 'p-kim', col: 'name' }]);
        assert.deepEqual(shown.at(-1), { text: 'people_name_required', kind: 'error', anchor: { row: 'p-kim', col: 'name' } });

        view.paste({ row: 'p-kim', col: 'country' }, [['us']], [{ row: 'p-kim', col: 'country' }]);
        assert.equal(shown.at(-1).text, 'people_paste_nothing');
        assert.equal(shown.at(-1).kind, 'warning');

        view.bulkInRound(['p-kim', 'p-pat'], 'r-solo', true);
        assert.equal(shown.at(-1).text, 'bulk_nothing');

        view.setFilter('removed');
        view.paste({ row: 'p-ola', col: 'name' }, [['A'], ['B']], [{ row: 'p-ola', col: 'name' }]);
        assert.equal(shown.at(-1).text, 'paste_no_add_removed');
    });

    test('NIT: the search result count is read out once the typing pauses, not after every letter', async () => {
        const { view, announced } = await setup();
        view.searchInput.value = 'k';
        fire(view.searchInput, 'input');
        view.searchInput.value = 'ki';
        fire(view.searchInput, 'input');
        assert.ok(!announced.some((text) => text.startsWith('shown_count')), 'nothing yet');
        await new Promise((resolve) => setTimeout(resolve, 760));
        assert.deepEqual(announced.filter((text) => text.startsWith('shown_count')), ['shown_count 1']);

        view.filtersElement.querySelector('[data-filter="no_round"]').click();
        assert.equal(announced.at(-1), 'shown_count 0', 'a filter button is said at once');
    });

    test('the phone list: the round select and the solo filters; an add refused is shown', async () => {
        const state = smallState();
        state.places.push(place('e-ana-solo', 'p-ana', 'r-solo'));
        state.people.push(person('p-x', 'X'));
        const { view, shown } = await setup({ state, phone: true });
        assert.ok([...view.filterSelect.options].some((option) => option.value === 'no_solo'));
        view.roundSelect.value = 'in:r-solo';
        fire(view.roundSelect, 'change');
        assert.deepEqual(view.ids, ['p-ana', 'p-kim', 'p-pat']);

        const input = view.context.root.querySelector('[data-plist-new]');
        input.value = 'x'.repeat(300);
        view.add();
        assert.equal(shown.at(-1).text, 'name_too_long');
        assert.equal(shown.at(-1).anchor, input);
    });

    test('online timing: a read-only "Personal link" column while the people come with their links - a link opening a new tab, Ctrl+C copies the whole address', async () => {
        const plain = await setup();
        assert.ok(!plain.view.columns.some((column) => column.key === 'onlineLink'), 'no online timing - no column');
        assert.ok(!plain.view.columnsMenu.querySelector('[data-column="onlineLink"]'));

        // The server sends every person's `online` record while a round uses online timing
        const withLinks = (state) => {
            state.people = state.people.map((row) => ({ ...row, online: { link: row.id === 'p-ana' ? 'https://example.test/en/compete/AnaPersonalLinkToken12' : null } }));

            return state;
        };
        const { view, model, queue } = await setup({ state: withLinks(smallState()) });
        const column = view.columns.find((candidate) => candidate.key === 'onlineLink');
        assert.ok(column, 'the column');
        assert.equal(column.kind, 'readonly');
        assert.equal(column.label, 'col_onlineLink');
        assert.ok(view.columnsMenu.querySelector('[data-column="onlineLink"]'), 'in the Columns menu');

        const ana = view.cell('p-ana', 'onlineLink');
        assert.equal(ana.copy, 'https://example.test/en/compete/AnaPersonalLinkToken12');
        assert.ok(ana.html.includes('href="https://example.test/en/compete/AnaPersonalLinkToken12"'), ana.html);
        assert.ok(ana.html.includes('target="_blank"') && ana.html.includes('tabindex="-1"'), ana.html);
        assert.ok(ana.html.includes('>example.test/en/compete/AnaPersonalLinkToken12</a>'), ana.html);
        assert.equal(view.grid.cellElement('p-ana', 'onlineLink').getAttribute('aria-readonly'), 'true');
        // Going without a link yet / removed: nothing to open
        assert.ok(view.cell('p-jo', 'onlineLink').html.includes('online_link_none'));
        assert.equal(view.cell('p-ola', 'onlineLink').text, '');

        // A state without online timing takes the column away
        const without = smallState({ version: 'v2' });
        model.replaceState(without);
        queue.emit({ type: 'state', state: without, kind: 'ok' });
        await tick();
        assert.ok(!view.columns.some((candidate) => candidate.key === 'onlineLink'));
        assert.ok(!view.columnsMenu.querySelector('[data-column="onlineLink"]'));
    });
    test('people choose their rounds: the round\'s cell of somebody waiting says their number and what a tick does', async () => {
        const state = smallState({ competition: { id: 'c1', name: 'Open', isOnline: false, registrationManaged: true, registrationByRound: true, capacity: null } });
        const wait = { round: 'r-solo', status: 'waitlisted', registeredAt: null, paidAt: null, checkedInAt: null, waitlistPosition: 3 };
        state.people = state.people.map((row) => ({ ...row, registration: { status: 'reserved', registeredAt: null, paidAt: null, checkedInAt: null, rounds: row.id === 'p-jo' ? [wait] : [] } }));
        const { view } = await setup({ state });

        const cell = view.cell('p-jo', 'round:r-solo');
        assert.equal(cell.checked, false);
        assert.deepEqual([cell.marker.text, cell.marker.title], ['#3', 'round_wait_title']);
        // The badge beside the name is of the round selected
        assert.ok(!JSON.stringify(view.cell('p-jo', 'name')).includes('sheet-badge-waitlist'));
        view.setFilter('all', { roundFilter: 'wait:r-solo' });
        assert.deepEqual(view.visibleIds(), ['p-jo']);
        assert.ok(JSON.stringify(view.cell('p-jo', 'name')).includes('sheet-badge-waitlist'));
    });

    test('people choose their rounds: a payment marked without a round selected says that it is of every round', async () => {
        const state = smallState({ competition: { id: 'c1', name: 'Open', isOnline: false, registrationManaged: true, registrationByRound: true, capacity: null } });
        const place = { round: 'r-solo', status: 'reserved', registeredAt: null, paidAt: null, checkedInAt: null, waitlistPosition: null };
        state.people = state.people.map((row) => ({ ...row, registration: { status: 'reserved', registeredAt: null, paidAt: null, checkedInAt: null, rounds: [place] } }));
        const { view } = await setup({ state });
        const said = async () => {
            view.openRegistrationMenu('p-jo', null);
            const menu = document.querySelector('.sheet-cell-menu [role="menuitem"]').textContent;
            view.closeMenu(false);
            view.setSelected(['p-jo'], true);
            view.bulkElement.querySelector('[data-bulk="markPaid"]').click();
            await tick();
            const dialog = openDialog('dialog.sheet-run');
            const text = dialog.textContent;
            dialog.querySelector('[data-run-cancel]').click();
            await tick();

            return [menu, text].map((shown) => shown.includes('reg_every_round'));
        };

        assert.deepEqual(await said(), [true, true]);
        view.setFilter('all', { roundFilter: 'in:r-solo' });
        assert.deepEqual(await said(), [false, false], 'of the round selected');
    });

    test('participant linking L4a: the row menu hands a person not linked their claim link - the QR in a dialog, a new link after a confirm', async () => {
        const { view, context, shown } = await setup();
        context.urls.claimLink = '/en/participants-sheet-api/c1/claim-link';
        const calls = [];
        globalThis.fetch = async (url, init) => {
            const body = JSON.parse(init.body);
            calls.push({ url, body, csrf: init.headers['X-CSRF-Token'] });

            return {
                type: 'basic',
                status: 200,
                ok: true,
                headers: { get: (name) => (name === 'Content-Type' ? 'application/json' : null) },
                json: async () => ({ participant: body.participant, url: `https://example.test/claim/Tok${calls.length}`, qr: '<svg data-test-qr></svg>' }),
            };
        };
        const items = () => [...document.querySelectorAll('.sheet-cell-menu [role="menuitem"]')];
        const pick = async (label) => {
            items().find((item) => item.textContent.startsWith(label)).click();
            await new Promise((resolve) => setTimeout(resolve, 5));
        };

        // Linked: no claim link
        view.rowAction('p-kim', 'menu', null);
        assert.ok(!items().some((item) => item.textContent.startsWith('claim_')));
        view.closeMenu(false);

        view.rowAction('p-ana', 'menu', null);
        const labels = items().map((item) => item.textContent);
        assert.ok(labels.includes('claim_copy'), labels.join(', '));
        assert.ok(labels.includes('claim_qr'));
        assert.ok(labels.some((label) => label.startsWith('claim_renew')));

        await pick('claim_qr');
        assert.deepEqual(calls[0], { url: '/en/participants-sheet-api/c1/claim-link', body: { participant: 'p-ana', renew: false }, csrf: 'tok' });
        const dialog = document.querySelector('[data-claim-link-dialog]');
        assert.ok(dialog);
        assert.ok(dialog.querySelector('svg[data-test-qr]'));
        assert.equal(dialog.querySelector('[data-claim-link-url]').value, 'https://example.test/claim/Tok1');
        dialog.querySelector('[data-claim-link-close]').click();

        // "New link" asks first - cancelled = nothing asked for
        window.confirm = () => false;
        view.rowAction('p-ana', 'menu', null);
        await pick('claim_renew');
        assert.equal(calls.length, 1);
        window.confirm = () => true;
        view.rowAction('p-ana', 'menu', null);
        await pick('claim_renew');
        assert.equal(calls[1].body.renew, true);
        assert.ok(shown.some((message) => message.text.startsWith('claim_renewed')));
        document.querySelector('[data-claim-link-close]').click();

        // Copy without a clipboard to write to: the dialog to copy from
        view.rowAction('p-jo', 'menu', null);
        await pick('claim_copy');
        assert.equal(calls[2].body.participant, 'p-jo');
        assert.equal(document.querySelector('[data-claim-link-url]').value, 'https://example.test/claim/Tok3');
        document.querySelector('[data-claim-link-close]').click();
    });

    test('hidden from the public (hidden-names.md): from the row menu and the panel, marked and found by the filter, the name stays readable', async () => {
        const { view, editor, acted, announced, model } = await setup({ confirm: true });
        const pick = (label) => {
            view.rowAction('p-ana', 'menu', null);
            [...document.querySelectorAll('.sheet-cell-menu [role="menuitem"]')].find((item) => item.textContent.startsWith(label)).click();
        };

        pick('row_hide_name');
        assert.equal(model.person('p-ana').nameHidden, 'yes');
        assert.ok(announced.at(-1).startsWith('name_hidden_done'), announced.at(-1));
        assert.equal(view.cell('p-ana', 'name').text, 'Ana Example');
        assert.match(view.cell('p-ana', 'name').html, /^Ana Example.*badge_name_hidden/);
        assert.ok(matchesFilter(model, model.person('p-ana'), 'hidden'));
        assert.ok(!matchesFilter(model, model.person('p-jo'), 'hidden'));

        const panel = editor();
        panel.open('p-ana', {});
        assert.match(panel.dialog.querySelector('[data-section="remove"]').textContent, /badge_name_hidden/);
        panel.dialog.querySelector('[data-hide-name]').click();
        assert.equal(model.person('p-ana').nameHidden, null);
        assert.equal(panel.dialog.querySelector('[data-hide-name]').dataset.hideName, '1');
        panel.dialog.querySelector('[data-hide-name]').click();
        assert.equal(model.person('p-ana').nameHidden, 'yes');

        pick('row_show_name');
        assert.equal(model.person('p-ana').nameHidden, null);
        assert.equal(acted.length, 4);
    });

    test('participant linking L4a: a refused claim link is said, nothing opens', async () => {
        const { view, context, shown } = await setup();
        context.urls.claimLink = '/claim-link';
        globalThis.fetch = async () => ({
            type: 'basic',
            status: 409,
            ok: false,
            headers: { get: (name) => (name === 'Content-Type' ? 'application/json' : null) },
            json: async () => ({ error: 'online_timing', message: 'Use the personal link' }),
        });

        view.rowAction('p-ana', 'menu', null);
        [...document.querySelectorAll('.sheet-cell-menu [role="menuitem"]')].find((item) => item.textContent === 'claim_qr').click();
        await new Promise((resolve) => setTimeout(resolve, 5));

        assert.equal(document.querySelector('[data-claim-link-dialog]'), null);
        assert.deepEqual(shown.at(-1), { text: 'Use the personal link', kind: 'error' });
    });

    test('participant linking L5: Suggestions - read when asked, the filter counts them, the dialog links the ticked ones in one step', async () => {
        const state = smallState();
        state.people.push(person('p-jo-self', 'jo do', { source: 'self_joined', connectedAt: '2026-10-01T10:00:00+00:00', player: { id: 'pl-jo', visible: true, name: 'Jo D.', code: 'jo01', country: null, avatar: null, profileUrl: null } }));
        const { view, context, acted, changes, announced } = await setup({ state });
        context.urls.linkSuggestions = '/en/participants-sheet-api/c1/link-suggestions';
        const calls = [];
        const profile = (id) => ({ id, visible: true, name: `Name ${id}`, code: id, country: 'cz', avatar: null, profileUrl: null });
        globalThis.fetch = async (url, init) => {
            calls.push({ url, method: init.method });

            return {
                type: 'basic',
                status: 200,
                ok: true,
                headers: { get: (name) => (name === 'Content-Type' ? 'application/json' : null) },
                json: async () => ({ people: [
                    { participant: 'p-ana', name: 'Ana Example', country: null, candidates: [{ tier: 'linked_before', player: profile('pl-1'), countryMatches: true, follows: false, nameFromOrganiser: true, joinedAt: null, linkedAt: { name: 'Open 2025', date: null }, selfJoined: null }] },
                    { participant: 'p-jo', name: 'Jo Do', country: null, candidates: [{ tier: 'joined_themselves', player: { id: 'pl-jo', visible: true, name: 'Jo D.', code: 'jo01', country: null, avatar: null, profileUrl: null }, countryMatches: false, follows: true, joinedAt: '2026-10-01T10:00:00+00:00', linkedAt: null, selfJoined: { participant: 'p-jo-self', mergeRefusal: null } }] },
                ] }),
            };
        };

        await view.reviewSuggestions();
        assert.deepEqual(calls, [{ url: '/en/participants-sheet-api/c1/link-suggestions', method: 'GET' }]);
        assert.match(view.filtersElement.querySelector('[data-filter="suggestions"]').textContent, /filter_suggestions 2/);

        const dialog = document.querySelector('[data-link-suggestions-dialog]');
        assert.ok(dialog);
        // R2: the edition link with the same country is ticked, the self-joined merge is not
        assert.equal(dialog.querySelector('[data-suggestion="p-ana"] [data-suggestion-choice]').checked, true);
        const jo = dialog.querySelector('[data-suggestion="p-jo"] [data-suggestion-choice]');
        assert.equal(jo.checked, false);
        jo.checked = true;
        fire(jo, 'change');
        dialog.querySelector('[data-suggestions-submit]').click();

        assert.equal(acted.length, 1, 'one undo step');
        assert.equal(acted[0].groups.length, 2, 'one group per person');
        assert.deepEqual(changes(), [
            { op: 'player', participant: 'p-ana', from: null, to: 'pl-1' },
            { op: 'remove', participant: 'p-jo-self' },
            { op: 'player', participant: 'p-jo', from: null, to: 'pl-jo' },
        ]);
        assert.ok(announced.some((text) => text.startsWith('sug_done 2')));
        // Linked now: the filter has nobody left
        assert.match(view.filtersElement.querySelector('[data-filter="suggestions"]').textContent, /filter_suggestions 0/);
    });

    test('follow-ups FU-L: the phone list reads the suggestions once - the filter counts them, a card says who, choosing the filter opens the dialog', async () => {
        const state = smallState();
        state.people.push(person('p-jo-self', 'jo do', { source: 'self_joined', connectedAt: '2026-10-01T10:00:00+00:00', player: { id: 'pl-jo', visible: true, name: 'Jo D.', code: 'jo01', country: null, avatar: null, profileUrl: null } }));
        const { view, context, acted, changes, announced } = await setup({ state, phone: true });
        context.urls.linkSuggestions = '/en/participants-sheet-api/c1/link-suggestions';
        const calls = suggestionsServer();

        await view.readSuggestions();
        assert.equal(calls.length, 1);
        assert.ok([...view.filterSelect.options].some((option) => option.value === 'suggestions' && /filter_suggestions/.test(option.textContent) && /"count":2/.test(option.textContent)));
        const card = (id) => view.list.querySelector(`[data-card="${id}"]`);
        // One candidate: who; several: how many
        assert.match(card('p-ana').querySelector('[data-pcard-suggestion]').textContent, /sug_card .*Name pl-1 #PL-1/);
        assert.match(card('p-jo').querySelector('[data-pcard-suggestion]').textContent, /sug_card_several 2/);
        assert.equal(card('p-lee').querySelector('[data-pcard-suggestion]'), null);
        assert.equal(document.querySelector('[data-link-suggestions-dialog]'), null, 'nothing opens by itself');

        // The filter: the two people, and the dialog (read again)
        view.filterSelect.value = 'suggestions';
        fire(view.filterSelect, 'change');
        assert.deepEqual(view.ids, ['p-ana', 'p-jo']);
        await tick();
        assert.equal(calls.length, 2);
        const dialog = document.querySelector('[data-link-suggestions-dialog]');
        assert.ok(dialog);
        assert.equal(dialog.querySelector('[data-suggestion="p-ana"] [data-suggestion-choice]').checked, true, 'R2: the edition link is ticked');
        dialog.querySelector('[data-suggestions-submit]').click();

        assert.equal(acted.length, 1);
        assert.deepEqual(changes(), [{ op: 'player', participant: 'p-ana', from: null, to: 'pl-1' }]);
        assert.ok(announced.some((text) => text.startsWith('sug_done 1')));
        assert.deepEqual(view.ids, ['p-jo']);
    });

    test('the person editor\'s ×: before the name beside the table and in the Android app, after it on every other phone; Escape, × and Back give the focus back', async () => {
        for (const [phone, app, first] of [[false, '', 'BUTTON'], [true, '', 'H2'], [true, 'platform-android', 'BUTTON']]) {
            const { editor } = await setup();
            window.matchMedia = () => ({ matches: phone, addEventListener() {}, removeEventListener() {} });
            window.HTMLDialogElement.prototype.show ??= window.HTMLDialogElement.prototype.showModal;
            document.documentElement.className = app;
            const personEditor = editor();
            const back = [];

            for (const close of [(dialog) => dialog.dispatchEvent(new window.Event('cancel', { cancelable: true })), (dialog) => dialog.querySelector('[data-person-close]').click(), (dialog) => dialog.close()]) {
                personEditor.open('p-jo', { returnFocus: (id) => back.push(id) });
                const dialog = document.querySelector('.sheet-person');
                assert.equal(dialog.classList.contains('is-modal'), phone);
                assert.equal(dialog.querySelector('.sheet-person-head').firstElementChild.tagName, first);
                assert.equal(document.activeElement, dialog.querySelector(phone ? 'h2' : '[data-field="name"]'));
                close(dialog);
                assert.equal(dialog.open, false);
            }

            assert.deepEqual(back, ['p-jo', 'p-jo', 'p-jo'], 'the Android app\'s Back closes the <dialog> alone');
        }
    });

    test('follow-ups FU-L: the person editor offers [Link] per candidate - a merge is one group, a refused merge is disabled, nothing pre-chosen', async () => {
        const state = smallState();
        state.people.push(person('p-jo-self', 'jo do', { source: 'self_joined', connectedAt: '2026-10-01T10:00:00+00:00', player: { id: 'pl-jo', visible: true, name: 'Jo D.', code: 'jo01', country: null, avatar: null, profileUrl: null } }));
        const { model, context, editor, changes, acted } = await setup({ state });
        const personEditor = editor();
        // Without the endpoint's answer: nothing
        assert.doesNotMatch(personEditor.playerHtml(model.person('p-jo')), /data-person-suggestions/);

        // Opened from a round tab (no People view read them): the editor reads them once
        context.urls.linkSuggestions = '/en/participants-sheet-api/c1/link-suggestions';
        const calls = suggestionsServer();
        personEditor.open('p-jo');
        await tick();
        await tick();
        assert.equal(calls.length, 1);
        const section = () => document.querySelector('.sheet-person [data-section="player"]');
        const buttons = [...section().querySelectorAll('[data-accept-suggestion]')];
        assert.deepEqual(buttons.map((button) => [button.dataset.acceptSuggestion, button.disabled]), [['pl-jo', false], ['pl-2', false]]);

        // Next person: no second read
        personEditor.open('p-ana');
        await tick();
        assert.equal(calls.length, 1);
        assert.equal(section().querySelector('[data-accept-suggestion="pl-1"]').disabled, false);

        personEditor.open('p-jo');
        section().querySelector('[data-accept-suggestion="pl-jo"]').click();
        assert.equal(acted.length, 1, 'one undo step');
        assert.deepEqual(changes(), [
            { op: 'remove', participant: 'p-jo-self' },
            { op: 'player', participant: 'p-jo', from: null, to: 'pl-jo' },
        ]);
        assert.equal(section().querySelector('[data-person-suggestions]'), null, 'linked: no suggestions any more');

        // R7: a merge the self-joined row refuses is "Merge by hand", its button disabled
        const { suggestionFor, rememberSuggested } = await import('../../assets/participants_sheet/link_suggestions.js');
        assert.equal(suggestionFor(model, 'p-jo'), null);
        rememberSuggested(model, [{ participant: 'p-lee', candidates: [{ tier: 'joined_themselves', player: { id: 'pl-kim', visible: true, name: 'K', code: 'k', country: null }, selfJoined: { participant: 'p-kim', mergeRefusal: 'paid' } }] }]);
        personEditor.open('p-lee');
        assert.equal(section().querySelector('[data-accept-suggestion="pl-kim"]').disabled, true);
        assert.match(section().textContent, /sug_merge_by_hand: sug_refusal_paid/);
    });
}

/** The suggestions endpoint: Ana = linked at another date (pl-1), Jo = joined by themselves (pl-jo) or Name and country (pl-2). */
function suggestionsServer() {
    const calls = [];
    const profile = (id) => ({ id, visible: true, name: `Name ${id}`, code: id, country: 'cz', avatar: null, profileUrl: null });
    globalThis.fetch = async (url, init) => {
        calls.push({ url, method: init.method });

        return {
            type: 'basic',
            status: 200,
            ok: true,
            headers: { get: (name) => (name === 'Content-Type' ? 'application/json' : null) },
            json: async () => ({ people: [
                { participant: 'p-ana', name: 'Ana Example', country: null, candidates: [{ tier: 'linked_before', player: profile('pl-1'), countryMatches: true, follows: false, nameFromOrganiser: true, joinedAt: null, linkedAt: { name: 'Open 2025', date: null }, selfJoined: null }] },
                { participant: 'p-jo', name: 'Jo Do', country: null, candidates: [
                    { tier: 'joined_themselves', player: { id: 'pl-jo', visible: true, name: 'Jo D.', code: 'jo01', country: null, avatar: null, profileUrl: null }, countryMatches: false, follows: true, joinedAt: '2026-10-01T10:00:00+00:00', linkedAt: null, selfJoined: { participant: 'p-jo-self', mergeRefusal: null } },
                    { tier: 'name_country', player: profile('pl-2'), countryMatches: true, follows: false, nameFromOrganiser: null, joinedAt: null, linkedAt: null, selfJoined: null },
                ] },
            ] }),
        };
    };

    return calls;
}
