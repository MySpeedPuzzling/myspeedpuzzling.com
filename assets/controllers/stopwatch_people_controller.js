/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { ownIconHtml } from '../own_icon.js';
import { playerFace } from '../player_face.js';

/**
 * "Who is solving with you?" (templates/stopwatch_people/_choose.html.twig). The teams and people the player knows are in the page;
 * this ticks a team's people with it, looks through the names while typing and adds who the players' search found or a guest as
 * written. The ticked boxes are what is sent, a team's holds its people too: the server keeps everybody once.
 */
export default class extends Controller {
    static targets = ['search', 'kind', 'query', 'team', 'person', 'section', 'people', 'found', 'more', 'full', 'problem', 'line'];
    static values = { searchUrl: String, room: Number, me: String, each: Boolean, invites: Boolean, texts: Object };

    static WAIT = 250;
    static FOUND_AT_ONCE = 8;
    // A tap that closes the keyboard moves the window under the finger
    static KEYBOARD_GOES = 500;
    // Over the field at the top of the window
    static OVER_FIELD = 8;
    // The page that stays in sight over a window, and four rows of people
    static OVER_WINDOW = 56;
    static ROWS_SEEN = 244;

    connect() {
        this.players = [];
        this.failed = false;
        this.showsAll = false;
        this.count();
        this.show();

        // The keyboard comes or changes its height
        const body = this.element.closest('.modal-body');

        if (body !== null) {
            this.sizes = new ResizeObserver(() => this.liftField());
            this.sizes.observe(body);
        }

        // A low window keeps its size when the keyboard comes
        this.onKeyboard = () => requestAnimationFrame(() => this.liftField());
        window.visualViewport?.addEventListener('resize', this.onKeyboard);
    }

    disconnect() {
        this.sizes?.disconnect();
        window.visualViewport?.removeEventListener('resize', this.onKeyboard);
        clearTimeout(this.roomTimer);
        clearTimeout(this.timer);
        this.asking?.abort();
    }

    // Ticking

    ticked(event) {
        const line = event.target.closest('li');

        if (this.teamTargets.includes(line)) {
            const people = this.valuesOf(line);

            this.personTargets
                .filter(person => people.includes(this.boxOf(person).value))
                .forEach(person => { this.boxOf(person).checked = event.target.checked; });
        }

        this.sayProblem('');
        this.count();

        // Chosen: the keyboard goes, and the buttons are there again
        if (this.hasFinger() && document.activeElement === this.queryTarget) {
            this.queryTarget.blur();
        }
    }

    // A team is ticked as long as everybody in it is
    count() {
        const ticked = new Set(this.personTargets.map(person => this.boxOf(person)).filter(box => box.checked).map(box => box.value));

        this.teamTargets.forEach(team => { this.boxOf(team).checked = this.valuesOf(team).every(value => ticked.has(value)); });

        const chosen = this.chosen();
        const isFull = chosen.size >= this.roomValue;

        this.personTargets.forEach(person => { this.boxOf(person).disabled = isFull && !this.boxOf(person).checked; });
        this.teamTargets.forEach(team => {
            this.boxOf(team).disabled = !this.boxOf(team).checked && new Set([...chosen, ...this.valuesOf(team)]).size > this.roomValue;
        });
        this.fullTarget.hidden = !isFull;
        // Each their own time: they come by themselves, with the code
        const isEach = this.kindTargets.some(kind => kind.checked && kind.value === 'each');
        const invites = this.invitesValue && !isEach && !this.eachValue && this.hasAccount(chosen);
        this.sendButtons().forEach(button => {
            button.disabled = chosen.size === 0 && !isEach;

            if ('swpSilent' in button.dataset) {
                button.hidden = !invites;

                return;
            }

            if (this.hasKindTarget || this.eachValue || this.invitesValue) {
                button.textContent = invites ? this.textsValue.invite : this.sendWords(isEach || this.eachValue, chosen);
            }

            // One clock for all: a message goes out only when this button says so, never by a form that was sent in another way
            if (this.invitesValue) {
                button.name = invites ? 'invite' : '';
                button.value = invites ? '1' : '';
            }
        });
        // What it means to have no account: a name in the common result, or a clock somebody else stops
        this.personTargets.filter(person => 'guest' in person.dataset).forEach(person => {
            person.querySelector('[data-swp="meta"]').textContent = isEach ? this.textsValue.guestNoteEach : this.textsValue.guestNote;
        });
    }

    // Only who has an account gets a message. Whether one really goes out is told to nobody
    sendWords(isEach, chosen) {
        if (isEach && this.hasAccount(chosen)) {
            return this.textsValue.invite;
        }

        return isEach && this.hasKindTarget ? this.textsValue.showCode : this.textsValue.add;
    }

    hasAccount(chosen) {
        return [...chosen].some(value => value.startsWith('#'));
    }

