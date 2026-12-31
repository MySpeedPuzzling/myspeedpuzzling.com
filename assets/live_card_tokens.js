/*
 * The tokens of an iPhone's lock screen cards on their way to our server (docs/features/mobile-apps/lock-screen.md "Tokens").
 * The app hands each one out once per launch and cannot tell whether it got through, so a token waits on the device until the
 * server took it: tried again on the page, and by the next page. It never leaves for anywhere but our own address.
 */
const KEY = 'live-card-tokens';
const TRY_AGAIN_MS = [5000, 30000, 120000];
// Longer than a request takes: two pages do not send the same one at once (each start token gets a new secret)
const BUSY_MS = 30000;

/**
 * @param send (body) => Promise<{ status, secret }>, status 0 = the server was not reached
 * @param onSecret (secret) => boolean, false = nobody is there any more to hand it to the app
 */
export function createCardTokens({ storage, playerId, now, setTimer, send, onSecret }) {
    const read = () => {
        try {
            const kept = JSON.parse(storage.getItem(KEY));

            // What another player's session left is not ours to send
            return kept?.playerId === playerId && kept.waiting !== null && typeof kept.waiting === 'object' ? kept.waiting : {};
        } catch {
            return {};
        }
    };
    const change = (edit) => {
        const waiting = read();
        edit(waiting);

        try {
            if (Object.keys(waiting).length === 0) {
                storage.removeItem(KEY);
            } else {
                storage.setItem(KEY, JSON.stringify({ playerId, waiting }));
            }
        } catch {
            // Full or closed: this page still sends what it was given
        }
    };
    const nameOf = (body) => body.cardId ?? 'start';

    async function register(body, attempt = 0) {
        const name = nameOf(body);
        const isStill = (waiting) => waiting[name]?.body.token === body.token;
        change((waiting) => {
            waiting[name] = { body, triedAt: now() };
        });

        const { status, secret } = await send(body);
        const isLater = status === 0 || status === 429 || status >= 500;
        // A page's own key ran out (403) or the session (401): the next page has a new one
        const isForNextPage = status === 401 || status === 403;

        if (status >= 200 && status < 300 && typeof secret === 'string' && onSecret(secret) === false) {
            // The page went meanwhile, the app would keep its old secret: the next page asks for a new one
            change((waiting) => {
                if (isStill(waiting)) {
                    waiting[name].triedAt = 0;
                }
            });
        } else if (!isLater && !isForNextPage) {
            change((waiting) => {
                if (isStill(waiting)) {
                    delete waiting[name];
                }
            });
        } else if (isLater && attempt < TRY_AGAIN_MS.length) {
            setTimer(() => {
                // Taken by another page, or changed by Apple meanwhile
                if (isStill(read())) {
                    register(body, attempt + 1);
                }
            }, TRY_AGAIN_MS[attempt]);
        }
    }

    return {
        take(data) {
            return register({ installationId: data.installationId, environment: data.environment, cardId: data.cardId ?? null, token: data.token });
        },
        // What an earlier page did not get through
        sendWaiting() {
            Object.values(read())
                .filter((entry) => Math.abs(now() - entry.triedAt) > BUSY_MS)
                .forEach((entry) => register(entry.body));
        },
    };
}
