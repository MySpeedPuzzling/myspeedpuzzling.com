// Renames the colours of one small stylesheet from stdin (assets/build/colours-by-job.js) - for ColoursByJobGuardTest.
import { readFileSync } from 'node:fs';
import tool from '../assets/build/colours-by-job.js';

process.stdout.write(JSON.stringify(tool.rename(readFileSync(0, 'utf8'))));
