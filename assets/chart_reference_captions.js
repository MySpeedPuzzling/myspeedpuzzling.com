const HEIGHT = 13;
const BESIDE = 4; // Free on the left and right of the words
const STEP = 8;
const CLOSE = 8; // Lines this close are one for the eye: their captions stand around both

// The times' own line as it is drawn (a curve between the points), a spot every few pixels
const lineSpots = (chart) => {
    const { left, right } = chart.chartArea;
    const { dataset: line, data: points } = chart.getDatasetMeta(0);
    const spots = points.map(({ x, y }) => ({ x, y }));

    for (let x = left; x <= right; x += 3) {
        spots.push(...[line?.interpolate({ x }, 'x') ?? []].flat().map((spot) => ({ x, y: spot.y })));
    }

    return spots.filter(({ y }) => Number.isFinite(y)).sort((a, b) => a.x - b.x);
};

const crosses = (spots, box) => spots.some((spot, index) => {
    const next = spots[index + 1] ?? spot;

    return next.x >= box.left && spot.x <= box.right && Math.max(spot.y, next.y) >= box.top && Math.min(spot.y, next.y) <= box.bottom;
});

// The usual places: beside its line at the left or the right
const usualPlaces = (first, last, above, below) => [[first, above], [last, above], [first, below], [last, below]];

// Anywhere along the line, then further and further from it
const otherPlaces = (first, last, above, below, reach) => {
    const found = [];

    for (let away = 0; away < reach; away += STEP / 2) {
        for (const y of [above - away, below + away]) {
            for (let x = first; x <= last; x += STEP) {
                found.push([x, y]);
            }
        }
    }

    return found;
};

/**
 * Writes the caption of a reference line (a dataset with `referenceCaption`, e.g. "Median 00:53:28" from
 * PlayerPuzzleTimesChart) in the line's colour beside it, where no line of the chart runs through the words: not the times'
 * own line (the first dataset), not another reference line, not another caption. A caption never stands beyond another
 * reference line, it would read as that one's - only where the two are nearly one, both captions stand beside the pair. A
 * chart without such a place writes it above its line at the left.
 */
export const referenceCaptions = {
    id: 'referenceCaptions',
    afterDatasetsDraw(chart) {
        const { ctx, chartArea } = chart;
        const lines = chart.data.datasets.flatMap((dataset, index) => {
            const meta = chart.getDatasetMeta(index);
            const y = meta.data[0]?.y;

            return dataset.referenceCaption && !meta.hidden && y >= chartArea.top && y <= chartArea.bottom ? [{ dataset, y }] : [];
        }).sort((one, other) => one.y - other.y);
        const spots = lines.length > 0 ? lineSpots(chart) : [];
        const written = [];

        ctx.save();
        ctx.font = '600 10px system-ui, -apple-system, "Segoe UI", sans-serif';
        ctx.textBaseline = 'top';

        for (const { dataset, y: lineY } of lines) {
            const width = ctx.measureText(dataset.referenceCaption).width;
            const [first, last] = [chartArea.left + BESIDE, chartArea.right - width - BESIDE];
            const close = lines.map((line) => line.y).filter((y) => Math.abs(y - lineY) <= CLOSE);
            const others = lines.map((line) => line.y).filter((y) => Math.abs(y - lineY) > CLOSE);
            const above = Math.min(...close) - HEIGHT - 2;
            const below = Math.max(...close) + 3;
            const inside = (y) => y >= chartArea.top && y + HEIGHT <= chartArea.bottom;
            const free = ([x, y]) => {
                const box = { left: x - BESIDE, top: y - 2, right: x + width + BESIDE, bottom: y + HEIGHT + 2 };
                const [from, to] = [Math.min(box.top, lineY), Math.max(box.bottom, lineY)];

                return inside(y)
                    && !others.some((other) => other >= from && other <= to)
                    && !written.some((one) => one.left < box.right && box.left < one.right && one.top < box.bottom && box.top < one.bottom)
                    && !crosses(spots, box);
            };
            const [x, y] = usualPlaces(first, last, above, below).find(free)
                ?? otherPlaces(first, last, above, below, chartArea.bottom - chartArea.top).find(free)
                ?? [first, inside(above) ? above : below];

            written.push({ left: x, top: y, right: x + width, bottom: y + HEIGHT });
            ctx.fillStyle = dataset.referenceCaptionColor ?? dataset.borderColor;
            ctx.fillText(dataset.referenceCaption, x, y + 2);
        }

        ctx.restore();
    },
};
