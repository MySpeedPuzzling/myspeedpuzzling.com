// "Ask 6 people by e-mail" (assets/participants_sheet/ask_for_answers.js): the button of the People tab, the window with who gets it and
// who does not, that it sends to the people it shows, and what stands there afterwards.
import assert from 'node:assert/strict';
import { askedFact, askedOf, peopleToAsk } from '../../assets/participants_sheet/ask_for_answers.js';
import { smallState } from '../participants-sheet-core/fixture.mjs';
import { setup } from './view.mjs';

const EMAIL = { subject: 'Open <1>', title: 'x', introHtml: 'For <strong>Open &lt;1&gt;</strong>', questions: ['T-shirt <size>?'], untilHtml: '', button: 'Answer', reply: 'There' };

function state(reminders = {}) {
    const base = smallState();
    base.competition = { ...base.competition, registrationManaged: true, questions: [{ id: 'q1', label: 'T-shirt <size>' }, { id: 'q2', label: 'Pairs: who?' }] };
    base.people = base.people.map((row) => ({ ...row, answers: { q1: { state: 'not_answered' }, q2: { state: 'not_known_yet' } } }));

    return {
        ...base,
        answerReminders: {
            ask: { 'p-kim': ['q1', 'q2'], 'p-pat': ['q1'], 'p-gone': ['q1'] },
            askedRecently: [],
            askYourself: [],
            askedAt: {},
            labels: { q1: 'T-shirt <size>', q2: 'Partner for <Pairs>' },
            languages: { en: 1, de: 1 },
            lastDay: '8 January 2027',
            somebodyLeftSomeEmpty: false,
            email: EMAIL,
            ...reminders,
        },
    };
}

const text = (element) => element.textContent.replace(/\s+/g, ' ').trim();
const button = () => document.querySelector('[data-ask-for-answers]');
const dialog = () => document.querySelector('.sheet-ask-dialog');
const settled = () => new Promise((resolve) => setTimeout(resolve, 5));

function server(answer, status = 200) {
    const sent = [];
    globalThis.fetch = async (url, options = {}) => {
        sent.push([url, JSON.parse(options.body)]);

        return new Response(JSON.stringify(answer), { status, headers: { 'Content-Type': 'application/json' } });
    };

    return sent;
}

