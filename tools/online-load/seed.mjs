#!/usr/bin/env node
/**
 * The load test's event on a target (load-test.md §5 step 6 and §5.6), through the internal API's existing endpoints
 * only (docs/features/internal-api.md "Competitions and events", "Online timing") - nothing new on the server:
 *
 *   node seed.mjs create  [--target local|sandbox|production] [--participants 10] [--minutes 15] [--starts-in 60]
 *                         [--camera required|none] [--no-video] [--maintainer <playerId>] [--public]
 *   node seed.mjs cleanup [--target …] [--competition <id>] [--confirm]
 *
 * create: a draft online event "Online load test (made-up)" (a public one with --public, never on production), one
 *   round of `--minutes` starting in `--starts-in` minutes (the organiser starts it by hand), online timing on
 *   (camera required + live video unless told otherwise; results by **review** - a Finished tap never becomes an
 *   official result, so the event can be deleted afterwards), N made-up people "Load Tester 0001…" in that round.
 *   Writes input/roster.json (the round, every personal link - secrets, mode 0600), input/links.csv (the same links for
 *   participants.js) and out/seeded-<target>.json (the ids only, what cleanup may delete). Spectators need the event's
 *   "Allow spectators" turned on by hand (Online timing page → Stage card): the internal API cannot set it.
 * cleanup: prints the exact scope first - the event, its rounds, its people (every one must be a "Load Tester NNNN"),
 *   their stored pictures - and deletes only with --confirm: every participant's online media, then the event (its
 *   rounds, people and links go with it). It refuses an event it did not seed (another id than out/seeded-<target>.json,
 *   another name, not a draft when it was seeded as one).
 *
 * The token comes from the environment by target, never from the command line: local = the stack's own
 * (out/stack-<NAME_PREFIX>/secrets.env), sandbox = SANDBOX_INTERNAL_API_TOKEN, production = INTERNAL_API_TOKEN (and
 * ALLOW_PRODUCTION=yes; Jan's OK in chat first). Locally the stack's address is on the Docker network: run it with
 * node.sh (a node container there). Nothing secret is printed: links and tokens never reach the terminal.
 */

