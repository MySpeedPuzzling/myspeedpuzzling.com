// The script of templates/result_page/_count_up.html.twig (stdin) in jsdom on a clock of its own, for
// tests/ResultPageScriptTest.php. Prints what the big time said along the way.

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const { JSDOM } = createRequire(import.meta.url)('jsdom');
const script = readFileSync(0, 'utf8');
const clock = (time) => time.split(':').join('<i>:</i>');

function page(time, seconds, { reduced = false, frames = true, app = false } = {}) {
    const dom = new JSDOM('<!DOCTYPE html><body></body>', { runScripts: 'outside-only' });
    const w = dom.window;
    if (app) Object.defineProperty(w.navigator, 'userAgent', { value: 'MySpeedPuzzling iOS; Hotwire Native iOS' });
    let queue = [];
    const timers = [];
    w.matchMedia = () => ({ matches: reduced });
    w.requestAnimationFrame = (run) => queue.push(run);
    w.setTimeout = (run) => timers.push(run);

    const open = () => {
        w.document.body.innerHTML = `<p data-seconds="${seconds}" data-time-id="a">${clock(time)}</p><script></script>`;
        Object.defineProperty(w.document, 'currentScript', { configurable: true, value: w.document.querySelector('script') });
        w.eval(script);
    };
    const at = (ms) => {
        const due = queue;
        queue = [];
        if (frames) due.forEach((run) => run(1000 + ms));

        return text();
    };
    const text = () => w.document.querySelector('p').textContent;
    const counted = () => w.document.querySelector('p').classList.contains('is-counted');
    open();

    return { w, open, at, text, counted, timeOut: () => timers.forEach((run) => run()) };
}

const run = (time, seconds) => {
    const p = page(time, seconds);

    return [p.text(), ...[0, 400, 1200, 2400, 2500].map(p.at)];
};

const result = { minutes: run('28:20', 1700), hours: run('1:05:09', 3909), short: run('8:12', 492), fullHour: run('1:00:00', 3600) };

const again = page('28:20', 1700);
[0, 2500].forEach(again.at);
result.settles = again.counted();
again.w.document.querySelector('p').dispatchEvent(new again.w.Event('animationend'));
result.settlesOnce = !again.counted();
again.open();
result.again = again.text();

const reduced = page('28:20', 1700, { reduced: true });
result.reduced = reduced.text();

const background = page('28:20', 1700, { frames: false });
background.timeOut();
result.background = background.text();

const translated = page('28:20', 1700);
translated.at(0);
result.label = [translated.w.document.querySelector('p').getAttribute('aria-label')];
const node = translated.w.document.querySelector('p').firstChild;
const font = translated.w.document.createElement('font');
font.textContent = node.data;
node.replaceWith(font);
[400, 2500].forEach(translated.at);
result.translated = translated.text();
result.label.push(translated.w.document.querySelector('p').getAttribute('aria-label'), translated.w.document.querySelector('p').getAttribute('role'));

const left = page('28:20', 1700);
[0, 400].forEach(left.at);
left.w.document.dispatchEvent(new left.w.Event('turbo:before-cache'));
result.left = [left.text(), left.at(800)];

// The app's loading screen goes with turbo:load; without one it runs all the same
const loaded = page('28:20', 1700, { app: true });
result.app = [loaded.at(0), loaded.at(1200)];
loaded.w.document.dispatchEvent(new loaded.w.Event('turbo:load'));
result.app.push(loaded.at(2000), loaded.at(3200), loaded.at(4500));
const silent = page('28:20', 1700, { app: true });
silent.timeOut();
result.appSilent = [silent.at(0), silent.at(2500)];

console.log(JSON.stringify(result));
process.exit(0);
