/**
 * Solving offline on the personal link (docs/features/online-competitions/venue-parts.md §7): a card per round this
 * person may solve before it starts or in the days after it, leading to the page of the recording - and, on the day, "You
 * have solved this round already" in the place of "You are not entered" (the state's `solvedInAdvance`: no entry of the
 * live round).
 *
 * The cards come with the page (`data-compete-advance-cards`), for whoever may only: without them this panel draws
 * nothing, asks nothing and the page has no word of it. With them they are read again when the page opens and when it comes
 * back (Back from the recording - also a page the browser or the app kept as it was), and every half a minute while one of
 * them may still move: what was open is sent meanwhile, perhaps from another device. Never on the screens of the round
 * itself. Who comes into a pair that has a recording (a host's yes at the check-in, §9) has a page without cards and words:
 * it loads itself again, once. Typed text (round names) only as textContent. No DOM at import (tests/online-advance-harness.mjs).
 */

import { register } from './panels.js';

export const SCREENS = Object.freeze(['welcome', 'checklist', 'waiting', 'after', 'no_round', 'not_entered']);
export const CARDS_ATTRIBUTE = 'data-compete-advance-cards';
export const CARDS_URL_ATTRIBUTE = 'data-compete-advance-cards-url';
// Something may come of it without this page being told (sent from another device, checked, made official)
const MOVING = ['going', 'sent', 'accepted'];
export const READ_AGAIN_MS = 30000;
const STATUSES = ['open', 'going', 'sent', 'accepted', 'official', 'refused', 'dropped', 'over'];

/**
 * The cards of the page, each checked - anything else is dropped
 */
export function cardsOf(json) {
    try {
        const cards = JSON.parse(json ?? '[]');

        return (Array.isArray(cards) ? cards : []).filter((card) => typeof card?.name === 'string' && typeof card?.url === 'string' && card.url.startsWith('/') && STATUSES.includes(card?.status));
    } catch (e) {
        return [];
    }
}

/**
 * The cards as the server has them now - null when it did not say (what the page knows stays)
 */
