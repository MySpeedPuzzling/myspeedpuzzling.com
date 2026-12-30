/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';
import { plainNumber } from '../plain_number.js';
import { prefersReducedMotion } from '../reduced_motion.js';
import { chartColour, onLookTurned, setChartDefaults } from '../chart_colours.js';
import { useLettersOfThePage } from '../chart_letters.js';
import { installChartTooltipDismiss } from '../chart_tooltip_dismiss.js';

/*
 * The statistics page's activity chart (docs/features/player-statistics.md "Activity"): one coral series - puzzles,
 * time or pieces per day, month or year of the period. The data comes from the server in the values; a Live re-render
 * changes them and the same chart redraws. A bar of a month or a year opens that month or year. The last bar is drawn
 * lighter while it is still running (today, this month, this year), so a month that has barely started never reads as
 * a slump.
 */

const CORAL = '#fe696a';
const CORAL_HOVER = '#e8484b';

// The visitor's pick stays while they move between periods (the section can leave the page and come back)
let chosenMetric = 'puzzles';

export default class extends Controller {
    static targets = ['canvas', 'metric'];

    static values = {
        data: Object,
        tips: Object,
        hoursUnit: String,
    };

    connect() {
        this.chart = null;
        this.disconnected = false;
        this.syncButtons();

        import('chart.js/auto').then(({ default: Chart }) => {
            if (this.disconnected) {
                return;
            }

            this.Chart = Chart;
            // Built without ux-chartjs, so no chartjs:init: its own colours, the page's letters, and a
            // touch outside closes its tooltip too
            setChartDefaults(Chart);
            useLettersOfThePage(Chart);
            installChartTooltipDismiss(document, Chart);
            this.render();
            this.stopListening = onLookTurned(() => {
                setChartDefaults(Chart);
                this.chart?.destroy();
                this.chart = null;
                this.render();
            });
        });
    }

    disconnect() {
        this.disconnected = true;
        this.stopListening?.();
        this.chart?.destroy();
        this.chart = null;
    }

    dataValueChanged() {
        this.render();
    }

    choose(event) {
        chosenMetric = event.currentTarget.dataset.metric;
        this.syncButtons();
        this.render();
    }

    syncButtons() {
        this.metricTargets.forEach((button) => {
            button.setAttribute('aria-pressed', button.dataset.metric === chosenMetric ? 'true' : 'false');
        });
    }

    series() {
        const data = this.dataValue;
        const values = data[chosenMetric] || [];

        // Time is drawn in hours, its tooltip says "3 h 20 min"
        return chosenMetric === 'time' ? values.map((seconds) => Math.round(seconds / 360) / 10) : values;
    }

    render() {
        if (!this.Chart || !this.hasCanvasTarget) {
            return;
        }

        const data = this.dataValue;
        const values = this.series();

        if (this.chart) {
            this.chart.data.labels = data.labels;
            this.chart.data.datasets[0].data = values;
            this.chart.data.datasets[0].backgroundColor = this.colors(chartColour('own') || CORAL);
            this.chart.data.datasets[0].hoverBackgroundColor = this.colors(chartColour('own-edge') || CORAL_HOVER);
            this.chart.options.scales.y.ticks.callback = this.tickFormatter();
            this.chart.update(prefersReducedMotion() ? 'none' : undefined);

            return;
        }

        this.chart = new this.Chart(this.canvasTarget, {
            type: 'bar',
            data: {
                labels: data.labels,
                datasets: [{
                    data: values,
                    backgroundColor: this.colors(chartColour('own') || CORAL),
                    hoverBackgroundColor: this.colors(chartColour('own-edge') || CORAL_HOVER),
                    borderRadius: { topLeft: 4, topRight: 4 },
                    borderSkipped: 'bottom',
                    maxBarThickness: 28,
                    categoryPercentage: 0.8,
                    barPercentage: 0.9,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: prefersReducedMotion() ? false : { duration: 250 },
                plugins: {
                    legend: { display: false },
                    // The house dropdown's look: white, a hairline, rounded corners
                    tooltip: {
                        displayColors: false,
                        backgroundColor: chartColour('card'),
                        borderColor: chartColour('card-line'),
                        borderWidth: 1,
                        cornerRadius: 8,
                        padding: 10,
                        caretPadding: 6,
                        titleColor: chartColour('card-ink'),
                        bodyColor: chartColour('ink-soft'),
                        titleFont: { weight: '600' },
                        callbacks: {
                            title: (items) => this.tipsValue.titles?.[items[0].dataIndex] ?? '',
                            label: (item) => this.tipLines(item.dataIndex),
                        },
                    },
                },
                scales: {
                    x: {
                        grid: { display: false },
                        border: { display: false },
                        ticks: { color: chartColour('ink-soft'), autoSkip: true, maxRotation: 0, font: { size: 11 } },
                    },
                    y: {
                        beginAtZero: true,
                        grace: '5%',
                        border: { display: false },
                        grid: { color: chartColour('grid') },
                        ticks: { color: chartColour('ink-soft'), precision: 0, maxTicksLimit: 5, font: { size: 11 }, callback: this.tickFormatter() },
                    },
                },
                onClick: (event, elements) => this.open(elements),
                onHover: (event, elements) => {
                    const clickable = elements.length > 0 && this.dataValue.granularity !== 'day';
                    event.native.target.style.cursor = clickable ? 'pointer' : 'default';
                },
            },
        });
    }

    // One colour per bar: the running last one lighter
    colors(color) {
        const data = this.dataValue;
        const count = (data.labels || []).length;

        return (data.labels || []).map((label, index) => (data.partial && index === count - 1 ? chartColour('coral-running') : color));
    }

    tickFormatter() {
        const unit = this.hoursUnitValue;

        return chosenMetric === 'time'
            ? (value) => `${value} ${unit}`
            : plainNumber;
    }

    // The bar's three numbers, the chosen one first
    tipLines(index) {
        const tips = this.tipsValue;
        const order = [chosenMetric, ...['puzzles', 'time', 'pieces'].filter((metric) => metric !== chosenMetric)];

        return order.map((metric) => tips[metric]?.[index]).filter(Boolean);
    }

    open(elements) {
        const data = this.dataValue;

        if (elements.length === 0 || data.granularity === 'day') {
            return;
        }

        const key = data.keys[elements[0].index];
        const root = this.element.closest('[data-controller~="live"]');

        if (!root || !key) {
            return;
        }

        getComponent(root).then((component) => {
            if (data.granularity === 'month') {
                const [year, month] = key.split('-').map(Number);
                component.action('selectMonth', { year, month });
            } else {
                component.action('selectYear', { year: Number(key) });
            }
        });
    }
}
