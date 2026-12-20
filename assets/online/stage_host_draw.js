/**
 * The hosts' stage page's drawing that must not repeat itself (venue-parts.md §3, review of #1069): every state answer
 * carries fresh presigned picture URLs (a new signature every second), so a picture is keyed by its slide id, never
 * by its URL - an `<img>` whose slide stays keeps its `src` and is never downloaded or flashed again. Only what changed
 * is touched; a node is moved only when the order changed. A link lives OnlineSlideFiles::URL_SECONDS (5 min): every
 * picture keeps the newest link it was given and takes it when its own fails (a lazy one scrolled into view late, a
 * network error) - once per link, at most MAX_RETRIES times in a row.
 *
 * Also the order of "Share screen": the browser's picker first (it needs the click's user activation - Safari loses it
 * after an awaited request), then the stage's `share`; a refused `share` takes the screen down at once, so nothing is
 * published that the stage did not accept.
 *
 * No globals: elements come in, their `ownerDocument` makes new ones (tests/online-stage-harness.mjs).
 */

/**
 * The slide strip: one `<li data-slide-id>` per slide = its `<img>`, made once with the URL of its first answer, and a
 * body `<div>` that `draw(body, slide, index, item)` fills on every call (buttons, the held line) - never the picture.
 */
export function patchSlideList(list, slides, draw) {
    const doc = list.ownerDocument;
    const existing = new Map(Array.from(list.children).map((item) => [item.dataset.slideId, item]));

    const items = slides.map((slide, index) => {
        let item = existing.get(slide.id);

        if (item === undefined) {
            item = doc.createElement('li');
            item.dataset.slideId = slide.id;
            const img = slidePicture(doc, slide.url);
            img.alt = '';
            img.loading = 'lazy';
            item.append(img, doc.createElement('div'));
        }

        keepFresh(Array.from(item.children)[0], slide.url);
        draw(Array.from(item.children)[1], slide, index, item);

        return item;
    });

    if (!sameNodes(Array.from(list.children), items)) {
        list.replaceChildren(...items);
    }
}

export const MAX_RETRIES = 3;

/** A slide's `<img>` that takes its newest link when the one it has fails (keepFresh() hands it the newest) */
export function slidePicture(doc, url) {
    const img = doc.createElement('img');
    img.src = url;
    img.dataset.freshSrc = url;
    img.dataset.retries = '0';
    img.addEventListener('load', () => {
        img.dataset.retries = '0';
    });
    img.addEventListener('error', () => {
        const fresh = img.dataset.freshSrc;
        const retries = Number(img.dataset.retries);

        if (fresh && fresh !== img.getAttribute('src') && retries < MAX_RETRIES) {
            img.dataset.retries = String(retries + 1);
            img.src = fresh;
        }
    });

    return img;
}

/** The newest link of the picture's slide - kept aside, never loaded while the picture is fine */
export function keepFresh(img, url) {
    if (img !== undefined && img !== null) {
        img.dataset.freshSrc = url;
    }
}

/**
 * The preview's main box: rebuilt only when what it shows changed (`key`: the slide's id, the video's identity and
 * kind, the words' kind) - the same slide keeps its picture whatever URL the answer carries.
 */
export function patchMain(box, key, build) {
    if (box.dataset.mainKey === key && Array.from(box.children).length > 0) {
        return false;
    }

    box.dataset.mainKey = key;
    box.replaceChildren(...build());

    return true;
}

/** Children replaced only when they are other nodes or in another order (moving a playing video restarts it) */
export function patchChildren(parent, nodes) {
    if (sameNodes(Array.from(parent.children), nodes)) {
        return false;
    }

    parent.replaceChildren(...nodes);

    return true;
}

/**
 * Share the screen: picker, the page's beat (`announce`: presence says "screen" before the stage names it, so the
 * act's one signal already shows it everywhere - StageOnAir shows a screen only while its page says it shares), then
 * the stage's `share`; refused = the screen stopped and the beat says so.
 *
 * @returns {Promise<'not_shared'|'shared'|'refused'>}
 */
export async function shareScreen(publisher, claim, announce = async () => {}) {
    if (!(await publisher.share())) {
        return 'not_shared';
    }

    await announce();

    if (await claim()) {
        return 'shared';
    }

    await publisher.stop('screen');
    await announce();

    return 'refused';
}

function sameNodes(current, wanted) {
    return current.length === wanted.length && current.every((node, index) => node === wanted[index]);
}

/**
 * The page's one solid button (docs/features/organizer-pages.md rule 2), in the order of the steps: the own camera and
 * microphone (where the page has video), then Go live, then the suggested scene - null: nothing to do next
 *
 * @param {{cameraStarted: boolean, live: boolean, suggesting: boolean}} facts
 * @returns {'start'|'goLive'|'suggest'|null}
 */
export function nextStep({ cameraStarted, live, suggesting }) {
    if (!cameraStarted) {
        return 'start';
    }

    if (!live) {
        return 'goLive';
    }

    return suggesting ? 'suggest' : null;
}