    chosen() {
        return new Set([...this.teamTargets, ...this.personTargets].filter(line => this.boxOf(line).checked).flatMap(line => this.valuesOf(line)));
    }

    // Searching

    typed() {
        // Fewer lines, the same window: it does not jump under the letters
        this.element.style.minHeight ||= `${this.element.offsetHeight}px`;
        clearTimeout(this.timer);
        this.asking?.abort();
        this.players = [];
        this.failed = false;
        this.sayProblem('');
        this.show();

        const query = this.query();

        if (query.length >= 2) {
            this.timer = setTimeout(() => this.search(query), this.constructor.WAIT);
        }
    }

    // Never sends the form. On a phone the keyboard goes, and what was found is seen
    enter(event) {
        if (event.isComposing) {
            // Some keyboards send the form all the same
            this.leftAt = performance.now();

            return;
        }

        event.preventDefault();

        if (this.hasFinger()) {
            this.queryTarget.blur();
        }
    }

    // A tap on a row takes the focus at its very beginning: the keyboard went, the window's buttons came back and the row moved away
    // under the finger, so the tap went to "Show the code" or nowhere
    holdField(event) {
        if (this.hasFinger() && document.activeElement === this.queryTarget && event.target.closest('.swp-row') !== null) {
            event.preventDefault();
        }
    }

    entered() {
        this.searchTarget.classList.add('is-typed-in');
    }

    // On the way to the button itself (Android moves the focus there) the name has to be spoken of
    left(event) {
        this.leftAt = event.relatedTarget?.type === 'submit' ? null : performance.now();
        this.waitForTheKeyboard();
    }

    // The button comes back and the free room under the list goes together with the keyboard, so the window moves once. Without one on the
    // screen it is soon
    waitForTheKeyboard() {
        const gone = () => {
            clearTimeout(this.roomTimer);
            window.visualViewport?.removeEventListener('resize', gone);

            if (document.activeElement !== this.queryTarget) {
                this.searchTarget.classList.remove('is-typed-in');
                this.element.style.minHeight = this.usualHeight ?? this.element.style.minHeight;
            }
        };

        window.visualViewport?.addEventListener('resize', gone);
        this.roomTimer = setTimeout(gone, this.constructor.KEYBOARD_GOES);
    }

    hasFinger() {
        return window.matchMedia('(pointer: coarse)').matches;
    }

    // The form goes without a press of its button: that one stepped aside for the keyboard, or the keyboard goes just now
    isOnTheWay(submitter) {
        return this.hasFinger() && (submitter?.offsetHeight === 0 || performance.now() - (this.leftAt ?? -Infinity) < this.constructor.KEYBOARD_GOES);
    }

    hasRoomForRows(body) {
        const { OVER_WINDOW, ROWS_SEEN } = this.constructor;
        const around = body.closest('.modal-content').offsetHeight - body.offsetHeight + OVER_WINDOW;
        const field = this.queryTarget.getBoundingClientRect().bottom - body.getBoundingClientRect().top + body.scrollTop;

        return (window.visualViewport?.height ?? window.innerHeight) - around >= field + ROWS_SEEN;
    }

    // The rows over a phone's keyboard: where four have no room under the field, it stands at the top of the window from the moment the
    // keyboard is there. The form is high enough for that however few are found, so nothing moves while somebody types
    liftField() {
        const body = this.element.closest('.modal-body');

        if (body === null || document.activeElement !== this.queryTarget || !this.hasFinger() || this.hasRoomForRows(body)) {
            return;
        }

        this.usualHeight ??= this.element.style.minHeight || `${this.element.offsetHeight}px`;

        const over = this.queryTarget.getBoundingClientRect().top - this.element.getBoundingClientRect().top;
        // First the window as high as it gets, then the room that is really there
        for (const room of [() => window.innerHeight, () => body.clientHeight]) {
            this.element.style.minHeight = `${Math.ceil(over + room())}px`;
        }

        body.scrollTop += this.queryTarget.getBoundingClientRect().top - body.getBoundingClientRect().top - this.constructor.OVER_FIELD;
    }

