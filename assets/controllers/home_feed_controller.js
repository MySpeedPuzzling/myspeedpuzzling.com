import { Controller } from '@hotwired/stimulus';
import { Dropdown, Offcanvas } from 'bootstrap';
import * as Turbo from '@hotwired/turbo';

/**
 * Home's feed (docs/features/home-feed/phase-2-feed.md): infinite scroll, the chips (in place - no navigation), "↑ N new"
 * without jumps, the card ⋯ menu (a bottom sheet on phones and in the apps, a dropdown on desktop), the card actions'
 * Turbo Streams and toasts, and the seen beacon on leaving.
 *
 * Rules it keeps:
 * - the list never moves by itself: new rows wait behind the pill until it is tapped (Jan's rule);
 * - no blips: a page or chip that answers within 300 ms swaps without any loading state; after 300 ms the old list
 *   dims / the fixed-height skeleton below the fold shows (D-design 8);
 * - the element is the held block of the apps' class B page (`data-live-ignore`): a morph after Back keeps it, so the
 *   chip, the appended pages and the scroll position stay; fresh data then comes as "↑ N new" only.
 */
const POLL_MS = 60000;
const IDLE_STOP_MS = 30 * 60 * 1000;
const SLOW_MS = 300;
const SEEN_MIN_VISIBLE_MS = 2000;
const TOAST_MS = 10000;

