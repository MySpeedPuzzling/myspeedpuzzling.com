# Charts

A chart answers one question that stands above it as its title. Chart.js draws it on a canvas, the server says everything in it: values,
ticks, words and colours. Jan finds the charts well made, so they keep their look. This page is what they have in common.

## Which chart is built where

| Charts of … | Server | Script |
|---|---|---|
| Insights, Compare, MSP Rating | `InsightsChartsFactory`, `InsightsFramesChartsFactory`, `ComparisonChartsFactory`, `RatingHistoryChartFactory` | `comparison_chart_controller.js` |
| a puzzle's or a player's times | `PuzzleTimesChart`, `PlayerPuzzleTimesChart`, `PlayerAverageTimeChart` | `leaderboard_chart_controller.js`, `time_chart_controller.js` |
| the bars of Statistics | the page's own data | `statistics_activity_controller.js` builds the chart itself |

A new chart takes the first row: the controller already does ticks, tooltips, the zero line and names at the end of a line.

## Colours

- **You are coral, the one you are compared with is indigo** (another player, all solvers, your usual), the rest of a line-up grey.
  On a puzzle's times you are the red bar with the word "You", first tries blue, repeats light coral, the median a dashed line.
- **"You" is one coral in every chart** (purple in the purple dark look; the soft ground of the same line is `ChartColour::ownArea()`): `ChartColour::You` (`$chart-you` for a legend), 3.9 to 1 on white. The brand's own coral has 2.8, too
  little for a thin line. It is for charts only: a button or a pill keeps the brand's coral.
- Never the colour alone: a legend, a word at the line or a dashed line says it too.
- A colour that is another one in the dark look is a name (`ChartColour::Grid->value`), never a typed grey: [dark.md](dark.md#charts).

## Edges and signs

- **An axis ends at a tick, and a point may lie right on it.** Chart.js would cut that point in half, so the controller leaves 16 px of
  room around the chart (`options.clip`). A chart with values beyond its axes says `clip: 0`, else a line runs past the axis.
- **A minus is "−", never a hyphen**, on the axes and in the tooltips: `SignedNumber::format()` (a test looks for `%+d` and the like).
- A chart in which every point stands on the axis itself (the learning curve) has 10 px between the axis and its words, not 6.

## Faster is a minus

**Where times are compared, faster = less time = minus, and on a horizontal axis it stands on the left** (Jan, 28 December): "less time =
faster = minus". A chart of times has the short ones on the left already, so every other one agrees with it.

- On the axis and in a list. "You against the median solver": "−20%" left of the 0, "← faster than the median solver · slower →".
- **Over time, better climbs:** in the two form charts the minus stands above the zero line, "↑ faster · ↓ slower". A line that
  goes up reads as better, as a rating does.
- Rating, points and places are no times: more is better, plus stays plus.
- In words, a pill too, there is no sign: "6% faster", never "−6% faster".

## Which way is up

- **A value inside the span shown is never cut off.** When one lies on the other side of the start, the axis goes on there. Only the part
  of a line that begins before the span is cut at the axis: the improvement chart's line on an average puzzle, which counts for itself.
- **When a plus could mean good or bad, one quiet line under the chart says it**, as an axis title: "← faster than the median solver ·
  slower →", "↑ longer · ↓ faster".
- The line everything is measured from (`zeroLine`) is a step darker where values lie on both sides of it.
- The sentence above a chart never says "−3% faster" or "0% faster": it says what is true and kind.

## Letters

The words in a chart are in the letters of the page, Rubik (`assets/chart_letters.js`). When our letters come late the page keeps the
ones it has, and so does the chart.

## For everybody

- `role="img"` and an `aria-label` that says what is shown; bars whose numbers stand nowhere else have a hidden table too.
- A touch anywhere outside closes the tooltip. With less motion asked for, a chart stands there at once.

Why it is so and what was turned down: [decisions](decisions/puzzles-and-results.md#what-all-charts-have-in-common-28-december-live).
