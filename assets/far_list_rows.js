/**
 * A very long list in the Android app: a row out of sight is not drawn (`content-visibility: auto`), it only keeps its height. Every
 * row stays in the page, for the keyboard, the screen reader and a search in the page.
 *
 * Why: a long list comes back from the copy kept for Back, and small scripts ask for a size again and again while they start. Each time
 * the styles of the whole page were worked out; with hundreds of rows that took seconds. In WebKit there was nothing to win.
 *
 * - Only from more than `FROM` rows on, so no usual list changes, and only in a list that asks for it: `data-far-rows="<whose list>"`.
 *   Two lists may have a row with the same id, so heights and rules belong to that name.
 * - A row's height is read while the row is drawn, and is kept for it: the page stays as high as it was, and so does the reader's place.
 * - The heights stand in sheets of the document, a rule for each row. A render, the copy for Back and Turbo's new <body> cannot take
 *   them away, and they are there before the list that comes back is laid out for the first time. New rows get a sheet of their own:
 *   one sheet written anew would make the browser style every row again at each "Show more".
 * - The row with the focus in it is a usual one: nothing may reach out of a row that could be left undrawn, and on a tablet or a phone
 *   turned sideways the list behind its dots opens beside the button, over the rows below.
 * - Only where the app has said that no screen reader is on: `window.mspScreenReader` is exactly 'off', there before any script of the
 *   page. Not there: nobody knows (older apps). With rows undrawn TalkBack fell silent for many swipes: the browser does not work out
 *   their styles and hands it every closed part of them too. Switched on while a list stands (`msp:screen-reader`): every row is drawn
 *   again at once, and that list stays so. 'off' counts again from the next page.
 *   It says something about a person's health, so it is read here and nowhere else, and never leaves the page: no request, log,
 *   attribute, class or kept copy says it (FarListRowsScriptTest)
 * - Only the `KEPT` lists used last keep their rules, the one shown and the next ones on the way back: the browser looks at every rule
 *   on every page. One that comes back after more lists than that has its rows drawn and measured anew.
 */
export const FROM = 200;
export const KEPT = 3;

const AROUND = ['padding-top', 'padding-bottom', 'border-top-width', 'border-bottom-width'];

// whose list => its sheets, the heights the rows in them had (row's id => height) and the measure they were read at; used last stands last
const lists = new Map();
// The list an element showed last
const shown = new WeakMap();
// Lists that stood while a screen reader was on, or nobody knew
const staysDrawn = new WeakSet();

function works() {
    return document.documentElement.classList.contains('platform-android')
        && 'adoptedStyleSheets' in document && typeof CSS !== 'undefined'
        && CSS.supports('content-visibility', 'auto') && CSS.supports('contain-intrinsic-size', 'auto 1px');
}

function drawEveryRow() {
    [...lists.keys()].forEach(forget);
    document.querySelectorAll('[data-far-rows]').forEach((list) => staysDrawn.add(list));
}

document.addEventListener('msp:screen-reader', () => {
    if (window.mspScreenReader !== 'off') {
        drawEveryRow();
    }
});

// A row is as high as its words need: at another width or with other letters no height is true any more
function measure() {
    return `${document.documentElement.clientWidth} ${document.documentElement.style.getPropertyValue('--letters')}`;
}

function forget(name) {
    const sheets = lists.get(name)?.sheets ?? [];
    if (lists.delete(name)) {
        document.adoptedStyleSheets = [...document.adoptedStyleSheets].filter((sheet) => !sheets.includes(sheet));
    }
}

function useLast(name) {
    const list = lists.get(name);

    if (list !== undefined) {
        lists.delete(name);
        lists.set(name, list);
    }

    [...lists.keys()].slice(0, -KEPT).forEach(forget);
}

// The same row is some thousandths of a pixel lower when it is not drawn: no new height
const steps = (height) => Math.round(64 * height);

// What is in the row, without the room the browser adds itself. To the 64th of a pixel, the step a browser counts in: hundreds of rows
// rounded to hundredths would make the page shorter
function inside(row, height) {
    const style = getComputedStyle(row);

    return Math.round(64 * AROUND.reduce((rest, side) => rest - (Number.parseFloat(style.getPropertyValue(side)) || 0), height)) / 64;
}

/**
 * Told after every change of the list and before it is left. `known`: only rows without a height yet are read (a list that came back,
 * rows that were put at its end, a window of the same width). Everything is read first, then written in one go
 */
export function leaveFarRowsUndrawn(list, known = false) {
    if (!list.hasAttribute('data-far-rows') || !works()) {
        return;
    }

    if (window.mspScreenReader !== 'off') {
        drawEveryRow();
        return;
    }

    if (staysDrawn.has(list)) {
        return;
    }

    const name = list.dataset.farRows;
    const rows = [...list.children].filter((row) => row.id !== '');

    if (shown.has(list) && shown.get(list) !== name) {
        // Pairs in the place of solo results: the rows opened there are gone, and it must not take the place of a list Back brings
        forget(shown.get(list));
    }
    shown.set(list, name);

    if (rows.length <= FROM) {
        forget(name);
        return;
    }

    if (lists.has(name) && lists.get(name).measure !== measure()) {
        // Every row is drawn again, so its new height can be read
        forget(name);
    }

    // A wide screen shows a real table: a browser cannot leave a part of one undrawn
    if (getComputedStyle(rows[0]).display.startsWith('table')) {
        return;
    }

    const { sheets, heights } = lists.get(name) ?? { sheets: [], heights: new Map() };
    const read = (known ? rows.filter((row) => !heights.has(row.id)) : rows)
        .map((row) => [row, row.getBoundingClientRect().height])
        .filter(([row, height]) => heights.get(row.id) !== steps(height));

    if (read.length === 0) {
        useLast(name);
        return;
    }

    const whose = `[data-far-rows="${CSS.escape(name)}"]`;
    const rules = read.map(([row, height]) => `${whose} > #${CSS.escape(row.id)}:not(:focus-within) { content-visibility: auto; contain-intrinsic-size: auto ${inside(row, height)}px; }`);
    const sheet = new CSSStyleSheet();
    sheet.replaceSync(rules.join('\n'));

    read.forEach(([row, height]) => heights.set(row.id, steps(height)));
    lists.set(name, { sheets: [...sheets, sheet], heights, measure: measure() });
    document.adoptedStyleSheets = [...document.adoptedStyleSheets, sheet];
    useLast(name);
}
