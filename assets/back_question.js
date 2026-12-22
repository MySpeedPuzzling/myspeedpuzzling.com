/**
 * A page that asks before Back loses something typed (organizer_leave_guard.js). Turbo acts on `popstate` without asking
 * anybody, and window listeners run in the order they were added - so this one is added before Turbo starts: app.js
 * imports it first.
 */
let asked = null;

// (no window = a script test that loads a module importing this one: nothing to listen to)
globalThis.window?.addEventListener('popstate', event => asked?.(event), true);

/**
 * @param {function(PopStateEvent): void} question stops the event (stopImmediatePropagation) to stay on the page
 * @returns {function(): void} takes the question back - not one another page has asked since
 */
export function askBeforeBack(question) {
    asked = question;

    return () => {
        if (asked === question) {
            asked = null;
        }
    };
}
