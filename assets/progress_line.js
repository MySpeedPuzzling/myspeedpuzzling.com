/**
 * The bar of templates/_progress.html.twig for a page that builds it itself (docs/design-system/progress.md): a photo on
 * its way. Coral, thin, hidden from screen readers - its number stands in the line of words the caller writes.
 *
 * @param {string} className of the page around it: a place, a margin - never a colour or a height
 * @returns {{element: HTMLSpanElement, fill: HTMLSpanElement}} the width of `fill` is how far it is
 */
export function progressLine(className) {
    const element = document.createElement('span');
    element.className = 'progress-line progress-line--you progress-line--small ' + className;
    element.setAttribute('aria-hidden', 'true');

    const track = document.createElement('span');
    track.className = 'progress-line__track';

    const fill = document.createElement('span');
    fill.className = 'progress-line__fill';
    fill.style.width = '0';

    track.append(fill);
    element.append(track);

    return { element, fill };
}
