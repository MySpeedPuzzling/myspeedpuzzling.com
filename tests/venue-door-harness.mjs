// The online venue's door scripts in jsdom with the real Stimulus, for tests/VenueDoorScriptTest.php:
// venue_door_controller.js (a preset paints the switches, a switch picks the preset it equals - or Custom; "Same as the
// venue" leaves them) and the check-in's two steps of online_venue_form_controller.js (venue.md "As built: A1": the
// check-in step, then - the server's answer - "Who is your partner?" alone, its Back leaves its answers out, "I'll tell
// the organiser later" keeps its value).
// Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/play/riverbend', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: VenueDoorController } = await import('../assets/controllers/venue_door_controller.js');
const { default: OnlineVenueFormController } = await import('../assets/controllers/online_venue_form_controller.js');
const { default: TurnstileController } = await import('../assets/controllers/turnstile_controller.js');
const { default: VenueGuestDoorController } = await import('../assets/controllers/venue_guest_door_controller.js');

// Cloudflare's widget, as far as the page talks to it: render() keeps the callbacks, so a scenario can pass, expire or fail the check
const turnstile = { widgets: [], resets: 0 };
window.turnstile = {
    render(element, options) {
        turnstile.widgets.push(options);

        return `widget-${turnstile.widgets.length}`;
    },
    reset() {
        turnstile.resets += 1;
    },
    remove() {},
};
const widget = () => turnstile.widgets.at(-1);