export default function (test) {
    test('whoever is gone or was answered for a moment ago is not asked', async () => {
        const { model } = await setup({ state: state() });
        assert.deepEqual(peopleToAsk(model).map(({ person, questions }) => [person.id, questions]), [['p-kim', ['T-shirt <size>', 'Partner for <Pairs>']], ['p-pat', ['T-shirt <size>']]]);

        const typed = state();
        typed.people = typed.people.map((row) => (row.id === 'p-pat' ? { ...row, answers: { q1: { state: 'answered', text: 'M' } } } : row));
        assert.deepEqual(peopleToAsk((await setup({ state: typed })).model).map(({ person }) => person.id), ['p-kim']);
    });

    for (const phone of [false, true]) {
        test(`the window says who gets it and sends to them${phone ? ' - on a phone' : ''}`, async () => {
            const { context } = await setup({ state: state({ askedRecently: ['p-jo'], somebodyLeftSomeEmpty: true }), phone });
            context.urls = { ...context.urls, askForAnswers: '/ask' };
            const said = [];
            context.notify = (words) => said.push(words);
            let read = 0;
            context.queue = { ...context.queue, refetch: async () => { read += 1; } };
            assert.match(button().textContent, /ask_button/);
            button().click();

            const people = [...dialog().querySelectorAll('[data-ask-people] li')].map(text);
            assert.equal(people.length, 2);
            assert.match(people[0], /^Kim Example T-shirt <size> · Partner for <Pairs>$/);
            assert.match(text(dialog()), /ask_out ask_recently.*ask_left_empty/);
            assert.doesNotMatch(text(dialog()), /ask_yourself/);

            // The e-mail is behind its line, and its button is a picture of one
            const fold = dialog().querySelector('details');
            assert.equal(fold.open, false);
            assert.match(text(fold), /Open <1> For Open <1> T-shirt <size>\? Answer There$/);
            assert.equal(fold.querySelector('a, button, [tabindex]'), null);
            assert.match(text(fold), /ask_example .*ask_languages/);
            assert.doesNotMatch(text(fold), /ask_own_questions/);

            const sent = server({ sent: 2 });
            dialog().querySelector('[data-ask-send]').click();
            await settled();
            assert.deepEqual(sent, [['/ask', { participants: ['p-kim', 'p-pat'] }]]);
            assert.equal(dialog(), null);
            assert.equal(read, 1);
            assert.equal(said.length, 1);
            assert.match(said[0], /ask_sent/);
        });
    }

    for (const phone of [false, true]) {
        test(`after sending the state changes nobody's row, the button goes all the same${phone ? ' - on a phone' : ''}`, async () => {
            const { model, queue } = await setup({ state: state(), phone });
            const after = state({ ask: {}, email: null, askedRecently: ['p-kim', 'p-pat'], askedAt: { 'p-kim': '2026-12-31T09:00:00+00:00', 'p-pat': '2026-12-31T09:00:00+00:00' } });
            assert.notEqual(button(), null);
            model.replaceState(after);
            queue.emit({ type: 'state', state: after, kind: 'ok' });
            assert.equal(button(), null);
            assert.match(text(document.querySelector('[data-counters]')), /ask_fact/);
        });
    }

    test('when it could not be sent the window stays and says so', async () => {
        const { context } = await setup({ state: state() });
        context.urls = { ...context.urls, askForAnswers: '/ask' };

        for (const [answer, status, words] of [[{ error: 'not_available', message: 'Too late.' }, 409, /^Too late\.$/], [{}, 500, /ask_failed/]]) {
            server(answer, status);
            button().click();
            dialog().querySelector('[data-ask-send]').click();
            await settled();
            const error = dialog().querySelector('[data-ask-error]');
            assert.equal(error.hidden, false);
            assert.match(error.textContent, words);
            assert.equal(dialog().querySelector('[data-ask-send]').disabled, false);
            dialog().querySelector('[data-ask-close]').click();
            assert.equal(dialog(), null);
        }
    });

    test('nobody to ask: no button, only when somebody was asked', async () => {
        const { model } = await setup({ state: state({ ask: {}, email: null, askedAt: { 'p-kim': '2026-12-31T09:00:00+00:00', 'p-pat': '2026-12-20T09:00:00+00:00', 'p-gone': '2027-01-02T09:00:00+00:00' } }) });
        assert.equal(button(), null);
        const say = (key, params = {}) => `${key} ${params.count ?? ''} ${params.date}`;
        assert.equal(askedFact(model, say, 'en'), 'ask_fact 1 31\u00a0Dec');
        assert.equal(askedOf(model, 'p-pat', say, 'en'), 'ask_person  20\u00a0Dec\u00a02026');
        assert.equal(askedOf(model, 'p-jo', say, 'en'), null);
        assert.match(text(document.querySelector('[data-counters]')), /ask_fact/);
    });

    test('a long list starts with the first five', async () => {
        const long = state();
        const ids = Array.from({ length: 23 }, (_, index) => `p-x${index}`);
        long.people = [...long.people, ...ids.map((id) => ({ ...long.people[0], id, name: `Person ${id}`, player: null }))];
        long.answerReminders.ask = Object.fromEntries(ids.map((id) => [id, ['q1']]));
        await setup({ state: long });
        button().click();
        assert.equal(dialog().querySelectorAll('[data-ask-people] li').length, 5);
        dialog().querySelector('[data-ask-all]').click();
        assert.equal(dialog().querySelectorAll('[data-ask-people] li').length, 23);
        assert.equal(document.activeElement, dialog().querySelectorAll('[data-ask-people] li')[5]);
        dialog().querySelector('[data-ask-close]').click();
    });

    test('an event without questions, or whose answers are closed, has none of it', async () => {
        await setup({ state: smallState() });
        assert.equal(button(), null);
    });
}
