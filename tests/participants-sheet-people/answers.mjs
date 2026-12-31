// The organiser's own registration questions in the People tab (assets/participants_sheet/registration_answers.js): a read-only
// column per question, the filter by where one stands with somebody, the answers in the person editor - on the grid and on a phone.
import assert from 'node:assert/strict';
import { ANSWER_STATES, answerFilterHtml, answerHtml, matchesAnswerFilter, parseAnswerFilter } from '../../assets/participants_sheet/registration_answers.js';
import { smallState } from '../participants-sheet-core/fixture.mjs';
import { fire, setup } from './view.mjs';

const say = (key, params = {}) => (Object.keys(params).length > 0 ? `${key} ${Object.values(params).join(' ')}` : key);
const options = (select) => [...select.querySelectorAll('option')].map((option) => option.textContent);

/** Kim: M, Pat does not know yet, Jo said nothing, everybody else was not asked; "Dinner?" is put aside and only Kim answered it. */
function asked(overrides = {}) {
    const state = smallState(overrides);
    state.competition = { ...state.competition, questions: [{ id: 'q1', label: 'T-shirt <size>' }, { id: 'q2', label: 'Dinner?', aside: true }] };
    const answers = {
        'p-kim': { q1: { state: 'answered', text: 'M <b>' }, q2: { state: 'answered', text: 'Yes' } },
        'p-pat': { q1: { state: 'not_known_yet' } },
        'p-jo': { q1: { state: 'not_answered' } },
    };
    state.people = state.people.map((row) => ({ ...row, answers: answers[row.id] ?? {} }));

    return state;
}

