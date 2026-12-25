/**
 * An icon of our own set (docs/design-system/icons.md) in what a script builds. It is cloned from the
 * `<template data-own-icon="…">` that templates/base.html.twig prints for the few icons many scripts need - there is no
 * second copy of the drawings here. A page without that template (an older version from the cache) gets no icon; the
 * words beside it say everything.
 */
export function ownIconHtml(name, classes = '') {
    const icon = globalThis.document?.querySelector(`template[data-own-icon="${name}"]`)?.innerHTML.trim() ?? '';

    return classes === '' ? icon : icon.replace('class="', `class="${classes} `);
}

/** The same as nodes, for a script that puts its page together from elements. */
export function ownIcon(name, classes = '') {
    const template = globalThis.document.createElement('template');
    template.innerHTML = ownIconHtml(name, classes);

    return template.content;
}
