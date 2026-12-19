/**
 * The winner's card on the compete page (docs/features/online-competitions/venue-parts.md §6 "Who sees what", "Steps"
 * 4): "You won! Choose your prize" - one card per win of this personal link (a giveaway not removed, the winner not
 * replaced), its title and "A giveaway by {organisation}", then the prizes left as buttons while it is the winner's turn,
 * "N winners choose before you" while it is not, or "Your prize: …" once chosen. In the iOS app the card says that Apple
 * is not involved (the texts partial carries the sentence only there).
 *
 * - **What it reads**: `GET /api/compete/{token}/giveaways` (compete_api.js giveaways()) - the link's own wins only,
 *   nobody else's name. At once on mount, on the data-free `online.giveaway` signal (spread over 0-2 s, never closer
 *   than 3 s), every 20 s without a live stream, again when the page is back (paced_reader.js, resumed()). Nothing on
 *   the screens of the round itself (countdown, running, time's up, practice): never near the clock or Finished.
 * - **Choosing** = `POST …/giveaways {winnerId, prizeId}`: a refusal answers with what is left now (`gone` - somebody
 *   took the last one a moment earlier) and the card says so; no network = "Choosing needs the network" and the buttons
 *   stay. An organiser's preview never chooses.
 * - Nothing at all while there is no win: the element stays empty. Drawn anew only when what it shows changed (no blink
 *   on a read that brings the same). Typed text (titles, prize names) only ever as textContent.
 * - No DOM at import; the reading's timers are injected (tests/online-winner-panel-harness.mjs).
 */

import { register } from './panels.js';
import { PacedReader } from './paced_reader.js';

export const GIVEAWAY_MESSAGE = 'online.giveaway';
export const SCREENS = Object.freeze(['welcome', 'checklist', 'waiting', 'finished', 'after', 'no_round', 'not_entered', 'taken_over', 'second_screen']);

/**
 * The wins of an answer, each checked - anything else is dropped
 */
export function winsOf(data) {
    const wins = Array.isArray(data?.wins) ? data.wins : [];

    return wins.filter((win) => win !== null && typeof win === 'object' && typeof win.winnerId === 'string' && typeof win.title === 'string').map((win) => ({
        winnerId: win.winnerId,
        title: win.title,
        by: typeof win.by === 'string' && win.by !== '' ? win.by : null,
        chosen: typeof win.chosen === 'string' ? win.chosen : null,
        mayChoose: win.mayChoose === true,
        waitingFor: Number.isInteger(win.waitingFor) ? Math.max(0, win.waitingFor) : 0,
        prizes: (Array.isArray(win.prizes) ? win.prizes : [])
            .filter((prize) => prize !== null && typeof prize === 'object' && typeof prize.id === 'string' && typeof prize.name === 'string')
            .map((prize) => ({ id: prize.id, name: prize.name, left: Number.isInteger(prize.left) ? Math.max(0, prize.left) : 0 })),
    }));
}

