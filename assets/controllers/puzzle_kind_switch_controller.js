import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

/* stimulusFetch: 'lazy' */

/**
 * The puzzle page's one Solo · Pair · Team switch (components/PuzzleTimes.html.twig; docs/features/insights/estimates.md "One
 * switch"). A tap does two things by itself: the Live action re-renders the times, and the switch's form changes the
 * prediction card in its Turbo frame. This keeps them together where one of them moves alone:
 * - "Choose people…" may answer with another kind (two people picked on Pair make a team): the times follow the card;
 * - a card that did not come (an error, the session is over): the one shown stays and the times go back to it;
 * - a page of the apps refreshed in place renders the times anew, never the card (`data-live-ignore`): it is asked for again.
 */
export default class extends Controller {
    static values = {
        // The kind the card shows, or is on its way to: solo, pair, team
        kind: String,
        cardUrl: String,
    };

    connect() {
        this.kind = this.kindValue || this.shownKind();
        this.onRefreshed = () => this.refreshCard();
        document.addEventListener('msp:page-refreshed', this.onRefreshed);
    }

    disconnect() {
        document.removeEventListener('msp:page-refreshed', this.onRefreshed);
    }

    /** The switch's form is on its way (turbo:submit-start) */
    tapped({ target, detail: { formSubmission } }) {
        if (target.matches('.puzzle-category-form')) {
            this.kind = formSubmission?.submitter?.value || this.kind;
        }
    }

    /** The switch's form is back (turbo:submit-end) - a new card is told by turbo:frame-load */
    async answered({ target, detail: { success } }) {
        if (target.matches('.puzzle-category-form') && !success) {
            await this.showTimesOfCard();
        }
    }

    /** Another card came into the frame (turbo:frame-load) */
    async follow({ target }) {
        if (target.id === 'estimate-card') {
            target.classList.remove('est-card-frame--quiet');
            await this.showTimesOfCard();
        }
    }

    /** An answer without a card (turbo:frame-missing): never "Content missing" over the one shown */
    keep(event) {
        if (event.target.id === 'estimate-card') {
            event.preventDefault();
            event.target.classList.remove('est-card-frame--quiet');
        }
    }

    async showTimesOfCard() {
        const shown = this.shownKind();

        if (shown === null || shown === this.kind) {
            return;
        }

        this.kind = shown;
        const component = await getComponent(this.element);
        component.action('changeResultsCategory', { category: { solo: 'solo', pair: 'duo', team: 'group' }[shown] });
    }

    // The same card with today's numbers, without dimming the one shown. A card without kinds (the lock, the note of who
    // switched predictions off) has no numbers. A frame that was changed knows its address already
    refreshCard() {
        const frame = this.frame();
        const shown = this.shownKind();

        if (frame === null || shown === null || this.element.querySelector('.puzzle-category-form') === null) {
            return;
        }

        frame.classList.add('est-card-frame--quiet');

        if (frame.hasAttribute('src')) {
            frame.reload();
        } else {
            const url = new URL(this.cardUrlValue, window.location.href);
            const page = new URLSearchParams(window.location.search);
            url.searchParams.set('tab', shown);
            // A line-up asked for by the page's own address (the apps' chooser)
            [['estimates_team', 'team'], ['estimates_with', 'with']].forEach(([from, to]) => page.get(from) && url.searchParams.set(to, page.get(from)));
            frame.src = url.toString();
        }
    }

    frame() {
        return this.element.querySelector('turbo-frame#estimate-card');
    }

    shownKind() {
        return this.element.querySelector('turbo-frame#estimate-card [data-tab]')?.dataset.tab ?? null;
    }
}
