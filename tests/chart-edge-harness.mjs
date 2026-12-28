// The real Chart.js in jsdom with assets/controllers/comparison_chart_controller.js, for tests/ChartEdgeScriptTest.php: does
// the chart cut what lies on the edge of its axes? Prints whether it does without our options,
// with them, and in a chart that asks for no room (`clip: 0`).

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!DOCTYPE html><html><body><canvas width="300" height="150"></canvas></body></html>', { pretendToBeVisual: true });

for (const name of ['window', 'document', 'Node', 'Element', 'HTMLElement', 'HTMLCanvasElement', 'Event', 'MouseEvent', 'navigator']) {
    Object.defineProperty(globalThis, name, { value: window[name], configurable: true, writable: true });
}

const canvas = window.document.querySelector('canvas');
const context = new Proxy({}, {
    get: (target, name) => (name === 'measureText' ? () => ({ width: 20 }) : name === 'canvas' ? canvas : name in target ? target[name] : () => undefined),
    set: (target, name, value) => { target[name] = value; return true; },
});
canvas.getContext = () => context;

const { Chart } = await import('chart.js/auto');
const { default: ComparisonChart } = await import('../assets/controllers/comparison_chart_controller.js');

// The learning curve: the first solve on top, right on the end of the axis
const config = (more = {}) => ({
    type: 'line',
    data: { labels: ['1st', '2nd'], datasets: [{ data: [0, 10], pointRadius: 4 }] },
    options: { ...more, responsive: false, animation: false, scales: { y: { min: 0, max: 10, reverse: true } }, plugins: { comparisonChart: { tooltips: [], ticks: {} } } },
});
const cuts = (options) => {
    const chart = new Chart(canvas, options);
    const { top, disabled } = chart.getDatasetMeta(0)._clip;
    chart.destroy();

    return !disabled && top === 0;
};

const ours = (more) => {
    const chart = config(more);
    ComparisonChart.prototype._onPreConnect.call(null, { detail: { config: chart } });

    return chart;
};

process.stdout.write(JSON.stringify({ without: cuts(config()), with: cuts(ours()), noRoom: cuts(ours({ clip: 0 })) }));
process.exit(0);
