/**
 * The page's own question before a live host leaves (templates/online_stage/_leave_dialog.html.twig; venue-parts.md §3
 * "As built: the host stays on air") - never `confirm()`:
 * - `danger: false` (a link, Back, a form while live): Stay is the solid button and has the focus - a click by mistake
 *   costs nothing;
 * - `danger: true` (the bar's own "Stop live"): it is the red one and has the focus.
 * Escape = Stay. Without `<dialog>` support the browser's own question stands in.
 *
 * askInDialog(dialog, {title, body, danger, yes}, win) → Promise<boolean> (true = leave)
 */
export function askInDialog(dialog, { title, body, danger = false, yes = null }, win = window) {
    if (dialog === null || dialog === undefined || typeof dialog.showModal !== 'function') {
        return Promise.resolve(win.confirm(`${title} ${body}`));
    }

    dialog.querySelector('[data-leave-title]').textContent = title;
    dialog.querySelector('[data-leave-body]').textContent = body;
    const stay = dialog.querySelector('[data-leave-stay]');
    const leave = dialog.querySelector('[data-leave-go]');

    if (yes !== null) {
        leave.textContent = yes;
    }

    leave.className = `btn ${danger ? 'btn-danger' : 'btn-outline-secondary'}`;
    stay.className = `btn ${danger ? 'btn-outline-secondary' : 'btn-primary'}`;

    return new Promise((resolve) => {
        const done = (answer) => {
            stay.onclick = null;
            leave.onclick = null;
            dialog.oncancel = null;

            if (dialog.open) {
                dialog.close();
            }

            resolve(answer);
        };
        stay.onclick = () => done(false);
        leave.onclick = () => done(true);
        dialog.oncancel = (event) => {
            event.preventDefault();
            done(false);
        };
        dialog.showModal();
        (danger ? leave : stay).focus();
    });
}
