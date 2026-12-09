import { Controller } from '@hotwired/stimulus';
import { pageScroller, pageScrollY } from '../page_scroller.js';
import { canStartPull, PullGesture } from '../pull_to_refresh.js';

const STALE_THRESHOLD_MS = 15 * 60 * 1000; // 15 minutes
const PULL_THRESHOLD = 70; // px to trigger refresh
const PULL_RESISTANCE = 2.8; // damping factor — increases resistance as you pull further
// The phone web's box: Safari's own pull asks for about 100 px of finger travel - so does ours (the installed app's
// damping above asks for ~255 px before the threshold: too far for the page's everyday reload)
const BOX_PULL_RESISTANCE = 1.3;
const BOX_PULL_RAMP = 600;
const INDICATOR_SIZE = 36; // px — diameter of the circular indicator
// Layers with their own scrolling over the page: while one is open, a finger moving down scrolls it, never the page
// (`.offcanvas-lg`: the puzzle database's filter sheet below lg - components/PuzzleSearch.html.twig)
const OVERLAY_SELECTOR = '.modal.show, .offcanvas.show, .offcanvas.showing, .offcanvas-lg.show, .offcanvas-lg.showing, dialog[open]';
// Pages whose clock runs in the page: never reloaded under a running stopwatch, round, competition or live entry
const CLOCK_SELECTOR = '[data-controller~="stopwatch"], [data-controller~="round-stopwatch"], [data-controller~="round-stopwatch-reveal"], [data-controller~="compete"], [data-controller~="live-results"]';

export default class extends Controller {
    connect() {
        this._isPwa = window.matchMedia('(display-mode: standalone)').matches
            || window.navigator.standalone === true;
        // The native apps (docs/features/mobile-apps/native-chrome.md): the same stale reload as an installed PWA, as a
        // Turbo replace visit (the shell shows it in place), never the web pull-to-refresh - the shells have their own
        this._isNativeApp = window.isNativeApp === true;
        // Any form the player touched on this page (typed, picked a photo, ticked a box) blocks the apps' stale reload and
        // the phone web's pull-to-refresh (the add-result form: like the apps' data-native-prevent-pull-to-refresh)
        this._formTouched = false;
        this._onFormTouched = (event) => {
            if (event.target instanceof Element && event.target.closest('form')) {
                this._formTouched = true;
            }
        };
        document.addEventListener('input', this._onFormTouched, true);
        document.addEventListener('change', this._onFormTouched, true);
        // The phone web scrolls the page in its own box (page_scroller.js), so Safari's and Chrome's own pull-to-refresh
        // are gone there (the document never scrolls): the installed app's pull-to-refresh below gives it back
        // Only where the page scrolls in its box when the page starts - never in "page" mode, on the chat or a desktop
        this._pullOnPhoneWeb = !this._isNativeApp && !this._isPwa && pageScroller() !== null;

        this._lastHiddenAt = null;
        this._onVisibilityChange = this._handleVisibilityChange.bind(this);
        this._onPageShow = this._handlePageShow.bind(this);

        document.addEventListener('visibilitychange', this._onVisibilityChange);
        window.addEventListener('pageshow', this._onPageShow);

        if (this._isPwa || this._pullOnPhoneWeb) {
            this._initPullToRefresh();
        }
    }

    disconnect() {
        document.removeEventListener('input', this._onFormTouched, true);
        document.removeEventListener('change', this._onFormTouched, true);
        document.removeEventListener('visibilitychange', this._onVisibilityChange);
        window.removeEventListener('pageshow', this._onPageShow);

        if (this._isPwa || this._pullOnPhoneWeb) {
            this._destroyPullToRefresh();
        }
    }

