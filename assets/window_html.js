/**
 * The site's window for a `<dialog class="modal">` that a script builds (DESIGN.md "The Window Rule", _window.scss `dialog.modal`):
 * the title with its ×, the body that scrolls alone, the buttons that stay in view. In a template write the same markup out,
 * see my_fields/_add_form_area.html.twig.
 *
 * The caller owns the <dialog>: it opens and closes it, and says where the focus starts (`autofocus` or focus() after
 * showModal()) - left alone it lands on the ×.
 */
function escape(text) {
    return String(text ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#39;');
}

/** The iPhone app: a <dialog> lies above the page's own edge, so the strip behind the glass menu stands in it (_window.scss) */
export function edgeHtml() {
    const app = document.documentElement.classList;

    return app.contains('native-app') && !app.contains('platform-android') ? '<div class="bottom-edge" aria-hidden="true"></div>' : '';
}

/**
 * The end of a window, as templates/form/_end.html.twig: the main button, then the way out. Without `main` it can only be closed.
 * Words are plain text, attributes are markup of ours.
 *
 * @param {{main?: {words: string, attributes: string, remove?: boolean}, cancel: {words: string, attributes: string}}} end
 *        `remove` = something is gone afterwards: white with red words
 */
export function windowEndHtml({ main = null, cancel }) {
    return `<div class="form-end">
        ${main === null ? '' : `<button class="btn ${main.remove === true ? 'btn-delete' : 'btn-primary'} form-end-main" ${main.attributes}>${escape(main.words)}</button>`}
        <button type="button" class="btn form-end-cancel" ${cancel.attributes}>${escape(cancel.words)}</button>
    </div>`;
}

/**
 * What stands in the <dialog>. `title` and `closeLabel` are plain text; `body` and `end` are markup, escaped by the caller.
 *
 * @param {{titleId: string, title: string, closeLabel: string, closeAttributes: string, body: string, bodyAttributes?: string,
 *          end?: string, form?: boolean, long?: boolean}} content without `end` = closed by its × alone; `form` = a
 *        <form method="dialog"> around it all; `long` = a long list or text: wide on a computer, on a phone always the whole
 *        height below a strip of the page, in the Android app the whole screen with × first (events/_country_sheet.html.twig)
 */
export function windowHtml({ titleId, title, closeLabel, closeAttributes, body, bodyAttributes = '', end = '', form = false, long = false }) {
    const [open, close] = form ? ['form method="dialog" novalidate', 'form'] : ['div', 'div'];
    const app = document.documentElement.classList;
    const android = long && app.contains('platform-android');
    const size = long ? ` modal-lg${android ? ' modal-fullscreen' : ''}${app.contains('native-app') ? '' : ' modal-sheet-sm-down'}` : '';
    const cross = `<button type="button" class="btn-close" aria-label="${escape(closeLabel)}" ${closeAttributes}></button>`;

    return `<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable${size}">
        <${open} class="modal-content">
            <div class="modal-header${android ? ' gap-2' : ''}">
                ${android ? cross : ''}
                <h2 class="modal-title${android ? ' me-auto' : ''}" id="${escape(titleId)}">${escape(title)}</h2>
                ${android ? '' : cross}
            </div>
            <div class="modal-body" ${bodyAttributes}>${body}</div>
            ${end === '' ? '' : `<div class="modal-footer">${end}</div>`}
        </${close}>
    </div>${edgeHtml()}`;
}
