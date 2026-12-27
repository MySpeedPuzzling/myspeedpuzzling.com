/**
 * Reading the k6 scripts' options (participants.js, evening.js) - plain functions, no k6 imports.
 */

export function duration(text, fallbackMs) {
    if (text === undefined || text === '') {
        return fallbackMs;
    }

    const match = String(text).trim().match(/^(\d+(?:\.\d+)?)(ms|s|m|h)?$/);

    if (!match) {
        throw new Error(`Not a duration: ${text}`);
    }

    const factor = { ms: 1, s: 1000, m: 60000, h: 3600000 }[match[2] ?? 's'];

    return Math.round(parseFloat(match[1]) * factor);
}

export function moment(text) {
    if (text === undefined || text === '') {
        return null;
    }

    const value = /^\d+$/.test(text) ? Number(text) : Date.parse(text);

    if (!Number.isFinite(value)) {
        throw new Error(`Not a moment: ${text}`);
    }

    return value;
}

export function share(text, fallback) {
    const value = text === undefined || text === '' ? fallback : Number(text);

    if (!Number.isFinite(value) || value < 0 || value > 1) {
        throw new Error(`Not a share between 0 and 1: ${text}`);
    }

    return value;
}

export function count(text, fallback) {
    const value = text === undefined || text === '' ? fallback : Number(text);

    if (!Number.isInteger(value) || value < 0) {
        throw new Error(`Not a count: ${text}`);
    }

    return value;
}

// A fixed fraction per participant (the same for both VUs of a phone, the same in every run)
export function fraction(index, salt) {
    const x = Math.sin((index + 1) * 12.9898 + salt * 78.233) * 43758.5453;

    return x - Math.floor(x);
}

export const PROFILES = {
    steady: { finishShare: 0.5, finishAfterMs: 60000, finishWindowMs: null },
    start_burst: { finishShare: 0, finishAfterMs: 60000, finishWindowMs: null },
    finish_wave: { finishShare: 0.3, finishAfterMs: 120000, finishWindowMs: 60000 },
};
