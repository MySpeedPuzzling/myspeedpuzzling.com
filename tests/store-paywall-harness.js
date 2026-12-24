// Runs the in-app paywall's script (assets/controllers/store_subscription_controller.js, its imports replaced by stubs)
// against a store answer, presses Subscribe and prints what it showed and what it asked the store to sell
// (tests/Controller/StorePaywallScriptTest.php).

const fs = require('fs');
const path = require('path');

const input = JSON.parse(fs.readFileSync(0, 'utf8'));

const source = fs.readFileSync(path.join(__dirname, '../assets/controllers/store_subscription_controller.js'), 'utf8')
    .replace(/^import .*$/gm, '')
    .replace('export default class', 'return class');

class BridgeComponent {
    connect() {}
    disconnect() {}
    send(event, data, callback) { (this.sent = this.sent || []).push({ event, data }); this.callbacks = { ...this.callbacks, [event]: callback }; }
}

const element = () => ({
    dataset: {}, className: '', textContent: '', hidden: false, disabled: false, children: [],
    classList: { add() {}, remove() {}, toggle() {} },
    setAttribute() {}, removeAttribute() {}, scrollIntoView() {},
    replaceChildren(...children) { this.children = children; },
    querySelector() { return null; },
});
global.document = { documentElement: { lang: 'en' }, createElement: (tag) => ({ ...element(), tag }) };
global.window = { sessionStorage: null, location: { origin: 'https://example.com' } };

const Controller = new Function('BridgeComponent', 'createOwnedAttachLedger', 'ownedToAttach', source)(
    BridgeComponent, () => ({ claim: () => [], release() {} }), () => [],
);

const plan = (key) => {
    const price = element();
    const radio = { checked: key === 'monthly', disabled: false };

    return {
        ...element(),
        dataset: { plan: key },
        price,
        querySelector: (selector) => {
            if (selector === '[data-role="price"]') return price;
            if (selector === 'input') return radio;
            if (selector === 'input:checked') return radio.checked ? radio : null;

            return null;
        },
    };
};

const message = (tone) => {
    const words = element();

    return { ...element(), dataset: { tone }, hidden: true, words, querySelector: () => words };
};

const controller = new Controller();
const buyButton = element();
// Subscribe as the template draws it: its colour follows the trial box
const classes = new Set(['btn', 'btn-primary']);
buyButton.classList = { ...buyButton.classList, toggle: (name, on) => (on ? classes.add(name) : classes.delete(name)) };
const trialBox = { ...element(), hidden: true };
Object.assign(controller, {
    storeValue: input.store, productsValue: input.catalogue, blockedValue: input.blocked, trialEligibleValue: input.trialEligible,
    accountTokenValue: 'token', messagesValue: { price_per_month: '%price% / month', price_per_year: '%price% / year', error_network: 'No connection', subscribe: 'Subscribe', subscribe_price: 'Subscribe · %price%', standard_price: 'Standard price:', trial_title: 'Free for %trial%' },
    planTargets: [plan('monthly'), plan('yearly')], hasPlanTarget: true, buyButtonTargets: [buyButton],
    restoreButtonTargets: [], messageTargets: ['warning', 'info', 'success'].map(message), hasMessageTarget: true, hasRetryTarget: false, hasTrialBoxTarget: input.trialEligible, trialBoxTarget: trialBox,
    hasTrialDividerTarget: false, hasChooseHeadingTarget: false, hasSubscribeLabelTarget: true, subscribeLabelTarget: buyButton, subscribeLabelTargets: [buyButton], hasRestoreButtonTarget: false,
});

(async () => {
    controller.connect();
    controller.callbacks.connect({ data: { products: input.products, canMakePayments: true } });
    await controller.purchase({ preventDefault() {} });

    const request = controller.sent.find((message) => message.event === 'purchase');

    // The store could not be reached
    if (request) controller.callbacks.purchase({ data: { status: 'failed', code: 'network' } });

    process.stdout.write(JSON.stringify({
        plans: controller.planTargets.map((target) => (target.hidden ? null : target.price.children.map((child) => `${child.tag}:${child.textContent}`))),
        buyDisabled: buyButton.disabled && !request,
        trialShown: !trialBox.hidden,
        subscribe: [...classes].join(' '),
        subscribeWords: buyButton.children.flatMap((line) => line.children.map((part) => part.textContent)),
        purchase: request ? request.data : null,
        messages: controller.messageTargets.filter((target) => !target.hidden).map((target) => `${target.dataset.tone}:${target.words.textContent}`),
    }));
    process.exit(0);
})();
