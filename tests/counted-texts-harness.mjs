// Lets the scripts that put a number into a text say it for tests/CountedTextsScriptTest.php: the real method of every
// controller with the messages of browser_translation(), as the template hands them over. Cases come on stdin as a JSON
// list of {texts: {key: {message, locale}}, count}; printed is one {key: text} per case.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stubs = {
    '@hotwired/stimulus': pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href,
    bootstrap: 'data:text/javascript,export const Modal = {};',
    '@symfony/ux-live-component': 'data:text/javascript,export const getComponent = null;',
};

registerHooks({
    resolve: (specifier, context, nextResolve) => (specifier in stubs ? { url: stubs[specifier], format: 'module', shortCircuit: true } : nextResolve(specifier, context)),
});

const { window } = new JSDOM('<!doctype html><html><body><div id="toast-container"></div><template id="floating-message-template"><div data-kind="done"><span data-floating-message-text></span></div></template></body></html>', { url: 'https://example.test/' });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const controller = async (name) => (await import(`../assets/controllers/${name}_controller.js`)).default.prototype;
const multiscan = await controller('multiscan');
const tableLabels = await controller('table_labels_editor');
const wizardNames = await controller('wizard_table_names');
const seating = await controller('round_seating');
const advance = await controller('advance_qualified');
const desk = await controller('results_desk');
const live = await controller('live_results');
const { makeTexts } = await import('../assets/controllers/participants_sheet_controller.js');
const { PeopleView, registrationSummaryHtml } = await import('../assets/participants_sheet/views/people_view.js');
const { resultPreview } = await import('../assets/participants_sheet/sheet_results.js');
const { RoundResultsCells } = await import('../assets/participants_sheet/round/round_common.js');

const element = () => document.createElement('div');
const text = (html) => Object.assign(element(), { innerHTML: html }).textContent.replace(/\s+/g, ' ').trim();
const names = (count) => Array.from({ length: count }, (_, index) => `A${index + 1}`);
/** `self` over the controller's own methods, in place of its targets and values */
const on = (prototype, self) => Object.create(prototype, Object.fromEntries(Object.entries(self).map(([name, value]) => [name, { value, writable: true }])));

function toast(notice, texts, count) {
    const tray = element();
    tray.setAttribute('data-multiscan-notice', notice);
    tray.setAttribute('data-multiscan-notice-seq', '1');
    tray.setAttribute('data-multiscan-notice-name', String(count));
    document.getElementById('toast-container').replaceChildren();
    on(multiscan, {
        trayTarget: tray, saveToStorage() {}, syncPhotos() {}, syncCollectionPicker() {}, scannerResume() {},
        recheckedMessageValue: texts['multiscan.toast.rechecked'], restoredMessageValue: texts['multiscan.toast.restored'],
    }).onRendered();

    return document.getElementById('toast-container').textContent;
}

