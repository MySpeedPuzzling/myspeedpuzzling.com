/**
 * The evening's other clients (evening.js; load-test.md §1.2-§1.3), each as its page behaves:
 *
 * - pairSecondDevice(): a second device joins a participant's filming phone the way venue.md §4 does it - the filming
 *   phone asks `POST /api/compete/{token}/pairing-code`, the second device opens the pairing page, types the code
 *   (the page's own form: CSRF field + Origin) and is sent to the personal link with `#paired`;
 * - signIn(): the sign-in form (email + password, the form's `_csrf_token`, same-origin Origin) - once, in setup();
 *   its cookies go to every host and spectator VU;
 * - host(): one tab of the control room - the page, then `live.json` every 2.5 s, every 1 s in the countdown
 *   (online_control_controller.js POLL_MS / COUNTDOWN_POLL_MS), the people every 60 s and the hosts' messages every 20 s;
 * - spectator(): "Watch the stage" of the event day (online_stage_watch_controller.js) - the page, its state every 15 s
 *   and soon after a signal, the key of the day's public stage meeting once (`stage/watch/token`: a hidden viewer at
 *   RealtimeKit, never the hall), the people every 60 s; its EventSource on the day's public stopwatch topics is
 *   spectatorStream() in its own VU. (The round's studio took spectators until 2026-12: its watch key is retired.)
 */

import http from 'k6/http';
import sse from 'k6/x/sse';
import { sleep } from 'k6';
import * as metrics from './metrics.js';

const API_TIMEOUT = '15s';
const HOST_POLL_MS = 2500;
const HOST_COUNTDOWN_POLL_MS = 1000;
const PEOPLE_EVERY_MS = 60000;
const HOST_MESSAGES_EVERY_MS = 20000;
const COUNTDOWN_MS = 10000;
const RECONNECT_BACKOFF_MS = [1000, 2000, 4000, 8000, 15000, 30000];

function tagged(endpoint, method, url, body, params = {}) {
    const res = http.request(method, url, body, {
        timeout: API_TIMEOUT,
        redirects: 0,
        ...params,
        tags: { endpoint, phase: params.phase ?? 'waiting' },
    });

    metrics.reqDuration.add(res.timings.duration, { endpoint, phase: params.phase ?? 'waiting' });
    metrics.reqCount.add(1, { endpoint, sc: metrics.statusClass(res.status) });

    return res;
}

function json(res) {
    try {
        return typeof res.body === 'string' ? JSON.parse(res.body) : null;
    } catch (e) {
        return null;
    }
}

function hiddenInput(html, name) {
    const match = String(html ?? '').match(new RegExp(`<input[^>]*name="${name}"[^>]*value="([^"]*)"`))
        ?? String(html ?? '').match(new RegExp(`<input[^>]*value="([^"]*)"[^>]*name="${name}"`));

    return match ? match[1] : null;
}

// k6 has no URL class: an address the page gives, made absolute against the site
function absolute(url, baseUrl) {
    if (/^https?:\/\//i.test(url)) {
        return url;
    }

    return `${baseUrl.replace(/\/+$/, '')}/${String(url).replace(/^\/+/, '')}`;
}

// The first finite number under this key anywhere in an answer (live.json nests the round's clock)
function findNumber(value, key, depth = 0) {
    if (value === null || typeof value !== 'object' || depth > 4) {
        return null;
    }

    if (Number.isFinite(value[key])) {
        return value[key];
    }

    for (const child of Object.values(value)) {
        const found = findNumber(child, key, depth + 1);

        if (found !== null) {
            return found;
        }
    }

    return null;
}

/**
 * The second device of a participant: pairs with the filming phone's device id. Returns true when the pairing page
 * sent this device to the personal link.
 */
