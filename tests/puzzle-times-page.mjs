// One puzzle's times in steps (templates/components/PuzzleTimes.html.twig, assets/controllers/times_board_controller.js), the page and
// the server played: 900 rows, the viewer's own at place 600. What happens in the page is the same in both places it runs - a real
// browser (tests/puzzle-times-browser.mjs) and jsdom (tests/native-page-refresh-harness.mjs, scenario "times") - with the real Turbo,
// Stimulus and Live Component library: only they show whether rows a tap brought outlive the list they came for.

export const TOTAL = 900;
const OWN = 600;
const BEFORE = 'leaderboard-row-';

const row = (chart, place) => `<tr class="times-row" id="${BEFORE}${chart}-${place}" style="height:${40 + place * 37 % 30}px"><td class="times-place">${place}</td><td>${chart}</td></tr>`;
const rows = (chart, from, to) => Array.from({ length: Math.max(0, to - from + 1) }, (_, index) => row(chart, from + index)).join('');
const markOf = (chart) => ({ time: '0000aaaa', ranking: '0000bbbb' })[chart];
const hidden = (values) => Object.entries(values).map(([name, value]) => `<input type="hidden" name="${name}" value="${value}">`).join('');

/** What is open: the first `limit` places, and around the own one two on each side with `above` more over them */
const parts = ({ limit, above }) => ({ from: OWN - 2 - above, closed: limit >= OWN - 3 - above });
const form = (chart, window, step, button) => `<form method="get" action="/times-rows" data-turbo-stream>${hidden({ list: markOf(chart), chart, ...window, step })}${button}</form>`;
const gapRow = (chart, window) => `<tr class="lb-gap-row" id="puzzle-times-gap-${markOf(chart)}"><td colspan="2">${form(chart, window, 'down', '<button type="submit" data-tap="down">The next 50</button>')}
    ${form(chart, window, 'up', '<button type="submit" data-tap="up">50 above you</button>')}</td></tr>`;
// _show_more.html.twig: its script gives the focus and keeps the place
const more = (chart, window) => `<div id="puzzle-times-more-${markOf(chart)}" data-controller="show-more" data-action="click->show-more#tapped:capture" data-show-more-list-value="#puzzle-times .times-row" data-show-more-came-value="More is shown" data-show-more-all-came-value="All are shown">${form(chart, window, 'more', '<button type="submit" data-tap="more" data-show-more-target="button">Show 100 more</button>')}
    ${form(chart, window, 'all', '<button type="submit" data-tap="all" data-show-more-target="button">Show all</button>')}</div>`;

let drawings = 0;
const component = (chart) => {
    const window = { limit: 100, above: 0, below: 0 };

    return `<div id="live-times" data-controller="live" data-live-name-value="PuzzleTimes" data-live-url-value="/en/_components/PuzzleTimes" data-live-props-value='{"chart":"${chart}","@checksum":"c"}'>
        <button type="button" data-tap="chart" data-action="live#action" data-live-action-param="changeChartView">The other chart</button>
        <button type="button" data-tap="again" data-action="live#$render">The same again</button><p data-part="chart">${chart}</p><p data-part="drawn">${++drawings}</p>
        <div id="puzzle-times-box" data-times-board-box><table id="puzzle-times" data-controller="times-board" data-times-board-nothing-more-value="Nothing more"><tbody id="puzzle-times-rows-${markOf(chart)}">
            ${rows(chart, 1, 100)}${gapRow(chart, window)}${rows(chart, OWN - 2, OWN + 2)}</tbody></table>${more(chart, window)}<div id="puzzle-times-said-${markOf(chart)}"></div></div>
        <p data-part="after" style="height:900px">What stands after the list</p></div>`;
};

export const page = () => component('time');

/** The component's own render, from the top of its list: the other chart by the action, else the same one */
export const drawnAnew = (path, sent) => {
    const chart = /"chart":"(\w+)"/.exec(sent)[1];

    return component(!path.endsWith('/changeChartView') ? chart : chart === 'time' ? 'ranking' : 'time');
};

