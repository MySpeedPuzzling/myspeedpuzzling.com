import { confirmTapAllowed } from '../official_results_live.js';
import { markTapped } from '../tapped.js';

/**
 * The question before a pair or team registered as a whole ends, loses whoever looks after it, or is passed by somebody who
 * waits with it (whole_teams.js wholeTeamQuestion()): the site's own question window (_question.scss), one answer under
 * another, Cancel last and with the focus. Never applies anything itself.
 *
 *   const window = openWholeTeamQuestion(question, { host, cancel: 'Cancel' });
 *   const answer = await window.result;   // one of the question's answers, null = cancelled
 */

let counter = 0;

function element(tag, className, text = '') {
    const node = document.createElement(tag);
    node.className = className;
    node.textContent = text;

    return node;
}

export function openWholeTeamQuestion(question, { host, cancel }) {
    const id = `whole-team-question-${++counter}`;
    const dialog = element('dialog', 'question');
    dialog.setAttribute('aria-labelledby', `${id}-title`);
    dialog.setAttribute('aria-describedby', `${id}-text`);
    let shownAt = null;
    let settle;
    const result = new Promise((resolve) => {
        settle = resolve;
    });
    const finish = (answer) => {
        if (settle === null) {
            return;
        }

        const resolve = settle;
        settle = null;
        dialog.remove();
        resolve(answer);
    };

    const title = element('h2', 'question-title', question.title);
    title.id = `${id}-title`;
    const text = element('div', 'question-text');
    text.id = `${id}-text`;
    text.append(...question.text.map((line, index) => element('p', index === question.text.length - 1 ? 'mb-0' : 'mb-2', line)));

    const buttons = element('div', 'question-buttons is-stacked');
    const button = (className, words, answer) => {
        const node = element('button', `btn ${className}`, words);
        node.type = 'button';
        node.dataset.wholeTeamAnswer = answer ?? 'cancel';
        node.addEventListener('click', () => {
            // The second tap of a double tap on the table answers nothing
            if (confirmTapAllowed(shownAt, performance.now())) {
                finish(answer);
            }
        });
        buttons.append(node);

        return node;
    };

    question.answers.forEach(({ answer, words, look, note }, index) => {
        const node = button(look, words, answer);

        if (note) {
            const under = element('p', 'question-note', note);
            under.id = `${id}-note-${index}`;
            node.setAttribute('aria-describedby', under.id);
            buttons.append(under);
        }
    });
    const back = button('btn-outline-secondary question-no', cancel, null);

    const card = element('div', 'question-card');
    card.append(title, text, buttons);
    dialog.append(card);
    dialog.addEventListener('close', () => finish(null));
    // The page's own Escape / shortcuts stay out of the question
    dialog.addEventListener('keydown', (event) => event.stopPropagation());
    host.append(dialog);
    markTapped(dialog);
    dialog.showModal();
    shownAt = performance.now();
    back.focus();

    return { result, close: () => finish(null) };
}