export function pairSecondDevice({ baseUrl, token, cameraDeviceId, controlsDeviceId, headers }) {
    const codeRes = tagged('pairing_code', 'POST', `${baseUrl}/api/compete/${token}/pairing-code`, JSON.stringify({ deviceId: cameraDeviceId }), {
        headers: { ...headers, 'Content-Type': 'application/json', Accept: 'application/json' },
        phase: 'join',
    });
    const code = json(codeRes)?.code;

    if (codeRes.status !== 200 || typeof code !== 'string') {
        metrics.pairingFailures.add(1, { step: 'code' });

        return false;
    }

    const pageRes = tagged('pair_page', 'GET', `${baseUrl}/en/pair`, null, { headers: { ...headers, Accept: 'text/html' }, phase: 'join' });
    const csrf = hiddenInput(pageRes.body, '_token');

    if (pageRes.status !== 200 || csrf === null) {
        metrics.pairingFailures.add(1, { step: 'page' });

        return false;
    }

    const res = tagged('pair', 'POST', `${baseUrl}/en/pair`, { _token: csrf, device: controlsDeviceId, code }, {
        headers: { ...headers, Accept: 'text/html', Origin: baseUrl, Referer: `${baseUrl}/en/pair` },
        phase: 'join',
    });
    const location = String(res.headers.Location ?? res.headers.location ?? '');

    if (res.status !== 303 || !location.includes('#paired')) {
        metrics.pairingFailures.add(1, { step: 'pair' });

        return false;
    }

    metrics.pairings.add(1);

    return true;
}

/**
 * Signs in through the form; the session's cookies for the other VUs ({name: value}) - throws when it did not work
 */
export function signIn({ baseUrl, email, password }) {
    const page = tagged('login', 'GET', `${baseUrl}/login`, null, { headers: { Accept: 'text/html' }, phase: 'join' });
    const csrf = hiddenInput(page.body, '_csrf_token');

    if (page.status !== 200 || csrf === null) {
        throw new Error(`The sign-in page answered ${page.status} without its form`);
    }

    const res = tagged('login', 'POST', `${baseUrl}/login`, { email, password, _csrf_token: csrf }, {
        headers: { Accept: 'text/html', Origin: baseUrl, Referer: `${baseUrl}/login` },
        phase: 'join',
    });
    const location = String(res.headers.Location ?? res.headers.location ?? '');

    if (res.status < 300 || res.status >= 400 || location.includes('/login')) {
        throw new Error(`Signing in did not work (${res.status}) - check HOST_EMAIL / HOST_PASSWORD`);
    }

    const cookies = {};

    for (const [name, values] of Object.entries(http.cookieJar().cookiesForURL(baseUrl))) {
        cookies[name] = values[0];
    }

    return cookies;
}

export function useCookies(baseUrl, cookies) {
    const jar = http.cookieJar();

    for (const [name, value] of Object.entries(cookies ?? {})) {
        jar.set(baseUrl, name, value);
    }
}

function phaseAt(startedAtMs, nowMs) {
    if (startedAtMs === null) {
        return 'waiting';
    }

    if (Math.abs(nowMs - startedAtMs) <= 3000) {
        return 'start';
    }

    return nowMs < startedAtMs ? 'waiting' : 'running';
}

/**
 * One tab of the control room until endAt
 */
export function host({ baseUrl, roundId, endAt, index }) {
    const headers = { 'User-Agent': `msp-online-load/1 (k6; host tab ${index + 1})` };

    tagged('control_page', 'GET', `${baseUrl}/en/online-rounds/${roundId}/control`, null, { headers: { ...headers, Accept: 'text/html' }, phase: 'join' });

    let startedAtMs = null;
    let nextPeople = 0;
    let nextMessages = 0;
    // The tabs of one host opened one after another
    sleep(Math.random() * 2);

    while (Date.now() < endAt) {
        const now = Date.now();
        const phase = phaseAt(startedAtMs, now);
        const live = json(tagged('live', 'GET', `${baseUrl}/en/online-rounds/${roundId}/live.json`, null, { headers: { ...headers, Accept: 'application/json' }, phase }));
        startedAtMs = findNumber(live, 'startedAtMs') ?? startedAtMs;

        if (now >= nextPeople) {
            nextPeople = now + PEOPLE_EVERY_MS;
            tagged('host_people', 'GET', `${baseUrl}/en/online-rounds/${roundId}/people.json`, null, { headers: { ...headers, Accept: 'application/json' }, phase });
        }

        if (now >= nextMessages) {
            nextMessages = now + HOST_MESSAGES_EVERY_MS;
            tagged('host_messages', 'GET', `${baseUrl}/en/online-rounds/${roundId}/messages`, null, { headers: { ...headers, Accept: 'application/json' }, phase });
        }

        const inCountdown = startedAtMs !== null && startedAtMs > Date.now() && startedAtMs - Date.now() <= COUNTDOWN_MS;
        sleep(Math.min(inCountdown ? HOST_COUNTDOWN_POLL_MS : HOST_POLL_MS, Math.max(0, endAt - Date.now())) / 1000);
    }
}


