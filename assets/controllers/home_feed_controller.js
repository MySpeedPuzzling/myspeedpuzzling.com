/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { Dropdown } from 'bootstrap';
import * as Turbo from '@hotwired/turbo';
import { ANSWER_LIMIT_MS, askForPart, NotLoaded } from '../ask_for_part.js';
import { say } from '../floating_message.js';
import { giveFocus } from '../give_focus.js';
import { announce } from '../live_region.js';
import { COALESCE_MS } from '../refresh_coalesce.js';
import { watchDockedRow } from '../native_window_strips.js';
import { keepsPlaceOnce } from '../scroll_anchoring.js';
import { pressAgain, wordsUnder, wordsWithAgain } from '../show_more_late.js';

/**
 * Home's feed (docs/features/home-feed/phase-2-feed.md): infinite scroll, the chips (in place - no navigation), "↑ N new"
 * without jumps, the card actions' Turbo Streams and messages, and the seen beacon on leaving. A card's ⋯ is a list like
 * every other (action_list.js).
 *
 * Rules it keeps:
 * - the list never moves by itself: new rows wait behind the pill until it is tapped (Jan's rule);
 * - no blips: a page or chip that answers within 300 ms swaps without any loading state; after 300 ms the old list
 *   dims / the fixed-height skeleton below the fold shows (D-design 8);
 * - the element is the held block of the apps' class B page (`data-live-ignore`): a morph after Back keeps it, so the
 *   chip, the appended pages and the scroll position stay; fresh data then comes as "↑ N new" only.
 * - rows never stand under a chip they are not of: a list that did not load gives way to the words and "Try again", and
 *   a copy of the page kept for Back in that moment asks again;
 * - the runtime state (the list's top, the chip, whose rows they are, the frozen seen mark) lives in instance fields
 *   mirrored onto the held `#home-feed`, never in the layout's data-* values after connect(): the apps' background refresh morphs those
 *   values to the fresh page's, while the held list still shows the old rows and chip.
 */
const POLL_MS = 60000;
const IDLE_STOP_MS = 30 * 60 * 1000;
const SLOW_MS = 300;
const SEEN_MIN_VISIBLE_MS = 2000;
const NEW_HIGHLIGHT_MS = 1600;

export default class extends Controller {
    static targets = ['list', 'next', 'pill', 'pillText', 'nothingNew', 'chipsFades'];

    static values = {
        pageUrl: String,
        countUrl: String,
        newUrl: String,
        seenUrl: String,
        chip: String,
        top: String,
        seen: String,
        signedIn: Boolean,
        web: Boolean,
        android: Boolean,
        token: String,
        chipUrl: String,
    };

