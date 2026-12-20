// What Google Analytics is told of the page the visitor came from (assets/controllers/analytics_controller.js
// injectGA()): a page of ours never with its address - tests/AnalyticsReferrerScriptTest.php. Prints the configs as JSON.

import { createRequire, registerHooks } from 'node:module';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(require.resolve('@hotwired/stimulus').replace(/stimulus(\.umd)?\.js$/, 'stimulus.js')).href;
registerHooks({
    resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus'
        ? { url: stimulusUrl, format: 'module', shortCircuit: true }
        : next(specifier, context)),
});
// Node's own (a module without a type), never the page's
process.removeAllListeners('warning');
process.on('warning', () => {});

const { default: AnalyticsController } = await import('../assets/controllers/analytics_controller.js');

const told = (referrer) => {
    const { window } = new JSDOM('<!DOCTYPE html><head></head>', { url: 'https://example.test/en/events', ...(referrer === '' ? {} : { referrer }) });
    globalThis.window = window;
    globalThis.document = window.document;
    // gtag() writes to the page's dataLayer by its bare name
    globalThis.dataLayer = window.dataLayer = [];
    Object.assign(Object.create(AnalyticsController.prototype), { trackingIdValue: 'G-TESTING' }).injectGA();

    return [...window.dataLayer].map((entry) => [...entry]).find(([command]) => command === 'config');
};

process.stdout.write(JSON.stringify(Object.fromEntries([
    'https://example.test/en/claim/S3cretT0ken',
    'https://example.test/login?return=/en/compete/S3cretT0ken',
    'https://example.test.other.test/page',
    'https://search.test/',
    '',
].map((referrer) => [referrer, told(referrer)]))));
process.exit(0);
