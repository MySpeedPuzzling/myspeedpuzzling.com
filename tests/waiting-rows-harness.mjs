// What an open list shows while its entries are on their way (assets/waiting_rows.js), with the real Tom Select in jsdom on a
// virtual clock, for tests/WaitingRowsScriptTest.php. Faked: the server (`answers`: per question, when it answers and what) and
// the live region's reader. One JSON object with what was seen in every scenario is printed.
//
// By hand: node tests/waiting-rows-harness.mjs

import { createRequire } from 'node:module';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const clock = createVirtualClock();
installVirtualClock(clock);

let window = null;
let TomSelect = null;
const never = null;

function page(asBefore = false) {
    clock.reset();
    window = new JSDOM(`<!doctype html><html><body class="${asBefore ? 'links-as-before' : ''}"><div id="toast-container" data-working-text="Loading" data-slow-text="Slow" data-again-text="Again" data-lost-view="Not loaded"></div><input id="field"></body></html>`, { pretendToBeVisual: true }).window;
    installVirtualClock(clock, [window]);

    for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
    }
    globalThis.getComputedStyle = window.getComputedStyle.bind(window);
    delete require.cache[require.resolve('tom-select')];
    TomSelect = require('tom-select');
}

page();
const { fetchFirstRows, showWaitingRows, sayNotLoaded } = await import('../assets/waiting_rows.js');
const { realMatchesFirst } = await import('../assets/tom_select_create_option.js');

const found = (...names) => names.map((name) => ({ value: name, text: name }));

// `answers`: { query: [[ms, options | undefined], …] }, one entry per time it is asked; null = never
function picker({ answers = {}, whole = false, replaces = false, create = true, options = [], again = null } = {}) {
    const asked = [];
    const settings = {
        create, maxItems: 1, valueField: 'value', labelField: 'text', searchField: ['text'], options,
        refreshThrottle: 0, loadThrottle: null, shouldLoad: (query) => query.length > 1,
        ...(again === null ? {
            load: (query, callback) => {
                asked.push(query);
                const answer = answers[query]?.shift() ?? never;
                if (answer !== never) { setTimeout(() => callback(answer[1]), answer[0]); }
            },
        } : {}),
        render: { no_results: () => '<div class="no-results">Nothing found</div>' },
    };
    showWaitingRows(settings, { kind: 'brand', whole, replaces, again });
    const tom = new TomSelect(window.document.getElementById('field'), settings);
    realMatchesFirst(tom);

    return { tom, asked };
}

const type = (tom, text) => {
    tom.control_input.value = text;
    tom.onInput(new window.Event('input'));
};

const seen = (tom) => {
    const { dropdown, dropdown_content: content } = tom;
    const isQuiet = dropdown.classList.contains('ts-waits-quiet');
    const names = Array.from(content.children).flatMap((row) => {
        if (row.classList.contains('ts-waiting')) {
            return [...Array.from(row.querySelectorAll('.ts-waiting__row')).map(() => 'grey'), ...Array.from(row.querySelectorAll('.ts-waiting__late')).map((late) => late.textContent)];
        }
        if (row.classList.contains('create')) {
            return dropdown.classList.contains('ts-waits-empty') ? [] : ['add'];
        }

        return [row.classList.contains('spinner') ? 'wheel' : row.textContent];
    });

    return {
        rows: tom.isOpen && !isQuiet ? names : null,
        faded: dropdown.classList.contains('ts-waits-over'),
        line: dropdown.querySelector('.ts-list-late')?.textContent ?? null,
        said: window.document.getElementById('leaderboard-window-live')?.textContent ?? null,
    };
};

const press = (tom) => tom.dropdown.querySelector('.ts-list-late button, .ts-waiting__late button').click();
const wait = (ms) => clock.advance(ms);
const facts = {};

const scenario = async (name, run, asBefore = false) => {
    page(asBefore);
    facts[name] = await run();
};

await scenario('firstSearch', async () => {
    const { tom } = picker({ answers: { ra: [[3000, found('Raven')]] } });
    tom.focus();
    type(tom, 'ra');
    const out = [seen(tom)];
    await wait(900); out.push(seen(tom));
    await wait(300); out.push(seen(tom));
    await wait(2000); out.push(seen(tom));

    return out;
});

await scenario('typedOnDuringTheWait', async () => {
    const { tom } = picker();
    tom.focus();
    const out = [];
    for (const text of ['ra', 'rav', 'rave']) { type(tom, text); await wait(400); out.push(seen(tom).rows); }

    return out;
});

await scenario('nextSearch', async () => {
    const { tom } = picker({ answers: { ra: [[10, found('Raven')]], rav: [[12000, found('Raven', 'Ravel')]] } });
    tom.focus();
    type(tom, 'ra'); await wait(50);
    type(tom, 'rav');
    const out = [seen(tom)];
    await wait(1200); out.push(seen(tom));
    await wait(9000); out.push(seen(tom));
    await wait(2000); out.push(seen(tom));

    return out;
});

await scenario('neverAnswered', async () => {
    const { tom, asked } = picker({ answers: { ra: [never, [500, found('Raven')]] } });
    tom.focus();
    type(tom, 'ra');
    await wait(10200);
    const out = [seen(tom)];
    press(tom); out.push(seen(tom));
    await wait(600); out.push(seen(tom));

    return { out, asked, loading: tom.loading };
});