// "Watch the stage" (online_stage_watch_controller.js, watch_view.js, people.js): the state every POLL_MS and 0-2 s after
// a signal, the people's net read, the key's waits
const STAGE_POLL_MS = 15000;
const STAGE_SIGNAL_SPREAD_MS = 2000;
const STAGE_PEOPLE_NET_MS = 60000;
const STAGE_KEY_RETRY_MS = [2000, 5000, 10000, 20000, 30000, 60000];
const STAGE_FULL_RETRY_MS = 60000;
const STAGE_LIMITED_RETRY_MS = 60000;
const STAGE_LIMITED_SPREAD_MS = 2000;
const STAGE_JITTER = 0.2;

function jittered(ms) {
    return Math.round(ms * (1 - STAGE_JITTER + 2 * STAGE_JITTER * Math.random()));
}

// An attribute printed with Twig's `e('html_attr')`: hex/decimal entities and the four named ones, in one pass
function decodeAttribute(value) {
    return value.replace(/&(#x[0-9a-f]+|#[0-9]+|quot|amp|lt|gt|apos);/gi, (whole, name) => {
        const lower = name.toLowerCase();

        if (lower.startsWith('#x')) {
            return String.fromCodePoint(parseInt(lower.slice(2), 16));
        }

        if (lower.startsWith('#')) {
            return String.fromCodePoint(parseInt(lower.slice(1), 10));
        }

        return { quot: '"', amp: '&', lt: '<', gt: '>', apos: "'" }[lower] ?? whole;
    });
}

/**
 * What the stage watch page hands its controller: urls {state, token, people, time} (with the page's `?day=`), the day's
 * public stopwatch topics and the Mercure hub - null when the page is not the open stage (closed page, 404)
 */
export function stageWatchConfig(html) {
    const raw = (name) => {
        const match = String(html ?? '').match(new RegExp(`data-online-stage-watch-${name}-value="([^"]*)"`));

        return match ? decodeAttribute(match[1]) : null;
    };

    try {
        const urls = JSON.parse(raw('urls') ?? 'null');
        const topics = JSON.parse(raw('topics') ?? 'null');
        const mercureUrl = raw('mercure-url');

        if (typeof urls?.state !== 'string' || typeof urls?.token !== 'string' || typeof urls?.people !== 'string' || !Array.isArray(topics)) {
            return null;
        }

        return { urls, topics, mercureUrl };
    } catch (e) {
        return null;
    }
}

function spectatorHeaders(index, spoofIps, suffix = '') {
    const headers = { 'User-Agent': `msp-online-load/1 (k6; spectator ${index + 1}${suffix})` };

    if (spoofIps) {
        // Every spectator its own client IP (local stack only, lib/target.js): the watch limits count per IP, real
        // spectators come from many addresses. 198.19.0.0/16 = the benchmarking range's other half (phones: 198.18)
        headers['X-Forwarded-For'] = `198.19.${Math.floor(index / 250)}.${(index % 250) + 1}`;
    }

    return headers;
}

export function stageWatchUrl(baseUrl, competitionId) {
    return `${baseUrl}/en/online-competitions/${competitionId}/stage/watch`;
}

/**
 * "Watch the stage" until endAt, as online_stage_watch_controller.js asks (its EventSource is spectatorStream(), another
 * VU): the page; the state at once and every STAGE_POLL_MS (`…/stage/watch/state`, the clock's offset from its
 * `serverNowMs` - no `/-/time`); the hidden viewer's key once (`…/stage/watch/token`; `stage_full` again in ~60 s,
 * 429 after Retry-After, other failures after the page's growing waits); the people once the key is there and every
 * NET_MS (people.js - the meeting's join loads them); a 404 from the state or the key closes the page.
 *
 * Signals the stream would bring (they are in the other VU) are stood in for: a read 0-2 s after the stream opens, at the
 * stage's `changesAtMs`, and after every `online.board` push - `boardSignals(startedAtMs)` = the server moments the
 * participants of this run finish or time out (their planned finishes, evening.js). Pushes of `online.stage` (a host
 * changing the stage) and the undo of a finish are not stood in for.
 */
