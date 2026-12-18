/**
 * A person's card on the compete page (docs/features/online-competitions/venue-parts.md §1 "Who sees what", "The card's
 * data"): a tap on a name that carries `data-person-card="<participantId>"` (the live board's names - board_panel.js -
 * and whoever draws a name later) opens a small sheet: avatar, name, flag, rating with its place, level and "Open the
 * profile". What it shows comes from `GET /api/compete/{token}/people/{participantId}/card` (OnlinePeople::cardFor(),
 * decided for the link's viewer); a 404 = nothing opens (a name without a card never carries the attribute - a stale one
 * stays quiet).
 *
 * - "Open the profile" opens a new tab on the web; in the apps it is not shown while the round runs (the profile would
 *   cover the clock) - only after Done.
 * - The sheet is a `<dialog>` (Back and Escape close it, native_overlay_controller.js); one at a time.
 * - Badges on the card come later (venue-parts.md §1 "Built last").
 * - Registered as panel `player_card` by player_card_panel.js; no DOM at import (tests/online-player-card-harness.mjs).
 */

export const SCREENS = Object.freeze(['checklist', 'practice', 'waiting', 'countdown', 'running', 'finished', 'timeup', 'after']);
export const CARD_ATTRIBUTE = 'data-person-card';
const PROFILE_HIDDEN_WHILE = Object.freeze(['countdown', 'running']);

export function createPlayerCard({ root = () => globalThis.document, nativeApp = () => globalThis.document?.documentElement?.classList?.contains('native-app') === true } = {}) {
    return {
        name: 'player_card',
        screens: SCREENS,
        element: null,
        context: null,
        screen: null,
        listener: null,
        asked: 0,

        mount(element, context) {
            this.element = element;
            this.context = context;
            this.listener = (event) => {
                const target = event.target?.closest?.(`[${CARD_ATTRIBUTE}]`) ?? null;

                if (target === null || (event.type === 'keydown' && event.key !== 'Enter' && event.key !== ' ')) {
                    return;
                }

                event.preventDefault?.();
                this.open(target.getAttribute(CARD_ATTRIBUTE));
            };
            root().addEventListener('click', this.listener);
            root().addEventListener('keydown', this.listener);
        },

        update(state, { screen } = {}) {
            this.screen = screen ?? this.screen;
        },

        unmount() {
            if (this.listener !== null) {
                root().removeEventListener('click', this.listener);
                root().removeEventListener('keydown', this.listener);
            }

            this.close();
            this.listener = null;
            this.element = null;
            this.context = null;
            this.asked++;
        },

        async open(participantId) {
            if (this.context === null || typeof participantId !== 'string' || !/^[0-9a-f-]{36}$/i.test(participantId)) {
                return;
            }

            const ask = ++this.asked;
            let answer = null;

            try {
                answer = await this.context.api.personCard(participantId);
            } catch (e) {
                answer = null;
            }

            if (ask !== this.asked || this.element === null || answer?.kind !== 'ok' || answer.data === null || typeof answer.data !== 'object') {
                return;
            }

            this.draw(answer.data);
        },

        close() {
            const dialog = this.element?.querySelector?.('dialog') ?? null;

            if (dialog?.open) {
                dialog.close();
            }
        },

        draw(card) {
            const { t } = this.context;
            const doc = root();
            const dialog = doc.createElement('dialog');
            dialog.className = 'compete-card';
            dialog.setAttribute('aria-label', card.name ?? '');

            const head = doc.createElement('div');
            head.className = 'compete-card__head';

            if (typeof card.avatar === 'string' && card.avatar !== '') {
                const avatar = doc.createElement('img');
                avatar.className = 'compete-card__avatar';
                avatar.src = card.avatar;
                avatar.alt = '';
                head.append(avatar);
            }

            const name = doc.createElement('strong');
            name.className = 'compete-card__name';
            name.textContent = card.name ?? '';
            head.append(name);

            if (typeof card.country === 'string' && /^[a-z]{2}$/i.test(card.country)) {
                const flag = doc.createElement('span');
                flag.className = `fi fi-${card.country.toLowerCase()} compete-card__flag`;
                head.append(flag);
            }

            dialog.append(head);

            const facts = doc.createElement('dl');
            facts.className = 'compete-card__facts';

            if (card.rating !== null && typeof card.rating === 'object') {
                const label = doc.createElement('dt');
                label.textContent = t('card_rating').replace('%pieces%', String(card.rating.pieces));
                const value = doc.createElement('dd');
                value.textContent = t('card_rating_value').replace('%rating%', String(card.rating.rating)).replace('%rank%', String(card.rating.rank));
                facts.append(label, value);
            }

            if (Number.isInteger(card.level)) {
                const label = doc.createElement('dt');
                label.textContent = t('card_level');
                const value = doc.createElement('dd');
                value.textContent = String(card.level);
                facts.append(label, value);
            }

            dialog.append(facts);

            const actions = doc.createElement('div');
            actions.className = 'compete-card__actions';

            if (typeof card.profileUrl === 'string' && !(nativeApp() && PROFILE_HIDDEN_WHILE.includes(this.screen))) {
                const link = doc.createElement('a');
                link.className = 'btn btn-sm btn-outline-primary';
                link.href = card.profileUrl;
                link.textContent = t('card_profile');
                link.setAttribute('data-turbo', 'false');

                if (!nativeApp()) {
                    link.target = '_blank';
                    link.rel = 'noopener';
                }

                actions.append(link);
            }

            const closeButton = doc.createElement('button');
            closeButton.type = 'button';
            closeButton.className = 'btn btn-sm btn-link compete-card__close';
            closeButton.textContent = t('card_close');
            closeButton.addEventListener('click', () => dialog.close());
            actions.append(closeButton);
            dialog.append(actions);

            this.element.replaceChildren(dialog);
            dialog.showModal?.();
        },
    };
}
