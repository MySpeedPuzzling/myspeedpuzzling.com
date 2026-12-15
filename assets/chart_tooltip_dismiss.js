// A chart's tooltip goes away as soon as a finger (or mouse) goes down anywhere outside the chart. Chart.js hides it only
// on the canvas' `mouseout`. On a phone that comes from the mouse events the browser makes up after a plain tap - a
// scroll makes none, so a tooltip opened by a tap stayed over the chart however far you scrolled, and a screenshot of
// the chart always had it (Android tester 2026-12-14, Insights "Your form over time"; walked in iOS Safari and phone
// Chromium 2026-12-15: a tap away closed it, a scroll did not). A scroll starts with `pointerdown` like a tap does.
// One listener on the document serves every chart on the site: the ux-chartjs ones (`chartjs:init`) and those our
// controllers build from chart.js/auto - the same module, so one `Chart.instances` list.

let chartClass = null;
const installedOn = new WeakSet();

export function dismissChartTooltipsOutside(Chart, target) {
    for (const chart of Object.values(Chart.instances)) {
        const canvas = chart.canvas;

        if (!canvas || (target instanceof Node && canvas.contains(target))) {
            continue;
        }

        const tooltipShown = (chart.tooltip?.getActiveElements() ?? []).length > 0;

        if (!tooltipShown && chart.getActiveElements().length === 0) {
            continue;
        }

        chart.setActiveElements([]);
        chart.tooltip?.setActiveElements([], { x: 0, y: 0 });
        chart.update();
    }
}

export function installChartTooltipDismiss(doc, Chart) {
    chartClass = Chart;

    if (installedOn.has(doc)) {
        return;
    }

    installedOn.add(doc);

    // Capture: a touch on something that stops the event (a dropdown, a sheet) still counts as touching away
    doc.addEventListener('pointerdown', (event) => {
        if (chartClass !== null) {
            dismissChartTooltipsOutside(chartClass, event.target);
        }
    }, { capture: true, passive: true });
}
