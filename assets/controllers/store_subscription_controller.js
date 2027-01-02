/* stimulusFetch: 'lazy' */
// Lazy: the bridge library loads only on an app's paywall / status page, never for web visitors (as the social sign-in
// controller)
import { BridgeComponent } from '@hotwired/hotwire-native-bridge';
import { rememberSave } from '../native_visit_limit.js';
import { createOwnedAttachLedger, ownedToAttach } from '../store_owned_purchases.js';

/*
 * In-app membership purchases (docs/features/mobile-apps/research/H-billing-verification.md §15, the exact contract:
 * docs/features/mobile-apps/STATUS.md "In-app billing - web"). The shell's `store-subscription` component talks to
 * StoreKit 2 / Play Billing; this page only asks it and posts what it reports to our server, which reads the truth from
 * the store's API. The component never decides eligibility or ownership, the page never decides membership.
 *
 *  connect  → the store's products with localized prices (the page shows only the store's displayPrice), and what the
 *             store account already owns - attached silently once (store_owned_purchases.js);
 *  purchase → the signed transaction (iOS) / purchase token (Android) → POST attach → the server's {result};
 *  restore  → every current purchase → POST attach each;
 *  manage   → the store's own subscription management.
 *
 * Rendered only when the shell advertises the component (the server reads the user agent); Stimulus skips the
 * controller otherwise too (BridgeComponent.shouldLoad). Used by the paywall (membership/native_store.html.twig) and by
 * the status page (membership/native.html.twig: restore and manage only).
 */

const CONNECT_TIMEOUT_MS = 8000;

// The one Play subscription of membership (GooglePlayProducts::PRODUCT_ID) - the attach route accepts only this one
const GOOGLE_PLAY_PRODUCT_ID = 'membership';

export default class extends BridgeComponent {
    static component = 'store-subscription';

    static targets = ['plan', 'buyButton', 'restoreButton', 'message', 'retry', 'trialBox', 'trialDivider', 'chooseHeading', 'subscribeLabel'];

    static values = {
        store: String,
        accountToken: String,
        products: Array,
        trialEligible: Boolean,
        // A discount is waiting that this app version cannot buy - never sell it at the full price instead
        blocked: Boolean,
        introEligibilityUrl: String,
        attachUrl: String,
        csrfToken: String,
        returnUrl: String,
        messages: Object,
    };

    connect() {
        super.connect();
        this.busy = false;
        this.storeProducts = null;
        this.appTransactionId = null;
        this.pendingAttach = null;

        if (this.hasPlanTarget) {
            this.loadProducts();
        }
    }

    disconnect() {
        clearTimeout(this.connectTimer);
        super.disconnect();
    }

    // ---- connect: products and prices ------------------------------------------------------------------------------

    loadProducts() {
        clearTimeout(this.connectTimer);
        this.hideMessage();
        this.connectTimer = setTimeout(() => this.storeUnavailable(), CONNECT_TIMEOUT_MS);

        this.send('connect', { products: this.productsValue }, (message) => {
            clearTimeout(this.connectTimer);
            this.showProducts(message.data || {});
        });
    }

    showProducts(data) {
        this.recoverOwned(data.owned);

        const products = Array.isArray(data.products) ? data.products : [];

        if (products.length === 0) {
            this.storeUnavailable();
            return;
        }

        // A reply after the timeout still counts - the "not available" note goes
        this.hideMessage();
        this.storeProducts = products;
        this.appTransactionId = typeof data.appTransactionId === 'string' && data.appTransactionId !== '' ? data.appTransactionId : null;

        this.planTargets.forEach((plan) => {
            const product = this.storeProduct(plan.dataset.plan);
            const input = plan.querySelector('input');

            if (!product) {
                plan.hidden = true;
                if (input) input.disabled = true;
                return;
            }

            plan.hidden = false;
            if (input) input.disabled = false;

            this.fillPrice(plan, product);

            if (product.period === 'P1Y') {
                const perMonth = this.formatMoney(Number(product.price) / 12, product.currency);
                this.fill(plan, 'note', perMonth ? this.text('yearly_note', { '%price%': this.text('price_per_month', { '%price%': perMonth }) }) : '');
            }

            const trial = this.offersTrial(product) ? this.trialLine(product) : null;
            this.fill(plan, 'trial', trial || '');
        });

        this.showYearlyBadge();
        this.showTrialBox();

        // A store answer without a selectable plan reads as "not available", never as a silent dead button
        if (!this.planTargets.some((plan) => !plan.hidden)) {
            this.storeUnavailable();
            return;
        }

        if (!this.planTargets.some((plan) => !plan.hidden && plan.querySelector('input:checked'))) {
            const first = this.planTargets.find((plan) => !plan.hidden);
            const input = first ? first.querySelector('input') : null;
            if (input) input.checked = true;
        }

        this.updateSubscribeLabel();

        if (data.canMakePayments === false) {
            this.showMessage(this.text('cannot_pay'));
            this.setBuyEnabled(false);
            return;
        }

        this.setBuyEnabled(true);
    }

