/*
 * The paywall's silent recovery of store purchases the server has not attached yet
 * (docs/features/mobile-apps/store-billing-bridge.md, `connect` → `owned`, decision 4): the app was killed between the
 * store sheet and the attach POST, or that POST failed. The paywall is rendered only for players the server sees
 * without a paid subscription, so whatever the device's store account owns of ours is posted once to the attach route.
 *
 * Once means once per item and tab for ATTEMPT_TTL_MS, remembered in sessionStorage before the POST: a reload, a Turbo
 * visit back to the paywall or a definitive answer that does not make the player a member never posts the same item
 * again, so no visit loop and no repeated POSTs. Only `failed` (our server busy, no network) releases the item, so the
 * next paywall visit tries it again - the case this recovery exists for. Pure (storage and clock passed in) - tests/store-owned-purchases-harness.mjs.
 */

export const ATTEMPT_TTL_MS = 30 * 60 * 1000;

const STORAGE_KEY = 'msp:store-owned-attached';

/**
 * The owned items worth an attach, as `{key, payload}`: iOS `{productId, jws}` (keyed by the transaction chain of the
 * JWS payload), Android `{productId, purchaseToken, state}` - only `purchased`, a pending purchase gives nothing yet.
 */
export function ownedToAttach(owned, store, googleProductId = 'membership') {
    if (!Array.isArray(owned)) {
        return [];
    }

    const items = [];
    const seen = new Set();

    for (const item of owned) {
        if (!item || typeof item !== 'object') {
            continue;
        }

        let entry = null;

        if (store === 'app_store') {
            if (typeof item.jws === 'string' && item.jws !== '') {
                entry = { key: `app_store:${appleChainKey(item.jws)}`, payload: { jws: item.jws } };
            }
        } else if (store === 'google_play') {
            const purchased = item.state === undefined || item.state === 'purchased';

            if (purchased && typeof item.purchaseToken === 'string' && item.purchaseToken !== '') {
                entry = {
                    key: `google_play:${item.purchaseToken}`,
                    payload: { purchaseToken: item.purchaseToken, productId: item.productId || googleProductId },
                };
            }
        }

        if (entry && !seen.has(entry.key)) {
            seen.add(entry.key);
            items.push(entry);
        }
    }

    return items;
}

/**
 * The chain of an App Store transaction JWS (`originalTransactionId` of its payload - only to tell items apart; the
 * server verifies the signature), else the whole JWS.
 */
export function appleChainKey(jws) {
    try {
        const part = jws.split('.')[1].replace(/-/g, '+').replace(/_/g, '/');
        const payload = JSON.parse(atob(part.padEnd(part.length + ((4 - (part.length % 4)) % 4), '=')));

        if (payload && (typeof payload.originalTransactionId === 'string' || typeof payload.originalTransactionId === 'number')) {
            return String(payload.originalTransactionId);
        }
    } catch (error) {
        // fall through
    }

    return jws;
}

/**
 * Which items were already tried in this tab: storage = sessionStorage (or anything with getItem/setItem; a throwing
 * one - private mode, blocked site data - falls back to memory for this page), now = () => ms.
 */
export function createOwnedAttachLedger(storage, now = () => Date.now()) {
    let memory = {};

    const read = () => {
        try {
            const raw = storage ? storage.getItem(STORAGE_KEY) : null;
            const parsed = raw ? JSON.parse(raw) : {};

            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (error) {
            return memory;
        }
    };

    const write = (attempts) => {
        memory = attempts;

        try {
            if (storage) storage.setItem(STORAGE_KEY, JSON.stringify(attempts));
        } catch (error) {
            // memory only
        }
    };

    const fresh = (attempts) => {
        const kept = {};
        const limit = now() - ATTEMPT_TTL_MS;

        Object.entries(attempts).forEach(([key, at]) => {
            if (typeof at === 'number' && at > limit) kept[key] = at;
        });

        return kept;
    };

    return {
        /** The items not tried within ATTEMPT_TTL_MS - and remembers them as tried now, before any POST */
        claim(items) {
            const attempts = fresh(read());
            const claimed = items.filter((item) => !(item.key in attempts));

            claimed.forEach((item) => { attempts[item.key] = now(); });
            write(attempts);

            return claimed;
        },

        /** Forget an item whose attach failed for now - the next visit tries it again */
        release(key) {
            const attempts = fresh(read());

            delete attempts[key];
            write(attempts);
        },
    };
}
