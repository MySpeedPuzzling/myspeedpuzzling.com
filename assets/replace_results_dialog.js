import { confirmTapAllowed } from './official_results_live.js';
import { markTapped } from './tapped.js';

/**
 * The question before saved results are replaced (official_results_replace.js replaceQuestion()): a native modal
 * `<dialog>` - focus inside on "Go back", Escape = go back, a second tap of a double tap within 350 ms answers nothing.
 * Shared by the live entry (no Bootstrap JS there, works offline), the results desk and the participants sheet; styles
 * `_question.scss` and `_replace-results-dialog.scss`. Never applies anything itself.
 *
 *   const dialog = openReplaceDialog(question);
 *   const answer = await dialog.result;   // 'replace' | 'other' | null = go back
 *   dialog.close();                       // the page went elsewhere: the same as go back
 *
 * replaceSummary(question) = the same words without the buttons, for a preview that is confirmed anyway (a paste).
 */

let counter = 0;

function element(tag, className, text = null) {
    const node = document.createElement(tag);
    node.className = className;

    if (text !== null) {
        node.textContent = text;
    }

    return node;
}

/**
 * Which round, that it is public, what goes: the first old → new lines, "and 9 more".
 */
export function replaceSummary(question) {
    const body = element('div', 'replace-dialog-body');
    const round = element('p', 'replace-dialog-round');
    round.append(element('strong', '', question.round));

    if (question.note) {
        round.append(element('span', 'd-block', question.note));
    }

    body.append(round, element('p', 'mb-1', question.what));
    const list = element('ul', 'replace-dialog-lines list-unstyled mb-0');

    for (const line of question.lines) {
        const item = element('li', '');
        const values = element('span', 'replace-dialog-values');
        values.append(element('del', '', line.from), element('i', 'bi bi-arrow-right mx-2'), element('strong', '', line.to));
        values.querySelector('i').setAttribute('aria-hidden', 'true');
        item.append(element('span', 'replace-dialog-name', line.name), values);
        list.append(item);
    }

    if (question.more) {
        list.append(element('li', 'text-muted', question.more));
    }

    body.append(list);

    return body;
}

export function openReplaceDialog(question, { host = document.body } = {}) {
    const id = `replace-results-${++counter}`;
    const dialog = element('dialog', 'question replace-dialog');
    dialog.setAttribute('aria-labelledby', `${id}-title`);
    dialog.setAttribute('aria-describedby', `${id}-body`);
    let settle;
    const result = new Promise((resolve) => {
        settle = resolve;
    });

    const title = element('h2', 'question-title', question.title);
    title.id = `${id}-title`;
    const body = replaceSummary(question);
    body.id = `${id}-body`;
    body.classList.add('question-text');
    const actions = element('div', `question-buttons replace-dialog-actions${question.other ? ' is-stacked' : ''}`);
    let shownAt = null;
    let pointerAt = null;

    const finish = (answer) => {
        if (settle === null) {
            return;
        }

        const resolve = settle;
        settle = null;

        if (dialog.open) {
            dialog.close();
        }

        dialog.remove();
        resolve(answer);
    };
    const button = (className, text, answer) => {
        const node = element('button', `btn ${className}`, text);
        node.type = 'button';
        node.dataset.replaceAnswer = answer ?? 'back';
        node.addEventListener('pointerdown', (event) => {
            pointerAt = event.timeStamp > 0 ? event.timeStamp : performance.now();
        });
        node.addEventListener('click', (event) => {
            const tappedAt = event.detail > 0 && pointerAt !== null ? pointerAt : performance.now();
            pointerAt = null;

            if (confirmTapAllowed(shownAt, tappedAt)) {
                finish(answer);
            }
        });
        actions.append(node);

        return node;
    };

    if (question.other) {
        button('btn-primary', question.other, 'other');
    }

    const back = button('btn-outline-secondary', question.back, null);
    button(question.other ? 'btn-delete' : 'btn-primary', question.confirm, 'replace');
    const card = element('div', 'question-card');
    card.append(title, body, actions);
    dialog.append(card);
    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        finish(null);
    });
    dialog.addEventListener('close', () => finish(null));
    // The page's own Escape / shortcuts stay out of the question
    dialog.addEventListener('keydown', (event) => event.stopPropagation());
    host.append(dialog);

    if (typeof dialog.showModal !== 'function') {
        // A browser without <dialog>: its own question, the same words
        finish(window.confirm([question.title, question.round, question.note, question.what, ...question.lines.map((line) => `${line.name}: ${line.from} → ${line.to}`), question.more].filter(Boolean).join('\n')) ? 'replace' : null);

        return { result, close: () => {} };
    }

    markTapped(dialog);
    dialog.showModal();
    shownAt = performance.now();
    back.focus();

    return { result, close: () => finish(null) };
}
