// The real Chart.js in jsdom with assets/chart_letters.js, for tests/ChartLettersScriptTest.php: the letters are there
// already, or they come after the chart was made. jsdom has no canvas and no document.fonts, so both are stand-ins.
// Prints the observed facts as JSON.
//
// By hand: node tests/chart-letters-harness.mjs

import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<!DOCTYPE html><html><body><canvas id="chart" width="400" height="300"></canvas></body></html>', { pretendToBeVisual: true });
const { window } = dom;
const { document } = window;

for (const name of ['window', 'document', 'Node', 'HTMLElement', 'HTMLCanvasElement', 'Event', 'MouseEvent', 'navigator']) {
    Object.defineProperty(globalThis, name, { value: window[name], configurable: true, writable: true });
}

const context = new Proxy({}, {
    get: (target, property) => {
        if (property === 'measureText') {
            return (text) => ({ width: String(text).length * 6 });
        }

        return property === 'canvas' ? document.getElementById('chart') : target[property] ?? (() => undefined);
    },
});
window.HTMLCanvasElement.prototype.getContext = () => context;

const { default: Chart } = await import('chart.js/auto');
const { useLettersOfThePage } = await import('../assets/chart_letters.js');
Chart.defaults.animation = false;

const own = Chart.defaults.font.family;
const letters = (chart) => ({ axis: chart.scales.y.options.ticks.font.family ?? chart.options.font.family, tooltip: chart.options.plugins.tooltip.titleFont.family ?? chart.options.font.family });
const draw = () => new Chart(document.getElementById('chart'), {
    type: 'line',
    data: { labels: ['Jan', 'Feb'], datasets: [{ data: [1, 2] }] },
    options: { responsive: false, scales: { y: { ticks: { font: { size: 11 } } } } },
});

// No sheet of the page has arrived: nothing is said about letters
useLettersOfThePage(Chart);
const withoutSheet = Chart.defaults.font.family === own;

document.body.style.fontFamily = 'Rubik, sans-serif';

let arrive;
document.fonts = { check: () => false, load: () => new Promise((resolve) => { arrive = resolve; }) };
useLettersOfThePage(Chart);
const early = draw();
const before = letters(early);
arrive();
await new Promise((resolve) => setTimeout(resolve, 0));
const after = letters(early);
early.destroy();

Chart.defaults.font.family = own;
document.fonts = { check: (font) => font === '12px Rubik, sans-serif' };
useLettersOfThePage(Chart);
const ready = draw();

console.log(JSON.stringify({ own, withoutSheet, before, after, ready: letters(ready) }));
process.exit(0);
