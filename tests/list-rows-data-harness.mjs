// Unpacks a list's data as the browser does (assets/list_rows_data.js) - Controller/Collections/CollectionListAnswersTest.php
// compares it with the cards of the page.
import { readFileSync } from 'node:fs';
import { unpackRows } from '../assets/list_rows_data.js';

const answers = JSON.parse(readFileSync(0, 'utf8'));

console.log(JSON.stringify(answers.map(unpackRows)));
