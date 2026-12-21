// The guard of every load tool (target.js): `node --test tools/online-load/lib/` - no dependencies
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { originOf, pragueClock, pragueOffsetMinutes, productionWindowEnd, redactTokens, resolveTarget } from './target.js';

const at = (iso) => Date.parse(iso);

test('Prague is UTC+1 in winter and UTC+2 in summer, switching on the last Sundays of March and October at 01:00 UTC', () => {
    assert.equal(pragueOffsetMinutes(at('2026-12-29T04:30:00Z')), 60);
    assert.equal(pragueOffsetMinutes(at('2027-07-01T04:30:00Z')), 120);
    // 2027: summer time from Sun 28 March 01:00 UTC to Sun 31 October 01:00 UTC
    assert.equal(pragueOffsetMinutes(at('2027-03-28T00:59:59Z')), 60);
    assert.equal(pragueOffsetMinutes(at('2027-03-28T01:00:00Z')), 120);
    assert.equal(pragueOffsetMinutes(at('2027-10-31T00:59:59Z')), 120);
    assert.equal(pragueOffsetMinutes(at('2027-10-31T01:00:00Z')), 60);
    assert.deepEqual(pragueClock(at('2026-12-29T04:00:00Z')), { year: 2026, month: 12, day: 29, hour: 5, minute: 0 });
});

test('the window ends at 07:00 Prague time of the same day', () => {
    assert.equal(productionWindowEnd(at('2027-01-06T04:10:00Z')), at('2027-01-06T06:00:00Z'));
    assert.equal(productionWindowEnd(at('2027-06-06T03:10:00Z')), at('2027-06-06T05:00:00Z'));
});

test('local is the default and never a public site of ours', () => {
    assert.equal(resolveTarget({}).baseUrl, 'http://online-load-web:8080');
    assert.equal(resolveTarget({ prefix: 'x' }).baseUrl, 'http://x-web:8080');
    assert.equal(resolveTarget({ baseUrl: 'http://localhost:8080/' }).baseUrl, 'http://localhost:8080');
    assert.equal(resolveTarget({ spoofIps: true }).target, 'local');

    for (const url of ['https://myspeedpuzzling.com', 'https://www.myspeedpuzzling.com', 'https://sandbox.myspeedpuzzling.com', 'https://speedpuzzling.cz']) {
        assert.throws(() => resolveTarget({ baseUrl: url }), /TARGET=local refuses/);
    }
});

test('local is an allow-list: no trailing dot, user part, public IP or other public host slips through', () => {
    for (const url of ['http://127.0.0.1:8080', 'http://[::1]:8080', 'http://msp.localhost', 'http://web.test:8080', 'http://olt-web:8080', 'http://olt2-web:8080', 'http://speedpuzzlingcz-web-1:8080', 'http://host.docker.internal:8080']) {
        assert.equal(resolveTarget({ baseUrl: url }).target, 'local', url);
    }

    const refused = [
        'https://myspeedpuzzling.com./',
        'https://sandbox.myspeedpuzzling.com.',
        'https://x@myspeedpuzzling.com',
        'http://olt-web:8080@myspeedpuzzling.com/',
        'https://user:pass@localhost',
        'http://203.0.113.7',
        'http://10.0.0.5:8080',
        'https://example.com',
        'http://localhost.example.com',
        'http://%6dyspeedpuzzling.com',
        'http://olt-web\\@myspeedpuzzling.com',
        'ftp://localhost',
        // A dotless number is an IPv4 address to fetch and Chromium (203.0.113.7 = 3405803777)
        'http://3405803777',
        'http://0x7f000001',
        'http://2130706433:8080',
        'http://0xcb007107',
        'http://017700000001',
    ];

    for (const url of refused) {
        assert.throws(() => resolveTarget({ baseUrl: url }), /refuses|goes only to|user part|Not an http/, url);
    }

    // The other targets compare the real host too
    assert.throws(() => resolveTarget({ target: 'sandbox', baseUrl: 'https://sandbox.myspeedpuzzling.com@evil.test' }), /user part/);
});

