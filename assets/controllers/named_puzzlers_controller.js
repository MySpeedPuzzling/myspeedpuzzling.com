/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Naming other puzzlers in a question of the organisers (templates/_named_puzzlers.html.twig): pills for those named, one field that
 * suggests players while typing. The lines of the form hold what is sent, a pill only shows its line. Whom the server offers is
 * the co-puzzler picker's search, unchanged; whether a name keeps its account is the server's to decide, and it never says so.
 */
export default class extends Controller {
    static targets = ['line', 'player', 'chips', 'adding', 'field', 'known', 'knownList', 'found', 'foundList', 'written', 'left'];
    static values = { mineUrl: String, searchUrl: String, me: String, most: Number, texts: Object };

    static KNOWN_AT_ONCE = 6;
    static FOUND_AT_ONCE = 6;
    static WAIT = 250;

    connect() {
        this.mine = [];
        this.found = [];
        this.avatars = new Map();
        this.lines = JSON.stringify(this.names());
    }

    disconnect() {
        clearTimeout(this.timer);
        this.asking?.abort();
    }

    // The people they puzzled with are asked for once they are about to name somebody
    async open() {
        if (this.asked) {
            this.showSuggestions();
            return;
        }

        this.asked = true;

        try {
            const response = await fetch(this.mineUrlValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            if (response.ok) {
                const { people } = await response.json();
                this.mine = people.filter(person => !person.hidden).sort((one, other) => other.together - one.together || other.score - one.score);
            }
        } catch (error) {
            // Typing a name works without it
        }

        this.showSuggestions();
    }

    typed() {
        clearTimeout(this.timer);
        this.asking?.abort();
        this.found = [];
        this.showSuggestions();

        const query = this.query();

        if (query.length >= 2) {
            this.timer = setTimeout(() => this.search(query), this.constructor.WAIT);
        }
    }

    async search(query) {
        this.asking = new AbortController();
        const url = new URL(this.searchUrlValue, window.location.origin);
        url.searchParams.set('query', query);

        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: this.asking.signal });
            const people = response.ok ? await response.json() : [];