    connect() {
        this.readState();
        this.lastInteraction = Date.now();
        // The Undo of a card action's answer stands in the site's floating message, outside this element (_toast.html.twig)
        this.onMessageUndo = (event) => event.target.matches('[data-home-feed-undo]') && this.undo(event);
        document.addEventListener('submit', this.onMessageUndo);
        this.visibleSince = document.visibilityState === 'visible' ? Date.now() : null;
        this.sentTop = null;
        this.armSeen();
        this.pending = 0;
        this.loadingNext = false;

        this.observer = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                this.loadNext();
            }
        }, { rootMargin: '0px 0px 150% 0px' });
        this.observeNext();
        this.numberArticles();
        // A chip opened by ?chip= (web reload) is in view in its sideways row
        this.element.querySelector('.hf-chips-scroll .hf-chip.is-selected')?.scrollIntoView({ block: 'nearest', inline: 'nearest' });

        this.onInteraction = () => { this.lastInteraction = Date.now(); };
        ['pointerdown', 'keydown', 'scroll', 'touchstart'].forEach((name) => window.addEventListener(name, this.onInteraction, { passive: true }));

        this.onVisibility = () => {
            if (document.visibilityState === 'visible') {
                this.visibleSince = Date.now();
                // Coming back is an interaction: an old tab must ask, or "Nothing new" would stand with no pill
                this.lastInteraction = Date.now();
                this.armSeen();
                this.poll();
            } else {
                this.sendSeen();
                this.visibleSince = null;
            }
        };
        this.onLeave = () => this.sendSeen();
        // The held block's state, never the fresh page's values the morph just wrote onto the layout
        this.onRefreshed = () => {
            this.readState();
            this.lastInteraction = Date.now();
            this.loadMissingList();
            this.poll();
        };
        document.addEventListener('visibilitychange', this.onVisibility);
        document.addEventListener('turbo:before-visit', this.onLeave);
        window.addEventListener('pagehide', this.onLeave);
        // The apps' background refresh after Back / "shown again" (native_page_refresh.js): fresh data only as the pill
        document.addEventListener('msp:page-refreshed', this.onRefreshed);
        document.addEventListener('msp:shown-again', this.onRefreshed);

        this.timer = window.setInterval(() => this.poll(), POLL_MS);

        this.watchChipsSlot();
        this.watchChipsEdges();
        // In the apps CSS alone keeps the row under the bar; an iPad's app goes on in its colour above it
        this.leaveDockedRow = watchDockedRow(this.element.querySelector('.hf-chips-bar'));

        // A copy kept for Back: its "Try again" does nothing any more
        if (this.rowsOf !== this.chip) {
            this.notLoadedWords()?.remove();
            this.loadMissingList();
        }
    }

    disconnect() {
        this.leaveDockedRow?.();
        this.slotObserver?.disconnect();
        window.removeEventListener('resize', this.onSlotResize);
        this.chipsResize?.disconnect();
        this.sendSeen();
        window.clearTimeout(this.seenTimer);
        // Who left is told nothing
        this.reloadAbort?.abort();
        this.reloadAbort = null;
        this.observer.disconnect();
        window.clearInterval(this.timer);
        ['pointerdown', 'keydown', 'scroll', 'touchstart'].forEach((name) => window.removeEventListener(name, this.onInteraction));
        document.removeEventListener('visibilitychange', this.onVisibility);
        document.removeEventListener('submit', this.onMessageUndo);
        document.removeEventListener('turbo:before-visit', this.onLeave);
        window.removeEventListener('pagehide', this.onLeave);
        document.removeEventListener('msp:page-refreshed', this.onRefreshed);
        document.removeEventListener('msp:shown-again', this.onRefreshed);
    }

    // --- Runtime state ---------------------------------------------------------------------------------------------

    heldElement() {
        return this.element.querySelector('#home-feed');
    }

    // The held block's copy wins: a reconnect after the apps' morph must not take the fresh page's top or chip
    readState() {
        const held = this.heldElement();
        this.top = held?.dataset.hfTop ?? this.topValue;
        this.chip = held?.dataset.hfChip ?? this.chipValue;
        this.seen = held?.dataset.hfSeen ?? this.seenValue;
        // The chip the rows on the page belong to; '' while the words stand in their place
        this.rowsOf = held?.dataset.hfRowsOf ?? this.chip;
        this.writeState();
    }

    writeState() {
        const held = this.heldElement();

        if (held) {
            held.dataset.hfTop = this.top;
            held.dataset.hfChip = this.chip;
            held.dataset.hfSeen = this.seen;
            held.dataset.hfRowsOf = this.rowsOf;
        }
    }

    // --- Infinite scroll -------------------------------------------------------------------------------------------

    observeNext() {
        this.observer.disconnect();
        const next = this.currentNext();

        // The web past a week of earlier days: "Show more", so the footer can be reached (D19 replaced 2026-12-09); a page
        // that failed to load waits for its "Show more" too
        if (next !== null && next.dataset.manual !== 'true') {
            this.observer.observe(next);
        }
    }

    currentNext() {
        const all = this.listTarget.querySelectorAll(':scope > .hf-next');

        return all.length > 0 ? all[all.length - 1] : null;
    }

    async loadNext(event) {
        if (event) {
            event.preventDefault();
        }

        const next = this.currentNext();

        if (next === null || this.loadingNext) {
            return;
        }

        this.loadingNext = true;
        const slow = window.setTimeout(() => {
            next.classList.add('is-loading');
            this.listTarget.setAttribute('aria-busy', 'true');
        }, SLOW_MS);
        const abort = new AbortController();
        this.nextAbort = abort;
        // "Show more" was tapped: the ring turns in it, and after ten seconds it says so and offers "Try again" (show_more_late.js)
        const button = next.dataset.manual === 'true' ? next.querySelector('a') : null;
        const ring = button?.querySelector('[data-show-more-wheel]');
        const limit = button === null ? window.setTimeout(() => abort.abort(), ANSWER_LIMIT_MS) : null;
        let isLetGo = false;
        button?.addEventListener('show-more:again', () => {
            isLetGo = true;
            abort.abort();
        }, { once: true });
        next.querySelector('.show-more-late')?.remove();
        ring?.classList.remove('d-none');

        try {
            const html = await this.fetchText(next.dataset.url, abort.signal);
            const fragment = document.createRange().createContextualFragment(html);
            // Rows that come under the screen, also while somebody stands at the end of the list
            keepsPlaceOnce();
            next.replaceWith(fragment);
            this.numberArticles();
        } catch {
            // A page that failed or took too long shows its "Show more" (it was only there for keyboards): a tap tries again. It
            // stands in the room of the grey shapes, so nothing moves
            next.classList.remove('is-loading');
            next.classList.toggle('has-room', button === null || next.classList.contains('has-room'));
            next.dataset.manual = 'true';
            next.querySelector('.hf-skeleton')?.remove();
            next.querySelector('a.visually-hidden-focusable')?.classList.replace('visually-hidden-focusable', 'btn');
            next.querySelector('a.btn')?.classList.add('btn-outline-primary', 'hf-show-more');
            ring?.classList.add('d-none');

            if (button !== null && !isLetGo && next.isConnected) {
                wordsUnder(button, document.getElementById('toast-container')?.dataset.lostView ?? '', (tap) => pressAgain(button, tap));
            }
        } finally {
            window.clearTimeout(slow);
            window.clearTimeout(limit);
            this.listTarget.setAttribute('aria-busy', 'false');
            this.loadingNext = false;
            this.observeNext();
        }
    }

    // A next page's fragment - infinite scroll's only request. Before 2026-12-09 this method was missing: every load
    // threw, the catch above turned the sentinel manual, and the list never grew by scrolling
    async fetchText(url, signal) {
        const response = await fetch(url, { headers: { Accept: 'text/html' }, credentials: 'same-origin', signal });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        return response.text();
    }

    numberArticles() {
        let position = 0;

        this.listTarget.querySelectorAll(':scope > article.hf-card').forEach((article) => {
            position += 1;
            article.setAttribute('aria-posinset', String(position));
            article.setAttribute('aria-setsize', '-1');
        });
    }

    // --- Chips -----------------------------------------------------------------------------------------------------

    async switchChip(event) {
        const chip = event.currentTarget.dataset.chip;

        if (!chip) {
            return;
        }

        event.preventDefault();
        this.selectChip(chip);
        this.rememberChip(chip);

        if (this.webValue) {
            // A reload keeps the chip; Back leaves the page (the events page's filters precedent)
            const url = new URL(window.location.href);

            if (chip === 'all') {
                url.searchParams.delete('chip');
            } else {
                url.searchParams.set('chip', chip);
            }

            window.history.replaceState(window.history.state, '', url.toString());
        }

        await this.reloadList();
    }

    // Home opens on the chip the player last picked (Jan, 2026-12-09) - saved per account, a moment after the last tap
    rememberChip(chip) {
        if (!this.signedInValue || !this.chipUrlValue) {
            return;
        }

        window.clearTimeout(this.chipTimer);
        this.chipTimer = window.setTimeout(() => {
            const data = new FormData();
            data.append('_token', this.tokenValue);
            data.append('setting', 'chip');
            data.append('value', chip);
            data.append('script', '1');
            fetch(this.chipUrlValue, { method: 'POST', body: data, credentials: 'same-origin', keepalive: true }).catch(() => {});
        }, 600);
    }

    selectChip(chip) {
        this.chip = chip;
        this.writeState();

        document.querySelectorAll('.hf-chip[data-chip]').forEach((element) => {
            const selected = element.dataset.chip === chip;
            element.classList.toggle('is-selected', selected);
            element.setAttribute('aria-selected', selected ? 'true' : 'false');
            element.setAttribute('tabindex', selected ? '0' : '-1');
        });

        this.hidePill();
    }

    chipKeys(event) {
        const keys = ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'];

        if (!keys.includes(event.key)) {
            return;
        }

        event.preventDefault();
        const chips = [...event.currentTarget.parentElement.querySelectorAll('.hf-chip')];
        const index = chips.indexOf(event.currentTarget);
        let target = index;

        if (event.key === 'Home') {
            target = 0;
        } else if (event.key === 'End') {
            target = chips.length - 1;
        } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
            target = (index - 1 + chips.length) % chips.length;
        } else {
            target = (index + 1) % chips.length;
        }

        chips[target].focus();
        chips[target].click();
    }

    async reloadList() {
        const list = this.listTarget;
        // Only the latest reload may write: two quick chip taps (or a tap while the pill's reload runs) must never end
        // with chip A's rows under chip B
        this.reloadAbort?.abort();
        const abort = new AbortController();
        this.reloadAbort = abort;
        const slow = window.setTimeout(() => {
            list.classList.add('is-dimmed');
            list.setAttribute('aria-busy', 'true');
        }, SLOW_MS);

        try {
            const url = new URL(this.pageUrlValue, window.location.origin);
            url.searchParams.set('chip', this.chip);
            url.searchParams.set('seen', this.seen);
            const { response, html } = await askForPart(url, { signal: abort.signal, limit: ANSWER_LIMIT_MS });

            if (this.reloadAbort !== abort) {
                return;
            }

            const wasAskedAgain = this.notLoadedWords()?.contains(document.activeElement) === true;
            list.innerHTML = html;
            // The old list's next page is not wanted any more, and the new list's must not wait for it
            this.nextAbort?.abort();
            this.top = response.headers.get('X-Feed-Top') ?? '';
            this.rowsOf = this.chip;
            this.writeState();
            this.numberArticles();
            this.observeNext();
            this.showListFromItsTop();

            if (wasAskedAgain) {
                // The pressed "Try again" is gone
                list.setAttribute('tabindex', '-1');
                giveFocus(list);
            }
        } catch (error) {
            // A later tap has the word, or the page was left
            if (this.reloadAbort !== abort) {
                return;
            }

            if (!(error instanceof NotLoaded)) {
                throw error;
            }

            this.tellNotLoaded();

            // A refusal is no lost connection: the address is wrong, or who asks
            if (error.status >= 400 && error.status < 500) {
                throw error;
            }
        } finally {
            window.clearTimeout(slow);

            if (this.reloadAbort === abort) {
                this.reloadAbort = null;
                list.classList.remove('is-dimmed');
                list.setAttribute('aria-busy', 'false');
            }
        }
    }

    // Rows that are right stay, and a message says it. Rows of another chip give way to the words
    tellNotLoaded() {
        if (this.rowsOf === this.chip) {
            this.sayNotLoaded();

            return;
        }

        const text = this.lostWords();

        // Asked again in vain: the line stays as it is, with the focus on its button
        if (this.notLoadedWords() === null) {
            this.nextAbort?.abort();
            const words = wordsWithAgain(document, text, () => this.reloadList());
            words.classList.add('show-more-late');
            this.listTarget.replaceChildren(words);
            this.rowsOf = '';
            this.writeState();
            this.observeNext();
            this.showListFromItsTop();
        }

        announce(text);
    }

    sayNotLoaded() {
        say(this.lostWords(), 'error');
    }

    /** @returns {Promise<{isDone: boolean, answer: string}|null>} null: no connection or a 5xx, and the page says so */
    async send(form, body, headers = {}) {
        try {
            const response = await fetch(form.action, { method: 'POST', body, headers, credentials: 'same-origin' });
            const answer = await response.text();

            if (!(response.status >= 500)) {
                return { isDone: response.ok, answer };
            }
        } catch {
            // It may have arrived all the same, so the words below
        }

        say(document.getElementById('toast-container')?.dataset.lostAction ?? '', 'error');

        return null;
    }

    lostWords() {
        return document.getElementById('toast-container')?.dataset.lostView ?? '';
    }

    notLoadedWords() {
        return this.listTarget.querySelector(':scope > .ls-words');
    }

    // Also when the page was left between the tap on a chip and its rows
    loadMissingList() {
        if (this.rowsOf !== this.chip && !this.reloadAbort && !document.documentElement.hasAttribute('data-turbo-preview')) {
            this.reloadList();
        }
    }

    // The list's top just under the sticky chips, without animation
    showListFromItsTop() {
        const chips = this.element.querySelector('.hf-chips-bar');
        const offset = chips ? chips.getBoundingClientRect().height : 0;
        const top = this.listTarget.getBoundingClientRect().top + window.scrollY - offset - this.headerHeight();

        if (window.scrollY > top) {
            window.scrollTo({ top, behavior: 'instant' });
        }
    }

    // --- The phone web's chips bar (the puzzle page's compact bar, compact_bar_controller.js) -------------------------

    // In the page's flow at rest - the cards above it (the Puzzled card, Getting started) stay visible - and fixed under
    // the header once its slot reaches the header; the slot keeps the room, so nothing moves at the switch. The bar
    // only changes `position`, by a class: no script sets its top or a transform while scrolling (Jan, 2026-12-09)
    watchChipsSlot() {
        const slot = this.element.querySelector('.hf-chips-slot');

        if (!this.webValue || slot === null || typeof IntersectionObserver === 'undefined') {
            return;
        }

        const observe = () => {
            this.slotObserver?.disconnect();
            const header = this.headerHeight();
            this.slotObserver = new IntersectionObserver(([entry]) => {
                slot.classList.toggle('is-stuck', entry.isIntersecting === false && entry.boundingClientRect.top < header + 1);
            }, { rootMargin: `-${header}px 0px 0px 0px`, threshold: [1] });
            this.slotObserver.observe(slot.querySelector('.hf-chips-sentinel') ?? slot);
        };

        observe();
        // The header changes height (menu, fonts, rotation) - the line the slot crosses moves with it
        this.onSlotResize = () => observe();
        window.addEventListener('resize', this.onSlotResize, { passive: true });
    }

    // The row's fades: on the right while more chips wait there, on the left once it is scrolled - a passive scroll
    // listener only toggles two classes (no layout change)
    watchChipsEdges() {
        if (!this.hasChipsFadesTarget) {
            return;
        }

        const fades = this.chipsFadesTarget;
        const row = fades.querySelector('.hf-chips-scroll');
        const update = () => {
            const max = row.scrollWidth - row.clientWidth;
            fades.classList.toggle('can-left', row.scrollLeft > 2);
            fades.classList.toggle('can-right', max - row.scrollLeft > 2);
        };

        update();
        row.addEventListener('scroll', update, { passive: true });

        if (typeof ResizeObserver !== 'undefined') {
            this.chipsResize = new ResizeObserver(update);
            this.chipsResize.observe(row);
        }
    }

    headerHeight() {
        const value = getComputedStyle(document.documentElement).getPropertyValue('--header-height');

        return Number.parseFloat(value) || 0;
    }

    // --- "↑ N new" -------------------------------------------------------------------------------------------------

    async poll() {
        // Nothing goes on top of a list that is not there
        if (document.visibilityState !== 'visible' || !this.top || this.rowsOf !== this.chip || Date.now() - this.lastInteraction > IDLE_STOP_MS) {
            return;
        }

        // Shown again in the apps = visibilitychange + msp:shown-again + the morph's msp:page-refreshed: one ask
        // (refresh_coalesce.js). Per controller = per page shown (a Back copy connects a new one); a failed ask does not
        // hold the next signal back
        if (Date.now() - (this.lastPollAt ?? 0) < COALESCE_MS) {
            return;
        }
        const askedAt = Date.now();
        this.lastPollAt = askedAt;
        const forget = () => {
            if (this.lastPollAt === askedAt) {
                this.lastPollAt = 0;
            }
        };

        try {
            const url = new URL(this.countUrlValue, window.location.origin);
            const chip = this.chip;
            const top = this.top;
            url.searchParams.set('after', top);
            url.searchParams.set('chip', chip);
            const response = await fetch(url.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            if (!response.ok) {
                forget();
                return;
            }

            const { count, label } = await response.json();

            // The chip or the list changed while the count was on its way: it counts something no longer shown
            if (chip !== this.chip || top !== this.top) {
                return;
            }

            this.showPill(Number(count) || 0, String(label ?? ''));
        } catch {
            // Offline or a deploy: the next poll asks again
            forget();
        }
    }

    showPill(count, label) {
        if (count <= 0) {
            this.hidePill();

            return;
        }

        // The status region announces only a change of the number, never the same number again
        if (count !== this.pending) {
            this.pillTextTarget.textContent = label;
        }

        this.pending = count;
        this.pillTarget.hidden = false;

        // "Nothing new since your last visit" is no longer true: it goes, never left above new cards
        if (this.hasNothingNewTarget) {
            this.nothingNewTarget.hidden = true;
        }
    }

    hidePill() {
        this.pending = 0;
        this.pillTarget.hidden = true;
    }

    async showNew() {
        if (!this.top) {
            return;
        }

        // The player asked for the new cards: they go on the very top, above everything on screen, whatever their
        // score or lift (Jan 2026-12-09: a followed card above them hid them) - planned on their own server-side
        // (docs/features/home-feed/ranking.md). The list below never reorders; a session on screen that grew is
        // replaced by its merged card on top (X-Feed-Replaces), never shown twice. A reload ranks everything again.
        const url = new URL(this.newUrlValue, window.location.origin);
        const chip = this.chip;
        url.searchParams.set('after', this.top);
        url.searchParams.set('chip', chip);
        let answer = null;

        try {
            answer = await askForPart(url, { limit: ANSWER_LIMIT_MS });
        } catch {
            // Offline, a deploy or no answer: the rows stay where they are and the pill too, a tap on it asks again
            if (chip === this.chip) {
                this.sayNotLoaded();
            }

            return;
        }

        if (chip !== this.chip) {
            return;
        }

        const { response, html } = answer;
        const top = response.headers.get('X-Feed-Top');

        if (html.trim() !== '') {
            this.putOnTop(html, (response.headers.get('X-Feed-Replaces') ?? '').split(' ').filter((id) => id !== ''));
        }

        if (top) {
            this.top = top;
            this.writeState();
        }

        // The new top is in view now: mark it seen once it has been for 2 s
        this.armSeen();
        this.hidePill();
        const pageTop = this.element.getBoundingClientRect().top + window.scrollY - this.headerHeight();
        window.scrollTo({ top: Math.max(0, pageTop), behavior: this.reducedMotion() ? 'instant' : 'smooth' });
    }

    // The new cards above everything, each briefly tinted (a 1.5 s fade of the primary tint, _home-feed.scss)
    putOnTop(html, replaces) {
        replaces.forEach((id) => this.listTarget.querySelector(`#${CSS.escape(id)}`)?.remove());
        const fragment = document.createRange().createContextualFragment(html);
        const added = [...fragment.children].filter((element) => element.matches('article.hf-card'));
        this.listTarget.prepend(fragment);
        added.forEach((element) => {
            element.classList.add('hf-card-new');
            window.setTimeout(() => element.classList.remove('hf-card-new'), NEW_HIGHLIGHT_MS);
        });
        this.numberArticles();
    }

    reducedMotion() {
        return window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true;
    }

    // --- Seen beacon (D20) -----------------------------------------------------------------------------------------

    // The mark goes once the top has been in view for 2 s - not only on leaving: a beacon sent while the page unloads
    // races the reload's own request, and the refreshed Home must say "Nothing new since your last visit" every time.
    // The page's own "Since" line and marker stay frozen for the visit (they were read at the first render).
    armSeen() {
        window.clearTimeout(this.seenTimer);

        if (this.signedInValue && document.visibilityState === 'visible') {
            this.seenTimer = window.setTimeout(() => this.sendSeen(), SEEN_MIN_VISIBLE_MS + 50);
        }
    }

    sendSeen() {
        if (!this.signedInValue || !this.top || this.top === this.sentTop || this.visibleSince === null || Date.now() - this.visibleSince < SEEN_MIN_VISIBLE_MS) {
            return;
        }

        const data = new FormData();
        data.append('_token', this.tokenValue);
        data.append('top', this.top);

        try {
            if (!navigator.sendBeacon || !navigator.sendBeacon(this.seenUrlValue, data)) {
                fetch(this.seenUrlValue, { method: 'POST', body: data, credentials: 'same-origin', keepalive: true }).catch(() => {});
            }
        } catch {
            // Leaving anyway
        }

        this.sentTop = this.top;
    }

    // --- The actions behind a card's ⋯ ------------------------------------------------------------------------------

    async cardAction(event) {
        event.preventDefault();
        const form = event.target;
        const button = form.querySelector('button[type="submit"]');

        if (button) {
            button.disabled = true;
        }

        try {
            const sent = await this.send(form, new FormData(form), { Accept: 'text/vnd.turbo-stream.html' });

            if (sent?.isDone) {
                Turbo.renderStreamMessage(sent.answer);
                this.numberArticles();
            }
        } finally {
            if (button) {
                button.disabled = false;
            }

            document.querySelectorAll('.hf-menu-button[aria-expanded="true"]').forEach((open) => Dropdown.getInstance(open)?.hide());
        }
    }

    async undo(event) {
        event.preventDefault();
        const form = event.target;
        const data = new FormData(form);
        data.append('script', '1');

        const sent = await this.send(form, data);

        // A card keeps its Undo for another tap
        if (sent === null) {
            return;
        }

        form.closest('.floating-message, .hf-card')?.remove();

        if (sent.isDone) {
            // The player asked for the change back: the list reads again from the top (not an unasked jump)
            await this.reloadList();
        }
    }

    // A busy card's "+N" cover opens its list, as "Show all" does
    openExpand(event) {
        const details = event.currentTarget.closest('article')?.querySelector('details.hf-expand');

        if (details) {
            details.open = true;
            details.querySelector('summary')?.focus({ preventScroll: true });
        }
    }

    removeCard(event) {
        event.currentTarget.closest('.hf-card')?.remove();
    }

    // --- Photo strip: a swipe never opens the card ----------------------------------------------------------------

    stripStart(event) {
        this.stripFrom = { x: event.clientX, y: event.clientY };
    }

    stripClick(event) {
        const from = this.stripFrom;
        this.stripFrom = null;

        if (from && (Math.abs(event.clientX - from.x) > 10 || Math.abs(event.clientY - from.y) > 10)) {
            event.preventDefault();

            return;
        }

        event.currentTarget.closest('.hf-card')?.querySelector('.hf-card-link')?.click();
    }
}
