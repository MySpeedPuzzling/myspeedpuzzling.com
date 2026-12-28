// Back and Forward on the web show the page where it was scrolled, at once.
//
// - The site scrolls smoothly (`html { scroll-behavior: smooth }`, app.scss) and Turbo puts a page in place with a plain
//   scrollTo: the list came at the wrong place and slid for half a second - in Safari it could stop on the way. The apps
//   never slide (`html.native-app`, _native-app.scss).
// - A window with its own history entry (dynamic_modal_controller.js, data-modal-history) pauses Turbo's history, and
//   Turbo gives the page a new identifier when it starts again: the place and the shown rows (rows_in_steps.js) of the
//   old one were forgotten. The page keeps its identifier.
// - A list whose further rows are not remembered comes back much shorter: its old place is gone and Turbo stops at the very
//   end, in the footer. Then the page starts at the top - or at the last row of a list that came back as far as it may
//   (kept_rows.js, KeptRows::UP_TO), with "Show more" under it.
// - Home's feed (`data-back-at-top`) always starts at the top: it comes with its first few cards and loads the next ones
//   only while their place is still below - any old place further down would be the footer, for good (docs/TODO.md).
//
// Never answer Back with `location.href`: the page is then another document and starts at the top. The pages of online
// events do it until after 28 February 2027 (docs/TODO.md "Back on the web"): on the way from them and to them Back is the
// full page load it was.

const loadsInFull = (body) => body.classList.contains('links-as-before');

export function endOfKeptRows(win) {
    const list = win.document.querySelector('[data-kept-rows]');
    const end = list?.querySelector('.show-more, .lb-show-more') ?? list;

    return end === null ? 0 : win.scrollY + end.getBoundingClientRect().bottom - win.innerHeight + 24;
}

export function installBackOnTheWeb(history, win = window) {
    const root = win.document.documentElement;
    let back = false;
    let address = '';
    let loading = false;

    win.document.addEventListener('turbo:visit', ({ detail }) => {
        back = detail.action === 'restore';
        address = detail.url;
        loading = back && loadsInFull(win.document.body);
        root.style.scrollBehavior = back ? 'auto' : '';

        if (loading) {
            win.location.href = address;
        }
    });
    win.document.addEventListener('turbo:before-render', (event) => {
        // The browser loads no page for an address with a # that it shows already: Turbo's answer is the only one
        if (!back || address.includes('#') || !(loading || loadsInFull(event.detail.newBody))) {
            return;
        }

        // The page that is about to go is not drawn over, and no second page view is counted
        event.preventDefault();

        if (!loading) {
            loading = true;
            win.location.href = address;
        }
    });
    win.document.addEventListener('turbo:load', () => {
        // Turbo has scrolled by now
        const place = history.getRestorationDataForIdentifier(history.restorationIdentifier).scrollPosition;

        if (back && win.document.querySelector('[data-back-at-top]') !== null) {
            win.scrollTo(0, 0);
        } else if (back && place !== undefined && place.y - win.scrollY > win.innerHeight) {
            win.scrollTo(0, endOfKeptRows(win));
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
