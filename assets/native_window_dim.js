/**
 * One dim behind every window in the apps (`--window-dim`, _native-app.scss) - and THE list of what keeps the one before
 * it: `html.dim-as-before` while such a page or window is open. The windows of the online event and of the results desk
 * stay as their people know them until the events of February 2027 are over: the whole list goes after 28 Feb 2027
 * (docs/TODO.md), and with it this file and the class.
 *
 * Not in the list, because they bring a dim of their own that nothing here changes: the stage's "Leave?"
 * (.online-stage-leave), the venue pages' question (.question) and the panels of the compete page (.compete-…-backdrop).
 */
const PAGES_AS_BEFORE = '[data-controller~="results-desk"], [data-controller~="participants-sheet"]';
const WINDOWS_AS_BEFORE = '[data-online-control-target="endDialog"], [data-advance-qualified-target="modal"]';

export const DIM_AS_BEFORE = 'dim-as-before';

export function installNativeWindowDim(doc = document) {
    const root = doc.documentElement;
    const isOldPage = () => doc.querySelector(PAGES_AS_BEFORE) !== null;
    const page = () => root.classList.toggle(DIM_AS_BEFORE, isOldPage());

    // Before Bootstrap puts its dim into the page
    doc.addEventListener('show.bs.modal', (event) => {
        if (event.target.matches(WINDOWS_AS_BEFORE)) {
            root.classList.add(DIM_AS_BEFORE);
        }
    }, true);
    doc.addEventListener('hidden.bs.modal', (event) => {
        if (event.target.matches(WINDOWS_AS_BEFORE)) {
            page();
        }
    }, true);
    doc.addEventListener('turbo:load', page);
    doc.addEventListener('turbo:render', page);
    page();
}
