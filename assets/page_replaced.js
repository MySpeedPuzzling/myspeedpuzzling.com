// The moment before Turbo puts the next page in the place of this one (or morphs it), before the next page's controllers
// connect.
//
// `turbo:before-render` alone does not say that. Turbo fires it also for a visit that only corrects the address
// (`willRender: false`), and the page stays: right after the page a redirect led to (Visit.followRedirect()), and after a
// frame that changes the address (`data-turbo-action`). It calls `detail.render` only when it renders, so what has to go
// with the page goes there. Until 2026-12-28 every window opened in the shared modal was dead after such a link.

export function whenPageIsReplaced(doc, callback, options = undefined) {
    doc.addEventListener('turbo:before-render', (event) => {
        const { render, renderMethod } = event.detail ?? {};

        if (typeof render !== 'function') {
            return;
        }

        event.detail.render = (current, next) => {
            try {
                callback(current, renderMethod);
            } catch {
                // Never in the way of a page load
            }

            return render(current, next);
        };
    }, options);
}
