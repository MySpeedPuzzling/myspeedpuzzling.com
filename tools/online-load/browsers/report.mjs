/**
 * The browser run's HTML report (run.mjs writes report.json next to it): the verdict per device, and over time the
 * cameras' main layer (median and worst fps) with the box's CPU. Self-contained - no script, no outside file.
 */

import { voiceHtml } from './voice.mjs';

const escape = (text) => String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const ms = (value) => (Number.isFinite(value) ? (value >= 10000 ? `${(value / 1000).toFixed(1)} s` : `${Math.round(value)} ms`) : '-');
const num = (value, digits = 1) => (Number.isFinite(value) ? value.toFixed(digits) : '-');
const pct = (value) => (Number.isFinite(value) ? `${Math.round(value * 100)} %` : '-');

function chart(series, { width = 900, height = 220, maxY }) {
    const all = series.flatMap((line) => line.points);

    if (all.length < 2) {
        return '<p>Not enough samples for a chart.</p>';
    }

    const minX = Math.min(...all.map(([x]) => x));
    const maxX = Math.max(...all.map(([x]) => x));
    const sx = (x) => 40 + ((x - minX) / Math.max(1, maxX - minX)) * (width - 60);
    const sy = (y) => height - 25 - (Math.min(y, maxY) / maxY) * (height - 40);
    const lines = series.map((line) => `<polyline fill="none" stroke="${line.color}" stroke-width="2" points="${line.points.map(([x, y]) => `${sx(x).toFixed(1)},${sy(y).toFixed(1)}`).join(' ')}"/>`).join('');
    const ticks = [0, maxY / 2, maxY].map((y) => `<text x="4" y="${sy(y) + 4}" font-size="11">${num(y, 0)}</text><line x1="40" x2="${width - 20}" y1="${sy(y)}" y2="${sy(y)}" stroke="#ddd"/>`).join('');
    const legend = series.map((line, i) => `<text x="${50 + i * 220}" y="${height - 6}" font-size="12" fill="${line.color}">${escape(line.name)}</text>`).join('');
    const minutes = `<text x="${width - 120}" y="${height - 6}" font-size="11">${((maxX - minX) / 60000).toFixed(1)} min</text>`;

    return `<svg viewBox="0 0 ${width} ${height}" width="100%" role="img">${ticks}${lines}${legend}${minutes}</svg>`;
}

