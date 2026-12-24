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
//
// Behind a switch until it was tried on a real iPhone (docs/features/feature_flags.md "Back on the web"): without
// `data-back-in-place` on <html> every Back is a full page load that starts at the top.

/** Back brings a page back where it was: always in the apps, on the web with the switch */
export function backReturnsToPlace(win = window) {
    return win.isNativeApp === true || win.document.documentElement.hasAttribute('data-back-in-place');
}

export function installBackOnTheWeb(history, win = window) {
    if (backReturnsToPlace(win)) {
        installBackInPlace(history, win);

        return;
    }

    win.document.addEventListener('turbo:visit', (event) => {
        if (event.detail.action === 'restore') {
            event.preventDefault();
            win.location.href = event.detail.url;
        }
    });
}

function installBackInPlace(history, win = window) {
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
