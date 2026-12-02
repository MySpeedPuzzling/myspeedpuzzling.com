// Runs assets/store_owned_purchases.js for tests/StoreOwnedPurchasesScriptTest.php: reads {owned, store, steps} as JSON
// on stdin and prints, per step, the payloads the paywall would post. A fake sessionStorage (shared by the "tabs" of one
// run, or one that always throws) and a clock the steps move stand in for the browser.
import { readFileSync } from 'node:fs';
import { createOwnedAttachLedger, ownedToAttach } from '../assets/store_owned_purchases.js';

const input = JSON.parse(readFileSync(0, 'utf8'));

let now = 1_000_000_000_000;
const data = {};
const workingStorage = {
    getItem: (key) => (key in data ? data[key] : null),
    setItem: (key, value) => { data[key] = String(value); },
};
const throwingStorage = {
    getItem: () => { throw new Error('denied'); },
    setItem: () => { throw new Error('denied'); },
};

const results = [];

for (const step of input.steps) {
    if (step.op === 'advance') {
        now += step.ms;
        continue;
    }

    // One paywall visit: a fresh ledger over the same storage, as a reload or a Turbo visit creates
    const ledger = createOwnedAttachLedger(step.throwing ? throwingStorage : workingStorage, () => now);
    const claimed = ledger.claim(ownedToAttach(step.owned ?? input.owned, step.store ?? input.store));
    // The attach answered `failed` (503, no network) for these: released for the next visit
    if (step.attachFails) {
        claimed.forEach((item) => ledger.release(item.key));
    }
    results.push(claimed.map((item) => item.payload));
}

process.stdout.write(JSON.stringify(results));
