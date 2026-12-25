// The lists and pickers of the round tabs (RoundDialog) worked with the keyboard: arrows, Home and End move in a list,
// Enter picks, Escape and a click beside it do nothing, and the focus always comes back to the cell or button it was
// opened from. What a line does, and what a list refuses to do, does not depend on how the list looks.
import assert from 'node:assert/strict';
import { key, tick } from '../participants-sheet-core/dom.mjs';
import { ROUND_PAIRS, ROUND_TEAMS, smallState } from '../participants-sheet-core/fixture.mjs';
import { mount } from './views.mjs';

const dialogOf = (root) => root.querySelector('dialog.sheet-round-dialog');
const lines = (root) => [...dialogOf(root).querySelectorAll('.sheet-round-dialog-item')];
const options = (root) => [...dialogOf(root).querySelectorAll('[role="option"]')];

/** What a browser does with Escape in an open modal dialog. */
function escape(dialog) {
    return dialog.dispatchEvent(new window.Event('cancel', { cancelable: true }));
}

function type(field, text) {
    field.value = text;
    field.dispatchEvent(new window.Event('input', { bubbles: true }));
}

export default function (test) {
    test('a list at a cell: the first line has the focus, arrows go round, Home and End, Escape gives the cell its focus back', async () => {
        const { view, root, log } = await mount('team');
        const cell = () => view.grid.cellElement('t-corners', 'name');
        view.grid.focusCell('t-corners', 'name');
        view.openRowMenu('t-corners', cell());
        const [rename, remove, out] = lines(root);
        assert.equal(lines(root).length, 3);
        assert.equal(document.activeElement, rename);
        key(rename, 'ArrowDown');
        assert.equal(document.activeElement, remove);
        key(remove, 'End');
        assert.equal(document.activeElement, out);
        key(out, 'ArrowDown');
        assert.equal(document.activeElement, rename);
        key(rename, 'ArrowUp');
        assert.equal(document.activeElement, out);
        key(out, 'Home');
        assert.equal(document.activeElement, rename);

        assert.equal(escape(dialogOf(root)), false, 'closed by the script, never by the browser alone');
        await tick();
        assert.equal(dialogOf(root), null);
        assert.equal(document.activeElement, cell());
        assert.deepEqual(log.acted, []);
        view.destroy();
    });

    test('a click beside a list closes it, one on its words does not', async () => {
        const { view, root, log } = await mount('team');
        view.grid.focusCell('t-corners', 'name');
        view.openRowMenu('t-corners', null);
        dialogOf(root).querySelector('h2').click();
        assert.ok(dialogOf(root), 'its title is no line');
        dialogOf(root).click();
        await tick();
        assert.equal(dialogOf(root), null);
        assert.equal(document.activeElement, view.grid.cellElement('t-corners', 'name'));
        assert.deepEqual(log.acted, []);
        view.destroy();
    });

    test('a line that is not possible now can be reached and says why when it is pressed: nothing is done, the list stays', async () => {
        const { view, root, log } = await mount('team', { roundId: ROUND_TEAMS });
        view.grid.focusCell('t-flat', 'name');
        view.openRowMenu('t-flat', null);
        const out = lines(root).at(-1);
        assert.equal(out.getAttribute('aria-disabled'), 'true');
        assert.equal(out.disabled, false, 'never the attribute: the browser would swallow the press');
        const reason = document.getElementById(out.getAttribute('aria-describedby'));
        assert.match(reason.textContent, /reason:team_has_result/);
        key(document.activeElement, 'End');
        assert.equal(document.activeElement, out);
        out.click();
        await tick();
        assert.ok(dialogOf(root));
        assert.equal(log.notified.at(-1).text, 'reason:team_has_result');
        assert.deepEqual(log.acted, []);
        view.destroy();
    });

    test('a picker: the search has the focus, arrows choose, Enter takes the chosen one, the focus returns', async () => {
        const { view, root, changes } = await mount('team');
        const button = root.querySelector('[data-tray-add]');
        button.focus();
        button.click();
        const search = dialogOf(root).querySelector('[role="combobox"]');
        assert.equal(document.activeElement, search);
        assert.deepEqual(options(root), [], 'nobody before something is typed');
        type(search, 'uma');
        assert.ok(options(root).length > 0);
        assert.equal(search.getAttribute('aria-activedescendant'), null);
        key(search, 'Enter');
        assert.ok(dialogOf(root), 'Enter alone takes nobody');
        key(search, 'ArrowDown');
        assert.equal(search.getAttribute('aria-activedescendant'), options(root)[0].id);
        assert.equal(options(root)[0].getAttribute('aria-selected'), 'true');
        key(search, 'ArrowUp');
        assert.equal(search.getAttribute('aria-activedescendant'), options(root).at(-1).id, 'round to the last one');
        key(search, 'ArrowDown');
        key(search, 'Enter');
        await tick();
        assert.equal(dialogOf(root), null);
        assert.equal(changes().at(-1).round, ROUND_PAIRS);
        assert.equal(changes().at(-1).to, 'in');
        assert.equal(document.activeElement, root.querySelector('[data-tray-add]'));
        view.destroy();
    });

    test('a picker closed with Escape or its × takes nobody', async () => {
        const { view, root, log } = await mount('team');

        for (const close of [escape, (dialog) => dialog.querySelector('.btn-close').click()]) {
            root.querySelector('[data-tray-add]').click();
            type(dialogOf(root).querySelector('[role="combobox"]'), 'uma');
            close(dialogOf(root));
            await tick();
            assert.equal(dialogOf(root), null);
            assert.equal(document.activeElement, root.querySelector('[data-tray-add]'));
        }

        assert.deepEqual(log.acted, []);
        view.destroy();
    });

    test('a phone: the list of a pair, "Rename" from it, Escape changes nothing and goes back to the ⋯ of the pair', async () => {
        const { view, root, log } = await mount('cards', { phone: true });
        const menu = () => root.querySelector('[data-key="menu:t-corners"]');
        menu().click();
        await tick();
        lines(root)[0].click();
        await tick();
        const field = dialogOf(root).querySelector('input');
        assert.equal(document.activeElement, field);
        assert.equal(field.selectionEnd - field.selectionStart, 'Corners'.length, 'the old name is selected');
        field.value = 'Pinecones';
        escape(dialogOf(root));
        await tick();
        assert.equal(dialogOf(root), null);
        assert.equal(document.activeElement, menu());
        assert.deepEqual(log.acted, []);
        view.destroy();
    });

    test('the Android app\'s Back closes the <dialog> itself: nothing is done, nothing stays behind', async () => {
        const { view, root, log } = await mount('cards', { phone: true });
        const menu = () => root.querySelector('[data-key="menu:t-corners"]');
        menu().click();
        await tick();
        dialogOf(root).close();
        await tick();
        assert.equal(dialogOf(root), null);
        assert.equal(document.activeElement, menu());
        assert.deepEqual(log.acted, []);
        view.destroy();
    });

    test('a phone: "New pair" goes from the name to the first person with Enter, and can be made with the name alone', async () => {
        const { view, root, changes } = await mount('cards', { phone: true, state: smallState() });
        root.querySelector('[data-key="new"]').click();
        await tick();
        const [name, search] = dialogOf(root).querySelectorAll('input');
        assert.equal(document.activeElement, name);
        name.value = 'Pinecones';
        assert.equal(key(name, 'Enter').defaultPrevented, true);
        assert.equal(document.activeElement, search);
        dialogOf(root).querySelector('[data-dialog-submit]').click();
        await tick();
        assert.equal(dialogOf(root), null);
        assert.equal(changes()[0].op, 'newTeam');
        assert.equal(changes()[0].name, 'Pinecones');
        view.destroy();
    });
}
