import { Controller } from '@hotwired/stimulus';
import { connectStreamSource, disconnectStreamSource } from '@hotwired/turbo';
import { answeredBy, isLive } from '../live_stream.js';

/*
 * The signed-in player's live stream (bell, chat, unread badges, import progress): one EventSource to the Mercure hub,
 * Turbo Streams handed to Turbo, JSON as `mercure:message` events on the document.
 *
 * The element sits in <body> (base.html.twig), which Turbo replaces on every visit. The connection lives in this module,
 * not in the controller: the next page's controller takes it over when it asks for the same URL (the same topics), so a
 * visit no longer closes the stream and opens a new one - measured on production 2026-12-12, about half of the apps'
 * connections lived under 30 s, one per visit (docs/features/mobile-apps/performance.md "Mercure"). Another URL (a page
 * with topics of its own, another account) opens a new one; a page without the element (signed out) closes it as soon as
 * that page has loaded (turbo:load), or after RELEASE_GRACE_MS - no message for the player before can reach it.
 *
 * A network path that cuts the stream right after it opens (a proxy or VPN without streaming) made the browser reconnect
 * every 3 s for as long as the page was open - one Android player opened 855 connections in an hour, 15 a minute. After
 * QUICK_FAILURES_BEFORE_BACKOFF quick failures in a row the stream waits, doubling from BACKOFF_START_MS up to
 * BACKOFF_MAX_MS. It tries at once - the count starting over - when the network comes back (`online`) and when the page
 * is shown again (`visibilitychange`; the Android shell's `msp:shown-again`, its WebViews always report visible), and
 * the next visit tries at once too, keeping the count: a path that still cuts the stream costs one connection a visit.
 */

// The next page's controller connects in the same mutation as the old one disconnects; this only covers a page without it
export const RELEASE_GRACE_MS = 1000;
// A stream that lived shorter than this before it failed counts as a quick failure
export const QUICK_FAILURE_MS = 15000;
export const QUICK_FAILURES_BEFORE_BACKOFF = 3;
export const BACKOFF_START_MS = 15000;
export const BACKOFF_MAX_MS = 5 * 60 * 1000;

const hub = {
    url: null,
    eventSource: null,
    streamSource: null,
    owner: null,
    releaseTimer: null,
    backoffTimer: null,
    openedAt: 0,
    quickFailures: 0,
    visibilityInstalled: false,
};

function streamSourceProxy() {
    return {
        listeners: new Map(),
        addEventListener(type, listener) {
            this.listeners.set(type, listener);
        },
        removeEventListener(type) {
            this.listeners.delete(type);
        },
    };
}

function route(event) {
    const data = String(event.data).trim();

    if (data.startsWith('<turbo-stream')) {
        const listener = hub.streamSource && hub.streamSource.listeners.get('message');
        if (listener) {
            listener(new MessageEvent('message', { data: event.data }));
        }
        return;
    }

    try {
        const parsed = JSON.parse(data);
        document.dispatchEvent(new CustomEvent('mercure:message', { detail: parsed }));
    } catch { /* Unknown message format */ }
}

function closeEventSource() {
    window.clearTimeout(hub.backoffTimer);
    hub.backoffTimer = null;

    if (hub.eventSource) {
        hub.eventSource.close();
        hub.eventSource = null;
    }
}

function openEventSource() {
    closeEventSource();

    const eventSource = new EventSource(hub.url, { withCredentials: true });
    hub.eventSource = eventSource;
    hub.openedAt = 0;

    eventSource.addEventListener('open', () => {
        hub.openedAt = Date.now();
        document.dispatchEvent(new CustomEvent('mercure:open'));
    });
    eventSource.addEventListener('message', (event) => {
        hub.quickFailures = 0;
        route(event);
    });
    eventSource.addEventListener('error', () => {
        if (hub.eventSource !== eventSource) {
            return;
        }

        const lived = hub.openedAt > 0 ? Date.now() - hub.openedAt : 0;
        hub.quickFailures = lived >= QUICK_FAILURE_MS ? 1 : hub.quickFailures + 1;
        hub.openedAt = 0;
        document.dispatchEvent(new CustomEvent('mercure:lost'));

        // The browser reconnects by itself in 3 s (CONNECTING); a CLOSED stream is reopened when the page is shown again
        if (eventSource.readyState === EventSource.CONNECTING && hub.quickFailures >= QUICK_FAILURES_BEFORE_BACKOFF) {
            eventSource.close();
            hub.eventSource = null;
            const delay = Math.min(BACKOFF_MAX_MS, BACKOFF_START_MS * 2 ** (hub.quickFailures - QUICK_FAILURES_BEFORE_BACKOFF));
            hub.backoffTimer = window.setTimeout(() => {
                hub.backoffTimer = null;
                if (hub.url !== null) {
                    openEventSource();
                }
            }, delay);
        }
    });
}

