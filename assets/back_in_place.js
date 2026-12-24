// Back and Forward on the web show the page where it was scrolled, at once.
//
// - The site scrolls smoothly (`html { scroll-behavior: smooth }`, app.scss) and Turbo puts a page in place with a plain
//   scrollTo: the list came at the wrong place and slid for half a second - in Safari it could stop on the way. The apps
//   never slide (`html.native-app`, _native-app.scss).
// - A window with its own history entry (dynamic_modal_controller.js, data-modal-history) pauses Turbo's history, and
//   Turbo gives the page a new identifier when it starts again: the place and the shown rows (rows_in_steps.js) of the
//   old one were forgotten. The page keeps its identifier.
export function installBackInPlace(history, doc = document) {
    const root = doc.documentElement;

    doc.addEventListener('turbo:visit', ({ detail }) => {
        root.style.scrollBehavior = detail.action === 'restore' ? 'auto' : '';
    });
    // Turbo has scrolled by now: jumps within the page glide again
    doc.addEventListener('turbo:load', () => {
        root.style.scrollBehavior = '';
    });

    const start = history.start.bind(history);

    history.start = () => {
        const paused = !history.started;
        const { restorationIdentifier } = history;
        start();

        if (paused) {
            history.replace(history.location, restorationIdentifier);
        }
    };
}
