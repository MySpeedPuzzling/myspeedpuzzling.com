// Asks a page about its look as the apps do (Look.kt, Look.swift) and says what the page itself tells them, for
// tests/NativeLookQuestionTest.php. In: { question, element }, the element as the site's template draws it
//
// By hand: echo '{"question":"…","element":"…"}' | node tests/native-look-question-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { chosenAppearance } from '../assets/native_appearance.js';

const { JSDOM } = createRequire(import.meta.url)('jsdom');
const { question, element } = JSON.parse(readFileSync(0, 'utf8'));
const answers = {};

for (const cookie of ['', 'msp_look=light', 'msp_look=dark', 'msp_look=auto', 'msp_look=Dark', 'msp_look=darker', 'my_msp_look=dark']) {
    const { window } = new JSDOM(`<!doctype html><html><body>${element}</body></html>`, { url: 'https://example.test/en/puzzle', runScripts: 'outside-only' });

    window.document.cookie = 'first=1';
    if (cookie !== '') window.document.cookie = cookie;
    window.document.cookie = 'last=1';
    answers[cookie] = { asked: window.eval(question), itself: chosenAppearance(window.document.cookie) };
}

process.stdout.write(JSON.stringify(answers));
