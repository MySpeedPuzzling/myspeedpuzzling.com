/**
 * The participant page's requests (docs/features/online-competitions/implementation-plan.md §3.1, contract §6): the
 * personal token in the path is the only credential - no cookies, no CSRF token, nothing that could start a session.
 * Every JSON answer carries `serverNowMs`, so every request is also a free clock sample (clock_sync.js observe()).
 *
 * Every call resolves (never rejects) to an answer the outboxes read (official_results_api.js shapes):
 * - {kind: 'ok', status, data}                  2xx with a JSON body
 * - {kind: 'client', status, data}              our JSON refusal (`{"error": code}`): unknown_link, invalid_json, …
 * - {kind: 'forbidden', status, data}           403 with our JSON
 * - {kind: 'server', status, retryAfter, busy}  5xx; and 408 / 425 / 429 or any 4xx without our JSON (a proxy, a ban
 *                                               page): `busy`, with Retry-After in ms when given
 * - {kind: 'auth', status}                      a redirect or a 2xx page that is not our JSON (a captive portal)
 * - {kind: 'offline'}                           no answer (no network, a timeout)
 *
 * connect() is the one call with the visitor's cookies: the signed-in "connect to my profile" POST (README §5.4) on the
 * site's main firewall, with its stateless CSRF token.
 *
 * fetch, the clocks and the abort timer are injected - pinned by tests/online-compete-harness.mjs.
 */

import { retryAfterMs } from '../official_results_api.js';
import { noAnswer } from './people.js';

export const REQUEST_TIMEOUT_MS = 15000;
const RETRYABLE_STATUSES = [408, 425, 429];
// Stands for the invitation's id in the studio answer's URL (CompetePageController::STUDIO_INVITE_PLACEHOLDER)
export const STUDIO_INVITE_PLACEHOLDER = '00000000-0000-0000-0000-000000000000';

async function readJson(response) {
    const type = response?.headers?.get?.('Content-Type') ?? '';

    if (!type.includes('application/json') && !type.includes('+json')) {
        return null;
    }

    try {
        return await response.json();
    } catch (e) {
        return null;
    }
}

/**
 * The answer of a response (and its JSON body, already read).
 */
export function readCompeteAnswer(response, data, now = Date.now()) {
    if (response === null || response === undefined) {
        return { kind: 'offline' };
    }

    if (response.type === 'opaqueredirect' || (response.status >= 300 && response.status < 400)) {
        return { kind: 'auth', status: response.status };
    }

    if (response.ok) {
        return data !== null && typeof data === 'object'
            ? { kind: 'ok', status: response.status, data }
            : { kind: 'auth', status: response.status };
    }

    const retryAfter = retryAfterMs(response.headers?.get?.('Retry-After') ?? null, now);

    if (response.status >= 500) {
        return { kind: 'server', status: response.status, retryAfter, busy: false };
    }

    if (RETRYABLE_STATUSES.includes(response.status) || typeof data?.error !== 'string') {
        return { kind: 'server', status: response.status, retryAfter, busy: true };
    }

    if (response.status === 403) {
        return { kind: 'forbidden', status: 403, data };
    }

    return { kind: 'client', status: response.status, data };
}

/**
 * The organiser replaced the link (or removed the participant): nothing this page sends will ever be taken.
 */
export function isDeadLink(answer) {
    return (answer?.kind === 'client' || answer?.kind === 'forbidden') && answer.data?.error === 'unknown_link';
}

// Reads of the panels that say their own trouble (people.js asks again, board_panel.js, messages_panel.js and
// winner_panel.js keep what they have and say it in their own line): their answers never move the page's connection
// line - a dead link still does
const PANEL_REQUESTS = Object.freeze(['people', 'partners', 'board', 'messages', 'sendMessage', 'giveaways', 'chooseGiveawayPrize', 'venue', 'lounge', 'loungeSend', 'loungeVoice', 'loungeCamera', 'loungeTable', 'tableVideoToken', 'loungeDelete', 'loungeReport', 'loungeBlock', 'profile', 'personCard', 'nextRound', 'earlierRounds']);

