// assets/participants_sheet/whole_teams.js with the real state and words of the sheet (tests/Controller/WholeTeamOrganiserControllerTest.php):
// {state, texts, asked: {<name>: [changes]}} comes on stdin, printed is what the organiser is asked about each, and what the round says

import { readFileSync } from 'node:fs';
import { changedAnswers } from '../assets/participants_sheet/changed_answers.js';
import { SheetModel } from '../assets/participants_sheet/sheet_model.js';
import { keeperOf } from '../assets/participants_sheet/round/round_common.js';
import { inRound, registrationCounts } from '../assets/participants_sheet/registration_actions.js';
import { freePlaces, inTeams, isWholeTeamRound, wholeTeamQuestion, wholeTeamsTouched } from '../assets/participants_sheet/whole_teams.js';

const { state, texts, asked } = JSON.parse(readFileSync(0, 'utf8'));
const model = new SheetModel(state, { now: () => 0 });

function t(key, params = {}) {
    if (typeof texts[key] !== 'string') {
        throw new Error(`No words for ${key}`);
    }

    return Object.entries(params).reduce((text, [name, value]) => text.replaceAll(`%${name}%`, String(value)), texts[key]);
}

const words = { t, tc: (key, count) => `${key} ${count}` };
const label = (teamId) => model.team(teamId)?.name ?? model.membersOf(teamId).map((person) => person.name).join(', ');
const questions = {};

for (const [name, changes] of Object.entries(asked)) {
    const question = wholeTeamQuestion(model, wholeTeamsTouched(model, changes), { t, label });
    questions[name] = question === null ? null : {
        title: question.title,
        text: question.text,
        answers: question.answers.map(({ answer, words: said, note = null }) => [answer, said, note]),
        next: question.touched[0].next?.id ?? null,
    };
}

process.stdout.write(JSON.stringify({
    questions,
    rounds: Object.fromEntries(model.rounds().map((round) => [round.id, isWholeTeamRound(round) ? {
        counts: inTeams(model, round, registrationCounts(model.people().map((person) => inRound(person, round.id)), round.registrationCapacity ?? null)),
        free: freePlaces(model, round.id),
        teams: model.teamsOf(round.id).map((team) => keeperOf(model, team.id, words)),
    } : null])),
    changed: changedAnswers(model).map(({ person, team, isName }) => [team?.name ?? person.name, isName]),
}));
