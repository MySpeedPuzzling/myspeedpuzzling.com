// Back and Forward on the web show the page where it was scrolled, at once.
//
// - The site scrolls smoothly (`html { scroll-behavior: smooth }`, app.scss) and Turbo puts a page in place with a plain
//   scrollTo: the list came at the wrong place and slid for half a second - in Safari it could stop on the way. The apps
//   never slide (`html.native-app`, _native-app.scss).
// - A window with its own history entry (dynamic_modal_controller.js, data-modal-history) pauses Turbo's history, and
//   Turbo gives the page a new identifier when it starts again: the place and the shown rows (rows_in_steps.js) of the
//   old one were forgotten. The page keeps its identifier.
// - A list whose further rows are not remembered (Home's feed, the marketplace) comes back much shorter: its old place is
//   gone and Turbo stops at the very end, in the footer. Then the page starts at the top.
export function installBackInPlace(history, win = window) {
    const root = win.document.documentElement;
    let back = false;

    win.document.addEventListener('turbo:visit', ({ detail }) => {
        back = detail.action === 'restore';
        root.style.scrollBehavior = back ? 'auto' : '';
    });
    win.document.addEventListener('turbo:load', () => {
        // Turbo has scrolled by now
        const place = history.getRestorationDataForIdentifier(history.restorationIdentifier).scrollPosition;

        if (back && place !== undefined && place.y - win.scrollY > win.innerHeight) {
            win.scrollTo(0, 0);
        }

        back = false;
        // Jumps within the page glide again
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