export function htmlReport(report) {
    const rows = report.devices.map((device) => `<tr class="${device.verdict === 'ok' ? 'ok' : 'bad'}">
        <td>${escape(device.label)}</td><td>${escape(device.role)}</td><td>${ms(device.joinMs)}</td>
        <td>${num(device.sent.sourceFpsMedian)}</td><td>${num(device.sent.hFpsMedian)} / ${num(device.sent.hFpsP5)}</td><td>${num(device.sent.hKbpsMedian)}</td><td>${pct(device.sent.healthyShare)}</td>
        <td>${escape(Object.entries(device.sent.heights).map(([h, n]) => `${h}p×${n}`).join(' '))}</td>
        <td>${escape(Object.entries(device.sent.limits).map(([reason, n]) => `${reason}×${n}`).join(' '))}</td>
        <td>${num(device.received.fpsMedian)}</td><td>${num(device.received.lossP95, 3)}</td>
        <td>${device.tiles ? `${device.tiles.distinct} (max ${device.tiles.shownMax} at once) · ${num(device.tiles.fpsMedian)} / ${num(device.tiles.fpsP5)} fps · ≥${report.thresholds?.tileMinHeight ?? 180}p ${pct(device.tiles.heightOkShare)} · healthy ${pct(device.tiles.healthyShare)} · dropped ${pct(device.tiles.droppedShare)}` : '-'}</td>
        <td>${device.audio ? `mic energy ${num(device.audio.micEnergy, 2)} · sound ${device.audio.sentKbps ?? '-'} kbit/s (${device.audio.sentKb ?? '-'} kB)` : `${device.received.stageSamples ?? 0} / ${device.received.heardSamples ?? 0}`}</td>
        <td>${pct(device.connectedShare)}</td>
        <td>${escape((device.rejoins ?? []).map((rejoin) => (rejoin.videoBackAfterMs === null ? 'not back' : ms(rejoin.videoBackAfterMs))).join(', ') || '-')}</td>
        <td>${device.errors}</td><td>${escape(Object.entries(device.codes ?? {}).map(([code, n]) => `${code}×${n}`).join(' '))}</td>
        <td>${escape(device.verdict)}</td></tr>`).join('');
    const timeline = report.timeline ?? [];
    const fpsChart = chart([
        { name: 'cameras, median main-layer fps', color: '#1f6feb', points: timeline.filter((t) => Number.isFinite(t.cameraFpsMedian)).map((t) => [t.atMs, t.cameraFpsMedian]) },
        { name: 'cameras, worst main-layer fps', color: '#d73a49', points: timeline.filter((t) => Number.isFinite(t.cameraFpsMin)).map((t) => [t.atMs, t.cameraFpsMin]) },
    ], { maxY: 30 });
    const cpuChart = chart([
        { name: 'box CPU busy %', color: '#6f42c1', points: timeline.filter((t) => Number.isFinite(t.cpuBusy)).map((t) => [t.atMs, t.cpuBusy * 100]) },
        { name: 'browsers running', color: '#2da44e', points: timeline.map((t) => [t.atMs, t.browsers]) },
    ], { maxY: 100 });
    const facts = Object.entries(report.run).map(([name, value]) => `<tr><th>${escape(name)}</th><td>${escape(typeof value === 'object' ? JSON.stringify(value) : value)}</td></tr>`).join('');

    return `<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>Online venue - browser run ${escape(report.run.name)}</title>
<style>
body{font:14px/1.45 system-ui,sans-serif;margin:24px;color:#1f2328}table{border-collapse:collapse;margin:12px 0}
td,th{border:1px solid #d0d7de;padding:4px 8px;text-align:left;vertical-align:top}tr.bad td{background:#fff1f0}
tr.ok td:last-child{color:#1a7f37}h1{font-size:20px}h2{font-size:16px;margin-top:28px}
</style></head><body>
<h1>Online venue - browser run "${escape(report.run.name)}"</h1>
<p><strong>${escape(report.verdict)}</strong></p>
<table>${facts}</table>
<h2>Devices</h2>
<table><tr><th>Device</th><th>Role</th><th>Join</th><th>Camera fps</th><th>Main layer fps median / p5</th><th>Main layer kbit/s</th><th>Healthy samples</th><th>Heights sent</th><th>Limits</th><th>Received fps</th><th>Loss p95</th><th>Lounge tiles: tiles · fps median / p5 · height · healthy · dropped</th><th>Stage: picture / sound samples (host: its microphone)</th><th>Connected</th><th>Rejoin: video back</th><th>Errors</th><th>Codes</th><th>Verdict</th></tr>${rows}</table>
<p>Main layer = the puzzle camera's <code>h</code> layer (at most 24 fps; healthy ≥ ${num(report.thresholds?.healthyFps)} fps) or a host's camera (30 fps; the stage host's against its clip's rate). Lounge tiles = the painted frames of each tile's &lt;video&gt; after the viewer's Finished tap (the small layer: healthy ≥ ${num(report.thresholds?.tileHealthyFps)} fps, ≥ ${report.thresholds?.tileMinHeight ?? 180}p; a tile's first 10 s not judged). Stage = 5-s samples in which this page's stage card painted new frames / received sound. Join =from opening the page to the first frame sent (cameras, hosts) or received (everybody else).</p>
${voiceHtml(report.voice)}
<h2>Cameras over time</h2>${fpsChart}
<h2>The box</h2>${cpuChart}
${report.calibration ? `<h2>Calibration</h2><table>${report.calibration.steps.map((step) => `<tr><td>${step.browsers} browsers</td><td>CPU ${pct(step.cpuBusy)}</td><td>${escape(step.stop ?? 'ok')}</td></tr>`).join('')}</table><p><strong>${escape(report.calibration.result)}</strong></p>` : ''}
</body></html>
`;
}
