// The real Chart.js in jsdom with assets/chart_reference_captions.js, for tests/ChartReferenceCaptionsScriptTest.php. jsdom has
// no canvas, so the 2D context is a recorder: Chart.js lays the chart out, `fillText` tells where each caption stands.
// Prints per chart where the captions and their lines are and what runs through the words, as JSON.
//
// By hand: node tests/chart-reference-captions-harness.mjs

import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<!DOCTYPE html><html><body><canvas id="chart" width="330" height="132"></canvas></body></html>', { pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'Node', 'HTMLElement', 'HTMLCanvasElement', 'Event', 'MouseEvent', 'navigator']) {
    Object.defineProperty(globalThis, name, { value: window[name], configurable: true, writable: true });
}

const HEIGHT = 13;
const widthOf = (text) => String(text).length * 5.5;
let written = [];
const context = new Proxy({}, {
    get(target, property) {
        if (property === 'measureText') {
            return (text) => ({ width: widthOf(text) });
        }
        if (property === 'fillText') {
            return (text, x, y) => written.push({ text, x, y });
        }
        if (property === 'canvas') {
            return window.document.getElementById('chart');
        }

        return property in target ? target[property] : () => undefined;
    },
    set(target, property, value) {
        target[property] = value;

        return true;
    },
});
window.HTMLCanvasElement.prototype.getContext = () => context;

const { default: Chart } = await import('chart.js/auto');
const { referenceCaptions } = await import('../assets/chart_reference_captions.js');

const look = (times, fastest, median) => {
    written = [];
    const flat = (value, referenceCaption) => ({ data: times.map(() => value), pointRadius: 0, referenceCaption });
    const chart = new Chart(window.document.getElementById('chart'), {
        type: 'line',
        data: {
            labels: times.map((_, index) => `${index + 1} Oct`),
            datasets: [{ data: times, cubicInterpolationMode: 'monotone', tension: 0.4 }, flat(fastest, 'Fastest 00:00:00'), flat(median, 'Median 00:00:00')],
        },
        options: {
            animation: false,
            responsive: false,
            maintainAspectRatio: false,
            scales: { y: { beginAtZero: true, ticks: { stepSize: 1800 } } },
            plugins: { legend: { display: false } },
        },
        plugins: [referenceCaptions],
    });
    const own = chart.getDatasetMeta(0);
    const lines = { Fastest: chart.getDatasetMeta(1).data[0].y, Median: chart.getDatasetMeta(2).data[0].y };
    const captions = written.filter(({ text }) => /^(Fastest|Median)/.test(text)).map(({ text, x, y }) => ({ name: text.split(' ')[0], left: x, right: x + widthOf(text), top: y - 2, bottom: y - 2 + HEIGHT }));
    const facts = {};

    for (const caption of captions) {
        const through = [];

        for (let x = Math.ceil(caption.left); x <= caption.right; x += 1) {
            const { y } = own.dataset.interpolate({ x }, 'x');

            if (y >= caption.top && y <= caption.bottom) {
                through.push('times');
                break;
            }
        }

        for (const [name, y] of Object.entries(lines)) {
            if (y >= caption.top && y <= caption.bottom) {
                through.push(name);
            }
        }

        if (captions.some((other) => other !== caption && other.left < caption.right && caption.left < other.right && other.top < caption.bottom && caption.top < other.bottom)) {
            through.push('caption');
        }

        facts[caption.name] = {
            through,
            side: caption.bottom <= lines[caption.name] ? 'above' : 'below',
            away: Math.round(caption.bottom <= lines[caption.name] ? lines[caption.name] - caption.bottom : caption.top - lines[caption.name]),
            left: Math.round(caption.left - chart.chartArea.left),
        };
    }

    chart.destroy();

    return facts;
};

process.stdout.write(JSON.stringify({
    clear: look([5400, 5000, 5200], 1500, 3300),
    dip: look([2200, 1900, 1700, 2400], 1350, 1850),
    waves: look([3000, 4200, 2900, 4100, 3000, 4300], 2500, 3600),
    aroundTheMedian: look([3300, 3700, 3350, 3650, 3400, 3600, 3500, 3550], 3200, 3500),
    linesClose: look([2600, 2500, 2400], 1800, 1900),
    oneLine: look([2600, 2500, 2400], 1900, 1900),
}));
