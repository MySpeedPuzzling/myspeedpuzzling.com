// The league table part in the browser (assets/league_grid.js, assets/live_swap_choices.js) in jsdom, for
// tests/LeagueGridScriptTest.php: what a visitor did - a tab, an unfolded row, a scrolled grid - stays over a live swap and
// alone never counts as a change. jsdom has no layout, so the widths are given. Prints the observed facts as JSON.

import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const row = (name) => `<li><details data-league-row-fold=""><summary><span data-league-team="">${name}</span></summary></details></li>`;
const part = (names, total) => `<div><input type="radio" name="t" id="t-1" checked=""><input type="radio" name="t" id="t-2">`
    + `<section id="p-1" data-league-table=""><div class="lg-grid-wrap mb-2" data-league-grid="" data-league-latest="7"><table><thead><tr>`
    + `<th data-league-week="7"></th><th data-league-week="8"></th><th class="lg-col-behind"></th><th class="lg-col-total"></th></tr></thead></table></div>`
    + `<ol>${names.map(row).join('')}</ol><details data-league-how=""><summary>How</summary>${total}</details></section></div>`;

const dom = new JSDOM('<!DOCTYPE html><html><body></body></html>', { pretendToBeVisual: true });
const { document } = dom.window;
globalThis.CSS = { escape: (value) => String(value) };
const observers = [];
globalThis.ResizeObserver = class {
    constructor(callback) {
        this.callback = callback;
        observers.push(this);
    }

    observe() {}

    disconnect() {
        this.gone = true;
    }
};

const { watchGrid } = await import('../assets/league_grid.js');
const { carryChoices, keepScroll } = await import('../assets/live_swap_choices.js');

/** A grid 600 px wide, 1000 px of table: week 7 ends at 700, 160 px are pinned on the right */
const layout = (grid, visible = true) => {
    const size = (element, values) => Object.entries(values).forEach(([key, value]) => Object.defineProperty(element, key, { value, configurable: true }));
    size(grid, { clientWidth: visible ? 600 : 0, scrollWidth: visible ? 1000 : 0 });
    size(grid.querySelector('[data-league-week="7"]'), { offsetLeft: 630, offsetWidth: 70 });
    size(grid.querySelector('.lg-col-behind'), { offsetWidth: 84 });
    size(grid.querySelector('.lg-col-total'), { offsetWidth: 76 });
};
const parsed = (html) => {
    const element = document.createElement('div');
    element.innerHTML = html;

    return element;
};

const facts = {};
const page = parsed(part(['Ana', 'Ben'], '1'));
document.body.append(page);
const grid = page.querySelector('[data-league-grid]');

// Its tab is closed: nothing to measure yet; opened: the latest week right before the pinned columns
layout(grid, false);
const letGo = watchGrid(grid);
observers[0].callback();
facts.closed = [grid.scrollLeft, grid.className];
layout(grid);
observers[0].callback();
facts.opened = [grid.scrollLeft, grid.className];

// The visitor scrolls on, unfolds Ben, chooses the second tab
grid.scrollLeft = 400;
grid.scrollTop = 120;
grid.dispatchEvent(new dom.window.Event('scroll'));
facts.atTheEnd = grid.className;
page.querySelectorAll('[data-league-row-fold]')[1].open = true;
page.querySelector('#t-2').checked = true;

// The same table again: no change
const same = parsed(part(['Ana', 'Ben'], '1'));
carryChoices(page, same);
facts.sameIsNoChange = same.innerHTML === page.innerHTML;

// New results, Ben overtook Ana
const next = parsed(part(['Ben', 'Ana'], '2'));
carryChoices(page, next);
facts.newIsAChange = next.innerHTML !== page.innerHTML;
const restore = keepScroll(page);
page.innerHTML = next.innerHTML;
restore();
const fresh = page.querySelector('[data-league-grid]');
layout(fresh);
letGo();
watchGrid(fresh);
observers[1].callback();
facts.afterTheSwap = {
    unfolded: [...page.querySelectorAll('[data-league-row-fold][open] [data-league-team]')].map((name) => name.textContent),
    how: page.querySelector('[data-league-how]').open,
    tab: page.querySelector('input:checked').id,
    scroll: [fresh.scrollLeft, fresh.scrollTop],
};
facts.letGo = observers[0].gone === true;

console.log(JSON.stringify(facts));
process.exit(0);
