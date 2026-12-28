// Searches the puzzle picker's options the way Tom Select does - its own scoring library (@orchidjs/sifter), the
// form types' weighted `searchField`, the pickers' `score` (assets/tom_select_punctuation.js), diacritics folded, every typed word required, ties in the options' order - for
// what tests/PuzzlePickerRankingTest.php hands over on stdin, and prints each query's matches as JSON.

import { readFileSync } from 'node:fs';
import { Sifter } from '@orchidjs/sifter';
import { scoreWithoutPunctuation } from '../assets/tom_select_punctuation.js';

const { options, fields, queries } = JSON.parse(readFileSync(0, 'utf8'));
const sifter = new Sifter(options.map((option, order) => ({ ...option, $order: order })), { diacritics: true });

const search = { fields, conjunction: 'and', sort: [{ field: '$order' }] };
const picker = { getScoreFunction: (query) => sifter.getScoreFunction(query, search) };

process.stdout.write(JSON.stringify(queries.map((query) => sifter
    .search(query, { ...search, score: scoreWithoutPunctuation.call(picker, query) })
    .items.map((item) => ({ value: options[item.id].value, score: item.score })))));
