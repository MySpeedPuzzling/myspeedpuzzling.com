/**
 * The requests of a solve recorded in advance (docs/features/online-competitions/venue-parts.md §7) - the compete page's
 * own client (compete_api.js: the answers the outboxes read, a clock sample with each) on the addresses of one run.
 */

import { createCompeteApi } from './compete_api.js';

export function createAdvanceApi({ urls, ...options }) {
    // The client names its calls after the compete page's addresses; each of ours is the same kind of POST on its own one
    const post = (url) => createCompeteApi({ ...options, urls: { events: url } }).events;
    const reads = createCompeteApi({ ...options, urls: { state: urls.state } });

    return {
        state: () => reads.state(),
        prepare: post(urls.prepare),
        start: post(urls.start),
        events: post(urls.events),
        media: post(urls.media),
        send: post(urls.send),
        firstTry: post(urls.firstTry),
    };
}