    async search(query) {
        const asking = new AbortController();
        this.asking = asking;
        const url = new URL(this.searchUrlValue, window.location.origin);
        url.searchParams.set('query', query);

        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: asking.signal });
            this.failed = !response.ok;
            this.players = response.ok ? await response.json() : [];
        } catch (error) {
            this.failed = true;
        }

        if (!asking.signal.aborted && this.query() === query) {
            this.show();
        }
    }

    show() {
        const query = this.query();
        const wanted = this.plain(query);

        [...this.teamTargets, ...this.personTargets].forEach(line => { line.hidden = !this.plain(line.dataset.text).includes(wanted); });

        if (query === '' && this.hasMoreTarget) {
            this.teamTargets.forEach((team, index) => { team.hidden = !this.showsAll && index >= 4 && !this.boxOf(team).checked; });
        }

        if (this.hasMoreTarget) {
            this.moreTarget.hidden = query !== '' || this.showsAll;
        }

        this.sectionTargets.forEach(section => { section.hidden = section.querySelector('li:not([hidden])') === null; });

        const here = new Set(this.personTargets.map(person => this.boxOf(person).value));
        const offered = query === '' ? [] : this.players
            .filter(person => !here.has(person.value) && person.value !== this.meValue)
            .slice(0, this.constructor.FOUND_AT_ONCE)
            .map(person => this.offer(person, person.code && person.label !== person.value ? person.value : ''));

        offered.push(...this.guestsWritten(query, here).map(name => this.offer({ label: name, value: name, guest: true }, this.textsValue.addGuest)));

        this.foundTarget.replaceChildren(...offered);
        this.foundTarget.hidden = offered.length === 0;
        this.liftField();
    }

    showAll(event) {
        const first = this.teamTargets.find(team => team.hidden);
        this.showsAll = true;
        this.show();

        if (first !== undefined) {
            this.boxOf(first).focus({ preventScroll: true, focusVisible: event.detail === 0 });
        }
    }

    // "Anna, Ben" are two people. A code is somebody's account: written as a guest only while the search does not answer
    guestsWritten(query, here) {
        if (query.length > 250 || (query.startsWith('#') && !this.failed)) {
            return [];
        }

        const known = new Set([...here].map(value => this.plain(value)));
        const names = query.split(',').map(name => name.trim()).filter(name => name !== '' && !/^#+$/.test(name));

        return [...new Set(names)].filter(name => !known.has(this.plain(name)));
    }

    // Somebody to add: a tap puts them among the people, ticked
    offer(person, words) {
        const line = this.newLine(person, words);
        const row = line.querySelector('.swp-row');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'swp-row swp-row--offer';
        button.append(...[...row.childNodes].filter(node => !(node instanceof HTMLInputElement)));

        const plus = document.createElement('span');
        plus.className = 'swp-row__plus';
        plus.setAttribute('aria-hidden', 'true');
        plus.innerHTML = ownIconHtml('plus', 'bi');
        button.append(plus);
        button.disabled = this.chosen().size >= this.roomValue;
        // The ring is for who came with the keyboard (their click has no count)
        button.addEventListener('click', event => this.add(person, event.detail === 0));

        const item = document.createElement('li');
        item.className = 'swp-line';
        item.append(button);

        return item;
    }

    add(person, keyed) {
        const line = this.newLine(person, person.guest ? this.textsValue.guestNote : '');

        if (person.guest) {
            line.dataset.guest = '';
        }

        this.peopleTarget.prepend(line);
        this.queryTarget.value = '';
        this.typed();
        this.count();
        this.boxOf(line).focus({ preventScroll: true, focusVisible: keyed });
        line.scrollIntoView({ block: 'nearest' });
    }

    newLine(person, words) {
        const line = this.lineTarget.content.firstElementChild.cloneNode(true);
        const meta = line.querySelector('[data-swp="meta"]');
        const box = this.boxOf(line);

        line.dataset.text = person.guest ? person.label : `${person.label} ${person.value}`;
        line.querySelector('[data-swp="name"]').textContent = person.label;
        meta.textContent = words;
        meta.hidden = words === '';
        box.value = person.value;
        box.checked = true;
        // A hidden player gets no colour of their own, that one is made of the id
        line.querySelector('.swp-row').prepend(playerFace({ ...person, id: person.hidden ? null : person.key }, 'swp-face'));

        return line;
    }

    // Sending

    // A name that is written and not added would be lost without a word
    sending(event) {
        const query = this.query();
        const seen = [...this.teamTargets, ...this.personTargets].some(line => !line.hidden && this.boxOf(line).checked);

        if (query === '' || seen) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        // Nobody pressed the button yet, they were on the way to a row: the keyboard goes and the rows are seen
        if (this.isOnTheWay(event.submitter)) {
            this.queryTarget.blur();

            return;
        }

        this.sayProblem(this.textsValue.notAdded.replace('%text%', () => query));
        this.queryTarget.focus();
    }

    sayProblem(words) {
        this.problemTarget.firstElementChild.textContent = words;
        this.problemTarget.hidden = words === '';
    }

    // The button stands in the window's foot, outside of the form
    sendButtons() {
        return [...this.element.elements].filter(control => control.type === 'submit');
    }

    boxOf(line) {
        return line.querySelector('input[type="checkbox"]');
    }

    valuesOf(line) {
        return this.boxOf(line).value.split(',');
    }

    query() {
        return this.queryTarget.value.trim().replace(/\s+/g, ' ');
    }

    plain(text) {
        return text.normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase();
    }
}