export default class extends Controller {
    static targets = ['list', 'next', 'pill', 'pillText'];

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
    };

    connect() {
        this.lastInteraction = Date.now();
        this.visibleSince = document.visibilityState === 'visible' ? Date.now() : null;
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
                this.poll();
            } else {
                this.sendSeen();
                this.visibleSince = null;
            }
        };
        this.onLeave = () => this.sendSeen();
        this.onRefreshed = () => this.poll();
        document.addEventListener('visibilitychange', this.onVisibility);
        document.addEventListener('turbo:before-visit', this.onLeave);
        window.addEventListener('pagehide', this.onLeave);
        // The apps' background refresh after Back / "shown again" (native_page_refresh.js): fresh data only as the pill
        document.addEventListener('msp:page-refreshed', this.onRefreshed);
        document.addEventListener('msp:shown-again', this.onRefreshed);

        this.timer = window.setInterval(() => this.poll(), POLL_MS);
    }

    disconnect() {
        this.sendSeen();
        this.observer.disconnect();
        window.clearInterval(this.timer);
        ['pointerdown', 'keydown', 'scroll', 'touchstart'].forEach((name) => window.removeEventListener(name, this.onInteraction));
        document.removeEventListener('visibilitychange', this.onVisibility);
        document.removeEventListener('turbo:before-visit', this.onLeave);
        window.removeEventListener('pagehide', this.onLeave);
        document.removeEventListener('msp:page-refreshed', this.onRefreshed);
        document.removeEventListener('msp:shown-again', this.onRefreshed);
    }

    // --- Infinite scroll -------------------------------------------------------------------------------------------

    observeNext() {
        this.observer.disconnect();
        const next = this.currentNext();

        // The web after the first 24 hours: "Show more" per earlier day, so the footer can be reached (D19)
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

        try {
            const html = await this.fetchText(next.dataset.url);
            const fragment = document.createRange().createContextualFragment(html);
            next.replaceWith(fragment);
            this.numberArticles();
        } catch {
            // A failed page keeps its "Show more": a tap tries again
            next.classList.remove('is-loading');
            next.dataset.manual = 'true';
        } finally {
            window.clearTimeout(slow);
            this.listTarget.setAttribute('aria-busy', 'false');
            this.loadingNext = false;
            this.observeNext();
        }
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
        await this.reloadList();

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
    }

    selectChip(chip) {
        this.chipValue = chip;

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
        const slow = window.setTimeout(() => {
            list.classList.add('is-dimmed');
            list.setAttribute('aria-busy', 'true');
        }, SLOW_MS);

        try {
            const url = new URL(this.pageUrlValue, window.location.origin);
            url.searchParams.set('chip', this.chipValue);
            url.searchParams.set('seen', this.seenValue);
            const response = await fetch(url.toString(), { headers: { Accept: 'text/html' }, credentials: 'same-origin' });

            if (!response.ok) {
                throw new Error(String(response.status));
            }

            list.innerHTML = await response.text();
            this.topValue = response.headers.get('X-Feed-Top') ?? '';
            this.numberArticles();
            this.observeNext();

            // The list's top just under the sticky chips, without animation
            const chips = this.element.querySelector('.hf-chips-bar');
            const offset = chips ? chips.getBoundingClientRect().height : 0;
            const top = list.getBoundingClientRect().top + window.scrollY - offset - this.headerHeight();

            if (window.scrollY > top) {
                window.scrollTo({ top, behavior: 'instant' });
            }
        } finally {
            window.clearTimeout(slow);
            list.classList.remove('is-dimmed');
            list.setAttribute('aria-busy', 'false');
        }
    }

    headerHeight() {
        const value = getComputedStyle(document.documentElement).getPropertyValue('--header-height');

        return Number.parseFloat(value) || 0;
    }

    // --- "↑ N new" -------------------------------------------------------------------------------------------------

    async poll() {
        if (document.visibilityState !== 'visible' || !this.topValue || Date.now() - this.lastInteraction > IDLE_STOP_MS) {
            return;
        }

        try {
            const url = new URL(this.countUrlValue, window.location.origin);
            url.searchParams.set('after', this.topValue);
            url.searchParams.set('chip', this.chipValue);
            const response = await fetch(url.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            if (!response.ok) {
                return;
            }

            const { count, label } = await response.json();
            this.showPill(Number(count) || 0, String(label ?? ''));
        } catch {
            // Offline or a deploy: the next poll asks again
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
    }

    hidePill() {
        this.pending = 0;
        this.pillTarget.hidden = true;
    }

    async showNew() {
        if (!this.topValue) {
            return;
        }

        const url = new URL(this.newUrlValue, window.location.origin);
        url.searchParams.set('after', this.topValue);
        url.searchParams.set('chip', this.chipValue);

        try {
            const response = await fetch(url.toString(), { headers: { Accept: 'text/html' }, credentials: 'same-origin' });

            if (response.ok && response.status !== 204) {
                const fragment = document.createRange().createContextualFragment(await response.text());
                // A card already on the list (a group of the same hour) is replaced, never doubled
                fragment.querySelectorAll('[id]').forEach((element) => document.getElementById(element.id)?.remove());
                this.listTarget.prepend(fragment);
                this.topValue = response.headers.get('X-Feed-Top') ?? this.topValue;
                this.numberArticles();
            }
        } finally {
            this.hidePill();
            const top = this.element.getBoundingClientRect().top + window.scrollY - this.headerHeight();
            window.scrollTo({ top: Math.max(0, top), behavior: 'smooth' });
        }
    }

    // --- Seen beacon (D20) -----------------------------------------------------------------------------------------

    sendSeen() {
        if (!this.signedInValue || !this.topValue || this.visibleSince === null || Date.now() - this.visibleSince < SEEN_MIN_VISIBLE_MS) {
            return;
        }

        const data = new FormData();
        data.append('_token', this.tokenValue);
        data.append('top', this.topValue);

        try {
            if (!navigator.sendBeacon || !navigator.sendBeacon(this.seenUrlValue, data)) {
                fetch(this.seenUrlValue, { method: 'POST', body: data, credentials: 'same-origin', keepalive: true }).catch(() => {});
            }
        } catch {
            // Leaving anyway
        }

        this.visibleSince = null;
    }

    // --- The card ⋯ menu, actions and toasts -----------------------------------------------------------------------

    openMenu(event) {
        event.preventDefault();
        event.stopPropagation();
        const button = event.currentTarget;
        const items = button.parentElement.querySelector('.hf-menu-items');

        if (this.webValue && window.matchMedia('(min-width: 992px)').matches) {
            Dropdown.getOrCreateInstance(button, { popperConfig: (config) => ({ ...config, modifiers: [...(config.modifiers || []), { name: 'preventOverflow', options: { boundary: 'viewport', padding: 16 } }] }) }).toggle();

            return;
        }

        const sheet = this.element.querySelector('[data-home-feed-sheet]');
        const body = sheet.querySelector('[data-home-feed-sheet-body]');
        body.innerHTML = items.innerHTML;
        this.sheet = Offcanvas.getOrCreateInstance(sheet);
        this.sheet.show();
    }

    async cardAction(event) {
        event.preventDefault();
        const form = event.target;
        const button = form.querySelector('button[type="submit"]');

        if (button) {
            button.disabled = true;
        }

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { Accept: 'text/vnd.turbo-stream.html' },
                credentials: 'same-origin',
            });

            if (response.ok) {
                Turbo.renderStreamMessage(await response.text());
                this.numberArticles();
                window.setTimeout(() => this.armToasts(), 0);
            }
        } finally {
            if (button) {
                button.disabled = false;
            }

            this.sheet?.hide();
            document.querySelectorAll('.hf-menu-button[aria-expanded="true"]').forEach((open) => Dropdown.getInstance(open)?.hide());
        }
    }

    async undo(event) {
        event.preventDefault();
        const form = event.target;
        const data = new FormData(form);
        data.append('script', '1');

        const response = await fetch(form.action, { method: 'POST', body: data, credentials: 'same-origin' });
        form.closest('[data-home-feed-toast], .hf-card')?.remove();

        if (response.ok) {
            // The player asked for the change back: the list reads again from the top (not an unasked jump)
            await this.reloadList();
        }
    }

    removeCard(event) {
        event.currentTarget.closest('.hf-card')?.remove();
    }

    armToasts() {
        this.element.querySelectorAll('[data-home-feed-toast]:not([data-armed])').forEach((toast) => {
            toast.setAttribute('data-armed', '');
            let timer = null;
            const start = () => {
                window.clearTimeout(timer);
                timer = window.setTimeout(() => {
                    if (!toast.matches(':hover') && !toast.contains(document.activeElement)) {
                        toast.remove();
                    } else {
                        start();
                    }
                }, TOAST_MS);
            };
            toast.addEventListener('mouseleave', start);
            toast.addEventListener('focusout', start);
            start();
        });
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
