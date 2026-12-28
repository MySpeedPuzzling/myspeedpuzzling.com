/**
 * The page behind an open, non-modal sheet is `inert` (Tab would reach it otherwise): every element beside the sheet's
 * path up to <body>, but its backdrop (a tap there closes it) and what stands above the sheet - a host's message (its OK)
 * and the page's own short notices stay live, also when they come while it is open. Only what this made inert is let go
 * again. Used by "More options" (options_panel.js) and "Can't hear?" (hear_help.js).
 */

const ABOVE_THE_SHEET = '[role="alertdialog"], .compete-banner--notice';
// Where such a thing is drawn, maybe only after the sheet opened: never inert as a whole, only its other children
const DRAWS_ABOVE_THE_SHEET = '[data-compete-panel="messages"], .compete-banners';

export class PageQuiet {
    constructor() {
        this.madeInert = [];
    }

    /** @param {Element} dialog  @param {Element|null} backdrop */
    on(dialog, backdrop) {
        this.off();
        const body = dialog.ownerDocument.body;

        for (let node = dialog; node !== null && node !== body && node.parentElement !== null; node = node.parentElement) {
            for (const sibling of node.parentElement.children) {
                if (sibling !== node && !sibling.contains(dialog)) {
                    this.quiet(sibling, backdrop);
                }
            }
        }
    }

    off() {
        for (const node of this.madeInert) {
            node.inert = false;
        }

        this.madeInert = [];
    }

    quiet(node, backdrop) {
        if (node === backdrop || node.inert || node.matches?.(ABOVE_THE_SHEET)) {
            return;
        }

        if (node.matches?.(DRAWS_ABOVE_THE_SHEET) || node.querySelector?.(`${ABOVE_THE_SHEET}, ${DRAWS_ABOVE_THE_SHEET}`)) {
            [...node.children].forEach((child) => this.quiet(child, backdrop));

            return;
        }

        node.inert = true;
        this.madeInert.push(node);
    }
}
