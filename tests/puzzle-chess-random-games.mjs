// Random games of puzzle chess and what assets/puzzle_chess/game.js says about them, a line of JSON each, for
// tests/Value/PuzzleChessStandingTest.php. The same ones every time. Most are played by the rules, some have one tap that is not.

import { standingOf } from '../assets/puzzle_chess/game.js';

let seed = 20270101;
const random = () => (seed = (seed * 48271) % 2147483647) / 2147483647;
const below = (number) => Math.floor(random() * number);
const oneOf = (things) => things[below(things.length)];

function byTheRules(standing) {
    const limit = standing.turn === null ? null : standing.limits[standing.turn];
    const left = limit === null ? Infinity : limit - standing.used[standing.turn];
    const tookMs = below(40000);

    switch (standing.state) {
        case 'ready': return { type: 'start', side: below(2) };
        case 'out': return random() < .5 ? { type: 'nolimit' } : null;
        case 'running':
            if (tookMs >= left) return { type: 'out', tookMs: left };
            return random() < .7 ? { type: 'turn', side: standing.turn, tookMs } : { type: 'pause', tookMs };
        default: {
            const chance = random();
            if (chance < .45 && standing.lastTurn !== null) return { type: 'back', of: standing.lastTurn };
            return { type: chance > .85 ? 'finish' : 'go' };
        }
    }
}

const anything = () => oneOf([
    { type: 'start', side: below(3) }, { type: 'turn', side: below(3), tookMs: below(400000) - 1000 }, { type: 'pause', tookMs: below(400000) - 1000 }, { type: 'go' },
    { type: 'back', of: below(30) }, { type: 'finish' }, { type: 'out', tookMs: below(3) * 60000 }, { type: 'nolimit' }, { type: 'drop' }, { type: 'alone', by: below(2) },
]);

for (let game = 0; game < 600; game++) {
    const limits = [oneOf([null, 60000, 300000]), oneOf([null, 60000, 300000])];
    const entries = [];
    const taps = 5 + below(40);

    while (entries.length < taps) {
        const standing = standingOf({ limits, entries });
        let entry = standing === null || random() < .006 ? anything() : byTheRules(standing);
        if (entry === null) break;
        // Not every turn can be taken back: the time since may be over the limit
        if (entry.type === 'back' && random() < .9 && standingOf({ limits, entries: [...entries, { step: entries.length, ...entry }] }) === null) entry = { type: 'go' };
        entries.push({ step: entries.length, by: null, atMs: 1767190000000 + entries.length, ...entry });

        if (standing === null || ['finished', 'dropped'].includes(standing.state)) break;
    }

    console.log(JSON.stringify({ limits, entries, standing: standingOf({ limits, entries }) }));
}
