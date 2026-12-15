// The real Chart.js (chart.js/auto, as ux-chartjs and our controllers load it) in jsdom with assets/chart_tooltip_dismiss.js,
// for tests/ChartTooltipDismissScriptTest.php: a tapped point shows its tooltip, a finger down outside the chart (a tap or
// the start of a scroll - only `pointerdown`, no made-up mouse events) closes it, a tap on the chart keeps it. jsdom has no canvas, so the 2D context is a recorder that draws nothing - Chart.js still lays
// the chart out, finds the tapped point and keeps its tooltip state.
// Prints the observed facts as JSON.
//
// By hand: node tests/chart-tooltip-dismiss-harness.mjs

import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<!DOCTYPE html><html><body><p id="text">Up means faster.</p>'
    + '<div style="width:400px;height:300px"><canvas id="chart" width="400" height="300"></canvas></div></body></html>', {
    url: 'https://msp.test/en/insights',
    pretendToBeVisual: true,
});
const { window } = dom;

for (const name of ['window', 'document', 'Node', 'HTMLElement', 'HTMLCanvasElement', 'Event', 'MouseEvent', 'navigator']) {
    Object.defineProperty(globalThis, name, { value: window[name], configurable: true, writable: true });
}

// A 2D context that accepts every call: Chart.js measures text, so measureText answers a width
const context = new Proxy({}, {
    get(target, property) {
        if (property === 'measureText') {
            return (text) => ({ width: String(text).length * 6 });
        }
        if (property === 'canvas') {
            return window.document.getElementById('chart');
        }
        if (property in target) {
            return target[property];
        }

        return () => undefined;
    },
    set(target, property, value) {
        target[property] = value;

        return true;
    },
});
window.HTMLCanvasElement.prototype.getContext = function () {
    return context;
};

const canvas = window.document.getElementById('chart');
canvas.getBoundingClientRect = () => ({ left: 0, top: 0, right: 400, bottom: 300, width: 400, height: 300, x: 0, y: 0 });

const { default: Chart } = await import('chart.js/auto');
const { installChartTooltipDismiss } = await import('../assets/chart_tooltip_dismiss.js');

Chart.defaults.animation = false;
installChartTooltipDismiss(window.document, Chart);
// A second install (another chart's chartjs:init) adds no second listener
installChartTooltipDismiss(window.document, Chart);

const chart = new Chart(canvas, {
    type: 'line',
    data: { labels: ['Dec 24', 'Apr 25', 'Aug 25', 'Dec 25'], datasets: [{ label: 'Median', data: [-17, 5, 20, 28] }] },
    options: { responsive: false, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false } },
});

const tooltipShown = () => (chart.tooltip.getActiveElements() ?? []).length > 0;
let updates = 0;
const update = chart.update.bind(chart);
chart.update = (...args) => {
    updates += 1;

    return update(...args);
};

// A finger on the chart: Chart.js listens for touchstart on the canvas
const point = chart.getDatasetMeta(0).data[2];
// Chart.js hands canvas events over on the next animation frame (its throttled listener)
const nextFrame = () => new Promise((resolve) => window.requestAnimationFrame(() => resolve()));
const tapChart = async () => {
    canvas.dispatchEvent(new window.MouseEvent('pointerdown', { bubbles: true, clientX: point.x, clientY: point.y }));
    const touch = new window.Event('touchstart', { bubbles: true });
    touch.touches = [{ clientX: point.x, clientY: point.y }];
    touch.changedTouches = touch.touches;
    canvas.dispatchEvent(touch);
    await nextFrame();
};
const tapOutside = () => window.document.getElementById('text').dispatchEvent(
    new window.MouseEvent('pointerdown', { bubbles: true, clientX: 10, clientY: 500 }),
);

const facts = {};
await tapChart();
facts.shownAfterTap = tooltipShown();
facts.activeAfterTap = chart.getActiveElements().length;
await tapChart();
facts.shownAfterSecondTapOnChart = tooltipShown();
const updatesBefore = updates;
tapOutside();
facts.shownAfterTapOutside = tooltipShown();
facts.activeAfterTapOutside = chart.getActiveElements().length;
facts.updatesForOneTapOutside = updates - updatesBefore;
const updatesBeforeIdleTap = updates;
tapOutside();
facts.updatesForTapWithNothingShown = updates - updatesBeforeIdleTap;
chart.destroy();
facts.instancesAfterDestroy = Object.keys(Chart.instances).length;
tapOutside();
facts.tapAfterDestroyFine = true;

process.stdout.write(JSON.stringify(facts));
