// Renames the colours of one small stylesheet from stdin (assets/build/colours-by-job.js) - for ColoursByJobGuardTest.
import { readFileSync } from 'node:fs';
import tool from '../assets/build/colours-by-job.js';

const { scss, exceptions } = JSON.parse(readFileSync(0, 'utf8'));

process.stdout.write(JSON.stringify(tool.rename(scss, exceptions.map(([selector, from, to]) => ({ selector, from, to, found: false })))));