    // A purchase the server has not attached yet (the app was killed before the attach POST, or it failed): posted once
    // per item and tab (the ledger), so neither a reload nor an answer that changes nothing posts it again
    async recoverOwned(owned) {
        if (this.recovering) {
            return;
        }

        let storage = null;

        try {
            storage = window.sessionStorage;
        } catch (error) {
            storage = null;
        }

        const ledger = createOwnedAttachLedger(storage);
        const items = ledger.claim(ownedToAttach(owned, this.storeValue));

        if (items.length === 0) {
            return;
        }

        this.recovering = true;
        this.setBusy(true);

        const results = [];

        for (const item of items) {
            const result = await this.attach(item.payload);
            results.push(result);

            if (result === 'failed') {
                ledger.release(item.key);
            }
        }

        this.recovering = false;
        this.setBusy(false);

        if (results.includes('active')) {
            this.showMessage(this.text('result_active'), 'success');
            this.visit();
            return;
        }

        const notable = {
            other_account: 'result_other_account',
            stripe_alive: 'result_already_member',
            other_store_alive: 'result_already_member',
            discount_not_allowed: 'result_discount_not_allowed',
            pending: 'result_pending',
        };
        const found = Object.keys(notable).find((result) => results.includes(result));

        if (found) {
            this.showMessage(this.text(notable[found]));
        }
    }

    storeUnavailable() {
        this.showMessage(this.text('store_unavailable'));
        this.setBuyEnabled(false);
        this.showRetry(() => this.loadProducts());
    }

    pick() {
        this.hideMessage();
        this.updateSubscribeLabel();
    }

    // The amount on its own line and the period under it, so the plan's name and note keep the width on a phone
    fillPrice(plan, product) {
        const element = plan.querySelector('[data-role="price"]');

        if (!element) {
            return;
        }

        const template = this.text(product.period === 'P1Y' ? 'price_per_year' : 'price_per_month');
        const amount = document.createElement('span');
        amount.className = 'store-paywall-amount';
        amount.textContent = product.displayPrice;

        const period = document.createElement('span');
        period.className = 'store-paywall-period';
        period.textContent = template.includes('%price%') ? template.split('%price%').join(' ').trim() : '';

        element.replaceChildren(...this.standardPrice(plan.dataset.plan, product), amount, period);
    }

    // The store's own standard price, crossed out above a discounted one - only when the store returned both
    standardPrice(plan, product) {
        const catalogue = this.productsValue.find((item) => item.plan === plan && !item.discountPercent);
        const standard = catalogue ? this.storeProductOf(catalogue) : null;

        if (!standard || standard === product || standard.currency !== product.currency || !(Number(standard.price) > Number(product.price))) {
            return [];
        }

        const label = document.createElement('span');
        label.className = 'visually-hidden';
        label.textContent = this.text('standard_price');

        const price = document.createElement('s');
        price.className = 'store-paywall-period';
        price.textContent = standard.displayPrice;

        return [label, price];
    }

    // The web's "2 months free" - only when the store's own prices make it true (a yearly price of at most ten months)
    showYearlyBadge() {
        const monthly = this.storeProduct('monthly');
        const yearly = this.storeProduct('yearly');
        const plan = this.planTargets.find((target) => target.dataset.plan === 'yearly');
        const badge = plan ? plan.querySelector('[data-role="badge"]') : null;

        if (!badge) {
            return;
        }

        const monthlyPrice = monthly ? Number(monthly.price) : NaN;
        const yearlyPrice = yearly ? Number(yearly.price) : NaN;

        badge.hidden = !(Number.isFinite(monthlyPrice) && Number.isFinite(yearlyPrice) && monthlyPrice > 0 && yearlyPrice > 0
            && monthly.currency === yearly.currency && yearlyPrice <= monthlyPrice * 10 + 0.005);
    }

