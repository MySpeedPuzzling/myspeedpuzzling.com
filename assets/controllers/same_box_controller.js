import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */

/**
 * Picks the puzzles of one box (docs/features/multi-box/README.md): what is typed or scanned is looked up, a tile ticked
 * among the results moves up to the picked ones, and the next search replaces only the rest. After the last one the field is
 * empty again: the word with nothing under it would read as "nothing found".
 */
export default class extends Controller {
    static targets = ['list', 'results', 'query', 'tile', 'submit'];
    static values = { url: String, labels: Boolean };

    connect() {
        this.refresh();
    }

    disconnect() {
        clearTimeout(this.timer);
        this.request?.abort();
    }

    typed() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.searchNow(), 300);
    }

    scanned(event) {
        if (!event.detail?.code) {
            return;
        }

        this.queryTarget.value = event.detail.code;
        this.searchNow();
    }

    async searchNow() {
        clearTimeout(this.timer);
        this.request?.abort();
        const query = this.queryTarget.value.trim();

        if (query.length < 2) {
            this.resultsTarget.replaceChildren();
            return;
        }

        const request = this.request = new AbortController();
        const url = new URL(this.urlValue, window.location.href);
        url.searchParams.set('q', query);

        if (this.labelsValue) {
            url.searchParams.set('labels', '1');
        }

        try {
            const response = await fetch(url, { signal: request.signal, headers: { 'X-Requested-With': 'XMLHttpRequest' } });

            if (!response.ok) {
                return;
            }

            const html = await response.text();

            if (!request.signal.aborted) {
                this.searched = query;
                this.show(html);
            }
        } catch {
            // Aborted by the next search, or offline - what is there stays
        }
    }

    show(html) {
        const template = document.createElement('template');
        template.innerHTML = html;
        const listed = new Set([...this.listTarget.querySelectorAll('[data-puzzle-id]')].map(tile => tile.dataset.puzzleId));

        for (const tile of template.content.querySelectorAll('[data-puzzle-id]')) {
            if (listed.has(tile.dataset.puzzleId)) {
                tile.remove();
            }
        }

        this.resultsTarget.replaceChildren(template.content);
        this.refresh();
        this.bringResultsUp();
    }

    // In a window with the keyboard up only a strip is left, and what was found stood behind the buttons: the field goes to
    // the top of what scrolls, once. A page does that at the tap (search_to_top.js)
    bringResultsUp() {
        const field = this.queryTarget;
        const box = field.closest('.modal-dialog-scrollable .modal-body') ?? field.closest('.modal');
        const found = this.resultsTarget.firstElementChild;

        if (!box || !found) {
            return;
        }

        const { top, bottom } = box.getBoundingClientRect();
        const view = window.visualViewport;
        const end = view ? Math.min(bottom, view.offsetTop + view.height) : bottom;

        const first = found.getBoundingClientRect();

        // Half of it is enough to see that something was found (the Android app leaves more room): nothing moves then
        if (end - first.top < (first.bottom - first.top) / 2) {
            box.scrollTop += Math.max(0, field.getBoundingClientRect().top - top - 8);
        }
    }

    ticked(event) {
        const tile = event.target.closest('[data-puzzle-id]');

        if (event.target.checked && this.resultsTarget.contains(tile)) {
            this.listTarget.append(tile);
            event.target.focus({ preventScroll: true });

            // Not what is being typed now, its own results are on their way
            if (this.resultsTarget.childElementCount === 0 && this.queryTarget.value.trim() === this.searched) {
                this.queryTarget.value = '';
            }
        }

        this.refresh();
    }

    // A big box in "Suggest a change": its other puzzles were there all the time
    showAll(event) {
        const folded = [...this.listTarget.querySelectorAll('[data-puzzle-id][hidden]')];
        folded.forEach((tile) => { tile.hidden = false; });
        event.target.closest('.show-more')?.remove();
        folded[0]?.querySelector('input')?.focus({ preventScroll: true });
    }

    // Where a card waits already, the button without a tick agrees with it - or is gone when this player did
    sayWhatIsSent() {
        if (!this.hasSubmitTarget || this.submitTarget.dataset.picked === undefined) {
            return;
        }

        const { picked, nothingPicked } = this.submitTarget.dataset;
        const words = this.element.querySelector('input[name="puzzles[]"]:checked') !== null ? picked : nothingPicked;
        this.submitTarget.hidden = words === '';
        this.submitTarget.textContent = words;
    }

    refresh() {
        this.sayWhatIsSent();

        if (!this.labelsValue) {
            return;
        }

        const tiles = [...this.listTarget.querySelectorAll('[data-puzzle-id]')].filter(tile => tile.querySelector('input').checked);
        const pieces = tiles.map(tile => Number(tile.dataset.pieces));

        for (const tile of this.tileTargets) {
            const whole = tile.querySelector('[data-role="whole"]');
            const biggest = tiles.includes(tile) && tiles.length > 2
                && Number(tile.dataset.pieces) === Math.max(...pieces) && Math.min(...pieces) < Math.max(...pieces);
            whole?.classList.toggle('d-none', !biggest && !whole.querySelector('input').checked);
        }
    }
}
