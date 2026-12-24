import { Controller } from '@hotwired/stimulus';
import { backReturnsToPlace } from '../back_in_place.js';
import { keepAddressesOut, reportedAddress, reportedReferrer } from '../analytics_address.js';

// Google's script reads a changed address a second after the change; by then GA must still be off
const ADDRESS_READ_MS = 1500;

// Off from the first moment of every Turbo visit, before the next page and its address are there. Only listen() switches it
// on again. The state is on the window: an error page makes Turbo run the scripts a second time.
document.addEventListener('turbo:visit', ({ detail }) => {
    window.gaVisiting = true;
    // Without the switch Back loads the page on the web: its new document tells the view
    window.gaLoadsAgain = detail.action === 'restore' && !backReturnsToPlace();
    window.clearTimeout(window.gaTimer);

    if (window.gaId) window[`ga-disable-${window.gaId}`] = true;
});

/**
 * The page shown may be measured and nobody reads the address before it any more: GA on, and the page views told
 */
function listen() {
    // A form answered by an error page changes the page without a visit
    if (document.querySelector('[data-controller~="analytics"]') === null) return;

    window.gaVisiting = false;
    window[`ga-disable-${window.gaId}`] = false;

    if (!window.gaReady) return;

    window.gtag('set', window.gaPage);
    window.gaViews.splice(0).forEach((page) => window.gtag('event', 'page_view', page));
}

/**
 * Stimulus controller for delayed Google Analytics loading with bot detection.
 *
 * Loads GA ONLY after real user interaction (scroll, pointer, touch, key).
 * Skips loading entirely for detected bots.
 *
 * There is deliberately NO idle/timeout fallback: during the 2026-07/08 bot
 * wave, requestIdleCallback fired for idle headless browsers too, which is
 * how thousands of proxy-bot page loads a day became GA "active users". A
 * real human produces some input within moments on any device; a headless
 * page-loader does not. The cost is losing zero-interaction bounces from
 * the numbers - accepted in exchange for GA reflecting humans.
 *
 * GA never reads an address itself: every page view is told from here with an address we built (analytics_address.js) - the
 * first one and one per Turbo visit. GA stays in the document for all of them, so two nets keep its own events away:
 * - it is off (`ga-disable-…`, Google's own opt-out) from the start of a visit until a page with this controller is shown
 *   and its address is old news - and all along on a page without it: a personal link, an error page;
 * - keepAddressesOut() takes the addresses out of what it hears while it is on.
 * Only the web has this controller: the apps load no GA (base.html.twig).
 */
export default class extends Controller {
    static values = {
        trackingId: String
    }

    connect() {
        if (!this.trackingIdValue) return;

        window.gaId = this.trackingIdValue;
        // A form shown again with its mistakes is no visit. During one this may be only Turbo's preview.
        if (!window.gaVisiting) window[`ga-disable-${window.gaId}`] = false;

        // Every visit ends with it, also one that kept this page (a refresh, a download); an error page has no controller
        this.visited = () => {
            this.notePageView();
            window.clearTimeout(window.gaTimer);
            window.gaTimer = window.setTimeout(listen, window.gaLoaded ? ADDRESS_READ_MS : 0);
        };
        document.addEventListener('turbo:load', this.visited);

        if (window.gaLoaded) return;

        // Bot detection first
        if (this.isLikelyBot()) {
            return;
        }

        // Interaction-only trigger (no idle fallback — see class comment)
        this.setupTriggers();
    }

    disconnect() {
        if (this.visited) {
            document.removeEventListener('turbo:load', this.visited);
            window[`ga-disable-${window.gaId}`] = true;
        }

        if (this.loadGA) {
            this.events?.forEach(e => document.removeEventListener(e, this.loadGA));
        }
    }

    isLikelyBot() {
        // 1. WebDriver detection (headless browsers like Puppeteer, Playwright, Selenium)
        if (navigator.webdriver) return true;

        // 2. Common bot user agents
        const ua = navigator.userAgent;
        const botPatterns = /bot|crawl|spider|slurp|facebookexternalhit|Twitterbot|WhatsApp|TelegramBot|preview|Lighthouse|PageSpeed|GTmetrix|Pingdom|Chrome-Lighthouse/i;
        if (botPatterns.test(ua)) return true;

        // 3. Missing browser features real users have
        if (!navigator.cookieEnabled) return true;

        try {
            if (!window.localStorage) return true;
        } catch (e) {
            // localStorage access can throw in private browsing
            return true;
        }

        return false;
    }

    setupTriggers() {
        this.events = ['scroll', 'mousemove', 'touchstart', 'keydown', 'click'];

        this.loadGA = () => {
            // During a visit the address is already the next page's
            if (window.gaLoaded || window.gaVisiting) return;
            window.gaLoaded = true;

            this.events.forEach(e => document.removeEventListener(e, this.loadGA));

            this.injectGA();
        };

        // User interaction triggers — the ONLY way GA loads
        this.events.forEach(e => document.addEventListener(e, this.loadGA, { passive: true }));
    }

    injectGA() {
        const dataLayer = window.dataLayer = window.dataLayer || [];

        // Create and inject gtag.js script
        const script = document.createElement('script');
        script.src = `https://www.googletagmanager.com/gtag/js?id=${window.gaId}`;
        script.async = true;
        script.onload = () => {
            keepAddressesOut(dataLayer, window.location.origin);
            window.gaReady = true;
            // The first tap often is a link: then both pages are told after the visit
            if (!window.gaVisiting) listen();
        };
        document.head.appendChild(script);

        // Initialize gtag
        window.gtag = function () { window.dataLayer.push(arguments); };
        // Before `config`: Google's site search event (an address with ?q=) is sent while that one is read
        window.gtag('set', this.page());
        window.gtag('js', new Date());
        window.gtag('config', window.gaId, { send_page_view: false });
        this.notePageView();
    }

    /**
     * One view per address, as GA counted them itself; listen() tells it. Its `set` gives the same page to whatever is sent
     * until the next one (a scroll, the events page's own events) - the referrer too, so no view inherits the one before it.
     */
    notePageView() {
        const address = window.location.href.split('#')[0];

        if (!window.gaLoaded || window.gaToldAddress === address) return;

        window.gaPage = this.page();
        window.gaToldAddress = address;
        window.gaViews ??= [];
        // Back and Forward are visits like any other when Turbo shows the page in this document
        window.gaLoadsAgain || window.gaViews.push(window.gaPage);
    }

    page() {
        const { href, origin } = window.location;

        return {
            page_location: reportedAddress(href),
            page_title: document.title,
            page_referrer: window.gaToldAddress === undefined ? reportedReferrer(document.referrer, origin) : `${origin}/`,
        };
    }
}