    // The web's free trial box: our rule allows the trial (the box exists) and the store's monthly product carries it
    showTrialBox() {
        if (!this.hasTrialBoxTarget) {
            return;
        }

        const monthly = this.storeProduct('monthly');
        const trial = monthly && this.offersTrial(monthly) ? this.formatPeriod(monthly.introOffer.period) : null;
        const box = this.trialBoxTarget;

        if (trial) {
            this.fillElement(box.querySelector('[data-role="trial_title"]'), this.text('trial_title', { '%trial%': trial }));
            this.fillElement(box.querySelector('[data-role="trial_price"]'), this.text('trial_price_month', { '%price%': monthly.displayPrice }));
        }

        box.hidden = !trial;

        // One coral button: the trial's when it is offered, else Subscribe
        for (const button of this.subscribeLabelTargets) {
            button.classList.toggle('btn-primary', !trial);
            button.classList.toggle('btn-outline-primary', Boolean(trial));
        }

        if (this.hasTrialDividerTarget) this.trialDividerTarget.hidden = !trial;
        if (this.hasChooseHeadingTarget) this.chooseHeadingTarget.hidden = Boolean(trial);
    }

    // "Subscribe · 150,00 Kč / month" for the picked plan, as the web's "Continue to payment · …"
    updateSubscribeLabel() {
        if (!this.hasSubscribeLabelTarget) {
            return;
        }

        const checked = this.planTargets.find((plan) => !plan.hidden && plan.querySelector('input:checked'));
        const product = checked ? this.storeProduct(checked.dataset.plan) : null;

        if (!product) {
            this.subscribeLabelTarget.textContent = this.text('subscribe');
            return;
        }

        const words = this.text('subscribe_price', { '%price%': this.text(product.period === 'P1Y' ? 'price_per_year' : 'price_per_month', { '%price%': product.displayPrice }) });
        const line = document.createElement('span');

        // The dot between the words and the price is the style's: none when the price goes to the second line
        line.className = 'btn-facts';
        line.replaceChildren(...words.split(' · ').map((part) => {
            const span = document.createElement('span');
            span.textContent = part;

            return span;
        }));
        this.subscribeLabelTarget.replaceChildren(line);
    }

    // ---- purchase ----------------------------------------------------------------------------------------------

    async purchase(event) {
        event.preventDefault();

        if (this.busy || this.blockedValue || !this.storeProducts) {
            return;
        }

        // The trial box buys the monthly plan (its param); Subscribe the picked one
        const checked = this.planTargets.find((plan) => !plan.hidden && plan.querySelector('input:checked'));
        const planKey = (event.params && event.params.plan) || (checked ? checked.dataset.plan : null);
        const product = planKey ? this.storeProduct(planKey) : null;
        const catalogue = planKey ? this.catalogueProduct(planKey) : null;

        if (!product || !catalogue) {
            return;
        }

        this.setBusy(true);
        this.hideMessage();

        const request = {
            plan: catalogue.plan,
            productId: product.productId,
            accountToken: this.accountTokenValue,
        };

        if (this.storeValue === 'app_store') {
            // Our one trial rule decides the intro offer, signed by the server - never StoreKit alone. A product with an
            // intro offer is bought only with that signature (fail closed: no signature, no purchase).
            if (product.introOffer) {
                const jws = await this.introEligibilityJws(product.productId);

                if (jws === null) {
                    this.setBusy(false);
                    this.showMessage(this.text('store_unavailable'));
                    return;
                }

                request.introEligibilityJws = jws;
            }
        } else {
            request.basePlanId = product.basePlanId || catalogue.googleBasePlanId;
            const trialToken = this.offersTrial(product) && product.introOffer ? product.introOffer.offerToken : null;
            request.offerToken = trialToken || product.offerToken;
        }

        this.send('purchase', request, (message) => this.purchased(message.data || {}, catalogue));
    }

    async introEligibilityJws(productId) {
        if (!this.appTransactionId || !this.hasIntroEligibilityUrlValue) {
            return null;
        }

        try {
            const url = new URL(this.introEligibilityUrlValue, window.location.origin);
            url.searchParams.set('productId', productId);
            url.searchParams.set('appTransactionId', this.appTransactionId);

            const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const body = response.ok ? await response.json() : null;

            return body && typeof body.jws === 'string' ? body.jws : null;
        } catch (error) {
            return null;
        }
    }