test('originOf compares scheme, host and port', () => {
    assert.equal(originOf('https://sandbox.myspeedpuzzling.com/en/compete/abc'), 'https://sandbox.myspeedpuzzling.com');
    assert.equal(originOf('HTTPS://Sandbox.MySpeedPuzzling.com:443/x'), 'https://sandbox.myspeedpuzzling.com');
    assert.equal(originOf('http://olt-web:8080/en'), 'http://olt-web:8080');
    assert.notEqual(originOf('http://sandbox.myspeedpuzzling.com/x'), originOf('https://sandbox.myspeedpuzzling.com'));
    assert.notEqual(originOf('https://sandbox.myspeedpuzzling.com:8443/x'), originOf('https://sandbox.myspeedpuzzling.com'));
    assert.throws(() => originOf('https://x@sandbox.myspeedpuzzling.com'), /user part/);
});

test('sandbox has its one address', () => {
    assert.equal(resolveTarget({ target: 'sandbox' }).baseUrl, 'https://sandbox.myspeedpuzzling.com');
    assert.throws(() => resolveTarget({ target: 'sandbox', baseUrl: 'https://myspeedpuzzling.com' }), /names another host/);
    assert.throws(() => resolveTarget({ target: 'sandbox', spoofIps: true }), /SPOOF_IPS/);
    assert.throws(() => resolveTarget({ target: 'staging' }), /TARGET must be one of/);
});

test('production needs the flag and, for a load run, the 05:00-07:00 window for its whole length', () => {
    const inside = at('2026-12-29T04:05:00Z');
    const tenMinutes = 10 * 60000;

    assert.throws(() => resolveTarget({ target: 'production', nowMs: inside, durationMs: tenMinutes }), /ALLOW_PRODUCTION=yes/);
    assert.throws(() => resolveTarget({ target: 'production', allowProduction: 'true', nowMs: inside, durationMs: tenMinutes }), /ALLOW_PRODUCTION=yes/);

    const ok = resolveTarget({ target: 'production', allowProduction: 'yes', nowMs: inside, durationMs: tenMinutes });
    assert.equal(ok.baseUrl, 'https://myspeedpuzzling.com');
    assert.equal(ok.windowEndMs, at('2026-12-29T06:00:00Z'));

    assert.throws(() => resolveTarget({ target: 'production', allowProduction: 'yes', nowMs: at('2026-12-29T03:59:00Z'), durationMs: tenMinutes }), /04:59/);
    assert.throws(() => resolveTarget({ target: 'production', allowProduction: 'yes', nowMs: at('2026-12-29T06:00:00Z'), durationMs: tenMinutes }), /07:00/);
    assert.throws(() => resolveTarget({ target: 'production', allowProduction: 'yes', nowMs: at('2026-12-29T05:55:00Z'), durationMs: tenMinutes }), /would end after 07:00 .* 5 min are left/);
    assert.throws(() => resolveTarget({ target: 'production', allowProduction: 'yes', nowMs: inside }), /needs its duration/);
    assert.throws(() => resolveTarget({ target: 'production', allowProduction: 'yes', baseUrl: 'https://sandbox.myspeedpuzzling.com', nowMs: inside, durationMs: tenMinutes }), /another host/);
});

test('seeding and clean-up on production need the flag, not the window', () => {
    const evening = at('2027-01-05T18:00:00Z');

    assert.equal(resolveTarget({ target: 'production', allowProduction: 'yes', kind: 'setup', nowMs: evening }).target, 'production');
    assert.throws(() => resolveTarget({ target: 'production', kind: 'setup', nowMs: evening }), /ALLOW_PRODUCTION=yes/);
});

test('personal link tokens never reach a log', () => {
    const token = '7Hq3kZ9xVbN2mPwR4tYc8D';

    assert.equal(redactTokens(`GET https://x/api/compete/${token}/state`), 'GET https://x/api/compete/<token>/state');
    assert.equal(redactTokens(`https://x/en/compete/${token}#paired`), 'https://x/en/compete/<token>#paired');
});