    // May a pull start now? The installed app: always (its own rules in canStartPull). The phone web: only while the
    // page scrolls in its box (not "page" mode, not the chat, not a desktop-wide window), never on a page whose form was
    // touched or is being typed in, never under a clock or with the ☰ open (a <dialog>: canStartPull's overlays too)
    _pullAllowedHere() {
        if (this._isPwa) {
            return true;
        }

        return pageScroller() !== null
            && !this._formTouched
            && !this._hasActiveFormInput()
            && document.querySelector(CLOCK_SELECTOR) === null
            && !document.documentElement.classList.contains('site-menu-open');
    }

    _handleVisibilityChange() {
        if (document.visibilityState === 'hidden') {
            this._lastHiddenAt = Date.now();
            return;
        }

        if (this._isPwa && this._lastHiddenAt !== null && (Date.now() - this._lastHiddenAt) >= STALE_THRESHOLD_MS) {
            if (!this._hasActiveFormInput()) {
                window.location.reload();
            }
        }

        if (this._isNativeApp && this._lastHiddenAt !== null && (Date.now() - this._lastHiddenAt) >= STALE_THRESHOLD_MS) {
            this._lastHiddenAt = null;

            if (!this._formTouched && !this._hasActiveFormInput() && !this._hasChangedFormState()
                && document.querySelector(CLOCK_SELECTOR) === null && window.Turbo) {
                window.Turbo.visit(window.location.href, { action: 'replace' });
            }
        }
    }

    _hasActiveFormInput() {
        const active = document.activeElement;
        if (active && (active.tagName === 'INPUT' || active.tagName === 'TEXTAREA' || active.tagName === 'SELECT')) {
            return true;
        }

        const forms = document.querySelectorAll('form');
        for (const form of forms) {
            for (const el of form.elements) {
                if (el.tagName === 'INPUT' && (el.type === 'text' || el.type === 'number' || el.type === 'search' || el.type === 'email' || el.type === 'url' || el.type === 'tel')) {
                    if (el.value !== el.defaultValue) return true;
                } else if (el.tagName === 'TEXTAREA') {
                    if (el.value !== el.defaultValue) return true;
                } else if (el.tagName === 'SELECT') {
                    const defaultSelected = [...el.options].find(o => o.defaultSelected);
                    if (defaultSelected && el.value !== defaultSelected.value) return true;
                }
            }
        }

        return false;
    }

    // The apps: what _hasActiveFormInput() does not see - a picked file (the add form's photos), a ticked box or radio,
    // a hidden value a script changed (a photo uploaded in the background), a select
    _hasChangedFormState() {
        for (const form of document.querySelectorAll('form')) {
            for (const el of form.elements) {
                if (el.tagName !== 'INPUT' && el.tagName !== 'SELECT') continue;
                if (el.type === 'file' && el.files && el.files.length > 0) return true;
                if ((el.type === 'checkbox' || el.type === 'radio') && el.checked !== el.defaultChecked) return true;
                if (el.type === 'hidden' && el.value !== el.defaultValue) return true;
                if (el.tagName === 'SELECT' && [...el.options].some((option) => option.selected !== option.defaultSelected)) return true;
            }
        }

        return false;
    }

    _handlePageShow(event) {
        if (event.persisted) {
            window.location.reload();
        }
    }

    // Which touches may become a pull and when one is: assets/pull_to_refresh.js (tested under node). This controller
    // only reads the page for it and draws the indicator.
    _initPullToRefresh() {
        this._gesture = new PullGesture();
        this._pullDistance = 0;
        this._thresholdReached = false;

        this._injectStyles();
        this._createIndicator();

        this._onTouchStart = this._handleTouchStart.bind(this);
        this._onTouchMove = this._handleTouchMove.bind(this);
        this._onTouchEnd = this._handleTouchEnd.bind(this);
        this._onTouchCancel = this._handleTouchCancel.bind(this);

        document.addEventListener('touchstart', this._onTouchStart, { passive: true });
        document.addEventListener('touchmove', this._onTouchMove, { passive: false });
        document.addEventListener('touchend', this._onTouchEnd, { passive: true });
        document.addEventListener('touchcancel', this._onTouchCancel, { passive: true });
    }