export async function readCards(url, request) {
    try {
        const response = await request(url, { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin' });

        if (response.status === 404) {
            return [];
        }

        return response.ok ? cardsOf(JSON.stringify((await response.json())?.cards)) : null;
    } catch (e) {
        return null;
    }
}

export function createAdvancePanel({ fetch: request = (...args) => globalThis.fetch(...args), page = globalThis.window ?? null, every = (task, ms) => setInterval(task, ms), stop = (timer) => clearInterval(timer) } = {}) {
    let element = null;
    let context = null;
    let cards = [];
    let drawn = null;
    let url = null;
    let reading = 0;
    let timer = null;
    let roundId = null;

    /**
     * The page was opened before this person had anything solved in advance - it can not say it. There is no entry of the
     * live round then, so nothing is lost by a new load; the mark keeps a server that still gives no cards from a loop.
     * It is this run's: gone with it, so another one solved in this tab reads its words too
     */
    const markOf = (round) => `msp:compete:advance-words:${round}`;
    const forgetMark = (round) => {
        try {
            page.sessionStorage.removeItem(markOf(round));
        } catch (e) {
            // No storage: no mark either
        }
    };
    const loadWithWords = (round) => {
        const key = markOf(round);

        try {
            if (page.sessionStorage.getItem(key) !== null) {
                return;
            }

            page.sessionStorage.setItem(key, '1');
        } catch (e) {
            return;
        }

        page.location.reload();
    };

    const root = () => element?.closest?.('.compete') ?? null;

    // `after`: the round is over, nothing is kept secret and nothing waited for
    const textOf = (status, after, until) => ({
        open: after ? context.t('advance_open_after', { date: until ?? '' }) : context.t('advance_open'),
        going: context.t('advance_going'),
        sent: context.t('advance_sent'),
        accepted: after ? context.t('advance_accepted_after') : context.t('advance_accepted'),
        official: context.t('advance_official'),
        refused: context.t('advance_refused'),
        dropped: context.t('advance_dropped'),
        over: context.t('advance_over'),
    })[status];

    const buttonOf = (status) => (status === 'open' ? context.t('advance_open_button') : (status === 'going' ? context.t('advance_going_button') : context.t('advance_see_button')));

    const part = (doc, tag, className, text) => {
        const node = doc.createElement(tag);
        node.className = className;
        node.textContent = text;

        return node;
    };

    function draw(solved) {
        const doc = element.ownerDocument;
        const nodes = [];

        // One thing said of a round: its own card knows what has become of the recording (the clock runs, refused, another
        // try, official) - the box stands only for "sent" and "accepted", or where no card is of the round
        const own = cards.find((card) => card.round === roundId);

        // The round is over and this person has not solved it (yet): nothing to thank for, no result to keep (compete.scss)
        if (own?.status === 'over' || (own?.after === true && ['open', 'going'].includes(own.status))) {
            root()?.setAttribute('data-still-to-solve', '1');
        } else {
            root()?.removeAttribute('data-still-to-solve');
        }

        if (solved && (own === undefined ? !cards.some((card) => card.status === 'going') : ['sent', 'accepted'].includes(own.status))) {
            const box = doc.createElement('section');
            box.className = 'compete-advance-card';
            box.append(part(doc, 'h1', 'compete-title', context.t('advance_solved_title')), part(doc, 'p', '', own?.after === true ? context.t('advance_solved_text_after') : context.t('advance_solved_text')));
            nodes.push(box);
        }

        for (const card of cards) {
            const box = doc.createElement('section');
            box.className = 'compete-advance-card';

            // The days have passed: said of the round this page is about, and nothing to open
            if (card.status === 'over') {
                if (card === own) {
                    box.append(part(doc, 'h1', 'compete-title', context.t('advance_over_title')), part(doc, 'p', '', textOf(card.status)));
                    nodes.push(box);
                }

                continue;
            }

            const link = part(doc, 'a', card.status === 'open' || card.status === 'going' ? 'btn btn-primary' : 'btn btn-outline-primary', buttonOf(card.status));
            link.setAttribute('href', card.url);
            link.setAttribute('data-turbo', 'false');
            box.append(part(doc, 'h2', '', context.t('advance_title', { round: card.name })), part(doc, 'p', '', textOf(card.status, card.after === true, card.until)), link);
            nodes.push(box);
        }

        element.replaceChildren(...nodes);
    }

    async function read() {
        if (url === null) {
            return;
        }

        reading += 1;
        const mine = reading;
        const answer = await readCards(url, request);

        if (answer === null || mine !== reading || element === null) {
            return;
        }

        cards = answer;

        if (drawn !== null) {
            draw(drawn);
        }
    }

    // The browser gave the page back as it was (its back/forward cache): an ordinary load has just read them
    const onPageShow = (event) => {
        if (event.persisted) {
            read();
        }
    };

    return {
        name: 'advance',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            cards = cardsOf(element.getAttribute(CARDS_ATTRIBUTE));
            drawn = null;
            roundId = null;
            url = cards.length > 0 ? element.getAttribute(CARDS_URL_ATTRIBUTE) : null;
            page?.addEventListener('pageshow', onPageShow);
            timer = url === null ? null : every(() => {
                if (drawn !== null && page?.document?.visibilityState !== 'hidden' && cards.some((card) => MOVING.includes(card.status))) {
                    read();
                }
            }, READ_AGAIN_MS);
            read();
        },

        // Shown again, online again, the stream open again (panels.js)
        resumed() {
            read();
        },

        update(state) {
            // Without the cards the page has no words for it either
            const solved = cards.length > 0 && state?.solvedInAdvance === true;

            const round = state?.round?.id ?? null;

            if (state?.solvedInAdvance === true && cards.length === 0 && round !== null) {
                loadWithWords(round);
            } else if (round !== null) {
                forgetMark(round);
            }

            if (drawn === solved && round === roundId) {
                return;
            }

            roundId = round;

            drawn = solved;
            draw(solved);

            if (solved) {
                root()?.setAttribute('data-solved-in-advance', '1');
            } else {
                root()?.removeAttribute('data-solved-in-advance');
            }
        },

        unmount() {
            page?.removeEventListener('pageshow', onPageShow);

            if (timer !== null) {
                stop(timer);
                timer = null;
            }

            root()?.removeAttribute('data-solved-in-advance');
            root()?.removeAttribute('data-still-to-solve');
            element?.replaceChildren();
            element = null;
            context = null;
            url = null;
            cards = [];
            drawn = null;
        },
    };
}

register(createAdvancePanel());
