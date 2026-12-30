// An answer to one of the organiser's own registration questions corrected in the sheet (assets/participants_sheet/answer_values.js,
// sheet_changes.js setAnswers(), the grid's columns and the person editor's fields): every kind of question, "Not known yet", what
// somebody changed on their own page meanwhile, a paste, undo.
import assert from 'node:assert/strict';
import { answerFromValue, answerOptions, answerValue, cleanAnswer, typedAnswer, valueText } from '../../assets/participants_sheet/answer_values.js';
import { setAnswers } from '../../assets/participants_sheet/sheet_changes.js';
import { smallState } from '../participants-sheet-core/fixture.mjs';
import { fire, setup } from './view.mjs';

const KNOWN = 'answer_not_known_yet';
const TEXT = { id: 'text', label: 'Team <b>', edit: 'text', max: 10, notKnownYet: true };
const LINES = { id: 'lines', label: 'Diet', edit: 'lines', max: 40 };
const NUMBER = { id: 'number', label: 'Guests', edit: 'number', max: 3 };
const SIZE = { id: 'size', label: 'Size', edit: 'one', notKnownYet: true, options: [{ id: 's', label: 'S' }, { id: 'm', label: 'M, wide' }, { id: 'old', label: 'XXL', aside: true }] };
const DAYS = { id: 'days', label: 'Days', edit: 'several', notKnownYet: true, options: [{ id: 'fr', label: 'Friday' }, { id: 'sa', label: 'Saturday' }, { id: 'su', label: 'Sunday', aside: true }] };
const PEOPLE = { id: 'people', label: 'Teammates', theirs: true };
const OPEN = { state: 'not_answered' };

/** Kim has an answer to each, Pat to none, nobody else is asked. */
function asked(overrides = {}) {
    const state = smallState(overrides);
    state.competition = { ...state.competition, questions: [TEXT, LINES, NUMBER, SIZE, DAYS, PEOPLE] };
    const answers = {
        'p-kim': {
            text: { state: 'answered', text: 'Fast' },
            lines: { state: 'answered', text: 'No nuts\nno fish' },
            number: { state: 'answered', text: '2' },
            size: { state: 'answered', text: 'XXL', value: '=old' },
            days: { state: 'answered', text: 'Friday, Sunday', value: '=fr,su' },
            people: { state: 'answered', text: 'Jo' },
        },
        'p-pat': { text: OPEN, lines: OPEN, number: OPEN, size: OPEN, days: OPEN, people: OPEN },
    };
    state.people = state.people.map((row) => ({ ...row, answers: answers[row.id] ?? {} }));

    return state;
}

const answer = (question, to, from, participant = 'p-kim') => ({ op: 'answer', participant, question, from, to });
const field = (key) => document.querySelector(`[data-field="question:${key}"]`);
const type = (input, value) => {
    input.focus();
    input.value = value;
    fire(input, 'input');
};
// Leaving a field a browser says `change` first; jsdom does not
const leave = (input) => {
    fire(input, 'change');
    input.blur();
};