    _injectStyles() {
        if (document.getElementById('pwa-ptr-styles')) return;

        const style = document.createElement('style');
        style.id = 'pwa-ptr-styles';
        style.textContent = `
            @keyframes pwa-ptr-spin {
                to { transform: rotate(360deg); }
            }
            .pwa-ptr-indicator {
                position: fixed;
                top: 0;
                left: 50%;
                z-index: 9999;
                width: ${INDICATOR_SIZE}px;
                height: ${INDICATOR_SIZE}px;
                margin-left: -${INDICATOR_SIZE / 2}px;
                border-radius: 50%;
                background: #e9ecef;
                box-shadow: 0 1px 6px rgba(0,0,0,.16);
                display: flex;
                align-items: center;
                justify-content: center;
                pointer-events: none;
                transform: translateY(-${INDICATOR_SIZE + 10}px) scale(0.3);
                opacity: 0;
                will-change: transform, opacity;
            }
            .pwa-ptr-indicator.is-pulling {
                transition: none;
            }
            .pwa-ptr-indicator.is-settling {
                transition: transform .3s cubic-bezier(.4,.0,.2,1), opacity .3s ease;
            }
            .pwa-ptr-indicator.is-refreshing {
                transition: transform .2s cubic-bezier(.4,.0,.2,1);
            }
            .pwa-ptr-arrow {
                width: 20px;
                height: 20px;
                color: #555;
                transition: transform .15s ease;
            }
            .pwa-ptr-spinner {
                width: 20px;
                height: 20px;
                display: none;
            }
            .pwa-ptr-spinner circle {
                fill: none;
                stroke: #555;
                stroke-width: 2.5;
                stroke-linecap: round;
                stroke-dasharray: 40, 60;
                animation: pwa-ptr-spin .7s linear infinite;
                transform-origin: center;
            }
            .pwa-ptr-indicator.is-refreshing .pwa-ptr-arrow { display: none; }
            .pwa-ptr-indicator.is-refreshing .pwa-ptr-spinner { display: block; }
            @media (prefers-reduced-motion: reduce) {
                .pwa-ptr-indicator.is-settling, .pwa-ptr-indicator.is-refreshing, .pwa-ptr-arrow { transition: none; }
                .pwa-ptr-spinner circle { animation-duration: 2.4s; }
            }
        `;
        document.head.appendChild(style);
    }

    _createIndicator() {
        this._indicator = document.createElement('div');
        this._indicator.className = 'pwa-ptr-indicator';
        this._indicator.innerHTML = `
            <svg class="pwa-ptr-arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                <line x1="12" y1="5" x2="12" y2="19"/>
                <polyline points="19 12 12 19 5 12"/>
            </svg>
            <svg class="pwa-ptr-spinner" viewBox="0 0 24 24">
                <circle cx="12" cy="12" r="9"/>
            </svg>
        `;
        document.body.appendChild(this._indicator);
    }

    _destroyPullToRefresh() {
        document.removeEventListener('touchstart', this._onTouchStart);
        document.removeEventListener('touchmove', this._onTouchMove);
        document.removeEventListener('touchend', this._onTouchEnd);
        document.removeEventListener('touchcancel', this._onTouchCancel);

        if (this._indicator && this._indicator.parentNode) {
            this._indicator.parentNode.removeChild(this._indicator);
        }
    }

    _handleTouchStart(event) {
        const touch = event.touches[0];

        if (!touch) {
            return;
        }

        this._gesture.start(touch.clientX, touch.clientY, this._pullAllowedHere() && canStartPull(event.target, {
            scrollY: pageScrollY(),
            overlayOpen: this._overlayOpen(),
            styleOf: (element) => window.getComputedStyle(element),
        }), event.touches.length);
    }