await scenario('failed', async () => {
    const { tom, asked } = picker({ answers: { ra: [[100, undefined], [500, []]] } });
    tom.focus();
    type(tom, 'ra');
    await wait(300);
    const out = [seen(tom)];
    press(tom); out.push(seen(tom));
    await wait(700); out.push(seen(tom));

    return { out, asked };
});

await scenario('failedWithoutAdding', async () => {
    const { tom } = picker({ create: false, answers: { ra: [[100, undefined]], rav: [[100, []]] } });
    tom.focus();
    type(tom, 'ra');
    await wait(300);
    const out = [seen(tom)];
    type(tom, 'rav');
    await wait(300); out.push(seen(tom));

    return out;
});

// The answer to what is typed is here: nobody waits for the older one, and it takes nothing away when it comes
await scenario('olderAnswerLast', async () => {
    const { tom } = picker({ replaces: true, create: false, answers: { ra: [[5000, found('Raven')]], rav: [[100, found('Ravel')]] } });
    tom.focus();
    type(tom, 'ra');
    type(tom, 'rav');
    await wait(300);
    const out = [seen(tom), tom.loading];
    await wait(6000);
    out.push(Object.keys(tom.options), seen(tom).rows);

    return out;
});

// Asked twice, both answer
await scenario('bothAnswersCome', async () => {
    const { tom } = picker({ replaces: true, create: false, answers: { ra: [[15000, found('Raven')], [8000, found('Raven')]] } });
    tom.focus();
    type(tom, 'ra');
    await wait(10500);
    press(tom);
    await wait(5000);
    const out = [seen(tom).rows, tom.loading];
    await wait(5000);
    out.push(seen(tom).rows, tom.loading);

    return out;
});

await scenario('wholeList', async () => {
    let calls = 0;
    const { tom } = picker({ whole: true, options: found('Chosen'), again: () => { calls++; tom.loading = 1; } });
    tom.loading = 1;
    tom.focus();
    await wait(20);
    const out = [seen(tom)];
    await wait(1100); out.push(seen(tom));
    type(tom, 'new'); out.push(seen(tom));
    type(tom, ''); await wait(9200); out.push(seen(tom));
    press(tom); out.push(seen(tom));

    return { out, calls };
});

await scenario('wholeListNotLoaded', async () => {
    let calls = 0;
    const { tom } = picker({ whole: true, again: () => {} });
    const again = () => { calls++; tom.loading = 1; };
    tom.loading = 1;
    tom.focus();
    await wait(1100);
    tom.loading = 0;
    sayNotLoaded(tom, again);
    tom.refreshOptions(false);
    const out = [seen(tom)];
    type(tom, 'new'); out.push(seen(tom));
    press(tom); out.push(seen(tom));

    return { out, calls };
});

// The people offered first: on their way for ever, asked again, failed; a search by typing works meanwhile
await scenario('firstRows', async () => {
    const { tom } = picker({ create: false, answers: { ra: [[200, found('Raven')]] } });
    const answers = [never, [300, 'lost'], [300, found('Anna')]];
    fetchFirstRows(tom, () => new Promise((resolve, reject) => {
        const answer = answers.shift();
        if (answer !== never) { setTimeout(() => (answer[1] === 'lost' ? reject(new Error('lost')) : resolve(answer[1])), answer[0]); }
    }), (people) => people.forEach((person) => tom.addOption(person)));
    tom.focus();
    await wait(20);
    const out = [seen(tom)];
    await wait(1100); out.push(seen(tom));
    type(tom, 'ra'); await wait(300); out.push(seen(tom));
    tom.clearOptions(); type(tom, ''); await wait(10200); out.push(seen(tom));
    // A search nobody waits for any more
    type(tom, 'never'); await wait(200); type(tom, ''); await wait(20); out.push(seen(tom));
    // One is still on its way: a failure of the second does not count yet
    press(tom); out.push(seen(tom)); await wait(400); out.push(seen(tom));
    await wait(10000); press(tom); await wait(400); out.push(seen(tom));

    return out;
});

await scenario('firstRowsFailed', async () => {
    const { tom } = picker({ create: false });
    const answers = [Promise.reject(new Error('lost')), Promise.resolve(found('Anna'))];
    const again = [];
    fetchFirstRows(tom, (isAgain) => { again.push(isAgain); return answers.shift(); }, (people) => people.forEach((person) => tom.addOption(person)));
    tom.focus();
    await wait(50);
    const out = [seen(tom)];
    press(tom); await wait(50); out.push(seen(tom));

    return { out, again };
});

// The list could not be had, and a search beside it finds nothing: that says nothing about the list
await scenario('searchBesideALostList', async () => {
    let calls = 0;
    const { tom } = picker({ create: false, answers: { qq: [[200, []]] } });
    sayNotLoaded(tom, () => { calls++; });
    tom.focus();
    await wait(20);
    const out = [seen(tom)];
    type(tom, 'qq'); await wait(300); out.push(seen(tom));
    press(tom);

    return { out, calls };
});

await scenario('asBefore', async () => {
    const { tom } = picker({ create: false });
    tom.focus();
    type(tom, 'ra');

    return seen(tom).rows;
}, true);

process.stdout.write(JSON.stringify(facts));
process.exit(0);
