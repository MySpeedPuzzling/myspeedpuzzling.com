// Runs the real Stimulus controller of a league's points editor (assets/controllers/league_points_controller.js) in jsdom
// for tests/LeaguePointsEditorScriptTest.php: the boxes write the plain fields back (the form works without it), the
// switch "Each division has its own" shows a row per division, a pasted spreadsheet row fills its row (several lines the
// rows below), "Later places" ticks the radio, "+ place" adds a column. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/manage-league/1/settings', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: LeaguePointsController, parsePoints, pastedRows } = await import('../assets/controllers/league_points_controller.js');

const application = Application.start(document.documentElement);
application.register('league-points', LeaguePointsController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

const fields = (scope, table, later) => `
    <div data-rule-param="table" data-points-scope="${scope}"><input type="text" name="t[${scope}]" value="${table}"></div>
    <div data-rule-param="afterTable" data-points-scope="${scope}">
        <div class="form-check"><input type="radio" name="a[${scope}]" value="zero" ${later === 'zero' ? 'checked' : ''}><label>0 points</label></div>
        <div class="form-check"><input type="radio" name="a[${scope}]" value="last" ${later === 'last' ? 'checked' : ''}><label>The last number again</label></div>
    </div>`;

// As templates/league_manage/_rules_form.html.twig renders the scoring family with two divisions
async function mount(own) {
    document.body.innerHTML = `<form>
        <fieldset data-controller="league-points" data-league-points-place-value="Place" data-league-points-later-value="Later places"
            data-league-points-add-value="+ place" data-league-points-paste-value="Paste a row" data-league-points-box-value="%division%, place %place%"
            data-league-points-points-value="Points" data-league-points-short-value='{"zero":"0","last":"Last again"}'>
            <div data-division-scoring-switch>
                <input type="radio" name="per" value="same" ${own ? '' : 'checked'}><input type="radio" name="per" value="own" ${own ? 'checked' : ''}>
            </div>
            <div data-rule-params="points_table" data-league-points-target="block" data-points-list="table" data-points-later="afterTable">
                <div data-division-scoring="same">${fields('same', '25, 18, 15', 'zero')}</div>
                <fieldset data-points-division="gold" data-points-label="Gold">${fields('gold', '50, 47', 'last')}</fieldset>
                <fieldset data-points-division="silver" data-points-label="Silver">${fields('silver', '', 'zero')}</fieldset>
            </div>
        </fieldset></form>`;
    await settle();

    return document.querySelector('[data-league-points-target="block"]');
}

const boxes = (block, row) => [...block.querySelectorAll(`[data-points-editor] input[data-row="${row}"]`)];
const values = (block, row) => boxes(block, row).map((box) => box.value);
const field = (scope) => document.querySelector(`[data-points-scope="${scope}"] input[type="text"]`);

function paste(box, text) {
    const event = new window.Event('paste', { bubbles: true, cancelable: true });
    event.clipboardData = { getData: () => text };
    box.dispatchEvent(event);

    return event;
}

const results = {};

async function scenario(name, run) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

await scenario('the lists are read as the form reads them', async () => {
    assert.deepEqual(parsePoints('50, 47;45\t43  41'), ['50', '47', '45', '43', '41']);
    assert.deepEqual(pastedRows('50\t47\t45\r\n\n29\t27\n'), [['50', '47', '45'], ['29', '27']]);
    // A place left empty is kept where it is; empty places at the end go
    assert.deepEqual(parsePoints('50, , 45, ,'), ['50', '', '45']);
    assert.deepEqual(parsePoints(', 47'), ['', '47']);
    assert.deepEqual(parsePoints('29, 27 25'), ['29', '27', '25']);
    assert.deepEqual(parsePoints('  '), []);
});

await scenario('clearing a box in the middle leaves its place empty - the later places never move up', async () => {
    const block = await mount(false);
    const box = boxes(block, 0)[1];
    box.value = '';
    box.dispatchEvent(new window.Event('input', { bubbles: true }));
    assert.equal(field('same').value, '25, , 15');

    // A redraw (the switch, + place, a restored form) reads the gap back where it was
    block.querySelector('.mng-points-add').dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    assert.deepEqual(values(block, 0), ['25', '', '15', '']);

    // Clearing the last one drops it - nothing is left empty at the end
    const last = boxes(block, 0)[2];
    last.value = '';
    last.dispatchEvent(new window.Event('input', { bubbles: true }));
    assert.equal(field('same').value, '25');
});

await scenario('a paste at place 5 of a 3-place list fills from place 5', async () => {
    const block = await mount(false);
    block.querySelector('.mng-points-add').dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    block.querySelector('.mng-points-add').dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    paste(boxes(block, 0)[4], '10\t8');

    assert.equal(field('same').value, '25, 18, 15, , 10, 8');
    assert.deepEqual(values(block, 0), ['25', '18', '15', '', '10', '8']);
});

await scenario('same points: one row of boxes over hidden fields, typing writes the field back', async () => {
    const block = await mount(false);
    assert.equal(block.querySelectorAll('[data-points-editor]').length, 1);
    assert.deepEqual(values(block, 0), ['25', '18', '15']);
    assert.equal(boxes(block, 1).length, 0);
    assert.ok(block.querySelector('[data-rule-param="table"][data-points-scope="same"]').hidden);

    let heard = 0;
    field('same').addEventListener('input', () => heard++);
    const box = boxes(block, 0)[1];
    box.value = '20';
    box.dispatchEvent(new window.Event('input', { bubbles: true }));
    assert.equal(field('same').value, '25, 20, 15');
    assert.equal(heard, 1, 'the field\'s own input event follows');
});

await scenario('each division its own: a row per division, as many places as the longest list', async () => {
    const block = await mount(false);
    const own = document.querySelector('[data-division-scoring-switch] input[value="own"]');
    own.checked = true;
    own.dispatchEvent(new window.Event('change', { bubbles: true }));

    assert.deepEqual(block.querySelectorAll('.mng-points-label').length, 2);
    assert.deepEqual([...block.querySelectorAll('.mng-points-label')].map((label) => label.textContent), ['Gold', 'Silver']);
    // The league's 3 places were the longest when drawn first - kept while the page lives
    assert.deepEqual(values(block, 0), ['50', '47', '']);
    assert.deepEqual(values(block, 1), ['', '', '']);
    assert.equal(boxes(block, 0)[0].getAttribute('aria-label'), 'Gold, place 1');
});

await scenario('a pasted spreadsheet row fills its row, the next lines the rows below', async () => {
    const block = await mount(true);
    const event = paste(boxes(block, 0)[0], '50\t47\t45\t43\n29\t27\t25\t23\t21\n');

    assert.ok(event.defaultPrevented);
    assert.equal(field('gold').value, '50, 47, 45, 43');
    assert.equal(field('silver').value, '29, 27, 25, 23, 21');
    assert.deepEqual(values(block, 1), ['29', '27', '25', '23', '21']);
    assert.deepEqual(values(block, 0), ['50', '47', '45', '43', '']);

    // One number is typed as usual
    assert.equal(paste(boxes(block, 0)[0], '7').defaultPrevented, false);
});

await scenario('Later places ticks the radio, + place adds a column', async () => {
    const block = await mount(true);
    const select = block.querySelectorAll('.mng-points-later')[1];
    assert.equal(select.value, 'zero');
    // The short words in the select, the radios' sentences as each option's title
    assert.deepEqual([...select.options].map((option) => option.textContent), ['0', 'Last again']);
    assert.deepEqual([...select.options].map((option) => option.title), ['0 points', 'The last number again']);
    select.value = 'last';
    select.dispatchEvent(new window.Event('change', { bubbles: true }));
    assert.ok(document.querySelector('[data-points-scope="silver"] input[value="last"]').checked);
    // The phones' line of the same division (under the boxes) follows, and works the same way back
    const phoneLine = block.querySelectorAll('.mng-points-later-list .mng-points-later-item')[1];
    assert.equal(phoneLine.querySelector('.mng-points-later-name').textContent, 'Silver');
    assert.equal(phoneLine.querySelector('select').value, 'last');
    phoneLine.querySelector('select').value = 'zero';
    phoneLine.querySelector('select').dispatchEvent(new window.Event('change', { bubbles: true }));
    assert.ok(document.querySelector('[data-points-scope="silver"] input[value="zero"]').checked);
    assert.equal(select.value, 'zero');

    block.querySelector('.mng-points-add').dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    assert.equal(boxes(block, 0).length, 3);
    assert.equal(document.activeElement, boxes(block, 0)[2]);
});

await scenario('a refusal of a list is said under the boxes', async () => {
    const block = await mount(true);
    const row = block.querySelector('[data-rule-param="table"][data-points-scope="silver"]');
    row.insertAdjacentHTML('beforeend', '<div class="invalid-feedback">Each place must get at most what the place before it gets.</div>');
    block.closest('form').dispatchEvent(new window.Event('organizer-edit-form:restored'));
    assert.match(block.querySelector('[data-points-editor] .invalid-feedback').textContent, /^Silver: Each place/);
});

await scenario('disconnect takes the editor away and leaves the plain fields', async () => {
    const block = await mount(false);
    document.querySelector('[data-controller="league-points"]').removeAttribute('data-controller');
    await settle();
    assert.equal(block.querySelectorAll('[data-points-editor]').length, 0);
    assert.equal(field('same').value, '25, 18, 15');
    assert.equal(block.querySelector('[data-rule-param="table"][data-points-scope="same"]').hidden, false, 'the plain fields are the form again');
});

process.stdout.write(JSON.stringify(results));
process.exit(0);