export function spectator({ baseUrl, competitionId, endAt, index, spoofIps = false, boardSignals = () => [] }) {
    const headers = spectatorHeaders(index, spoofIps);
    const page = tagged('stage_watch_page', 'GET', stageWatchUrl(baseUrl, competitionId), null, { headers: { ...headers, Accept: 'text/html' }, phase: 'join' });
    const config = page.status === 200 ? stageWatchConfig(page.body) : null;

    if (page.status === 404) {
        // "Allow spectators" off, no live video that day, or a draft for somebody who may not edit it (WATCH_SIGNED_IN=1)
        metrics.stageWatchClosed.add(1);

        return;
    }

    if (config === null) {
        // Another answer, or a page without the controller's values (a redirect, a challenge page)
        metrics.stageWatchUnreadable.add(1);

        return;
    }

    const urls = { state: absolute(config.urls.state, baseUrl), token: absolute(config.urls.token, baseUrl), people: absolute(config.urls.people, baseUrl) };
    const json200 = { ...headers, Accept: 'application/json' };
    const now = () => Date.now();
    // server = local + offsetMs (the state's serverNowMs)
    let offsetMs = 0;
    let startedAtMs = null;
    let closed = false;
    let joined = false;
    let keyAttempts = 0;
    let signals = [];
    let signalsFor = null;
    let nextSignal = 0;
    let nextPoll = now() + STAGE_POLL_MS;
    // The stream VU opens 0.5 s after this one: its `open` = a read soon
    let readAt = now() + 500 + Math.random() * STAGE_SIGNAL_SPREAD_MS;
    let changesReadAt = null;
    let tokenAt = now();
    let peopleAt = null;

    const phase = () => phaseAt(startedAtMs === null ? null : startedAtMs - offsetMs, now());
    const close = () => {
        closed = true;
        metrics.stageWatchClosed.add(1);
    };
    const readSoon = (fromMs) => {
        if (readAt === null) {
            readAt = fromMs + Math.random() * STAGE_SIGNAL_SPREAD_MS;
        }
    };
    const read = () => {
        const w0 = now();
        const res = tagged('stage_watch_state', 'GET', urls.state, null, { headers: json200, phase: phase() });
        const w1 = now();

        if (res.status === 404) {
            close();

            return;
        }

        const data = res.status === 200 ? json(res) : null;

        if (data === null) {
            return;
        }

        if (Number.isFinite(data.serverNowMs)) {
            offsetMs = data.serverNowMs - (w0 + (w1 - w0) / 2);
        }

        const clock = data.round?.clock ?? null;
        startedAtMs = Number.isFinite(clock?.startedAtMs) ? clock.startedAtMs : null;

        if (startedAtMs !== null && signalsFor !== startedAtMs) {
            signalsFor = startedAtMs;
            signals = (boardSignals(startedAtMs, clock?.minutesLimit ?? null) ?? []).filter(Number.isFinite).sort((a, b) => a - b);
            nextSignal = 0;
        }

        // Nobody signals a host who went quiet: the page reads at the stage's changesAtMs (+250 ms, then spread)
        const changesAtMs = data.stage?.changesAtMs;
        changesReadAt = Number.isFinite(changesAtMs) ? changesAtMs - offsetMs + 250 : null;
    };
    const askKey = () => {
        const res = tagged('stage_watch_token', 'POST', urls.token, null, { headers: json200, phase: phase() });
        const error = json(res)?.error ?? null;
        tokenAt = null;

        if (res.status === 200) {
            metrics.stageWatchTokens.add(1);
            joined = true;
            peopleAt = now();
        } else if (res.status === 404) {
            close();
        } else if (res.status === 409 && error === 'stage_full') {
            metrics.stageFull.add(1);
            tokenAt = now() + jittered(STAGE_FULL_RETRY_MS);
        } else if (res.status === 429) {
            const seconds = parseInt(String(res.headers['Retry-After'] ?? res.headers['retry-after'] ?? ''), 10);
            tokenAt = now() + (Number.isFinite(seconds) && seconds > 0 ? seconds * 1000 : STAGE_LIMITED_RETRY_MS) + Math.round(STAGE_LIMITED_SPREAD_MS * Math.random());
        } else {
            tokenAt = now() + jittered(STAGE_KEY_RETRY_MS[Math.min(keyAttempts, STAGE_KEY_RETRY_MS.length - 1)]);
            keyAttempts += 1;
        }
    };

    // connect(): read() and join() at once
    read();

    while (!closed && now() < endAt) {
        const t = now();

        // A board push the stream would have brought: a read 0-2 s after it (one pending read takes them all)
        while (nextSignal < signals.length && signals[nextSignal] - offsetMs <= t) {
            readSoon(signals[nextSignal] - offsetMs);
            nextSignal += 1;
        }

        if (changesReadAt !== null && t >= changesReadAt) {
            changesReadAt = null;
            readSoon(t);
        }

        if (tokenAt !== null && t >= tokenAt) {
            askKey();
        } else if (readAt !== null && t >= readAt) {
            readAt = null;
            read();
        } else if (t >= nextPoll) {
            while (nextPoll <= t) {
                nextPoll += STAGE_POLL_MS;
            }

            read();
        } else if (joined && peopleAt !== null && t >= peopleAt) {
            peopleAt = t + STAGE_PEOPLE_NET_MS;
            tagged('stage_watch_people', 'GET', urls.people, null, { headers: json200, phase: phase() });
        }

        if (closed) {
            break;
        }

        const due = Math.min(
            tokenAt ?? Infinity,
            readAt ?? Infinity,
            nextPoll,
            joined && peopleAt !== null ? peopleAt : Infinity,
            changesReadAt ?? Infinity,
            nextSignal < signals.length ? signals[nextSignal] - offsetMs : Infinity,
            endAt,
        );
        const wait = Math.min(due - now(), 1000);

        if (wait > 0) {
            sleep(wait / 1000);
        }
    }
}

