/**
 * The voice of several servers' runs as one (voice.mjs): do the holes lie at the same moment on all of them? One server
 * alone cannot tell the service from its own line. The servers' clocks must agree (chronyc tracking, load-test.md §5.2).
 *
 *   node browsers/voice-together.mjs out/runb-1/report.json out/runb-2/report.json …
 */
import { readFileSync } from 'node:fs';
import { voiceReport } from './voice.mjs';

const files = process.argv.slice(2);

if (files.length === 0) {
    console.error('usage: node browsers/voice-together.mjs <report.json> …');
    process.exit(2);
}

const devices = files.flatMap((file, i) => JSON.parse(readFileSync(file, 'utf8')).devices.map((device) => ({ ...device, label: `${i + 1}: ${device.label}` })));
const { line, together } = voiceReport(devices);

console.log(line);

if (together?.share != null) {
    console.log(`When a page had a hole, ${Math.round(together.share * 100)} % of the other pages had one, too (by chance: ${Math.round(Math.min(1, together.chance) * 100)} %).`);
}
