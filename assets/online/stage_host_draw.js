/**
 * The hosts' stage page's drawing that must not repeat itself (venue-parts.md §3, review of #1069): every state answer
 * carries fresh presigned picture URLs (a new signature every second), so a picture is keyed by its slide id, never
 * by its URL - an `<img>` whose slide stays keeps its `src` and is never downloaded or flashed again. Only what changed
 * is touched; a node is moved only when the order changed.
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
            const img = doc.createElement('img');
            img.src = slide.url;
            img.alt = '';
            img.loading = 'lazy';
            item.append(img, doc.createElement('div'));
        }

        draw(Array.from(item.children)[1], slide, index, item);

        return item;
    });

    if (!sameNodes(Array.from(list.children), items)) {
        list.replaceChildren(...items);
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
 * Share the screen: picker, then the stage's `share`; refused = the screen stopped.
 *
 * @returns {Promise<'not_shared'|'shared'|'refused'>}
 */
export async function shareScreen(publisher, claim) {
    if (!(await publisher.share())) {
        return 'not_shared';
    }

    if (await claim()) {
        return 'shared';
    }

    await publisher.stop('screen');

    return 'refused';
}

function sameNodes(current, wanted) {
    return current.length === wanted.length && current.every((node, index) => node === wanted[index]);
}