const application = Application.start(document.documentElement);
application.register('venue-door', VenueDoorController);
application.register('online-venue-form', OnlineVenueFormController);
application.register('turnstile', TurnstileController);
application.register('venue-guest-door', VenueGuestDoorController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

// VenueDoorPolicy::toArray() of each preset, as the template hands them over
const presets = [
    { key: 'secure', door: { who: 'list', passcode: 'everyone', qr: false, remember_days: 0, account: true, signed_in: 'wait' } },
    { key: 'balanced', door: { who: 'list_and_asked', passcode: 'strangers', qr: true, remember_days: 60, account: false, signed_in: 'pick' } },
    { key: 'convenient', door: { who: 'anyone', passcode: 'nobody', qr: true, remember_days: 60, account: false, signed_in: 'pick' } },
];

// As templates/online_venue/_door_fields.html.twig renders it (Balanced checked; optionally an event's "Same as the venue")
async function doorFields(venueChoice = false) {
    const radio = (name, value, checked, action) => `<input type="radio" name="door[${name}]" value="${value}" data-action="venue-door#${action}"${name === 'preset' ? ' data-venue-door-target="preset"' : ` data-venue-door-field="${name}"`}${checked ? ' checked' : ''}>`;
    const box = (name, checked) => `<input type="checkbox" name="door[${name}]" value="1" data-action="venue-door#changed" data-venue-door-field="${name}"${checked ? ' checked' : ''}>`;
    document.body.innerHTML = `
        <div data-controller="venue-door" data-venue-door-presets-value='${JSON.stringify(presets)}'>
            ${venueChoice ? radio('preset', 'venue', true, 'choose') : ''}
            ${radio('preset', 'secure', false, 'choose')}${radio('preset', 'balanced', !venueChoice, 'choose')}${radio('preset', 'convenient', false, 'choose')}${radio('preset', 'custom', false, 'choose')}
            ${radio('who', 'list', false, 'changed')}${radio('who', 'list_and_asked', true, 'changed')}${radio('who', 'anyone', false, 'changed')}
            ${radio('passcode', 'everyone', false, 'changed')}${radio('passcode', 'strangers', true, 'changed')}${radio('passcode', 'nobody', false, 'changed')}
            ${box('qr', true)}${box('remember', true)}${box('account', false)}
            ${radio('signed_in', 'pick', true, 'changed')}${radio('signed_in', 'wait', false, 'changed')}
        </div>`;
    await settle();
}

const preset = () => document.querySelector('input[name="door[preset]"]:checked')?.value ?? null;
const switches = () => ({
    who: document.querySelector('input[name="door[who]"]:checked').value,
    passcode: document.querySelector('input[name="door[passcode]"]:checked').value,
    qr: document.querySelector('input[name="door[qr]"]').checked,
    remember: document.querySelector('input[name="door[remember]"]').checked,
    account: document.querySelector('input[name="door[account]"]').checked,
    signedIn: document.querySelector('input[name="door[signed_in]"]:checked').value,
});

// A click as the browser reports it: input, then change (the templates' actions name no event = Stimulus's "input")
function click(selector) {
    const input = document.querySelector(selector);
    input.checked = input.type === 'checkbox' ? !input.checked : true;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
}

// As templates/online_venue/page.html.twig renders the check-in (venue.md "As built: A1"): the check-in step (passcode,
// name, "Check in") and "Other options" under the form - or, partners = the server's answer to it for somebody of a pair
// round, the partner step ("Who is your partner?", Check in, "I'll tell the organiser later") with the check-in step's
// fields hidden; held = the server just left a pass for its answer (VenuePartnerStepPass), checkInFirst = a refusal about
// the check-in step's fields after it (the partner step along, out of sight). robotCheck = a guest's Turnstile (with a
// partner step: its widget under both steps); folded = a guest's form behind "Check in as a guest"; match = "Is this you?".
async function venueForm({ partners = false, robotCheck = false, folded = false, match = false, held = false, checkInFirst = false, failedLine = true } = {}) {
    const busyButton = (attributes, label) => `<button type="submit" ${attributes} data-venue-busy-button><span data-venue-busy-label>${label}</span><span data-venue-busy hidden>…</span></button>`;
    const checked = robotCheck;
    const checkNow = checked && !folded;
    const partnersShown = partners && !checkInFirst;
    const away = partnersShown || match ? ' hidden' : '';
    const robotWidget = '<div data-turnstile-target="widget"></div><p data-turnstile-target="unavailable" hidden></p>'
        + (failedLine ? '<p data-turnstile-target="failed" hidden></p>' : '');
    turnstile.widgets = [];
    turnstile.resets = 0;
    document.body.innerHTML = `
        <div data-controller="${folded ? 'venue-guest-door' : ''}">
        <section data-venue-sign-in-first data-venue-check-in-only${partnersShown ? ' hidden' : ''}><a href="/login" class="btn btn-primary" data-venue-sign-in${folded ? ' data-venue-guest-door-target="signIn"' : ''}>Sign in with MySpeedPuzzling</a>
            ${folded ? '<a href="?event=evening&form=1" data-venue-guest-door-target="open" data-action="venue-guest-door#open" data-venue-guest-open>Check in as a guest</a>' : ''}
        </section>
        <div${folded ? ' hidden data-venue-guest-door-target="form"' : ''} data-venue-guest-form>
        <form novalidate id="venue-check-in" data-controller="online-venue-form${checkNow ? ' turnstile' : ''}"${checked && folded ? ' data-venue-turnstile-later' : ''}
              data-turnstile-site-key-value="test" data-turnstile-action-value="online_venue"
              data-action="submit->online-venue-form#lock turnstile:expired->online-venue-form#checkLost turnstile:interactive->online-venue-form#checkLost turnstile:passed->online-venue-form#checkPassed">
            <input type="hidden" name="event" value="evening">
            <div data-online-venue-form-target="checkIn" data-venue-step="check-in"${away}>
                <input name="passcode" required${partners ? ' value="tulip"' : ''}>
                <input name="name" required${partners ? ' value="Arthur"' : ''}>
                ${checked && !partners ? robotWidget : ''}
                <button type="submit" data-online-venue-form-target="submit"${checked ? ' data-turnstile-target="submit"' : ''} data-venue-submit><span data-online-venue-form-target="label">Check in</span><span data-online-venue-form-target="busy" hidden></span></button>
            </div>
            ${partners ? `<div data-online-venue-form-target="partnerStep" data-venue-partner-step${held ? ' data-venue-pass-held' : ''}${checkInFirst ? ' hidden' : ''}>
                <input type="hidden" name="partner_step" value="1" data-venue-partner-field>
                <input type="hidden" name="partners_back" value="1" disabled data-venue-partners-back>
                <button type="button" data-action="online-venue-form#back" data-online-venue-form-target="back" hidden>Evening</button>
                <section class="online-venue-team" data-venue-team="pairs" data-round-name="Pairs">
                    <div data-online-join-target="partner"><input type="text" name="teams[pairs][members][0][name]"></div>
                </section>
                ${busyButton('data-venue-partner-submit', 'Check in')}
                ${busyButton('name="teams_later" value="1" formnovalidate data-venue-later-all', "I'll tell the organiser later")}
            </div>
            ${checked ? robotWidget : ''}` : ''}
            ${match ? `<div data-online-venue-form-target="match" data-venue-match-step>
                ${busyButton('name="match" value="0123456789abcdef01234567" data-venue-match', "Yes, I'm Arthur Anonymous")}
                ${busyButton('name="match" value="new" formnovalidate data-venue-match-new', "None of these, I'm new")}
            </div>` : ''}
        </form>
        </div>
        <details data-venue-check-in-only data-venue-more${partnersShown ? ' hidden' : ''}><summary>Other options</summary>
            <details${folded ? ' hidden data-venue-guest-door-target="instead"' : ''} data-venue-instead><summary>I'm playing instead of…</summary><input name="instead_of" form="venue-check-in"></details>
        </details>
        </div>`;
    await settle();
}

const shown = () => ({
    step: document.querySelector('form').dataset.venueShownStep,
    checkIn: !document.querySelector('[data-venue-step="check-in"]').hidden,
    partners: document.querySelector('[data-venue-partner-step]')?.hidden === false,
    back: document.querySelector('[data-online-venue-form-target="back"]')?.hidden === false,
    more: !document.querySelector('[data-venue-more]').hidden,
    signIn: !document.querySelector('[data-venue-sign-in-first]').hidden,
});

// A submission as the browser starts it: the submit event names its button; returns whether it went out
function submitWith(button) {
    const event = new window.Event('submit', { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'submitter', { value: button ?? null });

    return document.querySelector('form').dispatchEvent(event);
}

const fill = (name, value) => {
    document.querySelector(`input[name="${name}"]`).value = value;
};

const scenarios = {
    async 'a preset paints the switches under "More options"'() {
        await doorFields();
        click('input[name="door[preset]"][value="secure"]');
        assert.deepEqual(switches(), { who: 'list', passcode: 'everyone', qr: false, remember: false, account: true, signedIn: 'wait' });
        click('input[name="door[preset]"][value="convenient"]');
        assert.deepEqual(switches(), { who: 'anyone', passcode: 'nobody', qr: true, remember: true, account: false, signedIn: 'pick' });
        assert.equal(preset(), 'convenient');
    },
    async 'a switch makes it Custom, and back to a preset when the switches equal one'() {
        await doorFields();
        click('input[name="door[account]"]');
        assert.equal(preset(), 'custom');
        click('input[name="door[account]"]');
        assert.equal(preset(), 'balanced');
        click('input[name="door[who]"][value="list"]');
        click('input[name="door[passcode]"][value="everyone"]');
        click('input[name="door[qr]"]');
        click('input[name="door[remember]"]');
        click('input[name="door[account]"]');
        assert.equal(preset(), 'custom', 'signed-in people still pick or join');
        click('input[name="door[signed_in]"][value="wait"]');
        assert.equal(preset(), 'secure', 'every switch of Most secure by hand');
        click('input[name="door[signed_in]"][value="pick"]');
        assert.equal(preset(), 'custom');
    },
    async 'Custom keeps the switches, "Same as the venue" too'() {
        await doorFields(true);
        assert.equal(preset(), 'venue');
        click('input[name="door[preset]"][value="custom"]');
        assert.deepEqual(switches(), { who: 'list_and_asked', passcode: 'strangers', qr: true, remember: true, account: false, signedIn: 'pick' });
        click('input[name="door[preset]"][value="venue"]');
        assert.deepEqual(switches(), { who: 'list_and_asked', passcode: 'strangers', qr: true, remember: true, account: false, signedIn: 'pick' });
        click('input[name="door[qr]"]');
        assert.equal(preset(), 'custom', 'a switch of an event that followed the venue makes a door of its own');
    },
    async 'the check-in step sends the form, the browser says what is missing first'() {
        await venueForm();
        assert.deepEqual(shown(), { step: undefined, checkIn: true, partners: false, back: false, more: true, signIn: true });
        const button = document.querySelector('[data-venue-submit]');
        assert.equal(button.hidden, false);

        assert.equal(submitWith(button), false, 'the passcode and name are missing');
        assert.equal(document.activeElement?.name, 'passcode');

        fill('passcode', 'tulip');
        fill('name', 'Arthur');
        assert.equal(submitWith(null), true, 'Enter sends it too - the server decides whether "Who is your partner?" comes');
        await settle();
        assert.equal(button.disabled, true, 'a second tap waits');
    },
    async 'the partner step is the server\'s answer: alone, the event\'s name goes back, its answers only along'() {
        await venueForm({ partners: true });
        assert.deepEqual(shown(), { step: 'partners', checkIn: false, partners: true, back: true, more: false, signIn: false });
        assert.equal(document.querySelector('[data-venue-partner-submit]').disabled, false, 'no robot check on the page (a signed-in player)');
        fill('teams[pairs][members][0][name]', 'Bea');

        document.querySelector('[data-online-venue-form-target="back"]').click();
        assert.deepEqual(shown(), { step: 'check-in', checkIn: true, partners: false, back: false, more: true, signIn: true });
        assert.equal(document.querySelector('input[name="name"]').value, 'Arthur', 'nothing typed is lost');
        const form = document.querySelector('form');
        assert.deepEqual([...new window.FormData(form).entries()].filter(([key]) => key.startsWith('teams') || key.startsWith('partner')), [['partners_back', '1'], ['teams[pairs][members][0][name]', 'Bea']], 'a check-in step again (the server asks anew for whom it is now), the typed partner along to be filled in again');
        assert.equal(submitWith(document.querySelector('[data-venue-submit]')), true);
    },
    async '"I\'ll tell the organiser later" goes out with its own value, then every button waits'() {
        await venueForm({ partners: true });
        const later = document.querySelector('[data-venue-later-all]');
        assert.equal(submitWith(later), true);
        // The browser reads the form after the submit event: a button disabled by then would leave teams_later out
        assert.equal(later.disabled, false);
        await settle();
        assert.equal(later.disabled, true);
        assert.equal(later.getAttribute('aria-busy'), 'true');
        assert.equal(later.querySelector('[data-venue-busy]').hidden, false);
        const other = document.querySelector('[data-venue-partner-submit]');
        assert.equal(other.disabled, true);
        assert.equal(other.querySelector('[data-venue-busy]').hidden, true, 'only the tapped one says it works');
        assert.equal(submitWith(other), false, 'a second tap does nothing');

        // Back from the next page: it works again
        window.dispatchEvent(new window.Event('pageshow'));
        assert.equal(later.disabled, false);
        assert.equal(later.querySelector('[data-venue-busy-label]').hidden, false);
    },
    async 'the check-in step waits for the robot check, and again once it runs out'() {
        await venueForm({ robotCheck: true });
        const button = document.querySelector('[data-venue-submit]');
        assert.equal(turnstile.widgets.length, 1);
        assert.equal(button.disabled, true, 'Check in waits for the check');
        widget().callback();
        assert.equal(button.disabled, false);
        fill('passcode', 'tulip');
        fill('name', 'Arthur');

        widget()['expired-callback']();
        assert.equal(button.disabled, true, 'nothing goes out with the used token');
        assert.equal(document.querySelector('input[name="passcode"]').value, 'tulip', 'nothing typed is lost');
        widget().callback();
        assert.equal(button.disabled, false);
    },
    async '"Is this you?" stands alone, and a tap on one answer locks both'() {
        await venueForm({ match: true });
        assert.deepEqual([shown().step, shown().checkIn, shown().partners, shown().more], ['match', false, false, false]);
        const yes = document.querySelector('[data-venue-match]');
        const none = document.querySelector('[data-venue-match-new]');
        const sent = new window.SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: yes });
        document.querySelector('form').dispatchEvent(sent);
        assert.equal(sent.defaultPrevented, false, 'the answer goes out - the steps above are answered already');
        assert.equal(yes.disabled, false, 'never before the browser read the form: the button\'s own value goes with it');
        await settle();
        assert.deepEqual([yes.disabled, none.disabled], [true, true]);
    },
    async '"Check in as a guest" opens the form in place, and the robot check starts only then'() {
        await venueForm({ robotCheck: true, folded: true });
        const open = document.querySelector('[data-venue-guest-open]');
        assert.equal(document.querySelector('[data-venue-guest-form]').hidden, true);
        assert.equal(document.querySelector('[data-venue-instead]').hidden, true, 'a field of the folded form waits with it');
        assert.equal(turnstile.widgets.length, 0, 'no check under a hidden form');

        const click = new window.MouseEvent('click', { bubbles: true, cancelable: true });
        open.dispatchEvent(click);
        assert.equal(click.defaultPrevented, true, 'in place - the link is for a browser without the script');
        assert.equal(open.hidden, true);
        assert.equal(document.querySelector('[data-venue-guest-form]').hidden, false);
        assert.deepEqual([...document.querySelector('[data-venue-sign-in]').classList], ['btn', 'btn-outline-primary'], 'the open form\'s button is the one solid button');
        assert.equal(document.querySelector('[data-venue-instead]').hidden, false);
        assert.equal(document.activeElement?.name, 'passcode');
        await settle();
        assert.equal(turnstile.widgets.length, 1, 'the check starts with the form');
        assert.equal(document.querySelector('[data-venue-submit]').disabled, true);
        widget().callback();
        assert.equal(document.querySelector('[data-venue-submit]').disabled, false);
    },
};

