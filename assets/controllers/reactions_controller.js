import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';
import { haptic } from '../haptics.js';

/**
 * A result's reactions row (docs/features/home-feed/phase-3-reactions-share.md "The react answer"): 👏 and ♡ toggle at
 * once (optimistic), the POST follows with the wanted state - never "toggle". The POSTs of one result run one after
 * another in tap order (a chain per result): parallel requests could reach the server's workers in any order, so a fast
 * on → off could end ON there while the page shows OFF. Requests are numbered per result: only the newest answer is
 * rendered, so a fast on → off → on never flashes a state the player has left. The answer morphs every row of the
 * result in place (the pressed button keeps its focus); a failure reverts and toasts. ♡ is the puzzle's wishlist state:
 * after its answer every heart of the same puzzle on the page (another card of that puzzle) follows.
 *
 * Fresh counts: the apps' held Home list is never morphed and a web Back restores an old page, so the rows on screen ask
 * `result_social_counts` and update count and state in place on "shown again", a restoration visit and bfcache.
 */
const sequences = new Map();
const chains = new Map();
// ResultReactionCountsController::MAX_IDS
const COUNTS_MAX_IDS = 30;
let refreshHooked = false;
let restoring = false;

export default class extends Controller {
    static values = {
        url: String,
        countsUrl: String,
        token: String,
        time: String,
        failed: String,
        close: { type: String, default: 'Close' },
    };

    connect() {
        hookRefresh(this.countsUrlValue);
    }

    async toggle(event) {
        event.preventDefault();
        event.stopPropagation();

        const button = event.currentTarget;
        const kind = button.dataset.kind;
        const on = button.getAttribute('aria-pressed') !== 'true';
        const before = snapshot(this.element);

        applyOptimistic(this.element, kind, on);
        pop(button);

        if (on) {
            haptic(kind === 'want' ? 'success' : 'light');
        }

        const time = this.timeValue;
        const sequence = (sequences.get(time) ?? 0) + 1;
        sequences.set(time, sequence);
        const puzzle = this.element.dataset.rxPuzzle ?? null;

        const body = new FormData();
        body.set('_token', this.tokenValue);
        body.set('kind', kind);
        body.set('on', on ? '1' : '0');
        body.set('seq', String(sequence));
        body.set('return', window.location.pathname + window.location.search);

        const url = this.urlValue;
        const failed = this.failedValue;
        const closeLabel = this.closeValue;
        const row = this.element;
        const send = async () => {
            try {
                const response = await fetch(url, {
                    method: 'POST',
                    body,
                    headers: { Accept: 'text/vnd.turbo-stream.html' },
                    credentials: 'same-origin',
                });

                if (sequences.get(time) !== sequence) {
                    return;
                }

                if (response.ok || response.status === 429) {
                    Turbo.renderStreamMessage(await response.text());

                    if (response.ok && kind === 'want' && puzzle) {
                        syncPuzzleHearts(puzzle, time, on);
                    }

                    return;
                }

                throw new Error(`HTTP ${response.status}`);
            } catch (error) {
                if (sequences.get(time) !== sequence) {
                    return;
                }

                restore(row, before);
                showToast(failed, 'danger', closeLabel);
            }
        };

        // One after another per result, in tap order - the server ends in the state of the last tap
        const chain = (chains.get(time) ?? Promise.resolve()).then(send, send);
        chains.set(time, chain);
        await chain;

        if (chains.get(time) === chain) {
            chains.delete(time);
        }
    }
}

/**
 * ♡ belongs to the puzzle: the other results of the same puzzle on the page (another card) show the same heart
 */
function syncPuzzleHearts(puzzle, time, on) {
    document.querySelectorAll(`.rx-row[data-rx-puzzle="${CSS.escape(puzzle)}"]`).forEach((row) => {
        if (row.dataset.rxTime === time) {
            return;
        }

        const heart = row.querySelector('button[data-kind="want"]');

        if (!heart) {
            return;
        }

        heart.setAttribute('aria-pressed', on ? 'true' : 'false');
        heart.classList.toggle('is-on', on);
        const icon = heart.querySelector('i.bi');

        if (icon) {
            icon.className = `bi ${on ? 'bi-heart-fill' : 'bi-heart'}`;
        }

        if (on) {
            heart.querySelector('.rx-want-word')?.remove();
        }
    });
}

function snapshot(row) {
    return Array.from(row.querySelectorAll('[data-kind], [data-rx-count]')).map((node) => ({
        node,
        pressed: node.getAttribute('aria-pressed'),
        className: node.className,
        html: node.dataset.rxCount !== undefined ? node.innerHTML : null,
        icon: node.querySelector('i.bi')?.className ?? null,
    }));
}

function restore(row, saved) {
    saved.forEach(({ node, pressed, className, html, icon }) => {
        if (pressed !== null) {
            node.setAttribute('aria-pressed', pressed);
        }

        node.className = className;

        if (html !== null) {
            node.innerHTML = html;
        }

        if (icon !== null && node.querySelector('i.bi')) {
            node.querySelector('i.bi').className = icon;
        }
    });
}

/**
 * The state and count change at once; the count slot is reserved (CSS), so the glyph never moves under the finger
 */
