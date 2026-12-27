import { Controller } from '@hotwired/stimulus';
import { plainNumber } from '../plain_number.js';
import { coalesced } from '../refresh_coalesce.js';

/**
 * Fresh 💬 counts (docs/features/home-feed/phase-4-comments.md "Fresh state"): a page shown again from a cache - the
 * apps' "shown again" / background refresh after Back (native_page_refresh.js), the web's restoration visit and the
 * bfcache - asks result_comments_counts for every comment entry on it and writes the numbers into their reserved slots
 * (.rc-entry-n-<time id>), in place. The same hooks as reactions_controller.js hookRefresh; hooked once per document
 * lifetime, whichever entry connects first. Their "N new" (.rc-entry-unread-<time id>) and names come along as ready text.
 */
const COUNTS_MAX_IDS = 30;
let hooked = false;
let restoring = false;

export async function refreshCommentCounts(countsUrl, root = document) {
    const ids = [...new Set(Array.from(root.querySelectorAll('.post-comments[data-rc-time]')).map((entry) => entry.dataset.rcTime))];

    if (ids.length === 0 || !countsUrl) {
        return;
    }

    const chunks = [];

    for (let index = 0; index < ids.length; index += COUNTS_MAX_IDS) {
        chunks.push(ids.slice(index, index + COUNTS_MAX_IDS));
    }

    let failed = false;

    await Promise.all(chunks.map(async (chunk) => {
        try {
            const url = new URL(countsUrl, window.location.href);
            url.searchParams.set('ids', chunk.join(','));

            const response = await fetch(url.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            if (!response.ok) {
                failed = true;
                return;
            }

            const { counts, unread, labels } = await response.json();

            chunk.forEach((id) => {
                const fresh = counts?.[id];

                // Left out = not shown to the viewer any more: the entry waits for the next full render
                if (typeof fresh !== 'number') {
                    return;
                }

                root.querySelectorAll(`.rc-entry-n-${CSS.escape(id)}`).forEach((slot) => {
                    slot.textContent = fresh > 0 ? plainNumber(fresh) : '';
                });

                // "N new" as ready text ('' = none) and the entry's whole name - never pluralised here
                if (typeof unread?.[id] === 'string') {
                    root.querySelectorAll(`.rc-entry-unread-${CSS.escape(id)}`).forEach((slot) => {
                        slot.textContent = unread[id];
                        const entry = slot.closest('[data-rc-label]');

                        if (entry !== null && typeof labels?.[id] === 'string') {
                            entry.setAttribute('aria-label', labels[id]);
                            entry.setAttribute('title', labels[id]);
                        }
                    });
                }
            });
        } catch (error) {
            failed = true;
            // Counts stay as they were - nothing to tell the player
        }
    }));

    // false = an ask failed: the shown-again window closes (refresh_coalesce.js)
    return !failed;
}

export default class extends Controller {
    static values = {
        url: String,
    };

    connect() {
        if (hooked) {
            return;
        }

        hooked = true;
        const url = this.urlValue;
        // Shown again + the morph's "refreshed" arrive together: one ask (refresh_coalesce.js)
        const refresh = coalesced(() => refreshCommentCounts(url));

        document.addEventListener('msp:page-refreshed', refresh);
        document.addEventListener('msp:shown-again', refresh);
        document.addEventListener('turbo:visit', (event) => {
            restoring = event.detail?.action === 'restore';
        });
        document.addEventListener('turbo:load', () => {
            if (restoring) {
                restoring = false;
                refresh();
            }
        });
        window.addEventListener('pageshow', (event) => {
            if (event.persisted) {
                refresh();
            }
        });
    }
}