    purchased(result, catalogue) {
        switch (result.status) {
            case 'purchased': {
                const payload = this.storeValue === 'app_store'
                    ? { jws: result.jws }
                    : { purchaseToken: result.purchaseToken, productId: catalogue.googleProductId || GOOGLE_PLAY_PRODUCT_ID };

                this.attachAll([payload], false);
                return;
            }
            case 'pending':
                this.finish(this.text('result_pending'));
                return;
            case 'cancelled':
                this.setBusy(false);
                return;
            case 'failed':
                if (result.code === 'already_owned') {
                    // Android ITEM_ALREADY_OWNED: the purchase exists - restore attaches it
                    this.setBusy(false);
                    this.restore();
                    return;
                }

                this.finish(this.failureText(result.code));
                return;
            default:
                this.finish(this.text('error_unknown'));
        }
    }

    // ---- restore -----------------------------------------------------------------------------------------------

    restore(event = null) {
        if (event) event.preventDefault();

        if (this.busy) {
            return;
        }

        this.setBusy(true);
        this.hideMessage();

        this.send('restore', {}, (message) => {
            const data = message.data || {};

            if (data.status === 'cancelled') {
                this.setBusy(false);
                return;
            }

            if (data.status !== 'ok') {
                this.finish(this.failureText(data.code));
                return;
            }

            const payloads = this.storeValue === 'app_store'
                ? (Array.isArray(data.jws) ? data.jws : []).filter((jws) => typeof jws === 'string' && jws !== '').map((jws) => ({ jws }))
                : (Array.isArray(data.purchases) ? data.purchases : [])
                    .filter((purchase) => purchase && typeof purchase.purchaseToken === 'string' && purchase.purchaseToken !== ''
                        && (purchase.state === undefined || purchase.state === 'purchased'))
                    .map((purchase) => ({ purchaseToken: purchase.purchaseToken, productId: purchase.productId || GOOGLE_PLAY_PRODUCT_ID }));

            if (payloads.length === 0) {
                this.finish(this.text('restore_nothing'));
                return;
            }

            this.attachAll(payloads, true);
        });
    }

    // ---- manage ------------------------------------------------------------------------------------------------

    manage(event) {
        event.preventDefault();

        // The store's own sheet / Play's subscription center; when it closes, the status may have changed
        this.send('manage', {}, (message) => {
            if ((message.data || {}).status === 'closed') {
                this.visit();
            }
        });
    }

    // ---- attach ------------------------------------------------------------------------------------------------

    async attachAll(payloads, restoring) {
        this.pendingAttach = { payloads, restoring };
        this.showMessage(this.text('working'), 'info');

        const results = [];

        for (const payload of payloads) {
            results.push(await this.attach(payload));
        }

        // The strongest answer wins: one active purchase makes the player a member
        const order = ['active', 'pending', 'stripe_alive', 'other_store_alive', 'discount_not_allowed', 'other_account', 'failed', 'inactive'];
        const best = order.find((result) => results.includes(result)) || 'failed';

        if (best === 'active') {
            this.pendingAttach = null;
            this.showMessage(this.text('result_active'), 'success');
            this.visit();
            return;
        }

        if (best === 'failed') {
            // The purchase went through - the store's notification brings it within minutes (H §15.3 step 5)
            this.finish(this.text('result_failed'));
            this.showRetry(() => this.attachAll(this.pendingAttach.payloads, this.pendingAttach.restoring));
            return;
        }

        this.pendingAttach = null;

        if (best === 'inactive' && restoring) {
            this.finish(this.text('restore_nothing'));
            return;
        }

        const key = {
            pending: 'result_pending',
            stripe_alive: 'result_already_member',
            other_store_alive: 'result_already_member',
            other_account: 'result_other_account',
            discount_not_allowed: 'result_discount_not_allowed',
            inactive: 'result_inactive',
        }[best];

        this.finish(this.text(key));
    }

