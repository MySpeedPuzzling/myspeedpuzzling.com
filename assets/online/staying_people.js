/**
 * "3 people are still looking at their results of Solo" + "Bring everyone to this round" on the control room and the Round
 * Stopwatch (templates/online_rounds/_staying_people.html.twig, docs/features/online-competitions/README.md §5.4 "After a
 * round"): the `staying` of the last answer of `online_live` (`{count, rounds}`, only before the start and while there is
 * somebody). Without an answer the line stays as it is. The button asks once; what came of it is said in the line.
 */
import { chooseTranslation } from '../translation_choice.js';

// How long "everyone is on their way" stays
export const CALLED_SHOWN_MS = 6000;

export function paintStayingPeople(root, live) {
    const box = root?.querySelector?.('[data-online-staying]') ?? null;

    if (box === null || live === null || typeof live !== 'object') {
        return;
    }

    const button = box.querySelector('[data-online-staying-call]');

    if (box.dataset.ready !== 'true') {
        box.dataset.ready = 'true';
        button.addEventListener('click', () => callEveryone(box));
    }

    // What came of the button is being said
    if (box.dataset.said !== undefined) {
        return;
    }

    const count = Number.isFinite(live.staying?.count) ? live.staying.count : 0;

    if (count > 0) {
        const { line } = JSON.parse(box.dataset.onlineStaying);
        say(box, (chooseTranslation(line.message, count, line.locale) ?? String(count))
            .replaceAll('%count%', String(count))
            .replaceAll('%round%', (Array.isArray(live.staying.rounds) ? live.staying.rounds : []).join(', ')));
    }

    button.hidden = false;
    box.querySelector('[data-online-staying-help]').hidden = false;
    box.hidden = count === 0;
}

// Read out when it changes, not with every answer
function say(box, text) {
    const place = box.querySelector('[data-online-staying-text]');

    if (place.textContent !== text) {
        place.textContent = text;
    }
}

export async function callEveryone(box, { request = (...args) => globalThis.fetch(...args), later = (task, ms) => setTimeout(task, ms) } = {}) {
    const { url, token, called, failed } = JSON.parse(box.dataset.onlineStaying);
    const button = box.querySelector('[data-online-staying-call]');
    button.disabled = true;
    let done = false;

    try {
        const response = await request(url, {
            method: 'POST',
            headers: { Accept: 'application/json' },
            body: new URLSearchParams({ _token: token }),
            credentials: 'same-origin',
            redirect: 'manual',
            cache: 'no-store',
        });
        done = response.ok && (await response.json())?.called === true;
    } catch (e) {
        done = false;
    }

    button.disabled = false;
    button.hidden = done;
    box.querySelector('[data-online-staying-help]').hidden = done;
    box.dataset.said = 'true';
    say(box, done ? called : failed);
    // The next answer says who is left
    later(() => {
        delete box.dataset.said;

        if (done) {
            box.hidden = true;
        }
    }, CALLED_SHOWN_MS);
}
