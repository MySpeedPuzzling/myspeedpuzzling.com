/**
 * The page's own question before a host goes off air (templates/online_stage/_leave_dialog.html.twig; venue-parts.md §3
 * "As built: the host stays on air") - never `confirm()`:
 * - `danger: false` (a link, Back, a form while on air): Stay is the solid button and has the focus - a click by mistake
 *   costs nothing;
 * - `danger: true` (the bar's own Leave): Leave is the red one and has the focus.
 * Escape = Stay. Without `<dialog>` support the browser's own question stands in.
 *
 * askInDialog(dialog, {title, body, danger}, win) → Promise<boolean> (true = leave)
 */
export function askInDialog(dialog, { title, body, danger = false }, win = window) {
    if (dialog === null || dialog === undefined || typeof dialog.showModal !== 'function') {
        return Promise.resolve(win.confirm(`${title} ${body}`));
    }

    dialog.querySelector('[data-leave-title]').textContent = title;
    dialog.querySelector('[data-leave-body]').textContent = body;
    const stay = dialog.querySelector('[data-leave-stay]');
    const leave = dialog.querySelector('[data-leave-go]');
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