export function createWinnerPanel({ readerOptions = {} } = {}) {
    let element = null;
    let context = null;
    let reader = null;
    let wins = [];
    let drawn = null;
    // winnerId → the note under its card (refused, offline, saving)
    const notes = new Map();
    let busy = null;

    const note = (winnerId, text) => {
        if (text === null) {
            notes.delete(winnerId);
        } else {
            notes.set(winnerId, text);
        }
    };

    const button = (doc, className, label, onClick) => {
        const node = doc.createElement('button');
        node.type = 'button';
        node.className = className;
        node.textContent = label;
        node.addEventListener('click', onClick);

        return node;
    };

    const choose = async (win, prize) => {
        if (busy !== null || context === null) {
            return;
        }

        if (context.preview) {
            note(win.winnerId, context.t('winner_preview'));
            draw(true);

            return;
        }

        busy = win.winnerId;
        note(win.winnerId, context.t('winner_saving'));
        draw(true);
        let answer = null;

        try {
            answer = await context.api.chooseGiveawayPrize({ winnerId: win.winnerId, prizeId: prize.id });
        } catch (e) {
            answer = null;
        }

        busy = null;

        if (context === null) {
            return;
        }

        if (answer?.kind !== 'ok') {
            note(win.winnerId, context.t('winner_offline'));
        } else {
            note(win.winnerId, answer.data?.chosen === true ? null : (answer.data?.refused === 'gone' ? context.t('winner_refused_gone') : context.t('winner_refused')));
            wins = winsOf(answer.data);
        }

        draw(true);
    };

    function draw(force = false) {
        if (element === null || context === null) {
            return;
        }

        const key = JSON.stringify({ wins, notes: [...notes.entries()], busy });

        if (!force && key === drawn) {
            return;
        }

        drawn = key;
        const doc = element.ownerDocument;

        if (wins.length === 0) {
            element.replaceChildren();

            return;
        }

        const apple = context.t('winner_apple');
        const cards = wins.map((win) => {
            const card = doc.createElement('section');
            card.className = 'compete-winner';
            card.setAttribute('data-winner', win.winnerId);

            const title = doc.createElement('h2');
            title.className = 'compete-winner__title';
            title.textContent = win.chosen !== null ? context.t('winner_title_chosen') : context.t('winner_title');
            card.append(title);

            const giveaway = doc.createElement('p');
            giveaway.className = 'compete-winner__giveaway';
            giveaway.textContent = win.title;
            card.append(giveaway);

            const by = doc.createElement('p');
            by.className = 'compete-winner__by';
            by.textContent = win.by !== null ? context.t('winner_by', { organization: win.by }) : context.t('winner_by_organisers');
            card.append(by);

            if (win.chosen !== null) {
                const chosen = doc.createElement('p');
                chosen.className = 'compete-winner__chosen';
                chosen.textContent = context.t('winner_your_prize', { prize: win.chosen });
                card.append(chosen);
            } else if (win.mayChoose) {
                const ask = doc.createElement('p');
                ask.className = 'compete-winner__ask';
                ask.textContent = context.t('winner_choose');
                card.append(ask);

                const list = doc.createElement('div');
                list.className = 'compete-winner__prizes';

                for (const prize of win.prizes) {
                    const gone = prize.left < 1;
                    const choice = button(doc, 'btn btn-outline-primary compete-winner__prize', gone ? context.t('winner_prize_gone', { prize: prize.name }) : prize.name, () => choose(win, prize));
                    choice.disabled = gone || busy !== null;
                    list.append(choice);
                }

                card.append(list);
            } else {
                const wait = doc.createElement('p');
                wait.className = 'compete-winner__wait';
                wait.textContent = context.tc('winner_waiting', win.waitingFor);
                card.append(wait);
            }

            // A note (gone, offline, refused…) is about choosing: once a prize is chosen - by them or a host for them - it
            // is no longer true, so "Your prize" stands alone
            if (win.chosen === null && notes.has(win.winnerId)) {
                const line = doc.createElement('p');
                line.className = 'compete-winner__note';
                line.setAttribute('role', 'status');
                line.textContent = notes.get(win.winnerId);
                card.append(line);
            }

            if (typeof apple === 'string' && apple !== '' && apple !== 'winner_apple') {
                const small = doc.createElement('p');
                small.className = 'compete-winner__apple';
                small.textContent = apple;
                card.append(small);
            }

            return card;
        });

        element.replaceChildren(...cards);
    }

    return {
        name: 'winner',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            drawn = null;

            reader = new PacedReader({
                load: async () => {
                    const read = await context.api.giveaways();

                    return read?.kind === 'ok' ? read.data : null;
                },
                onAnswer: (data) => {
                    wins = winsOf(data);
                    draw();
                },
                streamLive: () => (typeof context?.streamLive === 'function' ? context.streamLive() : false),
                ...readerOptions,
            });
            reader.start();
        },

        update() {
            // Nothing of the round's state: the wins come from their own read
        },

        received(data) {
            if (data?.type === GIVEAWAY_MESSAGE) {
                reader?.signal();
            }
        },

        resumed() {
            reader?.resume();
        },

        unmount() {
            reader?.stop();
            reader = null;
            element?.replaceChildren();
            element = null;
            context = null;
            wins = [];
            drawn = null;
            busy = null;
            notes.clear();
        },
    };
}

export default register(createWinnerPanel());
