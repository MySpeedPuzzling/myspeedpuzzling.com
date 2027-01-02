/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { giveFocus } from '../give_focus.js';

const plain = (text) => text.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase().trim();

/**
 * The people somebody puzzles with, under the name they are about to write on the start page of puzzle chess (docs/features/
 * puzzle-chess.md "Who plays"). One list for both sides, asked for at the first touch of a name and never waited for: without it, or
 * without an answer, a name is typed as ever. A tap writes the name and the account (`data-player-id` of the field, which
 * puzzle_chess_controller.js reads and takes away at the first letter typed after it).
 */
export default class extends Controller {
    static targets = ['field'];
    static values = { url: String };

    static AT_ONCE = 5;

    // What was typed since the name got the focus. Null: somebody was chosen, the list is closed
    wanted = null;

    connect() {
        // The keyboard comes after the list
        this.onKeyboard = () => this.lift();
        window.visualViewport?.addEventListener('resize', this.onKeyboard);
        // A page that comes back has no list yet, nor does it know whose it was
        this.onBeforeCache = () => this.list?.remove();
        document.addEventListener('turbo:before-cache', this.onBeforeCache);
    }

    disconnect() {
        window.visualViewport?.removeEventListener('resize', this.onKeyboard);
        document.removeEventListener('turbo:before-cache', this.onBeforeCache);
        this.asking?.abort();
        this.list?.remove();
        this.list = null;
        this.loading = null;
        this.field = null;
    }

    async open({ currentTarget }) {
        this.field = currentTarget;
        // A name that stands there already hides nobody: a tap on a person takes its place
        this.wanted = '';
        this.show();
        this.loading ??= this.load();
        await this.loading;
        this.show();
    }

    /** One more tap into the name that has the focus */
    openAgain(event) {
        if (this.field !== event.currentTarget || this.list?.hidden) {
            this.open(event);
        }
    }

    typed({ currentTarget }) {
        this.field = currentTarget;
        this.wanted = plain(currentTarget.value);
        this.show();
    }

    async load() {
        this.asking = new AbortController();

        try {
            // A session that is over leads to the sign-in page: that is no list
            const response = await fetch(this.urlValue, { headers: { Accept: 'text/html' }, credentials: 'same-origin', redirect: 'manual', signal: this.asking.signal });
            const list = response.ok ? new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('ul.swp-list') : null;
            this.list = list === null ? null : document.importNode(list, true);
            this.people = [...(this.list?.children ?? [])];
        } catch {
            this.list = null;
        }

        if (this.list === null) {
            // The next name asks again
            this.loading = null;
        }
    }

    show() {
        if (!this.list || !this.field) {
            return;
        }

        const stands = ({ name, playerId }) => this.fieldTargets.some((field) => (playerId ? field.dataset.playerId === playerId : field !== this.field && field.value === name));
        const offered = this.wanted === null ? [] : this.people
            .filter((line) => plain(line.dataset.text).includes(this.wanted) && !stands(line.querySelector('button').dataset))
            .slice(0, this.constructor.AT_ONCE);
        // Only they stand in the list: the lines between them are drawn from one to the next
        this.list.replaceChildren(...offered);
        this.list.hidden = offered.length === 0;
        const place = this.field.closest('.field');

        if (this.list.parentElement !== place) {
            place.append(this.list);
        }

        this.lift();
    }

    /** On a phone the keyboard covers what stands under the field: then the name goes to the top, the people under it */
    lift() {
        const seen = window.visualViewport;

        // The keyboard is often up before the list has come
        if (!seen || !this.list || this.list.hidden) {
            return;
        }

        if (this.hasFinger() && document.activeElement === this.field && this.list.getBoundingClientRect().bottom > seen.offsetTop + seen.height) {
            this.field.closest('.field').scrollIntoView({ block: 'start' });
        }
    }

    /** A tap on a row keeps the keyboard until it has landed: the row would move away under the finger */
    hold(event) {
        if (this.list?.contains(event.target) && this.hasFinger()) {
            event.preventDefault();
        }
    }

    pick({ currentTarget }) {
        const { name, playerId } = currentTarget.dataset;
        const { field } = this;
        // No longer than anybody can type it there
        field.value = [...name].slice(0, field.maxLength).join('').trim();
        // The names stand in the time limit, too
        field.dispatchEvent(new Event('input', { bubbles: true }));

        if (playerId !== undefined) {
            field.dataset.playerId = playerId;
        }

        this.dispatch('picked');

        if (this.hasFinger()) {
            field.blur();
        } else {
            giveFocus(field);
        }

        // After the focus, which opens the list
        this.wanted = null;
        this.show();
    }

    hasFinger() {
        return window.matchMedia('(pointer: coarse)').matches;
    }
}