scenarios['the partner step just asked is answered at once; shown again, after a tap or Back the robot check counts'] = async () => {
    await venueForm({ partners: true, robotCheck: true, held: true });
    const answer = document.querySelector('[data-venue-partner-submit]');
    const later = document.querySelector('[data-venue-later-all]');
    assert.equal(turnstile.widgets.length, 1, 'the widget is on the page with the partner step');
    assert.equal(document.querySelector('[data-turnstile-target="widget"]').closest('[data-venue-step], [data-venue-partner-step]'), null, 'outside both steps');
    assert.deepEqual([answer.disabled, later.disabled], [false, false], 'the pass covers this one answer');

    // A tap went out and the page came back (no answer, Back): the pass may be used up - the widget counts now
    assert.equal(submitWith(answer), true);
    await settle();
    window.dispatchEvent(new window.Event('pageshow'));
    assert.deepEqual([answer.disabled, later.disabled], [true, true]);
    widget().callback();
    assert.deepEqual([answer.disabled, later.disabled], [false, false]);

    // Shown again after a refusal (no pass): wait for the widget, typed partners there
    await venueForm({ partners: true, robotCheck: true });
    assert.equal(document.querySelector('[data-venue-partner-submit]').disabled, true);
    widget().callback();
    assert.equal(document.querySelector('[data-venue-partner-submit]').disabled, false);
    // Back: the check-in step's button waits for the same widget, which stays visible
    document.querySelector('[data-online-venue-form-target="back"]').click();
    assert.equal(document.querySelector('[data-turnstile-target="widget"]').closest('[hidden]'), null, 'the widget is still shown');
    assert.equal(document.querySelector('[data-venue-submit]').disabled, false, 'the check passed already');
};