import { chmodSync, existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';
import { redactTokens, resolveTarget } from './lib/target.js';

const DIR = dirname(fileURLToPath(import.meta.url));
const EVENT_NAME = 'Online load test (made-up)';
const PERSON = /^Load Tester \d{4}$/;
const MAX_PER_REQUEST = 1000;

function fail(message) {
    console.error(`seed.mjs: ${redactTokens(message)}`);
    process.exit(1);
}

const { positionals, values: args } = parseArgs({
    allowPositionals: true,
    options: {
        target: { type: 'string', default: process.env.TARGET || 'local' },
        participants: { type: 'string', default: '10' },
        minutes: { type: 'string', default: '15' },
        'starts-in': { type: 'string', default: '60' },
        camera: { type: 'string', default: 'required' },
        'no-video': { type: 'boolean', default: false },
        maintainer: { type: 'string' },
        public: { type: 'boolean', default: false },
        competition: { type: 'string' },
        confirm: { type: 'boolean', default: false },
    },
});

const command = positionals[0];

if (!['create', 'cleanup'].includes(command)) {
    fail('usage: seed.mjs create|cleanup [--target local|sandbox|production] … (see the head of this file)');
}

let site;

try {
    site = resolveTarget({ target: args.target, baseUrl: process.env.BASE_URL, prefix: process.env.NAME_PREFIX, allowProduction: process.env.ALLOW_PRODUCTION, kind: 'setup' });
} catch (e) {
    fail(e.message);
}

function token() {
    if (site.target === 'production') {
        return process.env.INTERNAL_API_TOKEN || fail('INTERNAL_API_TOKEN is not set (production\'s token - from the environment only)');
    }

    if (site.target === 'sandbox') {
        return process.env.SANDBOX_INTERNAL_API_TOKEN || fail('SANDBOX_INTERNAL_API_TOKEN is not set (the sandbox\'s token - never production\'s)');
    }

    const file = join(DIR, 'out', `stack-${process.env.NAME_PREFIX || 'online-load'}`, 'secrets.env');

    if (!existsSync(file)) {
        fail(`no ${file} - bring the local stack up first (local-stack.sh up)`);
    }

    const line = readFileSync(file, 'utf8').split('\n').find((row) => row.startsWith('INTERNAL_API_TOKEN='));

    return line?.slice('INTERNAL_API_TOKEN='.length).trim() || fail('the local stack has no INTERNAL_API_TOKEN (local-stack.sh up again)');
}

const bearer = token();

async function api(method, path, body = undefined) {
    const res = await fetch(`${site.baseUrl}${path}`, {
        method,
        headers: {
            Authorization: `Bearer ${bearer}`,
            Accept: 'application/json',
            'User-Agent': 'msp-online-load/1 (seed)',
            ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
        redirect: 'manual',
    });
    const text = await res.text();
    let data = null;

    try {
        data = text === '' ? null : JSON.parse(text);
    } catch (e) {
        data = null;
    }

    return { status: res.status, data, text };
}

function expect(answer, statuses, what) {
    if (!statuses.includes(answer.status)) {
        fail(`${what}: HTTP ${answer.status} ${answer.text.slice(0, 400)}`);
    }

    return answer.data;
}

function number(text, name, min, max) {
    const value = Number(text);

    if (!Number.isInteger(value) || value < min || value > max) {
        fail(`--${name} must be a whole number from ${min} to ${max}`);
    }

    return value;
}

const statePath = join(DIR, 'out', `seeded-${site.target}.json`);

function writeSecret(path, content) {
    mkdirSync(dirname(path), { recursive: true });
    writeFileSync(path, content, { mode: 0o600 });
    chmodSync(path, 0o600);
}

async function create() {
    const participants = number(args.participants, 'participants', 1, 2000);
    const minutes = number(args.minutes, 'minutes', 1, 240);
    const startsIn = number(args['starts-in'], 'starts-in', 1, 60 * 24 * 14);

    if (!['required', 'none'].includes(args.camera)) {
        fail('--camera is required or none');
    }

    if (args.public && site.target === 'production') {
        fail('--public is never for production: the event stays a draft there (its spectators sign in, WATCH_SIGNED_IN=1)');
    }

    if (existsSync(statePath)) {
        fail(`${statePath} exists - a seeded event is still there; clean it up first (seed.mjs cleanup)`);
    }

    const video = args.camera === 'required' && !args['no-video'];
    const startsAt = new Date(Date.now() + startsIn * 60000);
    const day = startsAt.toISOString().slice(0, 10);

    const competition = expect(await api('POST', '/internal-api/competitions', {
        name: EVENT_NAME,
        isOnline: true,
        dateFrom: day,
        dateTo: day,
        draft: !args.public,
        approve: args.public,
        ...(args.maintainer ? { maintainerIds: [args.maintainer] } : {}),
    }), [201], 'creating the event');
    const competitionId = competition.competitionId;

    if (typeof competitionId !== 'string') {
        fail(`the event's answer carries no competitionId: ${JSON.stringify(competition).slice(0, 300)}`);
    }

    // The ids first: whatever fails from here on, cleanup knows what to delete
    writeSecret(statePath, `${JSON.stringify({ target: site.target, competitionId, roundId: null, draft: !args.public, createdAt: new Date().toISOString() }, null, 2)}\n`);

    const round = expect(await api('POST', `/internal-api/competitions/${competitionId}/rounds`, {
        name: 'Round 1',
        category: 'solo',
        startsAt: startsAt.toISOString().replace(/\.\d{3}Z$/, 'Z'),
        minutesLimit: minutes,
    }), [201], 'creating the round');
    const roundId = round.roundId;

    if (typeof roundId !== 'string') {
        fail(`the round's answer carries no roundId: ${JSON.stringify(round).slice(0, 300)}`);
    }

    writeSecret(statePath, `${JSON.stringify({ target: site.target, competitionId, roundId, draft: !args.public, createdAt: new Date().toISOString() }, null, 2)}\n`);

    const settings = { cameraMode: args.camera, detectionMode: 'off', confirmation: 'review' };
    const turnOn = (body) => api('PUT', `/internal-api/rounds/${roundId}/online-timing`, body);
    let turnedOn = await turnOn({ ...settings, videoEnabled: video, participantsSeeEachOther: true });

    // A server without any live video (the local stack without VIDEO_ENV_FILE) refuses the two video keys, also "off"
    if (!video && turnedOn.status === 422 && turnedOn.text.includes('video_not_configured')) {
        turnedOn = await turnOn(settings);
    }

    const timing = expect(turnedOn, [200, 201], 'turning online timing on');

    if (video && timing.videoAvailable !== true) {
        fail('live video was asked for, but the target has none (REALTIMEKIT_* not set there - locally: VIDEO_ENV_FILE for local-stack.sh up)');
    }

    if (video && timing.onlineTiming?.videoEnabled !== true) {
        fail(`live video did not turn on: ${JSON.stringify(timing.onlineTiming)}`);
    }

    for (let from = 0; from < participants; from += MAX_PER_REQUEST) {
        const people = [];

        for (let i = from; i < Math.min(participants, from + MAX_PER_REQUEST); i++) {
            people.push({ name: `Load Tester ${String(i + 1).padStart(4, '0')}`, country: null });
        }

        expect(await api('POST', `/internal-api/competitions/${competitionId}/participants`, { participants: people, roundIds: [roundId] }), [200, 201], 'adding the people');
    }

    const links = expect(await api('GET', `/internal-api/competitions/${competitionId}/online-links`), [200], 'reading the links');
    const list = (Array.isArray(links) ? links : links.links ?? links.participants ?? [])
        .filter((link) => PERSON.test(link.name ?? ''))
        .sort((a, b) => a.name.localeCompare(b.name));

    if (list.length !== participants) {
        fail(`expected ${participants} personal links, got ${list.length}`);
    }

    const roster = { target: site.target, baseUrl: site.baseUrl, competitionId, roundId, video, camera: args.camera, minutes, startsAt: startsAt.toISOString(), links: list.map(({ participantId, name, url }) => ({ participantId, name, url })) };
    writeSecret(join(DIR, 'input', 'roster.json'), `${JSON.stringify(roster, null, 2)}\n`);
    writeSecret(join(DIR, 'input', 'links.csv'), `name,link\n${list.map((link) => `${link.name},${link.url}`).join('\n')}\n`);

    console.log(`Created on ${site.target}: event ${competitionId} (${args.public ? 'public' : 'draft'}), round ${roundId} (${minutes} min, planned ${startsAt.toISOString()}), ${participants} people, camera ${args.camera}, video ${video ? 'on' : 'off'}, results by review.`);
    console.log(`input/roster.json + input/links.csv written (${list.length} personal links - secrets, not printed); ids in ${statePath}.`);
    // The internal API has no stage settings: spectators ("Watch the stage") need the switch turned on by hand
    console.log(args.camera === 'required' && !video
        ? 'Spectators: none possible - a camera round without live video has no hall, so "Watch the stage" answers 404.'
        : `Spectators: turn on "Allow spectators" by hand (the event's Online timing page, its Stage card, signed in as the maintainer) - until then "Watch the stage" answers 404 to every spectator: ${site.baseUrl}/en/online-competitions/${competitionId}/stage/watch`);
}

async function cleanup() {
    if (!existsSync(statePath)) {
        fail(`nothing seeded on ${site.target} (no ${statePath})`);
    }

    const seeded = JSON.parse(readFileSync(statePath, 'utf8'));
    const competitionId = args.competition ?? seeded.competitionId;

    if (competitionId !== seeded.competitionId || seeded.target !== site.target) {
        fail(`refusing ${competitionId}: only the event seed.mjs created on ${site.target} (${seeded.competitionId}) is cleaned up here`);
    }

    const detail = await api('GET', `/internal-api/competitions/${competitionId}`);

    if (detail.status === 404) {
        console.log(`Event ${competitionId} is gone already on ${site.target} - removing ${statePath}.`);
        rmSync(statePath);

        return;
    }

    const competition = expect(detail, [200], 'reading the event');

    if (competition.name !== EVENT_NAME) {
        fail(`refusing ${competitionId}: its name is not "${EVENT_NAME}"`);
    }

    if (seeded.draft && competition.draft !== true) {
        fail(`refusing ${competitionId}: it was seeded as a draft and is not one any more - look at it by hand`);
    }

    // The people come from the links answer, which needs online timing on (409 otherwise). Without it the scope cannot
    // be read person by person: then only an event without anybody in it goes ahead
    const participantsCount = Number(competition.participantsCount ?? NaN);
    const linksAnswer = await api('GET', `/internal-api/competitions/${competitionId}/online-links`);

    if (linksAnswer.status === 409 && participantsCount !== 0) {
        fail(`refusing ${competitionId}: online timing is off, so its ${Number.isFinite(participantsCount) ? participantsCount : 'unknown number of'} people cannot be checked one by one - look at it by hand`);
    }

    const links = linksAnswer.status === 409 ? [] : expect(linksAnswer, [200], 'reading the people');
    const people = Array.isArray(links) ? links : links.links ?? links.participants ?? [];
    const strangers = people.filter((person) => !PERSON.test(person.name ?? ''));

    if (strangers.length > 0) {
        fail(`refusing ${competitionId}: ${strangers.length} of its people are no "Load Tester NNNN" - look at it by hand`);
    }

    // The links list only people of online rounds: anybody else in the event is outside what was checked
    if (!Number.isFinite(participantsCount) || participantsCount !== people.length) {
        fail(`refusing ${competitionId}: the event has ${Number.isFinite(participantsCount) ? participantsCount : 'an unknown number of'} people, the links answer shows ${people.length} - look at it by hand`);
    }

    let media = 0;
    let bytes = 0;
    const withMedia = [];

    for (const person of people) {
        const summary = expect(await api('GET', `/internal-api/competition-participants/${person.participantId}/online-media`), [200], 'reading the stored pictures');
        media += summary.media ?? 0;
        bytes += summary.bytes ?? 0;

        if ((summary.media ?? 0) > 0) {
            withMedia.push(person.participantId);
        }
    }

    console.log(`Scope on ${site.target} (${site.baseUrl}):`);
    console.log(`  event      ${competitionId} "${competition.name}" (${competition.draft ? 'draft' : 'public'}, status ${competition.status})`);
    console.log(`  rounds     ${(competition.rounds ?? []).map((round) => `${round.roundId} "${round.name}"`).join(', ') || 'none'}`);
    console.log(`  people     ${people.length} of ${participantsCount} in the event (all "Load Tester NNNN"); their personal links die with them`);
    console.log(`  pictures   ${media} stored (${(bytes / 1048576).toFixed(1)} MB) of ${withMedia.length} people - deleted per person first`);

    if (!args.confirm) {
        console.log('Nothing deleted. Run again with --confirm to delete exactly this.');

        return;
    }

    // `complete: false` = some objects stayed (a store failed) - call again, a few times, before the event goes
    for (const participantId of withMedia) {
        let complete = false;

        for (let attempt = 1; attempt <= 5 && !complete; attempt++) {
            const answer = await api('DELETE', `/internal-api/competition-participants/${participantId}/online-media`);
            const body = expect(answer, [200, 204], `deleting the pictures of ${participantId}`);
            complete = answer.status === 204 || body?.complete !== false;

            if (!complete) {
                await new Promise((done) => setTimeout(done, attempt * 2000));
            }
        }

        if (!complete) {
            fail(`the pictures of ${participantId} are not all deleted after 5 tries - the event is kept; run cleanup again later`);
        }
    }

    const deleted = await api('DELETE', `/internal-api/competitions/${competitionId}`);

    if (deleted.status === 409) {
        fail(`the event has results (${deleted.text.slice(0, 200)}) - reset the round in its Round Stopwatch, remove the results, then run cleanup again`);
    }

    expect(deleted, [200, 204], 'deleting the event');

    rmSync(statePath);

    // The links died with the event: the roster of this target goes too
    const rosterPath = join(DIR, 'input', 'roster.json');

    if (existsSync(rosterPath) && JSON.parse(readFileSync(rosterPath, 'utf8')).competitionId === competitionId) {
        rmSync(rosterPath);
        rmSync(join(DIR, 'input', 'links.csv'), { force: true });
    }

    console.log(`Deleted on ${site.target}: the pictures of ${withMedia.length} people, the event ${competitionId} with its rounds and people. ${statePath} and the roster removed.`);
}

await (command === 'create' ? create() : cleanup());
