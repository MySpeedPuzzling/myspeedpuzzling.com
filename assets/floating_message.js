const KINDS = { success: 'done', primary: 'done', info: 'info', warning: 'trouble', danger: 'trouble', error: 'trouble' };

/**
 * A message for the page's one floating place, made in a script. The markup is the server's own: base.html.twig prints one
 * empty templates/_floating_message.html.twig per kind into a <template>, toast_controller.js shows what is appended.
 * Plain text: a message can carry a puzzle name a player typed.
 */
export function buildMessage(text, type = 'success') {
    const kind = KINDS[type] ?? 'info';
    const message = document.getElementById('floating-message-template').content.querySelector(`[data-kind="${kind}"]`).cloneNode(true);
    message.querySelector('[data-floating-message-text]').textContent = text;

    return message;
}

export function say(text, type = 'success') {
    const container = document.getElementById('toast-container');

    if (container && text) {
        container.append(buildMessage(text, type));
    }
}