scenarios['a check that ran and did not confirm has its own words, never "didn\'t load"; a narrow card gets the compact widget'] = async () => {
    const lines = () => ['unavailable', 'failed'].filter((target) => document.querySelector(`[data-turnstile-target="${target}"]`)?.hidden === false);
    await venueForm({ robotCheck: true });
    const button = document.querySelector('[data-venue-submit]');
    // Turnstile's codes: 300xxx / 600xxx = the check failed (also a number), 200500 = its iframe never loaded
    widget()['error-callback']('300030');
    assert.deepEqual(lines(), ['failed']);
    assert.equal(button.disabled, true);
    widget()['error-callback'](600010);
    assert.deepEqual(lines(), ['failed']);
    widget()['error-callback']('200500');
    assert.deepEqual(lines(), ['unavailable']);
    widget().callback();
    assert.deepEqual(lines(), [], 'passed: no line');
    assert.equal(button.disabled, false);

    // A form without the failed line (the newsletter, sign-in, ...) keeps its one line for both
    await venueForm({ robotCheck: true, failedLine: false });
    widget()['error-callback']('300030');
    assert.deepEqual(lines(), ['unavailable']);
    widget().callback();
    assert.deepEqual(lines(), []);

    // Turnstile needs 300 px: a narrower place (a 320 px phone's card) gets the compact widget
    const measure = window.HTMLElement.prototype.getBoundingClientRect;
    try {
        for (const [width, size] of [[246, 'compact'], [300, 'flexible'], [316, 'flexible']]) {
            window.HTMLElement.prototype.getBoundingClientRect = () => ({ width, height: 65, top: 0, left: 0, right: width, bottom: 65, x: 0, y: 0 });
            await venueForm({ robotCheck: true });
            assert.equal(widget().size, size, `${width} px`);
        }
    } finally {
        window.HTMLElement.prototype.getBoundingClientRect = measure;
    }
};

scenarios['a refusal about the check-in step\'s fields opens there, the partners going along'] = async () => {
    await venueForm({ partners: true, checkInFirst: true });
    assert.deepEqual(shown(), { step: undefined, checkIn: true, partners: false, back: false, more: true, signIn: true });
    fill('teams[pairs][members][0][name]', 'Bea');
    const sent = [...new window.FormData(document.querySelector('form')).entries()].filter(([key]) => key.startsWith('teams') || key === 'partner_step');
    assert.deepEqual(sent, [['partner_step', '1'], ['teams[pairs][members][0][name]', 'Bea']], 'the partner step\'s answers go along');
    assert.equal(submitWith(document.querySelector('[data-venue-submit]')), true);
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.message ?? error);
    }
}

console.log(JSON.stringify(results));
process.exit(0);
