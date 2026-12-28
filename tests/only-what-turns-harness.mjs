// Runs the build's step for the dark look (assets/build/only-what-turns.js) on two small sheets from stdin - for DarkSheetStepTest.
import { readFileSync } from 'node:fs';
import postcss from 'postcss';
import step from '../assets/build/only-what-turns.js';

const { light, dark } = JSON.parse(readFileSync(0, 'utf8'));
let answer;

try {
    answer = { css: step.onlyWhatTurns(postcss.parse(light), postcss.parse(dark)).result.toString() };
} catch (error) {
    answer = { error: error.message };
}

process.stdout.write(JSON.stringify(answer));
