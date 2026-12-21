/**
 * Where a load tool may go - one module for every entry point (k6: participants.js, evening.js; Node: the browser
 * runner and seed.mjs), plain ES with no imports so both runtimes load it (docs/features/online-competitions/load-test.md
 * §5 "Run order and safety").
 *
 * - TARGET = local (the default) | sandbox | production. The site comes from the target, never the other way round:
 *   sandbox and production have their one address, a BASE_URL naming another host is refused; local takes BASE_URL
 *   (default http://<NAME_PREFIX>-web:8080) but never a public host of ours.
 * - production only with ALLOW_PRODUCTION=yes, and a load run (kind `load`) only inside 05:00-07:00 Europe/Prague:
 *   it must start inside the window and end (now + its duration) before 07:00. Seeding and clean-up (kind `setup`)
 *   need the flag, not the window - the plan seeds the day before.
 * - Spoofed client addresses (SPOOF_IPS) only locally: through Traefik they would be ignored anyway, and they must never
 *   look like an attempt to dodge a limit.
 *
 * Prague's time is computed here (EU rule: summer time from the last Sunday of March 01:00 UTC to the last Sunday of
 * October 01:00 UTC) - k6's JavaScript runtime has no time zone data. Pinned by target.test.mjs.
 */

export const TARGETS = {
    local: { baseUrl: null, host: null },
    sandbox: { baseUrl: 'https://sandbox.myspeedpuzzling.com', host: 'sandbox.myspeedpuzzling.com' },
    production: { baseUrl: 'https://myspeedpuzzling.com', host: 'myspeedpuzzling.com' },
};

export const PRODUCTION_WINDOW = { fromHour: 5, toHour: 7 };

// Hosts a local run never goes to (ours and the sandbox's, with or without www)
const PUBLIC_HOST = /(^|\.)(my)?speedpuzzling\.(com|cz)$/i;

function lastSundayUtc(year, month) {
    // The last day of the month, then back to its Sunday
    const last = new Date(Date.UTC(year, month + 1, 0));

    return Date.UTC(year, month, last.getUTCDate() - last.getUTCDay(), 1, 0, 0);
}

/**
 * Prague's offset from UTC at this moment, in minutes (60 in winter, 120 in summer)
 */
export function pragueOffsetMinutes(epochMs) {
    const year = new Date(epochMs).getUTCFullYear();
    const summerFrom = lastSundayUtc(year, 2);
    const summerTo = lastSundayUtc(year, 9);

    return epochMs >= summerFrom && epochMs < summerTo ? 120 : 60;
}

/**
 * {year, month (1-12), day, hour, minute} on Prague's clock
 */
export function pragueClock(epochMs) {
    const local = new Date(epochMs + pragueOffsetMinutes(epochMs) * 60000);

    return {
        year: local.getUTCFullYear(),
        month: local.getUTCMonth() + 1,
        day: local.getUTCDate(),
        hour: local.getUTCHours(),
        minute: local.getUTCMinutes(),
    };
}

/**
 * The window's end (07:00 Prague) of the day of this moment, epoch ms
 */
export function productionWindowEnd(epochMs) {
    const clock = pragueClock(epochMs);
    const naive = Date.UTC(clock.year, clock.month - 1, clock.day, PRODUCTION_WINDOW.toHour, 0, 0);

    return naive - pragueOffsetMinutes(naive) * 60000;
}

/**
 * Why a production load run may not run now - null when it may
 */
export function productionWindowRefusal(startMs, durationMs) {
    const clock = pragueClock(startMs);

    if (clock.hour < PRODUCTION_WINDOW.fromHour || clock.hour >= PRODUCTION_WINDOW.toHour) {
        return `production load runs only between 0${PRODUCTION_WINDOW.fromHour}:00 and 0${PRODUCTION_WINDOW.toHour}:00 Prague time - it is ${String(clock.hour).padStart(2, '0')}:${String(clock.minute).padStart(2, '0')} there now`;
    }

    if (!Number.isFinite(durationMs) || durationMs <= 0) {
        return 'a production load run needs its duration, to end before 07:00 Prague time';
    }

    if (startMs + durationMs > productionWindowEnd(startMs)) {
        const leftMin = Math.floor((productionWindowEnd(startMs) - startMs) / 60000);

        return `the run would end after 07:00 Prague time - ${leftMin} min are left in the window`;
    }

    return null;
}

// A local run goes only to these hosts (no public address, ours or anybody's - an allow-list, not a deny-list:
// `myspeedpuzzling.com.` with its trailing dot or a raw public IP would pass any deny-list)
const LOCAL_HOSTS = [
    /^localhost$/,
    /^127\.0\.0\.1$/,
    /^\[::1\]$/,
    /^[a-z0-9-]+(\.[a-z0-9-]+)*\.(localhost|test)$/,
    /^host\.docker\.internal$/,
    // A Docker container name on the stack's network (dotless: `olt-web`). A letter first: a dotless number -
    // `3405803777`, `0x7f000001`, `017700000001` - is an IPv4 address to fetch and Chromium (WHATWG: a last label of
    // digits only or 0x + hex), which could be anybody's, production's too
    /^[a-z][a-z0-9_-]*$/,
];