/**
 * "Watch the stage"'s EventSource: the day's public stopwatch topics the page names (`online.stage`, `online.board`, the
 * clocks), anonymous, reconnecting with a growing pause. The page is fetched once more here for its topics (not counted
 * in the request metrics - the spectator's own VU counts the page).
 */
export function spectatorStream({ baseUrl, competitionId, endAt, index, spoofIps = false }) {
    const headers = spectatorHeaders(index, spoofIps, '; stream');
    const page = http.get(stageWatchUrl(baseUrl, competitionId), { headers: { ...headers, Accept: 'text/html' }, tags: { endpoint: 'stage_watch_page', phase: 'join' }, redirects: 0 });
    const config = page.status === 200 ? stageWatchConfig(page.body) : null;

    if (config === null || !config.mercureUrl || config.topics.length === 0) {
        metrics.sseErrors.add(1);

        return;
    }

    // Mercure protocol 1.0: one `match=` per topic (online_stage_watch_controller.js startStream())
    const url = `${absolute(config.mercureUrl, baseUrl)}?${config.topics.map((topic) => `match=${encodeURIComponent(topic)}`).join('&')}`;
    let failures = 0;

    while (Date.now() < endAt) {
        const w0 = Date.now();
        let opened = false;

        const response = sse.open(url, { headers: { ...headers, Accept: 'text/event-stream' }, tags: { endpoint: 'mercure' } }, (client) => {
            client.on('open', () => {
                opened = true;
                failures = 0;
                metrics.sseConnects.add(1);
                metrics.sseConnect.add(Date.now() - w0);
            });
            client.on('event', (event) => {
                metrics.sseEvents.add(1);
                const data = (() => {
                    try {
                        return JSON.parse(event.data);
                    } catch (e) {
                        return null;
                    }
                })();

                if (Number.isFinite(data?.asOfMs)) {
                    metrics.sseEventLatency.add(Math.max(0, Date.now() - data.asOfMs));
                }

                if (Date.now() >= endAt) {
                    client.close();
                }
            });
            client.on('error', () => {
                metrics.sseErrors.add(1);
            });
        });

        if (!opened || response?.status !== 200) {
            failures += 1;
        }

        if (Date.now() < endAt) {
            sleep(RECONNECT_BACKOFF_MS[Math.min(Math.max(failures, 1), RECONNECT_BACKOFF_MS.length) - 1] / 1000);
        }
    }
}