            if (this.query() === query) {
                this.found = people;
                this.showSuggestions();
            }
        } catch (error) {
            // Aborted, or offline: the name as written stays
        }
    }

    // Never sends the form from here
    enter(event) {
        if (event.isComposing) {
            return;
        }

        event.preventDefault();

        if (this.query() !== '') {
            this.add({ label: this.query() });
        }
    }

    pick(person) {
        this.add(person);
    }

    add(person) {
        const free = this.lineTargets.findIndex(line => line.value.trim() === '');

        if (free === -1 || this.names().length >= this.mostValue) {
            return;
        }

        this.lineTargets[free].value = person.label;
        this.playerTargets[free].value = person.guest === false ? person.key : '';
        this.avatars.set(free, person);
        this.fieldTarget.value = '';
        clearTimeout(this.timer);
        this.asking?.abort();
        this.found = [];
        this.changed(this.lineTargets[free]);
        this.focusAfter();
    }

    remove(event) {
        const chip = event.currentTarget.closest('.named-puzzlers-chip');
        const shown = [...this.chipsTarget.children].indexOf(chip);
        const line = this.filledLines()[shown];

        this.lineTargets[line].value = '';
        this.playerTargets[line].value = '';
        this.avatars.delete(line);
        this.changed(this.lineTargets[line]);
        this.fieldTarget.focus();
    }

    // "I don't know yet" empties the lines, and brings them back
    changedOutside() {
        if (JSON.stringify(this.names()) !== this.lines) {
            this.show();
        }
    }

    // Heard by "I don't know yet" and by whoever asks before leaving with something not saved
    changed(line) {
        this.show();
        line.dispatchEvent(new Event('input', { bubbles: true }));
        line.dispatchEvent(new Event('change', { bubbles: true }));
    }

    show() {
        const filled = this.filledLines();
        const left = this.mostValue - filled.length;

        this.lines = JSON.stringify(this.names());
        this.chipsTarget.replaceChildren(...filled.map(line => this.chip(line)));
        this.addingTarget.hidden = left <= 0;
        this.leftTarget.textContent = left > 0 ? this.textsValue.left[left - 1] : '';
        this.showSuggestions();
    }

    showSuggestions() {
        const query = this.query();
        const named = new Set(this.playerTargets.map(player => player.value));
        const isFree = person => !named.has(person.key) && person.key !== this.meValue && !(person.guest && this.names().includes(person.label));
        const wanted = this.plain(query);
        const known = this.mine
            .filter(person => isFree(person) && this.plain(`${person.label} ${person.code ?? ''}`).includes(wanted))
            .slice(0, this.constructor.KNOWN_AT_ONCE);
        const shown = new Set(known.map(person => person.key));
        const found = query === '' ? [] : this.found.filter(person => isFree(person) && !shown.has(person.key)).slice(0, this.constructor.FOUND_AT_ONCE);

        this.knownListTarget.replaceChildren(...known.map(person => this.option(person)));
        this.knownTarget.hidden = known.length === 0;
        this.foundListTarget.replaceChildren(...found.map(person => this.option(person)));
        this.foundTarget.hidden = found.length === 0;
        this.writtenTarget.replaceChildren(...(query === '' ? [] : [this.asWritten(query)]));
        this.writtenTarget.hidden = query === '';
    }

    option(person) {
        const button = this.button('copuzzler-option', () => this.pick(person));
        button.append(this.avatar(person), this.words('copuzzler-option__title', person.label));

        // Two people of one name are told apart by their code
        if (person.code && person.label !== `#${person.code}`) {
            button.append(this.words('copuzzler-option__count', `#${person.code}`));
        }

        if (person.together > 0) {
            button.append(this.words('copuzzler-option__count', `(${person.together})`));
        }

        return button;
    }

    asWritten(query) {
        const button = this.button('copuzzler-option copuzzler-option--ghost', () => this.add({ label: query }));
        button.append(this.words('copuzzler-option__title', this.textsValue.asWritten.replace('%name%', () => query)));

        return button;
    }

    chip(line) {
        const name = this.lineTargets[line].value.trim();
        const chip = this.words('copuzzler-option named-puzzlers-chip', '');
        const known = this.avatars.get(line);
        const remove = this.button('copuzzler-chip__remove', event => this.remove(event));
        remove.setAttribute('aria-label', this.textsValue.remove.replace('%name%', () => name));
        remove.innerHTML = '<i class="bi bi-x-lg" aria-hidden="true"></i>';
        chip.append(this.avatar(known?.label === name ? known : {}), this.words('copuzzler-option__title', name), remove);

        return chip;
    }

    avatar(person) {
        if (person.avatar) {
            const image = document.createElement('img');
            image.className = 'copuzzler-avatar';
            image.src = person.avatar;
            image.alt = '';

            return image;
        }

        const icon = this.words('copuzzler-avatar copuzzler-avatar--icon', '');
        icon.setAttribute('aria-hidden', 'true');
        icon.innerHTML = '<i class="bi bi-person"></i>';

        return icon;
    }

    button(className, act) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = className;
        button.addEventListener('click', act);

        return button;
    }

    words(className, text) {
        const words = document.createElement('span');
        words.className = className;
        words.textContent = text;

        return words;
    }

    focusAfter() {
        if (this.addingTarget.hidden) {
            this.chipsTarget.lastElementChild?.querySelector('button').focus();
        } else {
            this.fieldTarget.focus();
        }
    }

    filledLines() {
        return this.lineTargets.map((line, index) => index).filter(index => this.lineTargets[index].value.trim() !== '');
    }

    names() {
        return this.filledLines().map(index => this.lineTargets[index].value.trim());
    }

    query() {
        return this.fieldTarget.value.trim().replace(/\s+/g, ' ');
    }

    plain(text) {
        return text.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase();
    }
}
