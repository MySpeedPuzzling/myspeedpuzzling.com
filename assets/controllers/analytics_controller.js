import { Controller } from '@hotwired/stimulus';
import { keepAddressesOut, reportedAddress, reportedReferrer } from '../analytics_address.js';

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
 * GA never reads an address itself (analytics_address.js): every page view is told from here with an address we built - the
 * first one and one per Turbo visit. GA stays in the document for all of them, so it is switched off (`ga-disable-…`,
 * Google's own opt-out) as long as a page without this controller is shown: a personal link, an error page.
 */
export default class extends Controller {
    static values = {
        trackingId: String
    }

    connect() {
        if (!this.trackingIdValue) return;

        window[`ga-disable-${this.trackingIdValue}`] = false;
        // Only a visit that ended well fires it - not an error page, not a form shown again with its mistakes
        this.tellPageView = () => this.pageView();
        document.addEventListener('turbo:load', this.tellPageView);

        if (window.gaLoaded) return;

        // Bot detection first
        if (this.isLikelyBot()) {
            return;
        }

        // Interaction-only trigger (no idle fallback — see class comment)
        this.setupTriggers();
    }

    disconnect() {
        if (this.tellPageView) {
            document.removeEventListener('turbo:load', this.tellPageView);
            window[`ga-disable-${this.trackingIdValue}`] = true;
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
            if (window.gaLoaded) return;
            window.gaLoaded = true;

            this.events.forEach(e => document.removeEventListener(e, this.loadGA));

            this.injectGA();
        };

        // User interaction triggers — the ONLY way GA loads
        this.events.forEach(e => document.addEventListener(e, this.loadGA, { once: true, passive: true }));
    }

    injectGA() {
        const dataLayer = window.dataLayer = window.dataLayer || [];

        // Create and inject gtag.js script
        const script = document.createElement('script');
        script.src = `https://www.googletagmanager.com/gtag/js?id=${this.trackingIdValue}`;
        script.async = true;
        script.onload = () => keepAddressesOut(dataLayer, window.location.origin);
        document.head.appendChild(script);

        // On the web Back loads the page (app.js), yet Turbo often shows its copy in this document first
        document.addEventListener('turbo:visit', ({ detail }) => { window.gaGoingBack = detail.action === 'restore'; });

        // Initialize gtag
        window.gtag = function () { window.dataLayer.push(arguments); };
        // Before `config`: Google's site search event (an address with ?q=) is sent while that one is read
        window.gtag('set', this.page());
        window.gtag('js', new Date());
        window.gtag('config', this.trackingIdValue, { send_page_view: false });
        this.pageView();
    }

    /**
     * One view per address, as GA counted them itself. `set` gives the same page to whatever is sent until the next one
     * (a scroll, the events page's own events) - the referrer too, so no view inherits the one before it.
     */
    pageView() {
        const address = window.location.href.split('#')[0];

        // On the window, not in this module: an error page makes Turbo run the scripts a second time
        if (!window.gaLoaded || window.gaToldAddress === address) return;

        const page = this.page();

        window.gaToldAddress = address;
        window.gtag('set', page);
        window.gaGoingBack || window.gtag('event', 'page_view', page);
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