    async attach(payload) {
        try {
            const response = await fetch(this.attachUrlValue, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify({ ...payload, csrfToken: this.csrfTokenValue }),
            });
            const body = await response.json().catch(() => null);

            return body && typeof body.result === 'string' ? body.result : 'failed';
        } catch (error) {
            return 'failed';
        }
    }

    // ---- helpers -----------------------------------------------------------------------------------------------

    offersTrial(product) {
        // Our rule (the server) and the store's (iOS: isEligibleForIntroOffer, reported as introOffer.eligible) agree
        return this.trialEligibleValue === true
            && product.introOffer
            && product.introOffer.type === 'free_trial'
            && product.introOffer.eligible !== false;
    }

    trialLine(product) {
        const trial = this.formatPeriod(product.introOffer.period);

        if (!trial) {
            return null;
        }

        return this.text(product.period === 'P1Y' ? 'trial_then_year' : 'trial_then_month', {
            '%trial%': trial,
            '%price%': product.displayPrice,
        });
    }

    // ISO 8601 period of a store offer (P3D, P1W, P2W, P1M, P1Y) → "1 week", in the page's language
    formatPeriod(period) {
        const match = typeof period === 'string' ? period.match(/^P(\d+)([DWMY])$/) : null;

        if (!match) {
            return null;
        }

        const unit = { D: 'day', W: 'week', M: 'month', Y: 'year' }[match[2]];

        try {
            return new Intl.NumberFormat(this.locale(), { style: 'unit', unit, unitDisplay: 'long' }).format(Number(match[1]));
        } catch (error) {
            return null;
        }
    }

    formatMoney(amount, currency) {
        if (!Number.isFinite(amount) || amount <= 0 || typeof currency !== 'string' || currency === '') {
            return null;
        }

        try {
            return new Intl.NumberFormat(this.locale(), { style: 'currency', currency }).format(amount);
        } catch (error) {
            return null;
        }
    }

    locale() {
        return document.documentElement.lang || 'en';
    }

    storeProduct(plan) {
        const catalogue = this.catalogueProduct(plan);

        if (!this.storeProducts || !catalogue) {
            return null;
        }

        return this.storeProductOf(catalogue);
    }

    // By id, never by plan: the store returns the standard and the discounted product of one plan. A discounted product
    // the store does not return stays missing - the full price must not take its place silently.
    storeProductOf(catalogue) {
        return this.storeProducts.find((product) => (this.storeValue === 'app_store'
            ? product.productId === catalogue.appleProductId
            : product.productId === catalogue.googleProductId && product.basePlanId === catalogue.googleBasePlanId)) || null;
    }

    // What this page sells of a plan: the discounted product when the server named one
    catalogueProduct(plan) {
        const products = this.productsValue.filter((product) => product.plan === plan);

        return products.find((product) => product.discountPercent) || products[0] || null;
    }

    failureText(code) {
        if (code === 'not_allowed') return this.text('cannot_pay');
        if (code === 'network') return this.text('error_network');
        if (code === 'store_unavailable') return this.text('store_unavailable');
        if (code === 'product_unavailable') return this.text('error_product_unavailable');

        return this.text('error_unknown');
    }

    text(key, parameters = {}) {
        let text = this.messagesValue[key] || '';

        Object.entries(parameters).forEach(([name, value]) => {
            text = text.split(name).join(value);
        });

        return text;
    }

    fill(plan, role, text) {
        this.fillElement(plan.querySelector(`[data-role="${role}"]`), text);
    }

    fillElement(element, text) {
        if (element) {
            element.textContent = text;
            element.hidden = text === '';
        }
    }

    finish(text) {
        this.setBusy(false);
        this.showMessage(text);
    }

    visit() {
        const url = this.returnUrlValue || window.location.pathname;

        if (window.Turbo) {
            rememberSave();
            window.Turbo.visit(url, { action: 'replace' });
        } else {
            window.location.assign(url);
        }
    }

    showMessage(text, tone = 'warning') {
        if (!this.hasMessageTarget || !text) {
            return;
        }

        // One notice per tone waits in the page (membership/_store_message.html.twig)
        this.messageTargets.forEach((message) => {
            const shown = message.dataset.tone === tone;

            if (shown) {
                message.querySelector('[data-role="message"]').textContent = text;
            }

            message.hidden = !shown;
        });
    }

    hideMessage() {
        this.messageTargets.forEach((message) => {
            message.hidden = true;
        });

        if (this.hasRetryTarget) {
            this.retryTarget.hidden = true;
        }
    }

    showRetry(callback) {
        this.retryCallback = callback;

        if (this.hasRetryTarget) {
            this.retryTarget.hidden = false;
        }
    }

    retry(event) {
        event.preventDefault();

        if (this.hasRetryTarget) {
            this.retryTarget.hidden = true;
        }

        if (this.retryCallback) {
            const callback = this.retryCallback;
            this.retryCallback = null;
            this.setBusy(true);
            Promise.resolve(callback()).finally(() => this.setBusy(false));
        }
    }

    setBuyEnabled(enabled) {
        this.buyEnabled = enabled && !this.blockedValue;
        this.buyButtonTargets.forEach((button) => { button.disabled = !this.buyEnabled || this.busy; });
    }

    setBusy(busy) {
        this.busy = busy;
        this.buyButtonTargets.forEach((button) => { button.disabled = busy || !this.buyEnabled; });
        this.restoreButtonTargets.forEach((button) => { button.disabled = busy; });
    }
}