export default function (test) {
    test('a value reads back as it was said, and is cleaned as the server cleans it', () => {
        assert.equal(answerValue(OPEN), null);
        assert.equal(answerValue({ state: 'not_known_yet' }), '?');
        assert.equal(answerValue({ state: 'answered', text: '?' }), '=?', 'a question mark written by somebody is an answer');
        assert.equal(answerValue({ state: 'answered', text: 'XXL', value: '=old' }), '=old');

        for (const [question, value] of [[TEXT, null], [TEXT, '?'], [TEXT, '=Fast'], [SIZE, '=s'], [DAYS, '=fr,sa']]) {
            assert.equal(answerValue(answerFromValue(question, value)), value);
        }

        assert.equal(valueText(DAYS, '=fr,su'), 'Friday, Sunday');
        assert.deepEqual(cleanAnswer(TEXT, '=  Two   words '), { value: '=Two words' });
        assert.deepEqual(cleanAnswer(TEXT, '=   '), { value: null });
        assert.deepEqual(cleanAnswer(TEXT, '=eleven char'), { reason: 'answer_text_too_long' });
        assert.deepEqual(cleanAnswer(NUMBER, '=０１2'), { value: '=12' });
        assert.deepEqual(cleanAnswer(NUMBER, '=1.5'), { reason: 'answer_number_invalid' });
        const limited = { ...NUMBER, limit: 4 };
        assert.deepEqual(cleanAnswer(limited, '=4'), { value: '=4' });
        assert.deepEqual(cleanAnswer(limited, '=5'), { reason: 'answer_number_too_high' });
        assert.deepEqual(cleanAnswer(limited, '= 05', '=5'), { value: '=5' }, 'given before the limit');
        assert.deepEqual(cleanAnswer(limited, '=6', '=5'), { reason: 'answer_number_too_high' });
        assert.deepEqual(cleanAnswer(NUMBER, '?'), { reason: 'question_changed' }, 'only where the question takes it');
        assert.deepEqual(cleanAnswer(DAYS, '=sa,fr'), { value: '=fr,sa' }, 'in the order of the question');
        assert.deepEqual(cleanAnswer(SIZE, '=s,m'), { reason: 'answer_choose_again' });
    });

    test('an option put aside stays with whoever has it, and nobody else gets it', () => {
        assert.deepEqual(cleanAnswer(DAYS, '=sa,su', '=fr,su'), { value: '=sa,su' });
        assert.deepEqual(cleanAnswer(DAYS, '=sa,su', '=fr'), { reason: 'answer_choose_again' });
        assert.deepEqual(answerOptions(SIZE, '', KNOWN, null).map((option) => option.value), ['=s', '=m', '?']);
        assert.deepEqual(answerOptions(SIZE, '', KNOWN, '=old').map((option) => option.value), ['=s', '=m', '=old', '?']);
        assert.deepEqual(answerOptions(SIZE, 'xxl', KNOWN, '=old', (label) => `${label} (gone)`).map((option) => [option.label, option.exact]), [['S', false], ['M, wide', false], ['XXL (gone)', true], [KNOWN, false]]);
        assert.deepEqual(answerOptions(NUMBER, '', KNOWN), []);
        // Opened on the answer there is: all of them, that one marked as the exact match
        assert.deepEqual(answerOptions(SIZE, SIZE.options[1].label, KNOWN, '=m').map((option) => [option.value, option.exact]), [['=s', false], ['=m', true], ['?', false]]);
        assert.deepEqual(answerOptions(SIZE, KNOWN, KNOWN, '?').map((option) => option.value), ['=s', '=m', '?']);
        assert.deepEqual(answerOptions(SIZE, SIZE.options[1].label, KNOWN, '=s').map((option) => option.value), ['=m']);
    });

    test('typed or pasted words name the options', () => {
        assert.deepEqual(typedAnswer(SIZE, ' m, WIDE ', KNOWN), { value: '=m' }, 'a comma of its own');
        assert.deepEqual(typedAnswer(DAYS, 'saturday, Friday', KNOWN), { value: '=fr,sa' });
        assert.deepEqual(typedAnswer(DAYS, 'Friday, Monday', KNOWN), { reason: 'answer_choose_again' });
        assert.deepEqual(typedAnswer(TEXT, KNOWN, KNOWN), { value: '?' });
        assert.deepEqual(typedAnswer(NUMBER, '', KNOWN), { value: null });
    });

    test('the grid: typed, chosen, or opened in the person editor - and only where the person is asked', async () => {
        const { view, context, changes } = await setup({ state: asked() });
        const kind = (key) => view.columns.find((column) => column.key === `question:${key}`).kind;
        assert.deepEqual(['text', 'lines', 'number', 'size', 'days', 'people'].map(kind), ['list', 'action', 'text', 'list', 'action', 'readonly']);
        assert.equal(view.grid.cellElement('p-ana', 'question:text').getAttribute('aria-readonly'), 'true');
        assert.equal(view.grid.cellElement('p-kim', 'question:text').getAttribute('aria-readonly'), null);
        assert.equal(view.editValue('p-kim', 'question:size'), 'XXL');
        // Why a cell can't be changed: a sentence of its own, never the question in the middle of one
        const why = (row, key) => {
            view.grid.focusCell(row, `question:${key}`);

            return view.grid.readonlyText();
        };
        assert.deepEqual([why('p-kim', 'people'), why('p-ana', 'text'), why('__new', 'lines')], ['answer_theirs', 'reason_question_not_asked', 'answer_after_name']);
        assert.equal(view.grid.cellElement('__new', 'question:lines').classList.contains('sheet-kind-readonly'), true, 'grey as its neighbours');

        view.commit('p-kim', 'question:text', { text: 'Faster' }, { seen: '=Fast', rows: ['p-kim'] });
        view.commit('p-pat', 'question:text', { text: '', option: { value: '?' } }, { seen: null, rows: ['p-pat'] });
        view.commit('p-pat', 'question:size', { text: 'S' }, { seen: null, rows: ['p-pat'] });
        assert.deepEqual(changes(), [answer('text', '=Faster', '=Fast'), answer('text', '?', null, 'p-pat'), answer('size', '=s', null, 'p-pat')]);
        assert.deepEqual(view.commit('p-pat', 'question:number', { text: 'two' }, { seen: null, rows: ['p-pat'] }), { error: 'answer_number_invalid' });

        const opened = [];
        context.openPersonEditor = (personId, options) => opened.push([personId, options.field]);
        view.activate('p-kim', 'question:days');
        view.activate('p-ana', 'question:days');
        assert.deepEqual(opened, [['p-kim', 'question:days']]);

        view.clear([{ row: 'p-kim', col: 'question:number' }, { row: 'p-ana', col: 'question:number' }, { row: 'p-kim', col: 'question:people' }]);
        assert.deepEqual(changes(3), [answer('number', null, '=2')]);
    });

    test('a paste: what can be read is corrected, the rest is said', async () => {
        const { view } = await setup({ state: asked() });
        const plan = view.planPaste({ row: 'p-kim', col: 'question:text' }, [['Quick', 'No milk', 'x', 'S', 'Saturday', 'Ana']], []);
        const sent = plan.actions.flatMap((action) => action.groups.flatMap((group) => group.changes));

        assert.deepEqual(sent, [answer('text', '=Quick', '=Fast'), answer('lines', '=No milk', '=No nuts\nno fish'), answer('size', '=s', '=old'), answer('days', '=sa', '=fr,su')]);
        assert.deepEqual(plan.problems.map((problem) => problem.status), ['error', 'skip']);
        assert.deepEqual(plan.problems[0].note, 'answer_number_invalid');
        assert.ok(view.describeGroup({ changes: [sent[2]] }).note.includes('Size: XXL → S'));
    });

    test('undone, the answer is what it was', async () => {
        const { model } = await setup({ state: asked() });
        const action = setAnswers(model, 'text', [{ personId: 'p-kim', value: '=  Quick ' }, { personId: 'p-ana', value: '=Quick' }]);
        assert.deepEqual(action.inverse.flatMap((group) => group.changes), [answer('text', '=Fast', '=Quick')]);
        assert.equal(action.errors.length, 0, 'whoever is not asked is left out of a fill');
        assert.equal(setAnswers(model, 'text', [{ personId: 'p-kim', value: '=Fast' }]).groups.length, 0, 'nothing changed, nothing sent');
    });

    test('the person editor: a field for each, what cannot be corrected stays to read', async () => {
        const { editor, changes } = await setup({ state: asked() });
        const panel = editor();
        panel.open('p-kim', { field: 'question:lines' });
        assert.equal(document.activeElement, field('lines'), 'opened from its cell');
        assert.equal(field('lines').value, 'No nuts\nno fish');
        assert.deepEqual([...document.querySelectorAll('.sheet-person-answers dt')].map((line) => line.textContent), ['Teammates']);
        assert.deepEqual([...field('size').options].map((option) => option.value), ['', '=s', '=m', '=old', '?']);

        type(field('text'), 'Quick');
        leave(field('text'));
        field('size').value = '?';
        fire(field('size'), 'change');
        const friday = document.querySelector('[data-several="question:days"] input[value="fr"]');
        friday.checked = false;
        fire(friday, 'change');
        const notKnown = document.querySelector('[data-not-known="days"]');
        notKnown.checked = true;
        fire(notKnown, 'change');
        assert.deepEqual(changes(), [answer('text', '=Quick', '=Fast'), answer('size', '?', '=old'), answer('days', '=su', '=fr,su'), answer('days', '?', '=su')]);
        assert.equal(document.querySelectorAll('[data-several="question:days"] input[value]:checked:not([data-not-known])').length, 0);

        // Nothing can be asked of somebody who is not asked
        panel.open('p-ana');
        assert.equal(document.querySelector('.sheet-person-questions'), null);
    });

    test('"Not known yet" beside a typed answer: the tick empties the field, words take the tick away', async () => {
        const { editor, changes } = await setup({ state: asked() });
        editor().open('p-kim');
        const tick = () => document.querySelector('[data-not-known="text"]');
        tick().checked = true;
        fire(tick(), 'change');
        assert.equal(field('text').value, '');

        // Left empty, the tick stays
        type(field('text'), '');
        leave(field('text'));
        assert.equal(tick().checked, true);

        type(field('text'), 'Fast');
        leave(field('text'));
        assert.equal(tick().checked, false);
        assert.deepEqual(changes(), [answer('text', '?', '=Fast'), answer('text', '=Fast', '?')]);
    });

    test('the person changed it on their own page meanwhile: what is typed stays, and the change says what was seen', async () => {
        const { editor, model, changes } = await setup({ state: asked() });
        editor().open('p-kim');
        type(field('text'), 'Mine');
        const next = asked({ version: 'v2' });
        next.people = next.people.map((row) => (row.id === 'p-kim' ? { ...row, answers: { ...row.answers, text: { state: 'answered', text: 'Theirs' } } } : row));
        model.replaceState(next);

        assert.equal(field('text').value, 'Mine');
        assert.ok(document.querySelector('[data-meanwhile="question:text"]').textContent.includes('Theirs'));
        leave(field('text'));
        assert.deepEqual(changes(), [answer('text', '=Mine', '=Fast')], 'the server answers with a conflict');
    });

    test('a refused answer stays in its field with the reason', async () => {
        const { editor, changes } = await setup({ state: asked() });
        editor().open('p-kim');
        type(field('number'), 'many');
        leave(field('number'));
        assert.equal(field('number').value, 'many');
        assert.equal(document.querySelector('[data-error="question:number"]').textContent, 'answer_number_invalid');
        assert.deepEqual(changes(), []);
    });

    test('on a phone the editor corrects the same', async () => {
        const { editor, changes } = await setup({ state: asked(), phone: true });
        editor().open('p-pat');
        field('size').value = '=m';
        fire(field('size'), 'change');
        assert.deepEqual(changes(), [answer('size', '=m', null, 'p-pat')]);
    });
}
