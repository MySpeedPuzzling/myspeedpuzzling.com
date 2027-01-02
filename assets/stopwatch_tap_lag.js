/**
 * How long the taps of the others needed to this phone, for the try with two real phones (docs/features/stopwatch.md "The same clock"):
 * until the live news was here, and until the screen had changed. Only an admin's page asks for it, in one small English line.
 * Both numbers are the server's now less the tap's moment, so they carry the error of the two clocks (about half a way to the server).
 *
 * A pure module: the moments and the storage are handed in (tests/stopwatch-same-clock-harness.mjs).
 */
const KEPT_KEY = 'stopwatch-tap-lag';
const KEPT = 20;
// More is no way through the net: one of the two phones had no signal, or the clock was kept going from a Stop long ago
const WITHOUT_SIGNAL_MS = 10_000;

export function createTapLag(storage) {
    const kept = readKept(storage);

    return {
        /**
         * @param {'news'|'screen'} until
         * @param {number} tappedAtMs    the tap's moment by the server's clock: each tap counts once
         * @param {number} nowMs         by the same clock
         * @param {number} watchingSince by the same clock: a phone that was asleep or turned away at the tap measures its sleep
         */
        note(until, tappedAtMs, nowMs, watchingSince) {
            if (tappedAtMs < watchingSince || kept[until].some(([at]) => at === tappedAtMs)) {
                return;
            }

            kept[until] = [...kept[until], [tappedAtMs, Math.max(0, nowMs - tappedAtMs)]].slice(-KEPT);

            try {
                storage.setItem(KEPT_KEY, JSON.stringify(kept));
            } catch {
                // Full or blocked: the line begins again with the next page
            }
        },
        words() {
            const said = [['news', 'until the news'], ['screen', 'until the screen']]
                .filter(([until]) => kept[until].length > 0)
                .map(([until, words]) => {
                    const all = kept[until].map(([, lag]) => lag);
                    const lags = all.filter((lag) => lag <= WITHOUT_SIGNAL_MS).sort((one, other) => one - other);
                    const others = all.length - lags.length;
                    const seconds = (ms) => `${(ms / 1000).toFixed(1)} s`;
                    const longer = others === 0 ? '' : `, ${others} over 10 s`;

                    if (lags.length === 0) {
                        return `${words}${longer.slice(1)}`;
                    }

                    return `${words} typical ${seconds(lags[Math.floor((lags.length - 1) / 2)])}, worst ${seconds(lags[lags.length - 1])} (${lags.length})${longer}`;
                });

            return said.length === 0 ? '' : `Last ${KEPT} taps of others: ${said.join('; ')}`;
        },
    };
}

function readKept(storage) {
    try {
        const kept = JSON.parse(storage.getItem(KEPT_KEY) ?? 'null');

        if (Array.isArray(kept?.news) && Array.isArray(kept.screen)) {
            return kept;
        }
    } catch {
        // Begins again
    }

    return { news: [], screen: [] };
}
