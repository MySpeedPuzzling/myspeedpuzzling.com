/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { dateLocale } from '../date_locale.js';
import { StandingLive } from '../standing_live.js';
import { carryChoices, keepScroll } from '../live_swap_choices.js';
import { followDivision, listIsOpen } from '../league_divisions.js';

const FETCH_TIMEOUT_MS = 10000;
// A little longer than the list takes to go down (assets/action_list.js)
const CLOSING_MS = 300;

/**
 * The public standing page follows its event's standings signal (templates/standing.html.twig, competition toolkit v2
 * S4, docs/features/competitions-management/standings.md "Live push") - the DOM adapter of assets/standing_live.js: the
 * `public_standing_table` fragment fetch, the swap of the `standing-table` frame's content, visibility and the
 * "Updated at …" line (aria-live polite). The frame's content is replaced only when it differs - the page keeps its
 * scroll position and nothing flickers.
 */
export default class extends Controller {
    static targets = ['frame', 'status'];

    static values = {
        url: String,
        topic: String,
        hub: String,
    };

    connect() {
        this.onVisibility = () => {
            if (document.visibilityState === 'visible') {
                this.live?.onVisible();
            }
        };
        document.addEventListener('visibilitychange', this.onVisibility);

        this.live = new StandingLive({
            hubUrl: this.hubValue,
            topic: this.topicValue,
            fetchTable: () => this.fetchTable(),
            apply: (html) => this.apply(html),
            updated: () => this.showUpdated(),
            isVisible: () => document.visibilityState !== 'hidden',
        });
        this.live.start();
    }

    disconnect() {
        document.removeEventListener('visibilitychange', this.onVisibility);
        this.live?.close();
        this.live = null;
    }

    async fetchTable() {
        const url = this.urlValue;
        const controller = typeof AbortController === 'undefined' ? null : new AbortController();
        const timer = setTimeout(() => controller?.abort(), FETCH_TIMEOUT_MS);

        try {
            const response = await fetch(url, {
                headers: { Accept: 'text/html' },
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller?.signal,
            });

            if (response.status === 404) {
                return { status: 'gone' };
            }

            if (!response.ok) {
                return { status: 'error' };
            }

            const html = await response.text();

            // Another part of the league was opened meanwhile: never the old one over it
            return url === this.urlValue ? { status: 'ok', html } : this.fetchTable();
        } catch (e) {
            return { status: 'error' };
        } finally {
            clearTimeout(timer);
        }
    }

    apply(html) {
        if (!this.hasFrameTarget) {
            return false;
        }

        // Another part was asked for and did not come (assets/frame_lost.js): not the one before under it
        if (this.frameTarget.querySelector(':scope > .ls-words') !== null) {
            return false;
        }

        // Somebody is reading the list of divisions: it is not taken away under their finger, the table comes after it
        if (listIsOpen(this.frameTarget)) {
            if (!this.waitsForList) {
                this.waitsForList = true;
                this.frameTarget.addEventListener('hidden.bs.dropdown', () => {
                    this.waitsForList = false;
                    setTimeout(() => this.live?.load(), CLOSING_MS);
                }, { once: true });
            }

            return false;
        }

        const fragment = new DOMParser().parseFromString(html, 'text/html').querySelector('turbo-frame#standing-table');

        if (fragment === null) {
            return false;
        }

        // The visitor's tab, open details and scroll stay (a league's division tabs) - and alone never count as a change
        carryChoices(this.frameTarget, fragment);
        // The league page's button and list say the same tab on both sides
        followDivision(this.frameTarget);
        followDivision(fragment);

        if (fragment.innerHTML.trim() === this.frameTarget.innerHTML.trim()) {
            return false;
        }

        const restoreScroll = keepScroll(this.frameTarget);
        this.frameTarget.innerHTML = fragment.innerHTML;
        restoreScroll();

        return true;
    }

    showUpdated() {
        if (!this.hasStatusTarget) {
            return;
        }

        const label = this.statusTarget.dataset.standingLiveUpdated ?? '';
        const time = new Date().toLocaleTimeString(dateLocale(document.documentElement.lang), { hour: '2-digit', minute: '2-digit' });
        this.statusTarget.textContent = label.replace('%time%', time);
    }
}
