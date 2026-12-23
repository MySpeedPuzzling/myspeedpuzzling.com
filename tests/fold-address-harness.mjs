// Runs assets/fold_address.js (the fold an address names) through its scenarios and prints {scenario: "ok" | error} as
// JSON - tests/FoldAddressScriptTest.php asserts every one is "ok".

import assert from 'node:assert/strict';
import { idOf, openAddressed } from '../assets/fold_address.js';

// list > outer fold > section > inner fold > answer; "elsewhere" stands outside the list
const element = (tagName, id, parentElement) => ({ tagName, id, parentElement, open: false });
const page = () => {
    const body = element('BODY', '', null);
    const list = element('DIV', 'list', body);
    const outer = element('DETAILS', 'outer', list);
    const section = element('SECTION', 'part', outer);
    const inner = element('DETAILS', 'über-uns', section);
    const other = element('DETAILS', 'other', list);
    const elsewhere = element('DETAILS', 'elsewhere', body);
    const all = [body, list, outer, section, inner, other, elsewhere];
    list.ownerDocument = { getElementById: (id) => all.find((one) => one.id === id) ?? null };
    list.contains = (one) => {
        while (one && one !== list) {
            one = one.parentElement;
        }

        return one === list;
    };

    return { list, outer, section, inner, other, elsewhere };
};

const scenarios = {
    'a fold named by the address opens, the others stay closed'() {
        const { list, outer, other } = page();
        assert.equal(openAddressed(list, '#other'), other);
        assert.deepEqual([other.open, outer.open], [true, false]);
    },
    'every fold around the target opens with it'() {
        const { list, outer, inner, other } = page();
        assert.equal(openAddressed(list, '#%C3%BCber-uns'), inner);
        assert.deepEqual([outer.open, inner.open, other.open], [true, true, false]);
    },
    'a target that is no fold opens the one around it only'() {
        const { list, outer, section, inner } = page();
        assert.equal(openAddressed(list, '#part'), section);
        assert.deepEqual([outer.open, inner.open], [true, false]);
    },
    'nothing for no address, a broken one, an unknown one or one outside the list'() {
        const { list, elsewhere } = page();
        for (const hash of ['', '#', '#%E0%A4%A', '#nobody', '#elsewhere']) {
            assert.equal(openAddressed(list, hash), null, hash);
        }
        assert.equal(elsewhere.open, false);
        assert.equal(idOf('#a%20b'), 'a b');
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error.message);
    }
}

process.stdout.write(JSON.stringify(results));