export default function (test) {
    test('three states and not asked: each person is in one of them or in none', () => {
        const state = asked();
        const which = (value) => state.people.filter((row) => matchesAnswerFilter({ competition: state.competition }, row, value)).map((row) => row.id);

        assert.deepEqual(ANSWER_STATES.map((name) => which(`q1:${name}`)), [['p-kim'], ['p-pat'], ['p-jo'], []]);
        assert.equal(which('').length, state.people.length);
        assert.equal(parseAnswerFilter(state.competition, 'gone:answered'), null, 'a question deleted meanwhile filters nobody out');
        assert.equal(parseAnswerFilter(state.competition, 'q1:nonsense'), null);
    });

    test('whoever is in a pair or team is not asked any more: its name in place of the wish, a number of their own', async () => {
        const state = smallState();
        state.competition = { ...state.competition, questions: [{ id: 'q', label: 'Wants to puzzle with', teamRounds: ['r-pairs'] }] };
        state.people = state.people.map((row) => ({ ...row, answers: { q: row.id === 'p-kim' ? { state: 'answered', text: 'Somebody Else', wants: { people: [{ name: 'Somebody Else' }] } } : { state: 'not_answered' } } }));
        const { view } = await setup({ state });
        const cell = (row) => view.grid.cellElement(row, 'question:q').textContent.trim();
        const model = view.model;
        const partners = model.membersOf(model.place('p-kim', 'r-pairs').teamId);
        const name = model.team(model.place('p-kim', 'r-pairs').teamId).name;

        assert.notEqual(name, null);
        partners.forEach((person) => assert.equal(cell(person.id), name));
        const without = model.trayOf('r-pairs')[0];
        assert.equal(cell(without.id), 'answer_not_answered');
        assert.ok(matchesAnswerFilter(model, partners[0], 'q:in_team'));
        assert.ok(!matchesAnswerFilter(model, partners[0], 'q:answered'));
        assert.ok(!matchesAnswerFilter(model, without, 'q:in_team'));
        const inTeams = model.people().filter((person) => matchesAnswerFilter(model, person, 'q:in_team')).length;
        assert.ok(answerFilterHtml(model, model.people(), '', say).includes(`answer_in_team ${inTeams}`));
        // A name the organisers change is the one here, too
        model.applyLocalMany([{ id: 'g1', changes: [{ op: 'renameTeam', team: model.place('p-kim', 'r-pairs').teamId, from: name, to: 'New Name' }] }]);
        assert.equal(cell('p-kim'), 'New Name');
    });

    test('what people wrote is escaped, what nobody wrote is quieter', () => {
        assert.equal(answerHtml({ state: 'answered', text: '<img src=x>' }, say), '&lt;img src=x&gt;');
        assert.equal(answerHtml({ state: 'not_answered' }, say), '<span class="sheet-answer-open">answer_not_answered</span>');
        assert.equal(answerHtml(null, say), '');
        assert.ok(answerFilterHtml({ competition: asked().competition }, asked().people, '', say).includes('label="T-shirt &lt;size&gt;"'));
    });

    test('an event without questions: no select, no column, nothing in the Columns menu, no answers in the editor', async () => {
        const { view, editor } = await setup();
        assert.equal(document.querySelector('[data-people-answer]'), null);
        assert.equal(document.querySelector('[data-column^="question:"]'), null);
        assert.ok(view.columns.every((column) => !column.key.startsWith('question:')));
        const panel = editor();
        panel.open('p-kim');
        assert.equal(document.querySelector('.sheet-person-answers'), null);
    });

    test('the grid: a read-only column per question in use, one put aside to switch on', async () => {
        const { view, changes } = await setup({ state: asked() });
        const cell = (row, col) => view.grid.cellElement(row, col);

        assert.deepEqual(view.columns.filter((column) => column.key.startsWith('question:')).map((column) => [column.key, column.kind]), [['question:q1', 'readonly']]);
        assert.equal(cell('p-kim', 'question:q1').textContent.trim(), 'M <b>');
        assert.equal(cell('p-pat', 'question:q1').textContent.trim(), 'answer_not_known_yet');
        assert.equal(cell('p-jo', 'question:q1').textContent.trim(), 'answer_not_answered');
        assert.equal(cell('p-ana', 'question:q1').textContent.trim(), '');
        assert.equal(cell('p-kim', 'question:q1').getAttribute('aria-readonly'), 'true');

        document.querySelector('[data-column="question:q2"]').click();
        assert.equal(cell('p-kim', 'question:q2').textContent.trim(), 'Yes');
        document.querySelector('[data-column="question:q1"]').click();
        assert.equal(view.grid.colIndex('question:q1'), -1);
        assert.deepEqual(changes(), []);
    });

    test('the filter counts whom the others show, and narrows them', async () => {
        const { view, model } = await setup({ state: asked() });
        const select = document.querySelector('[data-people-answer]');
        const shown = () => view.visibleIds();

        // "Not known yet" of the question put aside is not offered, and nobody is missing there
        assert.equal(options(select).length, 5);
        assert.deepEqual([...select.querySelectorAll('option')].map((option) => option.value), ['', 'q1:answered', 'q1:not_known_yet', 'q1:not_answered', 'q2:answered']);

        // As people do it: the focus stays in the select
        select.focus();
        select.value = 'q1:not_answered';
        fire(select, 'change');
        assert.equal(document.activeElement, select);
        assert.deepEqual(shown(), ['p-jo']);
        assert.deepEqual(options(select).filter((option) => option.includes(' · ')), ['filter_option {"filter":"answer_not_answered","count":1} · T-shirt <size>'], 'closed, it says of which question');
        assert.ok(document.querySelector('[data-filter="all"] .sheet-filter-count').textContent === '1', 'the pills count within it');
        assert.ok(options(select)[1].includes('1'), 'and its own options go on counting everybody');

        // Jo answered meanwhile: the row stays only while it is worked on
        const next = asked({ version: 'v2' });
        next.people = next.people.map((row) => (row.id === 'p-jo' ? { ...row, answers: { q1: { state: 'answered', text: 'S' } } } : row));
        const before = select.innerHTML;
        model.replaceState(next);
        assert.deepEqual(shown(), []);
        assert.equal(select.innerHTML, before, 'a list somebody may have open never changes from outside');
        select.blur();

        // The question was deleted
        const without = smallState({ version: 'v3' });
        model.replaceState(without);
        view.checkCompetition();
        assert.equal(document.querySelector('[data-people-answer]'), null);
        assert.equal(shown().length, 13);
        assert.equal(view.grid.colIndex('question:q1'), -1);
    });

    test('the first question arrives on an open page: the column and the select come', async () => {
        const { view, model } = await setup();
        model.replaceState(asked({ version: 'v2' }));
        view.checkCompetition();
        assert.notEqual(document.querySelector('[data-people-answer]'), null);
        assert.notEqual(view.grid.colIndex('question:q1'), -1);
        const select = document.querySelector('[data-people-answer]');
        select.value = 'q1:not_known_yet';
        fire(select, 'change');
        assert.deepEqual(view.visibleIds(), ['p-pat']);
    });

    test('on a phone: the cards say the answer filtered by, the editor all of them', async () => {
        const { editor } = await setup({ state: asked(), phone: true });
        assert.equal(document.querySelector('.sheet-pcard-answer'), null);
        const select = document.querySelector('[data-plist-answer]');
        select.focus();
        select.value = 'q1:answered';
        fire(select, 'change');
        assert.equal(select.selectedOptions[0].textContent.endsWith(' · T-shirt <size>'), true, 'closed, it says of which question');
        assert.deepEqual([...document.querySelectorAll('.sheet-pcard-answer')].map((line) => line.textContent), ['M <b>']);
        assert.deepEqual([...document.querySelectorAll('.sheet-pcard-question')].map((line) => line.textContent), ['T-shirt <size>']);

        editor().open('p-kim');
        assert.deepEqual([...document.querySelectorAll('.sheet-person-answers dd')].map((line) => line.textContent), ['M <b>', 'Yes']);
    });

    test('the editor: what is asked first, then what was asked once', async () => {
        const state = asked();
        state.competition.questions.reverse();
        const { editor } = await setup({ state });
        editor().open('p-kim');
        assert.deepEqual([...document.querySelectorAll('.sheet-person-answers dd')].map((line) => line.textContent), ['M <b>', 'Yes']);
    });
}
