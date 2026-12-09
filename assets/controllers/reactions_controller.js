import { Controller } from '@hotwired/stimulus';
import * as Turbo from '@hotwired/turbo';
import { haptic } from '../haptics.js';

/**
 * A result's reactions row (docs/features/home-feed/phase-3-reactions-share.md "The react answer"): 👏 and ♡ toggle at
 * once (optimistic), the POST follows with the wanted state - never "toggle". Requests are numbered per result: only the
 * newest request's answer is rendered, so a fast on → off → on never flashes a state the player has left. The answer
 * morphs every row of the result in place (the pressed button keeps its focus); a failure reverts and toasts.
 *
 * Fresh counts: the apps' held Home list is never morphed and a web Back restores an old page, so the rows on screen ask
 * `result_social_counts` and update count and state in place on "shown again", a restoration visit and bfcache.
 */
const sequences = new Map();
let refreshHooked = false;
let restoring = false;

export default class extends Controller {
    static values = {
        url: String,
        countsUrl: String,
        token: String,
        time: String,
        failed: String,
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

        const sequence = (sequences.get(this.timeValue) ?? 0) + 1;
        sequences.set(this.timeValue, sequence);

        const body = new FormData();
        body.set('_token', this.tokenValue);
        body.set('kind', kind);
        body.set('on', on ? '1' : '0');
        body.set('seq', String(sequence));
        body.set('return', window.location.pathname + window.location.search);

        try {
            const response = await fetch(this.urlValue, {
                method: 'POST',
                body,
                headers: { Accept: 'text/vnd.turbo-stream.html' },
                credentials: 'same-origin',
            });

            if (sequences.get(this.timeValue) !== sequence) {
                return;
            }

            if (response.ok || response.status === 429) {
                Turbo.renderStreamMessage(await response.text());

                return;
            }

            throw new Error(`HTTP ${response.status}`);
        } catch (error) {
            if (sequences.get(this.timeValue) !== sequence) {
                return;
            }

            restore(this.element, before);
            showToast(this.failedValue, 'danger');
        }
    }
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
export function showToast(message, type = 'success') {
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
    close.setAttribute('aria-label', 'Close');

    wrapper.append(body, close);
    toast.append(wrapper);
    container.append(toast);
}

/**
 * Fresh counts for the rows on screen, updated in place - never a reflow, never a new row
 */
export async function refreshCounts(countsUrl, root = document) {
    const rows = Array.from(root.querySelectorAll('.rx-row[data-rx-time]'));
    const ids = [...new Set(rows.map((row) => row.dataset.rxTime))].slice(0, 30);

    if (ids.length === 0 || !countsUrl) {
        return;
    }

    try {
        const url = new URL(countsUrl, window.location.href);
        url.searchParams.set('ids', ids.join(','));

        const response = await fetch(url.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

        if (!response.ok) {
            return;
        }

        const { counts } = await response.json();

        rows.forEach((row) => {
            const fresh = counts?.[row.dataset.rxTime];

            if (!fresh) {
                return;
            }

            const applause = row.querySelector('[data-rx-count="applause"]');

            if (applause && applause.tagName === 'SPAN') {
                applause.textContent = fresh.applause > 0 ? String(fresh.applause) : '';
            } else if (applause && fresh.applause > 0) {
                applause.textContent = String(fresh.applause);
            }

            const want = row.querySelector('[data-rx-count="want"]');

            if (want && fresh.want > 0) {
                want.textContent = String(fresh.want);
            }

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
        });
    } catch (error) {
        // Counts stay as they were - nothing to tell the player
    }
}

function hookRefresh(countsUrl) {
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
