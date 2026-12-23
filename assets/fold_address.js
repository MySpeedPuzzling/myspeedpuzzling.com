/**
 * The folds an address names (/en/faq#duplicate-accounts): the element with that id, when it is a fold itself, and every
 * fold around it. The browser opens a fold only for a target inside it, and a Turbo visit opens none.
 */

/** @returns {string|null} the id an address ends with; null without one or with a broken one */
export function idOf(hash) {
    try {
        return decodeURIComponent(hash.replace(/^#/, '')) || null;
    } catch {
        return null;
    }
}

/** @returns {Element|null} the element the hash names inside `root`, its folds open now */
export function openAddressed(root, hash) {
    const id = idOf(hash);
    const target = id === null ? null : root.ownerDocument.getElementById(id);

    if (target === null || !root.contains(target)) {
        return null;
    }

    for (let element = target; element !== null && element !== root.parentElement; element = element.parentElement) {
        if (element.tagName === 'DETAILS') {
            element.open = true;
        }
    }

    return target;
}