function applyOptimistic(row, kind, on) {
    const button = row.querySelector(`[data-kind="${kind}"]`);

    if (!button) {
        return;
    }

    button.setAttribute('aria-pressed', on ? 'true' : 'false');
    button.classList.toggle('is-on', on);

    if (kind === 'want') {
        const icon = button.querySelector('i.bi');

        if (icon) {
            icon.className = `bi ${on ? 'bi-heart-fill' : 'bi-heart'}`;
        }

        // The want count follows from the answer (an entry on the wishlist already does not count)
        return;
    }

    const count = row.querySelector('[data-rx-count="applause"]');

    if (count) {
        const current = parseInt((count.textContent || '0').replace(/\D/g, ''), 10) || 0;
        const next = Math.max(0, current + (on ? 1 : -1));
        count.textContent = next > 0 ? String(next) : '';
    }
}

function pop(button) {
    if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
        return;
    }

    button.classList.remove('rx-pop');
    // Restart the animation on a repeated tap
    void button.offsetWidth;
    button.classList.add('rx-pop');
}

/**
 * The site-wide toast (#toast-container, the same as a Turbo Stream's) - for a request that never got an answer
 */
export function showToast(message, type = 'success', closeLabel = 'Close') {
    const container = document.getElementById('toast-container');

    if (!container || !message) {
        return;
    }

    const toast = document.createElement('div');
    toast.className = `toast align-items-center text-bg-${type} border-0`;
    toast.setAttribute('role', 'status');
    toast.dataset.controller = 'turbo-stream-toast';
    toast.dataset.turboStreamToastDelayValue = '4000';

    const wrapper = document.createElement('div');
    wrapper.className = 'd-flex';

    const body = document.createElement('div');
    body.className = 'toast-body';
    body.textContent = message;

    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'btn-close btn-close-white me-2 m-auto';
    close.dataset.bsDismiss = 'toast';
    // The translated label comes from the caller's Stimulus value (forms.close) - base.html.twig's container stays as it is
    close.setAttribute('aria-label', closeLabel);

    wrapper.append(body, close);
    toast.append(wrapper);
    container.append(toast);
}

/**
 * Fresh counts for the rows on the page, updated in place - never a reflow, never a new row. Every row, asked in chunks
 * of the endpoint's limit: a long scrolled feed or a restored page keeps no stale lower cards. A count that dropped to
 * 0 is cleared too.
 */
export async function refreshCounts(countsUrl, root = document) {
    const rows = Array.from(root.querySelectorAll('.rx-row[data-rx-time]'));
    const ids = [...new Set(rows.map((row) => row.dataset.rxTime))];

    if (ids.length === 0 || !countsUrl) {
        return;
    }

    const chunks = [];

    for (let index = 0; index < ids.length; index += COUNTS_MAX_IDS) {
        chunks.push(ids.slice(index, index + COUNTS_MAX_IDS));
    }

    await Promise.all(chunks.map(async (chunk) => {
        try {
            const url = new URL(countsUrl, window.location.href);
            url.searchParams.set('ids', chunk.join(','));

            const response = await fetch(url.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            if (!response.ok) {
                return;
            }

            const { counts } = await response.json();

            rows.forEach((row) => {
                const fresh = counts?.[row.dataset.rxTime];

                if (fresh) {
                    applyFresh(row, fresh);
                }
            });
        } catch (error) {
            // Counts stay as they were - nothing to tell the player
        }
    }));
}

export function applyFresh(row, fresh) {
    writeCount(row.querySelector('[data-rx-count="applause"]'), fresh.applause);
    writeCount(row.querySelector('[data-rx-count="want"]'), fresh.want);

    const clap = row.querySelector('button[data-kind="applause"]');

    if (clap) {
        clap.setAttribute('aria-pressed', fresh.applauded ? 'true' : 'false');
        clap.classList.toggle('is-on', fresh.applauded);
    }

    const heart = row.querySelector('button[data-kind="want"]');

    if (heart) {
        heart.setAttribute('aria-pressed', fresh.wished ? 'true' : 'false');
        heart.classList.toggle('is-on', fresh.wished);
        const icon = heart.querySelector('i.bi');

        if (icon) {
            icon.className = `bi ${fresh.wished ? 'bi-heart-fill' : 'bi-heart'}`;
        }
    }
}

/**
 * A count slot gets the fresh number, '' for 0. Its server-rendered aria-label holds the old number in words, so a
 * changed number drops it (the number itself is read); an emptied "who" link leaves the tab order
 */
function writeCount(node, value) {
    if (!node) {
        return;
    }

    const next = value > 0 ? String(value) : '';

    if (node.textContent === next) {
        return;
    }

    node.textContent = next;
    node.removeAttribute('aria-label');

    if (node.tagName === 'A') {
        if (next === '') {
            node.setAttribute('tabindex', '-1');
            node.setAttribute('aria-hidden', 'true');
        } else {
            node.removeAttribute('tabindex');
            node.removeAttribute('aria-hidden');
        }
    }
}

export function hookRefresh(countsUrl) {
    if (refreshHooked) {
        return;
    }

    refreshHooked = true;
    const refresh = () => refreshCounts(countsUrl);

    // The apps: background refresh after Back / shown again (native_page_refresh.js)
    document.addEventListener('msp:page-refreshed', refresh);
    document.addEventListener('msp:shown-again', refresh);
    // The web: a restoration visit (Back) shows the page as it was cached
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
