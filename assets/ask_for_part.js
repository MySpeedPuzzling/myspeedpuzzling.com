/** How long somebody waits for an answer before the page says that it did not come */
export const ANSWER_LIMIT_MS = 15000;

/** No connection, no answer in time, or the server refused: it is told on the page. Whatever else goes wrong is an error of the script */
export class NotLoaded extends Error {
    constructor(status) {
        super(`Not loaded (${status})`);
        this.status = status;
    }
}

/**
 * A part of a page as the server prints it. Whatever fails on the way is a NotLoaded; who let the question go themselves
 * (`signal`) get their own AbortError.
 *
 * @param {URL|string} url
 * @param {{signal?: AbortSignal|null, limit?: number|null}} options limit: how long an answer may take, in ms
 * @returns {Promise<{response: Response, html: string}>}
 */
export async function askForPart(url, { signal = null, limit = null } = {}) {
    const asking = new AbortController();
    const giveUp = () => asking.abort();
    const timer = limit === null ? null : setTimeout(giveUp, limit);
    let response = null;
    let html = '';
    signal?.addEventListener('abort', giveUp, { once: true });

    try {
        response = await fetch(String(url), { headers: { Accept: 'text/html' }, credentials: 'same-origin', signal: asking.signal });
        html = await response.text();
    } catch (error) {
        throw signal?.aborted ? error : new NotLoaded(0);
    } finally {
        clearTimeout(timer);
    }

    if (!response.ok) {
        throw new NotLoaded(response.status);
    }

    return { response, html };
}
