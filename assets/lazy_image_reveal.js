/**
 * Lazy puzzle pictures (LazyImageTwigExtension) stay transparent over their grey box until they carry `loaded`: the first
 * four of a list are rendered with it, the rest get it from their own `onload`. A re-render that keeps an <img> but
 * takes `loaded` away leaves a picture that is already there and never fires `onload` again (its `src` did not change)
 * - an empty grey box for good. Every such picture that has loaded gets `loaded` back.
 */
export function revealLoadedLazyImages(root) {
    root.querySelectorAll('img.lazy-img:not(.loaded)').forEach((img) => {
        if (img.complete && img.naturalWidth > 0) {
            img.classList.add('loaded');
        }
    });
}

/**
 * The same after every Live Component render, on the web and in the apps. A Live list keeps its rows by id, so another
 * sort or a filter morphs a row that was one of the first four (rendered `loaded`, no `onload`) into a later place,
 * where the server's markup has no `loaded`: the library sets the class as rendered - it keeps only classes a script
 * added. Seen on a profile's Solved puzzles sorted Slowest (2026-12-12): the four fastest rows went grey, only with
 * fewer rows than one page (with more, those rows leave the page and come back as new nodes, which load again).
 * Runs in the same task as the morph, before anything is painted - no grey frame, no fade.
 */
export function installLazyImageReveal(doc = document) {
    const hooked = new WeakSet();

    doc.addEventListener('live:connect', (event) => {
        const component = event.detail && event.detail.component;
        if (!component || hooked.has(component) || typeof component.on !== 'function') {
            return;
        }
        hooked.add(component);

        component.on('render:finished', () => {
            if (component.element) {
                revealLoadedLazyImages(component.element);
            }
        });
    });
}