    _overlayOpen() {
        const body = document.body;

        return body.classList.contains('modal-open')
            || body.classList.contains('global-search-shown')
            // the photo viewer (photo_viewer_controller.js): a swipe down there closes the viewer, never refreshes
            || document.documentElement.classList.contains('lg-on')
            || document.querySelector(OVERLAY_SELECTOR) !== null;
    }

    _handleTouchMove(event) {
        if (this._gesture.state === 'idle') return;

        const touch = event.touches[0];
        const wasPulling = this._gesture.pulling;

        if (!touch || !this._gesture.move(touch.clientX, touch.clientY, { scrollY: pageScrollY(), cancelable: event.cancelable })) {
            if (wasPulling) {
                this._resetIndicator();
            }

            return;
        }

        event.preventDefault();

        if (!wasPulling) {
            this._thresholdReached = false;
            this._indicator.classList.remove('is-settling', 'is-refreshing');
            this._indicator.classList.add('is-pulling');
            // Below the header that stays on screen (the phone web's box), at the top of the screen otherwise
            const header = pageScroller() !== null ? document.querySelector('.site-header') : null;
            this._indicator.style.top = `${header ? Math.max(0, Math.round(header.getBoundingClientRect().bottom)) : 0}px`;
        }

        const delta = this._gesture.distance;

        // Progressive resistance — gets harder the further you pull
        this._pullDistance = this._isPwa
            ? delta / (PULL_RESISTANCE + (delta / 300))
            : delta / (BOX_PULL_RESISTANCE + (delta / BOX_PULL_RAMP));

        const progress = Math.min(this._pullDistance / PULL_THRESHOLD, 1);

        // Position: slides down from top, capped slightly past threshold
        const translateY = Math.min(this._pullDistance, PULL_THRESHOLD + 20) - INDICATOR_SIZE / 2;
        const scale = 0.3 + (progress * 0.7);
        this._indicator.style.transform = `translateY(${translateY}px) scale(${scale})`;
        this._indicator.style.opacity = Math.min(progress * 1.5, 1);

        // Arrow rotates: points down initially, flips up past threshold
        const arrow = this._indicator.querySelector('.pwa-ptr-arrow');
        const rotation = progress >= 1 ? 180 : 0;
        arrow.style.transform = `rotate(${rotation}deg)`;

        // Haptic feedback when crossing threshold
        if (progress >= 1 && !this._thresholdReached) {
            this._thresholdReached = true;
            this._haptic();
        } else if (progress < 1 && this._thresholdReached) {
            this._thresholdReached = false;
        }
    }

    _handleTouchCancel() {
        if (this._gesture.pulling) {
            this._resetIndicator();
        }

        this._gesture.cancel();
    }

    _handleTouchEnd() {
        if (!this._gesture.pulling) {
            this._gesture.cancel();
            return;
        }

        this._gesture.end();

        if (this._pullDistance >= PULL_THRESHOLD) {
            // Settle into refreshing position
            this._indicator.classList.remove('is-pulling');
            this._indicator.classList.add('is-refreshing');
            this._indicator.style.transform = `translateY(${INDICATOR_SIZE * 0.6}px) scale(1)`;
            this._indicator.style.opacity = '1';

            // The phone web's box: a Turbo replace visit (the page comes back at the top, nothing blinks); the
            // installed app as always
            if (!this._isPwa && window.Turbo) {
                window.Turbo.visit(window.location.href, { action: 'replace' });
            } else {
                window.location.reload();
            }
        } else {
            this._resetIndicator();
        }
    }

    _resetIndicator() {
        this._indicator.classList.remove('is-pulling');
        this._indicator.classList.add('is-settling');
        this._indicator.style.transform = `translateY(-${INDICATOR_SIZE + 10}px) scale(0.3)`;
        this._indicator.style.opacity = '0';

        setTimeout(() => {
            this._indicator.classList.remove('is-settling');
        }, 300);
    }

    _haptic() {
        if (navigator.vibrate) {
            navigator.vibrate(10);
        }
    }
}
