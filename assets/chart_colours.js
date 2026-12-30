// The colours of the charts in the light and in the dark look (docs/design-system/dark.md "Charts").
//
// A canvas knows no CSS variables. So the server says `var(--chart-grid)` (Value\ChartColour), and here it becomes the colour
// that the page has for it now (assets/styles/_chart-colours.scss) - before Chart.js, which also counts with colours
// (animations, a bar under the mouse), sees it. When the phone turns light or dark while a chart is on the screen, the chart
// is drawn again from the server's own values.
//
// Installed by app.js for the charts of ux-chartjs. A controller that builds its own chart asks chartColour() and gives
// itself to onLookTurned().

// With a colour behind the comma for the looks whose sheet does not have the name
const NAME = /^var\((--chart-[a-z0-9-]+)(?:, (.+))?\)$/;

export function chartColour(name) {
    return getComputedStyle(document.documentElement).getPropertyValue(`--chart-${name}`).trim();
}

// Every `var(--chart-…)` in a chart's data and options, at any depth, in place
export function putColoursIn(part, style = getComputedStyle(document.documentElement)) {
    for (const [key, value] of Object.entries(part ?? {})) {
        if (typeof value === 'object') {
            putColoursIn(value, style);
        } else if (typeof value === 'string' && NAME.test(value)) {
            const [, name, otherwise = ''] = NAME.exec(value);
            const colour = style.getPropertyValue(name).trim() || otherwise;

            // An old stylesheet beside a new page: better Chart.js's own colour than none
            if (colour === '') {
                delete part[key];
            } else {
                part[key] = colour;
            }
        }
    }
}

// What a chart takes that says nothing itself. In the light Chart.js's own values
export function setChartDefaults(Chart) {
    if (chartColour('ink-plain') === '') {
        return;
    }

    Chart.defaults.color = chartColour('ink-plain');
    Chart.defaults.borderColor = chartColour('grid-plain');
    Chart.defaults.plugins.tooltip.backgroundColor = chartColour('hint-plain');
}

// The dark sheet and its first colours hang on the same question (templates/_dark_look.html.twig); a page from before another
// choice turns by itself and says so (templates/_kept_look.html.twig). Returns how to stop
export function onLookTurned(run) {
    const dark = window.matchMedia('(prefers-color-scheme: dark)');
    let before = chartColour('ink');
    const turned = () => {
        const now = chartColour('ink');

        // A page that stays light, or was chosen dark, does not turn with the phone
        if (now !== before) {
            before = now;
            run();
        }
    };

    dark.addEventListener('change', turned);
    document.addEventListener('msp:look-turned', turned);

    return () => {
        dark.removeEventListener('change', turned);
        document.removeEventListener('msp:look-turned', turned);
    };
}

export function installChartColours(application) {
    let Chart = null;

    document.addEventListener('chartjs:init', ({ detail }) => {
        Chart = detail.Chart;
        setChartDefaults(Chart);
    });
    // Capture: before the controllers around a chart, which build their own rules out of its colours
    document.addEventListener('chartjs:pre-connect', ({ detail }) => putColoursIn(detail.config), true);
    document.addEventListener('chartjs:view-value-change', ({ detail }) => putColoursIn(detail), true);

    onLookTurned(() => {
        if (Chart === null) {
            return;
        }

        setChartDefaults(Chart);
        document.querySelectorAll('canvas[data-controller~="symfony--ux-chartjs--chart"]').forEach((canvas) => {
            // As if the server had sent the same chart again: the same events, the same helpers
            application.getControllerForElementAndIdentifier(canvas, 'symfony--ux-chartjs--chart')?.viewValueChanged();
        });
    });
}
