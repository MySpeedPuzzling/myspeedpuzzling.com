import { Controller } from '@hotwired/stimulus';

/**
 * A question card on Home that the viewer may have answered elsewhere (docs/features/home-feed/phase-5-puzzle-qa.md
 * D-card-in-place): the apps keep Home's feed block through refreshes (data-live-ignore), so when Home is shown again
 * (msp:shown-again / msp:page-refreshed, a restoration visit, the bfcache) the card asks hub_feed_question_state and,
 * when it no longer needs the viewer, turns into its quiet done line - with the scroll corrected when the card sits
 * above the viewport, so nothing the player looks at moves.
 */
export default class extends Controller {
    static values = { id: String, url: String };

    connect() {
        this.check = this.check.bind(this);
        this.onPageShow = (event) => {
            if (event.persisted) {
                this.check();
            }
        };
        document.addEventListener('msp:shown-again', this.check);
        document.addEventListener('msp:page-refreshed', this.check);
        window.addEventListener('pageshow', this.onPageShow);
    }

    disconnect() {
        document.removeEventListener('msp:shown-again', this.check);
        document.removeEventListener('msp:page-refreshed', this.check);
        window.removeEventListener('pageshow', this.onPageShow);
    }

    async check() {
        try {
            const url = new URL(this.urlValue, window.location.href);
            url.searchParams.set('ids', this.idValue);
            const response = await fetch(url.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            if (!response.ok) {
                return;
            }

            const { open } = await response.json();

            if (Array.isArray(open) && !open.includes(this.idValue)) {
                this.done();
            }
        } catch (error) {
            // The card stays as it was until the next full load
        }
    }

    done() {
        const card = this.element;
        const before = card.getBoundingClientRect();
        const line = document.createElement('div');
        line.className = 'hf-card hf-card-note hf-question-done';
        line.id = card.id;
        const text = document.createElement('p');
        text.className = 'mb-0';
        text.textContent = card.dataset.doneText || '';
        line.append(text);
        card.replaceWith(line);

        // Above the viewport: keep what the player looks at where it was
        if (before.bottom < 0) {
            window.scrollBy(0, line.getBoundingClientRect().height - before.height);
        }
    }
}