/** What PuzzleTimesRowsController answers with */
export const answer = (query) => {
    const chart = query.get('chart');
    const step = query.get('step');
    const window = Object.fromEntries(['limit', 'above', 'below'].map((name) => [name, Number(query.get(name))]));
    const gap = `puzzle-times-gap-${markOf(chart)}`;
    const said = (first) => `<turbo-stream action="update" target="puzzle-times-said-${markOf(chart)}"><template><div hidden data-controller="leaderboard-window" data-leaderboard-window-focus-value="${BEFORE}${chart}-${first}" data-leaderboard-window-announce-value="From ${first}"></div></template></turbo-stream>`;
    const { from } = parts(window);
    let came;

    if (step === 'down') {
        came = `<turbo-stream action="before" target="${gap}"><template>${rows(chart, window.limit + 1, Math.min(window.limit + 50, from - 1))}</template></turbo-stream>${said(window.limit + 1)}`;
        window.limit += 50;
    } else if (step === 'up') {
        const first = Math.max(window.limit + 1, from - 50);
        came = `<turbo-stream action="after" target="${gap}"><template>${rows(chart, first, from - 1)}</template></turbo-stream>${said(first)}`;
        window.above += 50;
    } else if (step === 'all') {
        const last = OWN + 2 + window.below;
        came = `<turbo-stream action="before" target="${gap}"><template>${rows(chart, window.limit + 1, from - 1)}</template></turbo-stream>`
            + `<turbo-stream action="append" target="puzzle-times-rows-${markOf(chart)}"><template>${rows(chart, last + 1, TOTAL)}</template></turbo-stream>`;
        window.limit = TOTAL;
        window.below = TOTAL;
    } else {
        const last = OWN + 2 + window.below;
        came = `<turbo-stream action="append" target="puzzle-times-rows-${markOf(chart)}"><template>${rows(chart, last + 1, Math.min(TOTAL, last + 100))}</template></turbo-stream>`;
        window.below += 100;
    }

    return `<turbo-stream action="replace" target="puzzle-times-more-${markOf(chart)}"><template>${more(chart, window)}</template></turbo-stream>${came}`
        + (parts(window).closed ? `<turbo-stream action="remove" target="${gap}"></turbo-stream>` : `<turbo-stream action="replace" target="${gap}"><template>${gapRow(chart, window)}</template></turbo-stream>`);
};

