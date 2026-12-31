// What "Remember my filters" keeps and when it is used (assets/remembered_filters.js), for tests/RememberedFiltersScriptTest.php.
// Prints the observed facts as JSON.

import { registerHooks } from 'node:module';

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/turbo'
            ? { url: 'data:text/javascript,export const session = { navigator: { currentVisit: null } };', format: 'module', shortCircuit: true }
            : nextResolve(specifier, context);
    },
});

const { session } = await import('@hotwired/turbo');
const { RememberedFilters, isLeftHere } = await import('../assets/remembered_filters.js');

const NAMES = ['brand', 'pieces', 'owner_solved', 'sort'];
let stored = new Map();
let writes = 0;
let mode = 'works';
let now = 1000;
Date.now = () => now++;

const storage = () => {
    if (mode === 'blocked') throw new Error('SecurityError');

    return new Proxy({
        getItem: (key) => stored.get(key) ?? null,
        setItem: (key, value) => {
            if (mode === 'full') throw new Error('QuotaExceededError');
            writes++;
            stored.set(key, String(value));
        },
        removeItem: (key) => stored.delete(key),
    }, { ownKeys: () => [...stored.keys()], getOwnPropertyDescriptor: () => ({ enumerable: true, configurable: true }) });
};
const T1 = '2026-12-01T10:00:00';
const T2 = '2026-12-20T10:00:00';
const T3 = '2026-12-29T10:00:00';
const page = ({ player = 'ada', list = 'collection:c1', newest = T2, rows = 214 } = {}) => new RememberedFilters({ player, list, seen: { newest, rows }, storage });
const visit = (given = {}, { address = '', asLeft = false } = {}) => page(given).opens({ address, names: NAMES, asLeft })?.toString() ?? null;
const fresh = (chosen = 'brand=Quillfish&pieces=1000') => {
    stored = new Map();
    mode = 'works';
    page().turn(true, chosen);
    writes = 0;
};
const facts = {};

stored = new Map();
page().changed('brand=Quillfish');
facts.offAtFirst = { isOn: page().isOn, opens: visit(), kept: stored.size };

fresh('brand=Quillfish&pieces=1000&sort=name&q=harbour');
facts.kept = { opens: visit(), writes, entry: [...stored.values()].join().includes('harbour') };
page().changed('brand=Quillfish&pieces=1000&sort=name&q=another');
facts.typedOnly = writes;
page().changed('');
facts.cleared = { opens: visit(), isOn: page().isOn };
page().turn(false, '');
facts.switchedOff = { isOn: page().isOn, kept: stored.size };

fresh();
const ROOM = { height: 83, width: 1280, language: 'en', letters: '16px' };
const room = () => JSON.parse([...stored.values()][0]).room ?? null;
page().tookRoom('brand=Quillfish&pieces=1000&q=typed', ROOM);
page().tookRoom('brand=Quillfish&pieces=1000', ROOM);
facts.room = { kept: room(), writes, opens: visit() };
page().tookRoom('pieces=1000', { ...ROOM, height: 36 });
facts.room.ofOthers = room();
page().changed('brand=Quillfish&pieces=1000&q=another');
facts.room.typed = room();
page().changed('pieces=1000');
facts.room.changed = room();
page().turn(false, '');
page().tookRoom('', ROOM);
facts.room.off = stored.size;

fresh();
facts.address = {
    filter: visit({}, { address: '?owner_solved=1' }),
    typed: visit({}, { address: '?q=harbour' }),
    somethingElse: visit({}, { address: '?return=%2Fen%2Fhome&in_app=1' }),
    asLeft: visit({}, { asLeft: true }),
    writes,
};

facts.others = {
    anotherPlayer: visit({ player: 'eve' }),
    nobody: visit({ player: '' }),
    anotherList: visit({ list: 'collection:c2' }),
    nobodyTurnsOn: page({ player: '' }).turn(true, 'brand=Quillfish'),
    firstPlayerAgain: visit(),
};

fresh();
facts.added = { first: visit({ newest: T3, rows: 215 }), isOn: page().isOn, writes, next: visit({ newest: T3, rows: 215 }) };
fresh();
facts.movedHereWithItsOldDay = { first: visit({ rows: 215 }), next: visit({ rows: 215 }) };
fresh();
facts.addedByLink = { first: visit({ newest: T3, rows: 215 }, { address: '?brand=Papermoon' }), next: visit({ newest: T3, rows: 215 }) };
fresh();
facts.newestRemoved = { without: visit({ newest: T1, rows: 213 }), undone: visit(), writes };
fresh();
page().changed('pieces=500');
facts.filterChangedBeforeUndo = visit();
fresh();
facts.edited = { opens: visit(), writes };

// Back into the middle of a big list: the page's first row is an older one, and a filter is changed there
fresh();
page({ newest: T1 }).changed('pieces=500');
facts.changedFarDown = visit();

fresh();
const [first, second] = [page(), page()];
first.changed('brand=Papermoon');
second.changed('pieces=500');
facts.twoTabs = visit();
first.turn(false, '');
second.changed('pieces=300');
facts.offInAnotherTab = page().isOn;

fresh();
const [key, value] = [...stored][0];
facts.unknown = Object.fromEntries(Object.entries({
    later: JSON.stringify({ ...JSON.parse(value), v: 2 }),
    broken: '{"v":1',
    half: '{"v":1,"at":1}',
    nothing: 'null',
}).map(([name, text]) => {
    stored.set(key, text);

    return [name, visit()];
}));
facts.unknownThenOn = page().turn(true, 'brand=Quillfish') && visit();

stored = new Map([['msp-first-rows', '{}']]);
Array.from({ length: 53 }, (_, index) => page({ list: `collection:n${index}` }).turn(true, 'pieces=500'));
facts.many = { kept: stored.size, oldest: visit({ list: 'collection:n0' }), third: visit({ list: 'collection:n2' }), fourth: visit({ list: 'collection:n3' }), others: stored.has('msp-first-rows') };

fresh();
mode = 'blocked';
facts.blocked = { opens: visit(), turned: page({ list: 'x' }).turn(true, 'pieces=500'), off: page().turn(false, '') };
mode = 'full';
facts.full = { opens: visit(), turned: page({ list: 'x' }).turn(true, 'pieces=500') };

const arrives = (action, type, refresh = {}) => {
    session.navigator.currentVisit = action === null ? null : { action, refresh };
    globalThis.window = { performance: { getEntriesByType: () => [{ type }] } };

    return isLeftHere();
};
facts.leftHere = {
    back: arrives('restore', 'navigate'),
    link: arrives('advance', 'reload'),
    refreshInPlace: arrives('replace', 'navigate', { scroll: 'preserve' }),
    reload: arrives(null, 'reload'),
    browserBack: arrives(null, 'back_forward'),
    typed: arrives(null, 'navigate'),
};

console.log(JSON.stringify(facts));
