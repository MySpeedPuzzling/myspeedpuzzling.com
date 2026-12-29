/**
 * One dim behind every window in the apps (`--window-dim`, _native-app.scss) - and THE list of what keeps the one before
 * it: `html.dim-as-before` while such a page or window is open. The pages of online events (`links-as-before`,
 * base.html.twig) with every window and question on them, the results desk and the participants sheet stay as their people
 * know them until the events of February 2027 are over: the whole list goes after 28 Feb 2027 (docs/TODO.md), and with it
 * this file and the class.
 *
 * Three things have a colour of their own that nothing here touches, before or after: the organisers' question
 * (`dialog.question`, _question.scss), the stage's "Leave?" (.online-stage-leave) and the compete page's panels
 * (.compete-…-backdrop).
 */
export const PAGES_AS_BEFORE = 'body.links-as-before, [data-controller~="results-desk"], [data-controller~="participants-sheet"]';
const WINDOWS_AS_BEFORE = '[data-online-control-target="endDialog"], [data-advance-qualified-target="modal"]';

export const DIM_AS_BEFORE = 'dim-as-before';

const isOldPage = (doc) => doc.querySelector(PAGES_AS_BEFORE) !== null;

/** On the website too, where the class is never set */
export const isDimAsBefore = (doc = document) => doc.documentElement.classList.contains(DIM_AS_BEFORE) || isOldPage(doc);

export function installNativeWindowDim(doc = document) {
    const root = doc.documentElement;
    const page = () => root.classList.toggle(DIM_AS_BEFORE, isOldPage(doc));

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
