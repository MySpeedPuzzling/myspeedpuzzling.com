// The online venue's door scripts in jsdom with the real Stimulus, for tests/VenueDoorScriptTest.php:
// venue_door_controller.js (a preset paints the switches, a switch picks the preset it equals - or Custom; "Same as the
// venue" leaves them) and the check-in's two steps of online_venue_form_controller.js (venue.md "As built: A1": the
// check-in step, then "Who is your partner?" - one at a time, Enter never leaves without it, "I'll tell the organiser
// later" keeps its value).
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

// As templates/online_venue/page.html.twig renders the check-in of an event with a pair round (venue.md "As built: A1"):
// the check-in step (passcode, name, "Next" - hidden until the script shows it), the partner step ("Who is your
// partner?", Check in, "I'll tell the organiser later") and "Other options" under the form. partnerError = the server's
// answer was about a partner; robotCheck = a guest's Turnstile; folded = a guest's form behind "Check in as a guest".
async function venueForm({ partnerError = false, robotCheck = false, folded = false, match = false } = {}) {
    const busyButton = (attributes, label) => `<button type="submit" ${attributes} data-venue-busy-button><span data-venue-busy-label>${label}</span><span data-venue-busy hidden>…</span></button>`;
    const checkNow = robotCheck && !folded;
    turnstile.widgets = [];
    turnstile.resets = 0;
    document.body.innerHTML = `
        <div data-controller="${folded ? 'venue-guest-door' : ''}">
        <section data-venue-sign-in-first data-venue-check-in-only><a href="/login" class="btn btn-primary" data-venue-sign-in${folded ? ' data-venue-guest-door-target="signIn"' : ''}>Sign in with MySpeedPuzzling</a>
            ${folded ? '<a href="?event=evening&form=1" data-venue-guest-door-target="open" data-action="venue-guest-door#open" data-venue-guest-open>Check in as a guest</a>' : ''}
        </section>
        <div${folded ? ' hidden data-venue-guest-door-target="form"' : ''} data-venue-guest-form>
        <form novalidate id="venue-check-in" data-controller="online-venue-form${checkNow ? ' turnstile' : ''}"${robotCheck && folded ? ' data-venue-turnstile-later' : ''}
              data-turnstile-site-key-value="test" data-turnstile-action-value="online_venue"
              data-action="submit->online-venue-form#lock turnstile:expired->online-venue-form#checkLost turnstile:interactive->online-venue-form#checkLost turnstile:passed->online-venue-form#checkPassed">
            <input type="hidden" name="event" value="evening">
            <div data-online-venue-form-target="checkIn" data-venue-step="check-in"${match ? ' hidden' : ''}>
                <input name="passcode" required>
                <input name="name" required>
                ${robotCheck ? '<div data-turnstile-target="widget"></div><p data-turnstile-target="unavailable" hidden></p>' : ''}
                <button type="button" data-online-venue-form-target="submit" data-action="online-venue-form#next" hidden${robotCheck ? ' data-turnstile-target="submit"' : ''} data-venue-submit><span data-online-venue-form-target="label">Next</span><span data-online-venue-form-target="busy" hidden></span></button>
            </div>
            <div data-online-venue-form-target="partnerStep" data-venue-partner-step${partnerError ? ' data-venue-partner-error' : ''}${match ? ' hidden' : ''}>
                <button type="button" data-action="online-venue-form#back" data-online-venue-form-target="back" hidden>Evening</button>
                <section class="online-venue-team" data-venue-team="pairs" data-round-name="Pairs">
                    <div data-online-join-target="partner"><input type="text" name="teams[pairs][members][0][name]"></div>
                </section>
                ${busyButton('data-venue-partner-submit', 'Check in')}
                ${busyButton('name="teams_later" value="1" formnovalidate data-venue-later-all', "I'll tell the organiser later")}
            </div>
            ${match ? `<div data-online-venue-form-target="match" data-venue-match-step>
                ${busyButton('name="match" value="0123456789abcdef01234567" data-venue-match', "Yes, I'm Arthur Anonymous")}
                ${busyButton('name="match" value="new" formnovalidate data-venue-match-new', "None of these, I'm new")}
            </div>` : ''}
        </form>
        </div>
        <details data-venue-check-in-only data-venue-more><summary>Other options</summary>
            <details${folded ? ' hidden data-venue-guest-door-target="instead"' : ''} data-venue-instead><summary>I'm playing instead of…</summary><input name="instead_of" form="venue-check-in"></details>
        </details>
        </div>`;
    await settle();
}

