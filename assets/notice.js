// A notice a script puts on the page: the same elements as templates/_notice.html.twig ("inside" a card or a form), so
// assets/styles/_notice.scss gives both one look. The caller adds its own attributes, role and margins.

const ICONS = { problem: 'bi-exclamation-octagon', waiting: 'bi-exclamation-triangle', info: 'bi-info-circle' };

/**
 * @param {'problem'|'waiting'|'info'} kind
 * @param {string} text plain words
 * @param {null|string} icon a 'bi-…' instead of the kind's
 */
export function createNotice(kind, text, icon = null) {
    const notice = document.createElement('div');
    notice.className = `notice is-${kind} is-inside`;

    const plate = document.createElement('span');
    plate.className = 'notice-icon';
    plate.setAttribute('aria-hidden', 'true');
    const sign = document.createElement('i');
    sign.className = `bi ${icon ?? ICONS[kind]}`;
    plate.append(sign);

    const main = document.createElement('div');
    main.className = 'notice-main';
    const words = document.createElement('div');
    words.className = 'notice-words';
    const line = document.createElement('p');
    line.textContent = text;
    words.append(line);
    main.append(words);
    notice.append(plate, main);

    return notice;
}

/** Its buttons: the first is the white one, the others underlined links - never two buttons of one weight */
export function addNoticeActions(notice, buttons) {
    if (buttons.length === 0) {
        return;
    }

    const actions = document.createElement('div');
    actions.className = 'notice-actions';
    buttons.forEach((button, index) => {
        button.classList.add(...(index === 0 ? ['btn', 'btn-outline-secondary'] : ['notice-link']));
        actions.append(button);
    });
    notice.querySelector('.notice-main').append(actions);
}