function close() {
    window.clearTimeout(hub.releaseTimer);
    hub.releaseTimer = null;
    closeEventSource();

    if (hub.streamSource) {
        disconnectStreamSource(hub.streamSource);
        hub.streamSource = null;
    }

    hub.url = null;
    hub.owner = null;
    hub.quickFailures = 0;
}

// A stream that is not there (closed by the browser, or waiting out a backoff) opens now; one open or reconnecting is
// left alone
function reopenNow({ startOver }) {
    if (hub.url === null) {
        return;
    }

    if (hub.eventSource !== null && hub.eventSource.readyState !== EventSource.CLOSED) {
        return;
    }

    if (startOver) {
        hub.quickFailures = 0;
    }

    openEventSource();
}

// iOS suspends a WebView in the background and its EventSource can come back closed; a stream waiting out a backoff
// (offline for a while, a path that cut it) tries at once when the network is back or the page is shown again - bell,
// chat and badges stay live. A signed-out page (no owner once it has loaded) closes the stream at once.
function installReopenTriggers() {
    if (hub.visibilityInstalled) {
        return;
    }
    hub.visibilityInstalled = true;

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            reopenNow({ startOver: true });
        }
    });
    document.addEventListener('msp:shown-again', () => reopenNow({ startOver: true }));
    window.addEventListener('online', () => reopenNow({ startOver: true }));
    document.addEventListener('turbo:load', () => {
        if (hub.owner === null && hub.url !== null) {
            close();
        }
    });
}

/**
 * Is the stream open at this moment: not while it reconnects, waits out a backoff or was refused. Who must not miss anything asks the
 * server more often until it is (`mercure:open` and `mercure:lost` on the document say when it changes). An open one is no promise
 * that every message comes
 */
answeredBy(() => hub.eventSource !== null && hub.eventSource.readyState === EventSource.OPEN);
export { isLive };

/** The live stream for `url`: the one already open when it is the same URL, else a new one */
export function acquire(url, owner) {
    window.clearTimeout(hub.releaseTimer);
    hub.releaseTimer = null;

    if (hub.url !== url) {
        close();
        hub.url = url;
        hub.streamSource = streamSourceProxy();
        connectStreamSource(hub.streamSource);
        openEventSource();
    } else {
        // The hub answered with an error (a restart, a deploy's 502, a 401) and the browser gave up, or the stream waits
        // out a backoff: every visit tries at once, as it did when each page opened its own stream
        reopenNow({ startOver: false });
    }

    hub.owner = owner;
    installReopenTriggers();
}

/**
 * The owner's page went: the stream stays for the next page's controller, else it closes when the next page has loaded
 * (installReopenTriggers) or after RELEASE_GRACE_MS
 */
export function release(owner) {
    if (hub.owner !== owner) {
        return;
    }

    hub.owner = null;
    window.clearTimeout(hub.releaseTimer);
    hub.releaseTimer = window.setTimeout(() => {
        hub.releaseTimer = null;
        if (hub.owner === null) {
            close();
        }
    }, RELEASE_GRACE_MS);
}

export default class extends Controller {
    static values = { mercureUrl: String, topics: Array };

    connect() {
        if (!this.mercureUrlValue || !this.topicsValue.length) return;

        const url = new URL(this.mercureUrlValue);
        this.topicsValue.forEach(topic => url.searchParams.append('match', topic));

        acquire(url.toString(), this);
    }

    disconnect() {
        release(this);
    }
}