/**
 * Whether an answer of the request `name` counts toward the page's connection line (compete_controller.js noteAnswer())
 */
export function countsForConnection(name, answer) {
    return name !== 'connect' && (!PANEL_REQUESTS.includes(name) || isDeadLink(answer));
}

/**
 * @param {object} options
 * @param {{state: string, heartbeat: string, events: string, media: string, connect?: string|null, videoToken?: string|null, people?: string|null, board?: string|null, giveaways?: string|null, partners?: string|null, venue?: string|null, lounge?: string|null, timelapseVideo?: string|null, studioAnswer?: string|null}} options.urls
 * @param {function(string, object): Promise<Response>} [options.fetch]
 * @param {function(): number} [options.now]       the monotonic clock (performance.now)
 * @param {function(): number} [options.wallNow]   Date.now - a sample the phone slept through is refused by the clock
 * @param {function({t0: number, t1: number, w0: number, w1: number, serverNowMs: number}, string): void} [options.onSample]
 *        a clock sample (clock_sync.js observe()) and the name of the request it came with
 * @param {function(string, object): void} [options.onAnswer]  every answer, by request name (the connection status)
 * @param {number} [options.timeoutMs]
 */
export function createCompeteApi({
    urls,
    fetch: request = (...args) => globalThis.fetch(...args),
    now = () => globalThis.performance.now(),
    wallNow = () => Date.now(),
    onSample = () => {},
    onAnswer = () => {},
    timeoutMs = REQUEST_TIMEOUT_MS,
    schedule = (task, ms) => setTimeout(task, ms),
    cancel = (timer) => clearTimeout(timer),
}) {
    async function call(name, url, init, { timeoutMs: limitMs = timeoutMs } = {}) {
        if (typeof url !== 'string' || url === '') {
            return { kind: 'offline' };
        }

        const controller = typeof AbortController === 'undefined' ? null : new AbortController();
        const timer = controller === null ? null : schedule(() => controller.abort(), limitMs);
        const t0 = now();
        const w0 = wallNow();
        let answer;

        try {
            const response = await request(url, { ...init, signal: controller?.signal });
            // Headers in: the server answered - the body only adds download time to the round trip
            const t1 = now();
            const w1 = wallNow();
            const data = await readJson(response);

            if (Number.isFinite(data?.serverNowMs)) {
                try {
                    onSample({ t0, t1, w0, w1, serverNowMs: data.serverNowMs }, name);
                } catch (e) {
                    // The clock must never break a request
                }
            }

            answer = readCompeteAnswer(response, data, w1);
        } catch (e) {
            answer = { kind: 'offline' };
        } finally {
            if (timer !== null) {
                cancel(timer);
            }
        }

        try {
            onAnswer(name, answer);
        } catch (e) {
            // A listener must never break a request
        }

        return answer;
    }

    // `keepalive`: the request outlives the page going to the background or away (puzzler_away.js's away beat)
    function json(name, url, body, options) {
        return call(name, url, {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify(body ?? {}),
            credentials: 'omit',
            cache: 'no-store',
            redirect: 'manual',
            ...(options?.keepalive === true ? { keepalive: true } : {}),
        }, options);
    }

    return {
        state() {
            return call('state', urls.state, {
                method: 'GET',
                headers: { Accept: 'application/json' },
                credentials: 'omit',
                cache: 'no-store',
                redirect: 'manual',
            });
        },

        // `timeoutMs`: given up sooner before a start (round_state.js HEARTBEAT_TIMEOUT_MS); `keepalive`: the away beat
        heartbeat(body, { timeoutMs: limitMs, keepalive = false } = {}) {
            return json('heartbeat', urls.heartbeat, body, { timeoutMs: limitMs, keepalive });
        },

        events(body) {
            return json('events', urls.events, body);
        },

        media(body) {
            return json('media', urls.media, body);
        },

        /**
         * "Get ready for …" on the page of a round that is over (README §5.4, next_round_panel.js): `{roundId}` = the
         * state's `nextRound` - from now on the link opens that one
         */
        nextRound(body) {
            return json('nextRound', urls.nextRound ?? null, body);
        },

        /**
         * The link's own rounds that are over, besides the one on the page (earlier_rounds_panel.js): `{rounds: […]}`
         */
        earlierRounds() {
            return call('earlierRounds', urls.earlierRounds ?? null, {
                method: 'GET',
                headers: { Accept: 'application/json' },
                credentials: 'omit',
                cache: 'no-store',
                redirect: 'manual',
            });
        },

        /**
         * "Make my time-lapse" (venue.md §5): `{consent: bool}` → `{timelapse: bool}` (off whatever was asked while the
         * media consent is withdrawn). A page without the switch: never sent.
         */
        timelapse(body) {
            return json('timelapse', urls.timelapse ?? null, body);
        },

        /**
         * The person's time-lapse video (venue.md §5, timelapse_video_panel.js): GET → `{video: null|{status, watchUrl,
         * downloadUrl, shared, pageUrl, durationMs}}`; with `{shared: bool}` the owner's "Others can watch it" (POST)
         */
        timelapseVideo(body = null, { roundId = null } = {}) {
            // Of an earlier round of theirs (earlier_rounds_panel.js) - without it the round of the page
            const url = roundId === null || !urls.timelapseVideo ? urls.timelapseVideo ?? null : `${urls.timelapseVideo}?round=${encodeURIComponent(roundId)}`;

            if (body !== null) {
                return json('timelapseVideo', url, body);
            }

            return call('timelapseVideo', url, {
                method: 'GET',
                headers: { Accept: 'application/json' },
                credentials: 'omit',
                cache: 'no-store',
                redirect: 'manual',
            });
        },

        /**
         * A person's card (venue-parts.md §1, player_card.js): `{id, name, country, avatar, profileUrl, level, rating}`;
         * a person without a card for this viewer answers 404
         */
        personCard(participantId) {
            const template = typeof urls.personCard === 'string' ? urls.personCard : '';
            const valid = typeof participantId === 'string' && /^[0-9a-f-]{36}$/i.test(participantId);

            return call('personCard', template === '' || !valid ? null : template.replace(STUDIO_INVITE_PLACEHOLDER, participantId.toLowerCase()), {
                method: 'GET',
                headers: { Accept: 'application/json' },
                credentials: 'omit',
                cache: 'no-store',
                redirect: 'manual',
            });
        },

        /**
         * The result to the profile (venue-parts.md §1, profile_panel.js): GET → `{offered, on, result, firstTry, photo}`;
         * with a body `{on?, firstTry?, keepPhoto?, photoPublic?}` the person's answers (POST), answered the same way
         */
        profile(body = null, { roundId = null } = {}) {
            // Between two rounds: of the round on the page, the link may be at the next one already
            const url = roundId === null || !urls.profile ? urls.profile ?? null : `${urls.profile}?round=${encodeURIComponent(roundId)}`;

            if (body !== null) {
                return json('profile', url, body);
            }

            return call('profile', url, {
                method: 'GET',
                headers: { Accept: 'application/json' },
                credentials: 'omit',
                cache: 'no-store',
                redirect: 'manual',
            });
        },

        /**
         * The round's live board (venue-parts.md §2, board_panel.js): `{roundId, status, counts, rows: [{ids, state, place,
         * seconds, pieces}]}` - participant ids only, the names come from people()
         */
        board() {
            return call('board', urls.board ?? null, {
                method: 'GET',
                headers: { Accept: 'application/json' },
                credentials: 'omit',
                cache: 'no-store',
                redirect: 'manual',
            });
        },

        /**
         * Messages of the link's round (venue-parts.md §2, messages_panel.js): `after` = the last host message the page
         * has (paging by arrival) → `{roundId, messages: [{id, text, atMs}], more, mine: [{id, kind, claimedMs,
         * receivedMs, read, handled}]}`, with `next` = the same of the round that is next while the page stays with one that
         * is over (`nextAfter`: the last message of that one)
         */
        messages({ after = null, nextAfter = null } = {}) {
            const base = urls.messages ?? null;
            const query = Object.entries({ after, nextAfter })
                .filter(([, id]) => typeof id === 'string' && id !== '')
                .map(([name, id]) => `${name}=${encodeURIComponent(id)}`)
                .join('&');
            const url = base === null || query === '' ? base : `${base}?${query}`;

            return call('messages', url, {
                method: 'GET',
                headers: { Accept: 'application/json' },
                credentials: 'omit',
                cache: 'no-store',
                redirect: 'manual',
            });
        },

        /**
         * A message to the hosts: `{id, roundId, kind, text, claimedMs}` → `{id, sent}` or `{id, sent: false, refused}`
         */
        sendMessage(body) {
            return json('sendMessage', urls.messages ?? null, body);
        },

        /**
         * The winner's card (venue-parts.md §6, winner_panel.js): the link's own wins → `{wins: [{winnerId, giveawayId,
         * title, by, chosen, mayChoose, waitingFor, prizes: [{id, name, left}]}]}`
         */
        giveaways() {
            return call('giveaways', urls.giveaways ?? null, {
                method: 'GET',
                headers: { Accept: 'application/json' },
                credentials: 'omit',
                cache: 'no-store',
                redirect: 'manual',
            });
        },

        /**
         * Whom they play with in the event's pair and team rounds to come (venue-parts.md §9, partners_panel.js):
         * `{partners: [{roundId, round, state, names}]}`
         */
        partners() {
            return call('partners', urls.partners ?? null, {
                method: 'GET',
                headers: { Accept: 'application/json' },
                credentials: 'omit',
                cache: 'no-store',
                redirect: 'manual',
            });
        },

        /**
         * A prize chosen: `{winnerId, prizeId}` → `{chosen: true, wins}` or `{chosen: false, refused, wins}`
         */
        chooseGiveawayPrize(body) {
            return json('chooseGiveawayPrize', urls.giveaways ?? null, body);
        },

        /**
         * The lounge of the link's day (venue-parts.md §4, lounge_panel.js) - the same for everybody of the day, ids only:
         * `{lounge: null}` or `{lounge: {open, opensAtMs, closesAtMs, chat, handsForced, maxVoices, voices, hands, heard},
         * me: {id, refused, voice, hand}}`
         */
        venue() {
            return call('venue', urls.venue ?? null, {
                method: 'GET',
                headers: { Accept: 'application/json' },
                credentials: 'omit',
                cache: 'no-store',
                redirect: 'manual',
            });
        },

        /**
         * The lounge's chat (personal: whom the link's player blocked is left out): `after` = the last number the page has
         * → `{messages: [{id, from, host, text, atMs, seq}], more, deleted, last}`
         */
        lounge({ after = null, table = null } = {}) {
            const base = urls.lounge ?? null;
            // A table's chat (F3): `?table=` of the table the person sits at
            const query = [
                ...(Number.isInteger(after) ? [`after=${after}`] : []),
                ...(typeof table === 'string' && table !== '' ? [`table=${encodeURIComponent(table)}`] : []),
            ];
            const url = base === null || query.length === 0 ? base : `${base}?${query.join('&')}`;

            return call('lounge', url, {
                method: 'GET',
                headers: { Accept: 'application/json' },
                credentials: 'omit',
                cache: 'no-store',
                redirect: 'manual',
            });
        },

        /** A chat line `{id, text}` → `{id, done}` or `{id, done: false, refused}` */
        loungeSend(body) {
            return json('loungeSend', urls.lounge ?? null, body);
        },

        /** The microphone `{action: open|hand|stop}` → `{done, status, position}` or `{done: false, refused}` */
        loungeVoice(body) {
            return json('loungeVoice', urls.lounge ? `${urls.lounge}/voice` : null, body);
        },

        /** The person's camera for the lounge `{action: on|off, deviceId}` (F2) - the server decides, as for the microphone (the camera device only) */
        loungeCamera(body) {
            return json('loungeCamera', urls.lounge ? `${urls.lounge}/camera` : null, body);
        },

        /**
         * The tables (F3): `{action: open, tableId, name, knock}` / `{action: join, tableId}` / `{action: answer, tableId,
         * knockerId, letIn}` / `{action: leave}` → `{done, status}` or `{done: false, refused}`
         */
        loungeTable(body) {
            return json('loungeTable', urls.lounge ? `${urls.lounge}/table` : null, body);
        },

        /** A table's video key `{deviceId, tableId, role}` (F3) - only for who sits there now (`not_at_table` 409) */
        tableVideoToken(body) {
            return json('tableVideoToken', urls.lounge ? `${urls.lounge}/table/video-token` : null, body);
        },

        /** One's own chat line taken back `{id}` */
        loungeDelete(body) {
            return json('loungeDelete', urls.lounge ? `${urls.lounge}/delete` : null, body);
        },

        /** "Report" on somebody else's line `{id}` */
        loungeReport(body) {
            return json('loungeReport', urls.lounge ? `${urls.lounge}/report` : null, body);
        },

        /**
         * "Block" on somebody's line `{id}` (venue-parts.md §4) - the player's own blocklist, so the signed-in visitor's
         * cookies and the stateless CSRF token; only on a page the server gave the address (the link's own player)
         */
        loungeBlock({ id, csrfToken = '' }) {
            return call('loungeBlock', urls.loungeBlock ?? null, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
                body: JSON.stringify({ id }),
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'manual',
            });
        },

        /**
         * Two devices (venue.md §4): a pairing code for a second device, shown on `{deviceId}` →
         * `{code, expiresAtMs, pairUrl, qrSvg}`
         */
        pairingCode(body) {
            return json('pairingCode', urls.pairingCode ?? null, body);
        },

        /**
         * Live video (contract phase-1b.md §8): a token of a room of the round - `{deviceId, room: 'hall' | 'studio',
         * role: 'camera' | 'screen'}` → `{url, token, identity, room}`. No video parts on the page: never sent.
         */
        videoToken(body) {
            return json('videoToken', urls.videoToken ?? null, body);
        },

        /**
         * Who is who in the event, for the player of this link (people.js) - noAnswer() when there is none
         */
        async people() {
            const answer = await call('people', urls.people ?? null, {
                method: 'GET',
                headers: { Accept: 'application/json' },
                credentials: 'omit',
                cache: 'no-store',
                redirect: 'manual',
            });

            return answer.kind === 'ok' ? answer.data : noAnswer(answer.retryAfter ?? null);
        },

        /**
         * The answer to an invitation to the studio: 'join' | 'decline' → `{studio: {inviteId, status}}`
         * (`urls.studioAnswer` holds STUDIO_INVITE_PLACEHOLDER where the invitation's id goes).
         */
        studioAnswer({ inviteId, answer }) {
            const template = typeof urls.studioAnswer === 'string' ? urls.studioAnswer : '';
            const valid = typeof inviteId === 'string' && /^[0-9a-f-]{36}$/i.test(inviteId);

            return json('studioAnswer', template === '' || !valid ? null : template.replace(STUDIO_INVITE_PLACEHOLDER, inviteId), { answer });
        },

        /**
         * "Connect to my profile" (README §5.4) - the signed-in visitor's own cookies and the stateless CSRF token;
         * `confirm` = an organiser's explicit "This is me".
         */
        connect({ csrfToken = '', confirm = false } = {}) {
            const body = new URLSearchParams();
            body.set('_token', csrfToken);

            if (confirm) {
                body.set('confirm', '1');
            }

            return call('connect', urls.connect ?? null, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-CSRF-Token': csrfToken },
                body,
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'manual',
            });
        },
    };
}
