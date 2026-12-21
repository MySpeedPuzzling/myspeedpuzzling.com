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
 * - spectator(): the watch page (online_watch_controller.js) - the page, 3 × `/-/time`, the round's public state, the
 *   video key (`watch/token`: a hidden viewer at RealtimeKit), the people every 60 s, the state again 2 s before and
 *   1 s after GO and 1 s after the limit; its EventSource on the round's topic is spectatorStream() in its own VU.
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

function attribute(html, name) {
    const match = String(html ?? '').match(new RegExp(`${name}="([^"]*)"`));

    return match ? match[1].replace(/&quot;/g, '"').replace(/&amp;/g, '&').replace(/&#039;/g, "'") : null;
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

/**
 * The watch page until endAt. Returns what the page carries for its stream ({mercureUrl, topic}) via the callback.
 */
export function spectator({ baseUrl, roundId, endAt, index }) {
    const headers = { 'User-Agent': `msp-online-load/1 (k6; spectator ${index + 1})` };
    const page = tagged('watch_page', 'GET', `${baseUrl}/en/online-rounds/${roundId}/watch`, null, { headers: { ...headers, Accept: 'text/html' }, phase: 'join' });

    if (page.status !== 200) {
        // A draft's watch page answers 404 to anybody who may not edit it: WATCH_SIGNED_IN=1 (load-test.md §5)
        return;
    }

    for (let i = 0; i < 3; i++) {
        tagged('time', 'GET', `${baseUrl}/-/time`, null, { headers, phase: 'join' });
        sleep(0.15);
    }

    let state = json(tagged('watch_state', 'GET', `${baseUrl}/round-stopwatch-state/${roundId}`, null, { headers: { ...headers, Accept: 'application/json' }, phase: 'join' }));
    const token = tagged('watch_token', 'POST', `${baseUrl}/en/online-rounds/${roundId}/watch/token`, null, { headers: { ...headers, Accept: 'application/json' }, phase: 'join' });

    if (token.status === 200) {
        metrics.watchTokens.add(1);
    } else if (json(token)?.error === 'studio_full') {
        metrics.watchFull.add(1);
    }

    let nextPeople = 0;
    const checksDone = {};

    while (Date.now() < endAt) {
        const now = Date.now();
        const startedAtMs = Number.isFinite(state?.startedAtMs) ? state.startedAtMs : null;
        const phase = phaseAt(startedAtMs, now);

        if (now >= nextPeople) {
            nextPeople = now + PEOPLE_EVERY_MS;
            tagged('watch_people', 'GET', `${baseUrl}/en/online-rounds/${roundId}/watch/people`, null, { headers: { ...headers, Accept: 'application/json' }, phase });
        }

        // The page's checks: 2 s before GO, 1 s after it, 1 s after the limit (the push may have been missed)
        if (startedAtMs !== null) {
            const moments = [startedAtMs - 2000, startedAtMs + 1000];

            if (Number.isFinite(state?.minutesLimit)) {
                moments.push(startedAtMs + state.minutesLimit * 60000 + 1000);
            }

            for (const moment of moments) {
                const key = `${startedAtMs}:${moment}`;

                if (!checksDone[key] && now >= moment) {
                    checksDone[key] = true;
                    state = json(tagged('watch_state', 'GET', `${baseUrl}/round-stopwatch-state/${roundId}`, null, { headers: { ...headers, Accept: 'application/json' }, phase })) ?? state;
                }
            }
        } else if (now % 15000 < 1000) {
            // Without a start known the page learns it from its stream; a k6 spectator's stream is another VU
            state = json(tagged('watch_state', 'GET', `${baseUrl}/round-stopwatch-state/${roundId}`, null, { headers: { ...headers, Accept: 'application/json' }, phase })) ?? state;
        }

        sleep(Math.min(1, Math.max(0, endAt - Date.now()) / 1000));
    }
}

/**
 * The watch page's EventSource: the round's public stopwatch topic, anonymous, reconnecting with a growing pause
 */
export function spectatorStream({ baseUrl, roundId, endAt, index }) {
    const headers = { 'User-Agent': `msp-online-load/1 (k6; spectator ${index + 1}; stream)`, Accept: 'text/html' };
    const page = http.get(`${baseUrl}/en/online-rounds/${roundId}/watch`, { headers, tags: { endpoint: 'watch_page', phase: 'join' }, redirects: 0 });
    const mercureUrl = attribute(page.body, 'data-online-watch-mercure-url-value');
    const topic = attribute(page.body, 'data-online-watch-topic-value');

    if (page.status !== 200 || !mercureUrl || !topic) {
        metrics.sseErrors.add(1);

        return;
    }

    // Mercure protocol 1.0: `match=` (online_watch_controller.js)
    const url = `${absolute(mercureUrl, baseUrl)}?match=${encodeURIComponent(topic)}`;
    let failures = 0;

    while (Date.now() < endAt) {
        const w0 = Date.now();
        let opened = false;

        const response = sse.open(url, { headers: { 'User-Agent': headers['User-Agent'], Accept: 'text/event-stream' }, tags: { endpoint: 'mercure' } }, (client) => {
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