/** Runs in the page. `server` is what it says: { wait: ms, fails: true } - a real browser's fetch and jsdom's both read it */
export const inThePage = ({ server, laysOut, TOTAL }) => {
    const pause = (time) => new Promise((resolve) => { setTimeout(resolve, time); });
    const button = (name) => document.querySelector(`[data-tap="${name}"]`);
    const listed = () => [...document.querySelectorAll('#puzzle-times .times-row')].map(({ id }) => id.slice('leaderboard-row-'.length));
    const run = (chart, ...spans) => spans.flatMap(([from, to]) => Array.from({ length: to - from + 1 }, (_, index) => `${chart}-${from + index}`));
    const check = (what, is, expected) => {
        const [a, b] = [is, expected].map((value) => JSON.stringify(value));
        if (a !== b) {
            // From the first difference on: the lists are long
            const from = Math.max(0, [...a].findIndex((letter, index) => letter !== b[index]) - 40);
            throw new Error(`${what} (${is?.length}, not ${expected?.length}): …${a.slice(from, from + 200)} instead of …${b.slice(from, from + 200)}`);
        }
    };
    const until = async (what, true_) => {
        for (let i = 0; i < 300; i++) {
            if (true_()) return;
            await pause(10);
        }
        throw new Error(`It never came: ${what}`);
    };
    const tap = async (name) => {
        const before = listed().length;
        button(name).click();
        await until(`rows after "${name}"`, () => listed().length > before);
        await pause(80);
    };
    const drawn = async (chart) => {
        await until(`the chart "${chart}"`, () => document.querySelector('[data-part="chart"]').textContent === chart);
        await pause(80);
    };
    const ready = () => [...document.querySelectorAll('[data-times-board-box] button')].every((one) => !one.disabled && !one.hasAttribute('aria-disabled'));
    const topOf = (id) => Math.round(document.getElementById(`leaderboard-row-${id}`).getBoundingClientRect().top);

    return {
        async itOpensFromBothEnds() {
            let byTurbo = 0;
            document.addEventListener('turbo:before-stream-render', () => { byTurbo++; });
            await tap('down');
            check('from the top', listed(), run('time', [1, 150], [598, 602]));
            check('the focus', document.activeElement.id, 'leaderboard-row-time-101');
            check('the place of what is said came with the rows', document.querySelectorAll('#leaderboard-window-live').length, 1);
            await tap('up');
            check('from the own row', listed(), run('time', [1, 150], [548, 602]));
            check('the focus', document.activeElement.id, 'leaderboard-row-time-548');
            await tap('more');
            check('under the list', listed(), run('time', [1, 150], [548, 702]));
            check('the buttons', ready(), true);
            check('put in by the script, all at once', byTurbo, 0);
        },
        async anotherListStartsFromItsTop() {
            await tap('down');
            await tap('more');

            for (const chart of ['ranking', 'time']) {
                button('chart').click();
                await drawn(chart);
                check(`only the rows of "${chart}"`, listed(), run(chart, [1, 100], [598, 602]));
                check('one row for the gap', document.querySelectorAll('.lb-gap-row').length, 1);
                // The Live library books what a script put in: a row of a list left that still stands there is never let go
                const { externalMutationTracker: book } = document.querySelector('[data-live-name-value="PuzzleTimes"]').__component;
                check('no row of the list left is held', book.getAddedElements().map(({ id }) => id), []);
                await tap('up');
                check('a tap on it', listed(), run(chart, [1, 100], [548, 602]));
            }
        },
        async theSameListDrawnAgainKeepsItsRows() {
            await tap('down');
            const redrawn = () => document.querySelector('[data-part="drawn"]').textContent;

            for (const step of ['more', 'up']) {
                const before = redrawn();
                server.wait = 200;
                button(step).click();
                await pause(20);
                button('again').click();
                await until('the component drawn again', () => redrawn() !== before);
                await pause(400);
                server.wait = 0;
            }

            check('the rows, and those on their way', listed(), run('time', [1, 150], [548, 702]));
            check('one box', document.querySelectorAll('[data-times-board-box]').length, 1);
            button('chart').click();
            await drawn('ranking');
            check('another list', listed(), run('ranking', [1, 100], [598, 602]));
            await tap('down');
        },
        async anAnswerForAListLeftAndOpenedAgainIsGivenUp() {
            server.wait = 1500;
            button('up').click();
            await pause(20);

            for (const chart of ['ranking', 'time']) {
                button('chart').click();
                await drawn(chart);
            }

            await pause(1800);
            check('the list from its top', listed(), run('time', [1, 100], [598, 602]));
            check('the buttons', ready(), true);
        },
        async anAnswerThatComesTooLateHasNoPlace() {
            server.wait = 900;
            const changes = [];
            const watch = new MutationObserver((records) => changes.push(...records
                // The apps' mark goes in once, with the first tap (hold())
                .filter(({ addedNodes }) => !addedNodes[0]?.hasAttribute?.('data-msp-refresh-hold'))
                .map(({ type, attributeName }) => attributeName ?? type)));
            watch.observe(document.querySelector('[data-times-board-box]'), { attributes: true, childList: true, subtree: true });
            button('down').click();
            await pause(50);
            check('the others wait for it', button('more').getAttribute('aria-disabled'), 'true');
            check('for now without a ring', button('down').dataset.bringing, undefined);
            await pause(500);
            check('the ring turns', button('down').dataset.bringing, button('down').querySelector('.lb-reveal-icon') ? 'icon' : 'words');
            // A class, `disabled` or an element put in has Chrome style the whole page anew (_times.scss)
            check('waiting is told by attributes no :has() rule looks at', [...new Set(changes)].filter((name) => !['aria-disabled', 'aria-busy', 'data-bringing'].includes(name)), []);
            watch.disconnect();
            button('chart').click();
            await drawn('ranking');
            await pause(700);
            check('nothing of the other list', listed(), run('ranking', [1, 100], [598, 602]));
            check('the buttons', ready(), true);
            server.wait = 0;
            await tap('down');
            check('and they work', listed(), run('ranking', [1, 150], [598, 602]));
        },
        async withoutAnAnswerTheButtonWorksAgain() {
            server.fails = true;
            button('down').click();
            await pause(300);
            check('nothing came', listed(), run('time', [1, 100], [598, 602]));
            check('the buttons', ready(), true);
            server.fails = false;
            await tap('down');
            check('the next tap', listed().length, 155);
        },
        async twoTapsAtOnceAreOne() {
            server.wait = 100;
            button('down').click();
            button('up').click();
            button('down').click();
            await pause(600);
            check('one of them', listed(), run('time', [1, 150], [598, 602]));
        },
        // What is on the screen stands still: rows come under the last one from the top, and over the first one around the own row
        ...(laysOut ? {
            async nothingJumps() {
                document.getElementById('leaderboard-row-time-100').scrollIntoView({ block: 'center' });
                await pause(100);
                let stood = topOf('time-100');
                await tap('down');
                check('the rows over the gap', topOf('time-100'), stood);
                document.getElementById('leaderboard-row-time-602').scrollIntoView({ block: 'end' });
                await pause(100);
                stood = topOf('time-602');
                await tap('more');
                check('the rows over the button', topOf('time-602'), stood);
            },
            // It fills the gap too, thousands of pixels over whoever pressed it at the end of the list
            async showAllLeavesTheReaderWhereTheyAre() {
                document.getElementById('leaderboard-row-time-602').scrollIntoView({ block: 'center' });
                await pause(100);
                const stood = topOf('time-602');
                await tap('all');
                check('every row', listed(), run('time', [1, TOTAL]));
                check('the last row over the button', topOf('time-602'), stood);
                check('the focus: the first new row under it', document.activeElement.id, 'leaderboard-row-time-603');
                await pause(100);
                check('the browser holds on again', document.documentElement.style.overflowAnchor, '');
            },
            async showAllLeavesWhoeverScrolledOnWhereTheyAre() {
                document.getElementById('leaderboard-row-time-602').scrollIntoView({ block: 'center' });
                await pause(100);
                server.wait = 600;
                button('all').click();
                await pause(100);
                // Up over the gap, the end of the list still in sight
                document.getElementById('leaderboard-row-time-100').scrollIntoView({ block: 'center' });
                await pause(100);
                const stood = topOf('time-100');
                await until('every row', () => listed().length === TOTAL);
                check('the row over the gap', topOf('time-100'), stood);
                await pause(100);
                check('and it stays', topOf('time-100'), stood);
            },
            // The browser holds on to nothing from the tap on. However it ends, it does again
            async itHoldsOnAgainWhateverComes() {
                const holds = () => document.documentElement.style.overflowAnchor !== 'none';
                server.wait = 1500;
                button('more').click();
                check('while it waits', holds(), false);
                await pause(1200);
                check('it still waits', holds(), false);
                await until('the rows', () => listed().length > 105);
                await pause(80);
                check('the rows are there', holds(), true);
                // Two taps, one of them given up: the first one's end is not the second one's
                server.wait = 700;
                button('more').click();
                document.querySelector('[data-tap="more"]').dispatchEvent(new CustomEvent('show-more:again', { bubbles: true }));
                button('all').click();
                await pause(100);
                check('the second tap', holds(), false);
                await until('every row', () => listed().length === TOTAL);
                await pause(80);
                check('after both', holds(), true);
            },
            async itHoldsOnAgainWithoutRows() {
                const holds = () => document.documentElement.style.overflowAnchor !== 'none';
                server.fails = true;
                button('more').click();
                check('while it waits', holds(), false);
                await until('the browser holds on after no answer', holds);
                server.fails = false;
                server.wait = 1000;
                button('more').click();
                button('chart').click();
                await drawn('ranking');
                await until('the browser holds on after another list', holds);
                button('more').click();
                check('it waits', holds(), false);
                document.dispatchEvent(new CustomEvent('turbo:before-render', { detail: {} }));
                check('the page is left', holds(), true);
            },
        } : {}),
    };
};
