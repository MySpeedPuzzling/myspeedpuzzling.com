// The league table part in the browser (assets/league_grid.js, assets/live_swap_choices.js) in jsdom, for
// tests/LeagueGridScriptTest.php: what a visitor did - a tab, an unfolded row, a scrolled grid - stays over a live swap and
// alone never counts as a change. jsdom has no layout, so the widths are given. Prints the observed facts as JSON.

import { createRequire, registerHooks } from 'node:module';
import { readFileSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const row = (name) => `<li><details data-league-row-fold=""><summary><span data-league-team="">${name}</span></summary></details></li>`;
const part = (names, total) => `<div><input type="radio" name="t" id="t-1" checked=""><input type="radio" name="t" id="t-2">`
    + `<section id="p-1" data-league-table=""><div class="lg-grid-wrap mb-2" data-league-grid="" data-league-latest="7"><table><thead><tr>`
    + `<th data-league-week="7"></th><th data-league-week="8"></th><th class="lg-col-behind"></th><th class="lg-col-total"></th></tr></thead><tbody><tr><td class="lg-col-behind"></td></tr></tbody></table></div>`
    + `<ol>${names.map(row).join('')}</ol><details data-league-how=""><summary>How</summary>${total}</details></section></div>`;

const dom = new JSDOM('<!DOCTYPE html><html><body></body></html>', { pretendToBeVisual: true });
const { document } = dom.window;
globalThis.CSS = { escape: (value) => String(value) };
// No stylesheet: "Behind" is pinned unless the grid says it has no room for it - its head is sticky to the top even then
globalThis.getComputedStyle = (element) => ({ position: element.closest('[data-narrow] tbody') ? 'relative' : 'sticky', scrollMarginTop: '100px' });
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

const { latestScroll, watchGrid } = await import('../assets/league_grid.js');
const { carryChoices, keepScroll } = await import('../assets/live_swap_choices.js');

/** Callbacks of the observers still watching */
const measureAll = () => observers.filter((observer) => !observer.gone).forEach((observer) => observer.callback());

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

// The page's own line before the first paint (templates/league/_grid_start.html.twig) scrolls exactly as the script, which
// then leaves the grid alone
const line = readFileSync(new URL('../templates/league/_grid_start.html.twig', import.meta.url), 'utf8').match(/<script[^>]*>(.*)<\/script>/s)[1];
facts.beforeThePaint = [false, true].map((narrow) => {
    const start = parsed(part(['Ana'], '1')).querySelector('[data-league-grid]');
    start.toggleAttribute('data-narrow', narrow);
    layout(start);
    const expected = latestScroll(start);
    new Function('document', line)({ currentScript: { previousElementSibling: start } });
    const classes = start.className;
    const scrolled = start.scrollLeft;
    watchGrid(start);
    measureAll();

    return [scrolled, scrolled === expected, start.scrollLeft === scrolled, classes === start.className];
});

// A grid scrolled in a tab that is closed while new results come in stands there again when its tab is opened; one never
// opened still opens at the latest week
{
    const closed = parsed(part(['Ana'], '1') + part(['Cid'], '1').replaceAll('-1"', '-3"').replaceAll('-2"', '-4"'));
    const [seen, unseen] = closed.querySelectorAll('[data-league-grid]');
    layout(seen);
    layout(unseen, false);
    [seen, unseen].forEach(watchGrid);
    measureAll();
    seen.scrollLeft = 90;
    seen.scrollTop = 40;
    seen.dispatchEvent(new dom.window.Event('scroll'));
    layout(seen, false);
    // What a browser answers for a hidden box
    seen.scrollLeft = 0;
    seen.scrollTop = 0;
    measureAll();
    const putBack = keepScroll(closed);
    closed.innerHTML = String(closed.innerHTML);
    putBack();
    const grids = [...closed.querySelectorAll('[data-league-grid]')];
    grids.forEach((element) => layout(element, false));
    grids.forEach(watchGrid);
    measureAll();
    grids.forEach((element) => layout(element));
    measureAll();
    facts.closedTab = grids.map((element) => [element.scrollLeft, element.scrollTop]);
}

// An open part stays the same part when a block comes before it, and the second of two teams of one name stays the second
{
    const before = parsed(part(['Ana', 'Ana', 'Ben'], '1') + '<section id="p-9" data-league-table=""><details data-league-how="">x</details></section>');
    before.querySelectorAll('[data-league-row-fold]')[1].open = true;
    before.querySelector('[data-league-how]').open = true;
    const after = parsed(part(['Ana', 'Ana', 'Ben'], '1').replace('<details data-league-how', '<details data-league-unplaced="">2 more</details><details data-league-folded="">1 more</details><details data-league-how') + '<section id="p-9" data-league-table=""><details data-league-how="">x</details></section>');
    carryChoices(before, after);
    facts.openParts = {
        rows: [...after.querySelectorAll('[data-league-row-fold]')].map((details) => details.open),
        folded: after.querySelector('[data-league-folded]').open,
        unplaced: after.querySelector('[data-league-unplaced]').open,
        how: [...after.querySelectorAll('[data-league-how]')].map((details) => details.open),
    };
    // The opened "Not ranked" block stays open over the next swap, the one beside it closed
    after.querySelector('[data-league-unplaced]').open = true;
    const later = parsed(after.innerHTML.replace('<details data-league-unplaced="" open="">', '<details data-league-unplaced="">').replace('2 more', '3 more'));
    later.querySelector('[data-league-unplaced]').open = false;
    carryChoices(after, later);
    facts.openBlock = [later.querySelector('[data-league-unplaced]').open, later.querySelector('[data-league-folded]').open];
}

// Another tab over a swap, then back to the first: the attribute's place in the tag is no change
{
    const html = part(['Ana'], '1').replace('checked=""', 'checked="" data-after=""');
    const tabs = parsed(html);
    tabs.querySelector('#t-2').checked = true;
    const other = parsed(html);
    carryChoices(tabs, other);
    tabs.innerHTML = other.innerHTML;
    tabs.querySelector('#t-1').checked = true;
    const again = parsed(html);
    carryChoices(tabs, again);
    facts.tabThereAndBack = [again.innerHTML === tabs.innerHTML, tabs.querySelector('input:checked').id];
}

// "Jump to my row" (league_table_controller.js): my row is in the second tab only - the tab opens, the row scrolls into view
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
registerHooks({
    resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : next(specifier, context)),
});
for (const key of ['window', 'document', 'Element', 'HTMLElement', 'Node', 'MutationObserver', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[key] = key === 'window' ? dom.window : dom.window[key];
}
const { Application } = await import(stimulusUrl);
const { default: LeagueTable } = await import('../assets/controllers/league_table_controller.js');
document.body.innerHTML = `<div data-controller="league-table" data-league-table-player-value="me"><input type="radio" name="j" data-league-tab-input="" checked=""><input type="radio" name="j" data-league-tab-input="">`
    + `<button data-action="league-table#jump"></button><section data-league-table=""><p data-league-players="other"></p></section><section data-league-table=""><p id="mine" data-league-players="partner me"></p></section></div>`;
const tabs = [...document.querySelectorAll('[data-league-tab-input]')];
// No layout in jsdom: a row is visible when its tab is chosen
dom.window.Element.prototype.getClientRects = function () {
    return tabs[[...document.querySelectorAll('[data-league-table]')].indexOf(this.closest('[data-league-table]'))]?.checked ? [{}] : [];
};
const scrolled = [];
dom.window.Element.prototype.scrollIntoView = function (options) {
    scrolled.push([this.id, options.block]);
};
const application = new Application(document.documentElement);
application.register('league-table', LeagueTable);
await application.start();
document.querySelector('button').click();
facts.jump = { tab: tabs.findIndex((tab) => tab.checked), scrolled: [...scrolled] };

// Without a place in a final table: my row is in the folded block of the open tab - it is opened, no other tab
{
    scrolled.length = 0;
    document.body.innerHTML = '<div data-controller="league-table" data-league-table-player-value="me"><input type="radio" name="f" data-league-tab-input="" checked=""><input type="radio" name="f" data-league-tab-input=""><button data-action="league-table#jump"></button>'
        + '<section data-league-table=""><details data-league-unplaced=""><summary>2</summary><ul><li id="folded" data-league-players="me"></li></ul></details></section><section data-league-table=""><p id="elsewhere" data-league-players="me"></p></section></div>';
    tabs.splice(0, tabs.length, ...document.querySelectorAll('[data-league-tab-input]'));
    const rects = dom.window.Element.prototype.getClientRects;
    // What is inside a closed <details> has no box
    dom.window.Element.prototype.getClientRects = function () {
        const block = this.closest('details');

        return block !== null && block !== this && !block.open ? [] : rects.call(this);
    };
    await new Promise((resolve) => setTimeout(resolve, 0));
    document.querySelector('button').click();
    facts.jumpToAFoldedRow = { open: document.querySelector('details').open, tab: tabs.findIndex((tab) => tab.checked), scrolled: [...scrolled] };
    dom.window.Element.prototype.getClientRects = rects;
}

// In a grid: its box goes under the site's header and the row to the middle of what its own header leaves; a short table's
// row too far down for that goes to the middle of the screen
const jumpIn = async ({ boxScrolls, rowTop }) => {
    scrolled.length = 0;
    document.body.innerHTML = '<div data-controller="league-table" data-league-table-player-value="me"><input type="radio" data-league-tab-input="" checked=""><button data-action="league-table#jump"></button>'
        + '<section data-league-table=""><div data-league-grid="" id="box"><table><thead></thead><tbody><tr id="mine" data-league-players="me"><td></td></tr></tbody></table></div></section></div>';
    tabs.splice(0, tabs.length, document.querySelector('input'));
    const size = (element, values) => Object.entries(values).forEach(([key, value]) => Object.defineProperty(element, key, { value, configurable: true }));
    const box = document.getElementById('box');
    size(box, { clientWidth: 600, scrollWidth: 600, clientHeight: boxScrolls ? 500 : 900, scrollHeight: 900 });
    size(box.querySelector('thead'), { offsetHeight: 50 });
    box.getBoundingClientRect = () => ({ top: 200, height: 500 });
    document.getElementById('mine').getBoundingClientRect = () => ({ top: 200 + rowTop, height: 40 });
    box.scrollTo = ({ top }) => scrolled.push(['inside', top]);
    await new Promise((resolve) => setTimeout(resolve, 0));
    document.querySelector('button').click();

    return [...scrolled];
};
facts.jumpInAGrid = {
    // 700 - 50 (the head) - (450 - 40) / 2
    box: await jumpIn({ boxScrolls: true, rowTop: 700 }),
    near: await jumpIn({ boxScrolls: false, rowTop: 300 }),
    far: await jumpIn({ boxScrolls: false, rowTop: 850 }),
};

console.log(JSON.stringify(facts));
process.exit(0);