const say = {
    'multiscan.toast.rechecked': (texts, count) => toast('rechecked', texts, count),
    'multiscan.toast.restored': (texts, count) => toast('restored', texts, count),
    'seating.labels.preview': (texts, count) => {
        const preview = element();
        on(tableLabels, {
            textsValue: { preview: texts['seating.labels.preview'] }, listTarget: { value: names(count).join('\n') }, previewTarget: preview, problemsTarget: element(), warningTarget: element(), saveTarget: {},
            entriesValue: [], roundsValue: [], roundIdValue: 'r', hasStatusTarget: false,
        }).update();

        return preview.textContent;
    },
    'seating.labels.too_few_toast': (texts, count) => on(seating, { textsValue: { labelsTooFew: texts['seating.labels.too_few_toast'] } }).t('labelsTooFew', { '%count%': count }),
    'event_wizard.extras.table_names_preview': (texts, count) => {
        const preview = element();
        on(wizardNames, {
            textsValue: { summary: texts['event_wizard.extras.table_names_preview'], categories: { solo: 'Solo' } }, hasPreviewTarget: true, previewTarget: preview,
            seatsTargets: [{ dataset: { category: 'solo' }, value: '1' }], lettersTarget: { value: 'A' }, numbersTarget: { value: `1-${count}` }, seatStyleTarget: { value: 'side' }, orderTarget: { value: 'row' }, skipTarget: { value: '' },
        }).update();

        return preview.textContent;
    },
    'results_desk.advance.plan.target': (texts, count) => {
        const plan = element();
        on(advance, {
            textsValue: { plan_target: texts['results_desk.advance.plan.target'] }, planTarget: plan, applyButtonTarget: element(),
            plan: { targets: [{ roundId: 'f', name: 'Final', entriesBefore: 8, entriesAfter: count }], assignments: [], skipped: [], bestOfEachCountry: null },
        }).renderPlan('');

        return plan.querySelector('li').textContent;
    },
    'competition_toolkit.desk_puzzles.preview_pieces': (texts, count) => on(desk, {
        textsValue: { puzzles_preview_pieces: texts['competition_toolkit.desk_puzzles.preview_pieces'] },
        pickFormat: () => ({ toSolve: 2, puzzles: [{ roundPuzzleId: '018d0000-0000-0000-0000-00000000000a', piecesCount: 500 }, { roundPuzzleId: '018d0000-0000-0000-0000-00000000000b', piecesCount: 500 }] }),
        puzzlesEditorRows: () => ({ rows: [{ id: '018d0000-0000-0000-0000-00000000000a', done: false, at: null, pieces: count }], counted: [], countedPlaced: 0, missing: null, didYouMean: null }),
        leagueLine: () => '',
    }).puzzlesEditorValue({ querySelector: (selector) => (selector === '[data-editor-mode]' ? { value: 'pieces' } : null) }).preview,
    'competition_toolkit.round_format.missing.total': (texts, count) => {
        const parsed = element();
        on(live, {
            pluralsValue: { missingTotal: texts['competition_toolkit.round_format.missing.total'] }, round: { format: null }, choice: null, piecesPref: 'placed',
            pickRows: () => ({ rows: [], result: { piecesPlaced: count } }), renderPickRows() {}, rememberDraft() {},
            piecesSwitchTarget: element(), piecesRowsTarget: element(), piecesLabelTarget: element(), piecesInputTarget: element(), piecesParsedTarget: parsed,
        }).piecesTyped();

        return parsed.textContent;
    },
    'participants_sheet_people.counter_round': (texts, count) => counters(texts, count)[0],
    'participants_sheet_people.counter_round_paid': (texts, count) => counters(texts, count)[2],
    'participants_sheet_people.make_team_size_pair': (texts, count) => teamSize('pair', 'duo', texts, count),
    'participants_sheet_people.make_team_size_team': (texts, count) => teamSize('team', 'team', texts, count),
    'participants_sheet_round.result_preview_unfinished': (texts, count) => {
        const cells = on(RoundResultsCells.prototype, { texts: makeTexts({ result_preview_unfinished: texts['participants_sheet_round.result_preview_unfinished'] }) });

        return resultPreview({ kind: 'result', result: { piecesPlaced: count } }, cells.previewTexts());
    },
};

function teamSize(kind, category, texts, count) {
    let first = null;
    const view = on(PeopleView.prototype, {
        people: makeTexts({ [`make_team_size_${kind}`]: texts[`participants_sheet_people.make_team_size_${kind}`] }),
        model: { person: (id) => ({ name: id }), placeValue: () => 'out' },
        context: { preview: ({ lines }) => { first = lines[0].text; return { result: Promise.resolve(false) }; }, queue: { preview: () => new Promise(() => {}) } },
    });
    // Asked before the first `await`; what the dialog answers does not matter here
    view.previewTeam({ groups: [] }, { id: 'r', name: 'Final', category }, names(count), [], 4).catch(() => {});

    return first;
}

function counters(texts, count) {
    const people = makeTexts({ counter_round: texts['participants_sheet_people.counter_round'], counter_round_paid: texts['participants_sheet_people.counter_round_paid'], counter_waiting: '-' });
    const registration = { status: 'reserved', rounds: [{ round: 'r', status: 'paid', paidAt: 'x', checkedInAt: null, waitlistPosition: null }] };
    const model = { people: () => names(count).map((id) => ({ id, registration })), round: () => ({ id: 'r', name: 'Final', registrationCapacity: null }) };

    return text(registrationSummaryHtml(model, { registrationByRound: true }, (key, params) => people.t(key, params), (key, number, params) => people.tc(key, number, params), 'in:r')).split(' · ');
}

process.stdout.write(JSON.stringify(JSON.parse(readFileSync(0, 'utf8')).map(({ texts, count }) => Object.fromEntries(Object.keys(texts).map((key) => {
    try {
        return [key, say[key](texts, count)];
    } catch (error) {
        return [key, String(error.stack)];
    }
})))));
