// A link or a form inside the site that ends at an error page (404, 500...).
//
// Turbo shows such a page in another way than all others: it puts the whole <head> in place of the old one and runs every
// script of it again. app.js then ran twice until the next full load: two Turbo sessions, two of every controller. Back to
// a list built its filter twice and the list came back short, at the wrong place.
//
// - Our bundle is not run again: `data-turbo-eval="false"` on its tags, Turbo's own switch (base.html.twig).
// - So the bundle never fetches again what it had put into the old <head> - the styles of parts loaded later, Turbo's own
//   progress bar. They come along.
// - An error page of ours from another build (a deploy in between) does not belong to the running scripts. After a link the
//   browser loads the address itself, once: the page it gets has its own scripts. After a form it is shown as it is - a full
//   load would show an empty form and no word of what happened - and the next link loads in full.
// - Somebody else's error page (the server's own 502, Cloudflare) is shown as it is, too, and the next link loads in full.
//   Not a full load: that page has no script of ours, the browser counts it and the page before as one document, and Back
//   would change the address and nothing else. Only one without a word, a blank page, is loaded by the browser.
// - It starts at its top. Turbo scrolls only a page that is no error: a link far down on a page left "Page not found" above
//   the screen, or only the footer to be seen. Back to one, too: it is asked for again. An app that draws it from its kept
//   copy has no answer here and puts it in its old place itself.
//
// In the apps a link never gets here (the shells show their own error screen), a form does.

const TRACKED = '[data-turbo-track="reload"]';

const buildOf = (head) => [...head?.querySelectorAll(TRACKED) ?? []]
    .map((element) => element.getAttribute('src') ?? element.getAttribute('href') ?? element.outerHTML)
    .sort()
    .join('\n');

const isBlank = (body) => body.childElementCount === 0 && body.textContent.trim() === '';

const styleOf = (element) => element.getAttribute('href') ?? element.textContent;

function bringStyles(from, to) {
    const STYLES = 'link[rel="stylesheet"], style';
    const there = new Set([...to.querySelectorAll(STYLES)].map(styleOf));

    from.querySelectorAll(STYLES).forEach((element) => {
        if (!there.has(styleOf(element))) {
            there.add(styleOf(element));
            to.append(element.cloneNode(true));
        }
    });
    // The new head declares the site's font anew, and `optional` never waits: the letters would stay the system's until the
    // next full load. The same faces once more, after it, wait the moment the browser's cache takes. Only the faces: the
    // rest of that style hides the page until the stylesheet after it is there
    const faces = [...to.querySelectorAll('style')].flatMap(({ textContent }) => textContent.match(/@font-face\s*{[^}]*font-display:\s*optional[^}]*}/g) ?? []);
    const waiting = faces.join('').replace(/font-display:\s*optional/g, 'font-display:block');

    if (waiting !== '' && !there.has(waiting)) {
        const style = to.ownerDocument.createElement('style');
        style.textContent = waiting;
        to.append(style);
    }
}

export function installErrorPage(win = window, loadInFull = () => win.location.reload()) {
    const doc = win.document;
    // The last answer to a page's own request, when it was an error (a form shown again with its mistakes, 422, is none)
    let failed = null;

    doc.addEventListener('turbo:visit', () => {
        failed = null;
    });
    doc.addEventListener('turbo:before-fetch-response', ({ target, detail }) => {
        const form = target instanceof win.HTMLFormElement;

        if (form || target === doc.documentElement) {
            failed = detail.fetchResponse.statusCode >= (form ? 500 : 400) ? { form } : null;
        }
    });
    doc.addEventListener('turbo:before-render', (event) => {
        const head = event.detail.newBody.parentElement?.querySelector('head') ?? null;

        if (failed === null || head === null) {
            return;
        }

        if (buildOf(head) === buildOf(doc.head)) {
            bringStyles(doc.head, head);
        } else if (!failed.form && (head.querySelector(TRACKED) !== null || isBlank(event.detail.newBody))) {
            event.preventDefault();
            loadInFull();
        } else {
            // Turbo compares the tags of two pages as they are written: one of another build is like no other
            head.querySelector(TRACKED)?.setAttribute('data-other-build', '');
        }
    });
    // Right after the page was put in, before it is painted. A frame's error does not come here. At once: the site glides
    doc.addEventListener('turbo:render', () => {
        if (failed !== null) {
            win.scrollTo({ top: 0, left: 0, behavior: 'instant' });
        }

        failed = null;
    });
}