/**
 * The host of an http(s) address, strictly: no user part (`https://x@host` really goes to `host`), lower case. k6 has
 * no URL class, so this parses by hand.
 */
export function hostOf(url) {
    return partsOf(url).host;
}

/**
 * Scheme, host and port as one string (`https://sandbox.myspeedpuzzling.com`, `http://olt-web:8080`), the scheme's
 * default port left out - two addresses go to the same server exactly when these are equal
 */
export function originOf(url) {
    const { scheme, host, port } = partsOf(url);
    const defaultPort = scheme === 'https' ? '443' : '80';

    return `${scheme}://${host}${port === null || port === defaultPort ? '' : `:${port}`}`;
}

function partsOf(url) {
    const match = String(url).match(/^(https?):\/\/([^/?#]*)(?:[/?#]|$)/i);

    if (!match) {
        throw new Error(`Not an http(s) address: ${url}`);
    }

    const authority = match[2];

    if (authority.includes('@') || authority.includes('\\') || authority.includes('%')) {
        throw new Error(`An address with a user part or escapes is refused: ${url}`);
    }

    const hostPort = authority.match(/^(\[[0-9a-f:.]+\]|[^:\[\]]+)(?::(\d{1,5}))?$/i);

    if (!hostPort || hostPort[1] === '') {
        throw new Error(`Not an http(s) address: ${url}`);
    }

    return { scheme: match[1].toLowerCase(), host: hostPort[1].toLowerCase(), port: hostPort[2] === undefined ? null : String(Number(hostPort[2])) };
}

export function isLocalHost(host) {
    return LOCAL_HOSTS.some((pattern) => pattern.test(host));
}

/**
 * @param {object} options
 * @param {string} [options.target]           local | sandbox | production (local)
 * @param {string} [options.baseUrl]          BASE_URL - for local; for the others only checked
 * @param {string} [options.prefix]           NAME_PREFIX of the local stack (online-load)
 * @param {string} [options.allowProduction]  ALLOW_PRODUCTION - must be `yes` for production
 * @param {string} [options.kind]             load (default: the window applies) | setup (seed / clean-up)
 * @param {number} [options.nowMs]
 * @param {number} [options.durationMs]      the whole run (load runs on production)
 * @param {boolean} [options.spoofIps]
 * @returns {{target: string, baseUrl: string, host: string, windowEndMs: number|null}}
 */
export function resolveTarget({ target, baseUrl, prefix, allowProduction, kind = 'load', nowMs = Date.now(), durationMs = null, spoofIps = false } = {}) {
    const name = target === undefined || target === null || target === '' ? 'local' : String(target);

    if (!Object.prototype.hasOwnProperty.call(TARGETS, name)) {
        throw new Error(`TARGET must be one of ${Object.keys(TARGETS).join(', ')} - not "${name}"`);
    }

    if (kind !== 'load' && kind !== 'setup') {
        throw new Error(`Unknown kind ${kind}`);
    }

    const given = baseUrl === undefined || baseUrl === null || baseUrl === '' ? null : String(baseUrl).replace(/\/+$/, '');

    if (name === 'local') {
        const url = given ?? `http://${prefix || 'online-load'}-web:8080`;
        const host = hostOf(url);

        if (PUBLIC_HOST.test(host.replace(/\.+$/, ''))) {
            throw new Error(`TARGET=local refuses ${host}: a public site of ours is TARGET=sandbox or TARGET=production`);
        }

        if (!isLocalHost(host)) {
            throw new Error(`TARGET=local goes only to localhost, 127.0.0.1, [::1], *.localhost, *.test or a Docker container name - not ${host}`);
        }

        return { target: name, baseUrl: url, host, windowEndMs: null };
    }

    const fixed = TARGETS[name];

    if (given !== null && hostOf(given) !== fixed.host) {
        throw new Error(`TARGET=${name} is ${fixed.baseUrl} - BASE_URL ${given} names another host`);
    }

    if (spoofIps) {
        throw new Error('SPOOF_IPS is for the local stack only');
    }

    if (name === 'production') {
        if (allowProduction !== 'yes') {
            throw new Error('TARGET=production needs ALLOW_PRODUCTION=yes - and Jan\'s OK for this run, given in chat');
        }

        if (kind === 'load') {
            const refusal = productionWindowRefusal(nowMs, durationMs);

            if (refusal !== null) {
                throw new Error(`TARGET=production refused: ${refusal}`);
            }

            return { target: name, baseUrl: fixed.baseUrl, host: fixed.host, windowEndMs: productionWindowEnd(nowMs) };
        }
    }

    return { target: name, baseUrl: fixed.baseUrl, host: fixed.host, windowEndMs: null };
}

/**
 * The personal link's token in a text (a link, a log line) replaced - reports and logs never carry one
 */
export function redactTokens(text) {
    return String(text).replace(/(\/(?:compete|api\/compete)\/)[1-9A-HJ-NP-Za-km-z]{22}/g, '$1<token>');
}