const shown = () => ({
    step: document.querySelector('form').dataset.venueShownStep,
    checkIn: !document.querySelector('[data-venue-step="check-in"]').hidden,
    partners: !document.querySelector('[data-venue-partner-step]').hidden,
    back: !document.querySelector('[data-online-venue-form-target="back"]').hidden,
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
    async 'one step at a time: Next asks for what is missing first, then "Who is your partner?", the event\'s name goes back'() {
        await venueForm();
        assert.equal(document.querySelector('[data-venue-submit]').hidden, false, 'the script shows Next');
        assert.deepEqual(shown(), { step: 'check-in', checkIn: true, partners: false, back: false, more: true, signIn: true });

        document.querySelector('[data-venue-submit]').click();
        assert.equal(shown().step, 'check-in', 'the passcode and name are missing');
        assert.equal(document.activeElement?.name, 'passcode');

        fill('passcode', 'tulip');
        fill('name', 'Arthur');
        document.querySelector('[data-venue-submit]').click();
        assert.deepEqual(shown(), { step: 'partners', checkIn: false, partners: true, back: true, more: false, signIn: false });
        assert.equal(document.activeElement?.name, 'teams[pairs][members][0][name]');

        document.querySelector('[data-online-venue-form-target="back"]').click();
        assert.deepEqual(shown(), { step: 'check-in', checkIn: true, partners: false, back: false, more: true, signIn: true });
        assert.equal(document.querySelector('input[name="name"]').value, 'Arthur', 'nothing typed is lost');
    },
    async 'Enter on the check-in step leads to the partner step, never out without it'() {
        await venueForm();
        fill('passcode', 'tulip');
        fill('name', 'Arthur');
        assert.equal(submitWith(null), false, 'the form stays');
        assert.equal(shown().step, 'partners');
        assert.equal(document.querySelector('[data-venue-partner-submit]').disabled, false, 'nothing locked');
    },
    async 'an answer about a partner opens the partner step'() {
        await venueForm({ partnerError: true });
        assert.deepEqual(shown(), { step: 'partners', checkIn: false, partners: true, back: true, more: false, signIn: false });
    },
    async '"I\'ll tell the organiser later" goes out with its own value, then every button waits'() {
        await venueForm();
        fill('passcode', 'tulip');
        fill('name', 'Arthur');
        document.querySelector('[data-venue-submit]').click();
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
    async 'the robot check running out on the partner step holds every button and brings the guest back to the check'() {
        await venueForm({ robotCheck: true });
        const next = document.querySelector('[data-venue-submit]');
        const partnerSubmit = document.querySelector('[data-venue-partner-submit]');
        const later = document.querySelector('[data-venue-later-all]');
        assert.equal(turnstile.widgets.length, 1);
        assert.equal(next.disabled, true, 'Next waits for the check');
        widget().callback();
        fill('passcode', 'tulip');
        fill('name', 'Arthur');
        fill('teams[pairs][members][0][name]', 'Bea');
        next.click();
        assert.equal(shown().step, 'partners');

        widget()['expired-callback']();
        assert.deepEqual(shown(), { step: 'check-in', checkIn: true, partners: false, back: false, more: true, signIn: true });
        assert.deepEqual([next.disabled, partnerSubmit.disabled, later.disabled], [true, true, true], 'nothing goes out with the used token');
        assert.equal(submitWith(later), false, 'Enter stays on the page too');
        assert.equal(document.querySelector('input[name="passcode"]').value, 'tulip', 'nothing typed is lost');
        assert.equal(document.querySelector('input[name="teams[pairs][members][0][name]"]').value, 'Bea');

        // The widget asks again where it stands; passed, Next leads on and both buttons work
        widget().callback();
        assert.deepEqual([next.disabled, partnerSubmit.disabled, later.disabled], [false, false, false]);
        next.click();
        assert.equal(shown().step, 'partners');

        // A failed check is the same
        widget()['error-callback']();
        assert.equal(shown().step, 'check-in');
        assert.equal(partnerSubmit.disabled, true);
    },
    async 'an answer about a partner to a guest: the partner step waits for the new robot check, a tap it wants shows it'() {
        await venueForm({ partnerError: true, robotCheck: true });
        const partnerSubmit = document.querySelector('[data-venue-partner-submit]');
        const later = document.querySelector('[data-venue-later-all]');
        assert.equal(shown().step, 'partners');
        assert.deepEqual([partnerSubmit.disabled, later.disabled], [true, true], 'the token of the first try is used up');
        widget().callback();
        assert.deepEqual([partnerSubmit.disabled, later.disabled], [false, false], 'passed unseen: on from here');

        await venueForm({ partnerError: true, robotCheck: true });
        widget()['before-interactive-callback']();
        assert.equal(shown().step, 'check-in', 'the check wants a tap: where it can be seen');
        assert.equal(document.querySelector('[data-venue-partner-submit]').disabled, true);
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
