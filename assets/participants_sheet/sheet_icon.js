/**
 * An icon in what the sheet builds, by its name as in templates/_icon_named.html.twig: a glyph of the icon font by its
 * class ('bi-trash'), one of our own by its bare name ('edit'). Ours are cloned from the `<template data-sheet-icon>`s
 * that templates/participants_sheet/page.html.twig prints - no second copy of the drawings here
 * (docs/design-system/icons.md). A name the page does not print shows no icon; the words beside it say everything.
 */
export function iconHtml(name, classes = '') {
    const more = classes === '' ? '' : ` ${classes}`;

    if (name.startsWith('bi-')) {
        return `<i class="bi ${name}${more}" aria-hidden="true"></i>`;
    }

    const icon = globalThis.document?.querySelector(`template[data-sheet-icon="${name}"]`)?.innerHTML.trim() ?? '';

    return icon.replace('class="', `class="${more.trimStart()}${more === '' ? '' : ' '}`);
}
