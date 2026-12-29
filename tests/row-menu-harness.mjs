// The lists behind ⋯ put together by assets/row_menu.js beside the ones the server makes, for tests/PuzzleRowMenusTest.php.
// Reads {lines, rows: [{state, server, numbers}]}, prints {compared, differences: [{state, server, browser}]}.

import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';

const { JSDOM } = createRequire(import.meta.url)('jsdom');
const { lines, rows } = JSON.parse(readFileSync(0, 'utf8'));
const { window } = new JSDOM(`<!doctype html><body><div id="list"></div>${lines}</body>`, { url: 'https://example.test/' });

for (const name of ['document', 'Node', 'NodeFilter']) {
    globalThis[name] = window[name];
}

const { fillRowMenu } = await import('../assets/row_menu.js');
const list = document.getElementById('list');

// What a reader, a tap and a script find: no order of attributes, no indentation, an address by what it says
const said = (node) => {
    if (node.nodeType === Node.TEXT_NODE) {
        return node.data.replace(/\s+/g, ' ').trim();
    }

    const attributes = [...node.attributes].map(({ name, value }) => {
        const url = ['href', 'action'].includes(name) ? new URL(value, 'https://example.test/') : null;

        return `${name}=${url === null ? value.replace(/\s+/g, ' ').trim() : `${url.pathname} ${JSON.stringify([...url.searchParams])}`}`;
    }).sort();

    return `<${node.localName} ${attributes.join(' | ')}>${[...node.childNodes].filter((child) => child.nodeType !== Node.COMMENT_NODE).map(said).filter(Boolean).join('\n')}</>`;
};
const menuOf = (html) => {
    list.innerHTML = html;

    return list.querySelector('.puzzle-row-menu > .action-list');
};
const differences = [];

for (const { state, server, numbers } of rows) {
    const expected = said(menuOf(server));
    const menu = menuOf(numbers);
    fillRowMenu(menu);
    const made = said(menu);

    if (made !== expected || expected.split('<li').length < 3) {
        const [a, b] = [expected.split('\n'), made.split('\n')];
        const at = a.findIndex((line, index) => line !== b[index]);
        differences.push({ state, server: a.slice(at, at + 2).join('\n'), browser: b.slice(at, at + 2).join('\n') });
    }
}

process.stdout.write(JSON.stringify({ compared: rows.length, differences: differences.slice(0, 5) }));
