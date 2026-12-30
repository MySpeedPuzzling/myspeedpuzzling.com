// Runs the results desk's pure helpers (assets/official_results_qualification.js,
// assets/official_results_pending_changes.js and assets/official_results_desk_moment.js) for the cases tests/OfficialResultsDeskHelpersTest.php hands over on
// stdin, and prints one result per case as JSON.

import { readFileSync } from 'node:fs';
import { bestOfEachCountry, overallForRound, prefillFromStep, qualificationDiff, seatAdvanced, topN } from '../assets/official_results_qualification.js';
import { PendingChanges, keepMineInEditor, openEditor, saveEditor, savedMeanwhile } from '../assets/official_results_pending_changes.js';
import { formatDeskMoment } from '../assets/official_results_desk_moment.js';
import { heldRefs, missingAtPublish, revealScope } from '../assets/official_results_desk_publish.js';

const cases = JSON.parse(readFileSync(0, 'utf8'));

function runPending(steps) {
    const pending = new PendingChanges();
    let counter = 0;
    const newId = () => `c${++counter}`;
    let lastTaken = [];
    let editor = null;
    const output = [];

    for (const step of steps) {
        switch (step.op) {
            case 'set':
                pending.set(step.ref, step.field, step.to, step.server, step.group ?? null, step.adopt === true);
                break;
            case 'take': {
                const taken = pending.take(newId, step.limit ?? 500);
                // `settle` answers the last request that sent something
                lastTaken = taken.length > 0 ? taken : lastTaken;
                output.push({ taken });
                break;
            }
            case 'settle':
                pending.settle({ clientChangeId: lastTaken[step.index].clientChangeId, status: step.status, reason: step.reason ?? null, current: step.current ?? null, message: step.message ?? null, enteredBy: step.enteredBy ?? null });
                break;
            case 'retryInFlight':
                pending.retryInFlight();
                break;
            case 'failInFlight':
                pending.failInFlight(step.message);
                break;
            case 'keepMine':
                pending.keepMine(step.ref, step.field);
                break;
            case 'discard':
                pending.discard(step.ref, step.field);
                break;
            case 'retry':
                pending.retry(step.ref, step.field);
                break;
            // An inline editor of the desk (results_desk_controller.js): opened, a live update, saved
            case 'openEditor':
                editor = openEditor(pending, step.ref, step.field, step.server);
                output.push({ seen: editor.seen });
                break;
            case 'meanwhile':
                output.push({ meanwhile: savedMeanwhile(pending, editor, { value: step.server, enteredBy: step.enteredBy ?? null }) });
                break;
            case 'keepMineInEditor':
                editor = keepMineInEditor(pending, editor, step.server);
                break;
            case 'saveEditor':
                saveEditor(pending, step.adopt === true ? { ...editor, adopt: true } : editor, step.to);
                editor = null;
                break;
            case 'snapshot':
                output.push({
                    cells: pending.list().map((cell) => ({ ref: cell.ref, field: cell.field, base: cell.base, to: cell.to, status: cell.status, conflict: cell.conflict, message: cell.message })),
                    shown: step.shown ? pending.value(step.shown.ref, step.shown.field, step.shown.server) : undefined,
                    counts: pending.counts(),
                });
                break;
            default:
                throw new Error(`Unknown step ${step.op}`);
        }
    }

    return output;
}

// {"fn": "suite", "name": "puzzles"} runs tests/official-results-desk/<name>.mjs (node:assert tests) and answers
// {"suite", "passed", "failures": [{"name", "message"}]}
async function runSuite(name) {
    if (!['puzzles'].includes(name)) {
        throw new Error(`Unknown suite ${name}`);
    }

    const tests = [];
    (await import(`./official-results-desk/${name}.mjs`)).default((testName, fn) => tests.push({ name: testName, fn }));
    const failures = [];
    let passed = 0;

    for (const { name: testName, fn } of tests) {
        try {
            await fn();
            passed++;
        } catch (error) {
            failures.push({ name: testName, message: String(error?.stack ?? error).split('\n').slice(0, 6).join('\n') });
        }
    }

    return { suite: name, passed, failures };
}

const suites = new Map();
for (const testCase of cases) {
    if (testCase.fn === 'suite') {
        suites.set(testCase.name, await runSuite(testCase.name));
    }
}

process.stdout.write(JSON.stringify(cases.map((testCase) => {
    switch (testCase.fn) {
        case 'topN':
            return topN(testCase.entries, testCase.count);
        case 'bestOfEachCountry':
            return bestOfEachCountry(testCase.entries, testCase.perCountry);
        case 'qualificationDiff':
            return qualificationDiff(testCase.entries, testCase.selected, testCase.keepOthers);
        case 'seatAdvanced':
            return seatAdvanced(testCase.targetEntries, testCase.refs, testCase.slowestFirst ?? false);
        case 'overallForRound':
            return overallForRound(testCase.answer, testCase.entries);
        case 'prefillFromStep':
            return prefillFromStep(testCase.step, testCase.rounds);
        case 'pending':
            return runPending(testCase.steps);
        case 'formatDeskMoment':
            return formatDeskMoment(testCase.iso, { now: new Date(testCase.now), zone: testCase.zone, locale: testCase.locale, roundStartsAt: testCase.roundStartsAt ?? null });
        case 'missingAtPublish': {
            const { missing, held, unchecked } = missingAtPublish(testCase.entries, heldRefs(testCase.held), heldRefs(testCase.unchecked));

            return { missing: missing.map((entry) => entry.ref), held, unchecked: unchecked.map((entry) => entry.ref) };
        }
        case 'revealScope':
            return revealScope(testCase.puzzle);
        case 'suite':
            return suites.get(testCase.name);
        default:
            throw new Error(`Unknown case ${testCase.fn}`);
    }
})));
