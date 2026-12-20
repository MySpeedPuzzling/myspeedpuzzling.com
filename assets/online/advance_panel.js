/**
 * Solving in advance on the personal link (docs/features/online-competitions/venue-parts.md §7): a card per round this
 * person may solve before it starts, leading to the page of the recording - and, on the day, "You have solved this round
 * already" in the place of "You are not entered" (the state's `solvedInAdvance`: no entry of the live round).
 *
 * The cards come with the page (`data-compete-advance-cards`), for whoever may only: without them this panel draws
 * nothing and the page has no word of it. Never on the screens of the round itself. Typed text (round names) only as
 * textContent. No DOM at import (tests/online-advance-harness.mjs).
 */

import { register } from './panels.js';

export const SCREENS = Object.freeze(['welcome', 'checklist', 'waiting', 'after', 'no_round', 'not_entered']);
export const CARDS_ATTRIBUTE = 'data-compete-advance-cards';
const STATUSES = ['open', 'going', 'sent', 'accepted', 'official', 'refused', 'dropped'];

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

export function createAdvancePanel() {
    let element = null;
    let context = null;
    let cards = [];
    let drawn = null;

    const root = () => element?.closest?.('.compete') ?? null;

    const textOf = (status) => ({
        open: context.t('advance_open'),
        going: context.t('advance_going'),
        sent: context.t('advance_sent'),
        accepted: context.t('advance_accepted'),
        official: context.t('advance_official'),
        refused: context.t('advance_refused'),
        dropped: context.t('advance_dropped'),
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

        if (solved) {
            const box = doc.createElement('section');
            box.className = 'compete-advance-card';
            box.append(part(doc, 'h1', 'compete-title', context.t('advance_solved_title')), part(doc, 'p', '', context.t('advance_solved_text')));
            nodes.push(box);
        }

        for (const card of cards) {
            const box = doc.createElement('section');
            box.className = 'compete-advance-card';
            const link = part(doc, 'a', card.status === 'open' || card.status === 'going' ? 'btn btn-primary' : 'btn btn-outline-primary', buttonOf(card.status));
            link.setAttribute('href', card.url);
            link.setAttribute('data-turbo', 'false');
            box.append(part(doc, 'h2', '', context.t('advance_title', { round: card.name })), part(doc, 'p', '', textOf(card.status)), link);
            nodes.push(box);
        }

        element.replaceChildren(...nodes);
    }

    return {
        name: 'advance',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            cards = cardsOf(element.getAttribute(CARDS_ATTRIBUTE));
            drawn = null;
        },

        update(state) {
            // Without the cards the page has no words for it either
            const solved = cards.length > 0 && state?.solvedInAdvance === true;

            if (drawn === solved) {
                return;
            }

            drawn = solved;
            draw(solved);

            if (solved) {
                root()?.setAttribute('data-solved-in-advance', '1');
            } else {
                root()?.removeAttribute('data-solved-in-advance');
            }
        },

        unmount() {
            root()?.removeAttribute('data-solved-in-advance');
            element?.replaceChildren();
            element = null;
            context = null;
            cards = [];
            drawn = null;
        },
    };
}

register(createAdvancePanel());
