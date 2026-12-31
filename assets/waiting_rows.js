import { announce } from './live_region.js';
import { pickRow } from './pick_row.js';

/**
 * What the open list of a picker shows while its entries are on their way (docs/design-system/loading.md "An open list"), in
 * place of Tom Select's turning wheel: nothing in the first second, then grey rows of the size of the real ones, after ten
 * seconds "This takes longer than usual. Try again". A list that did not load says so, never "nothing found". The look is
 * _waiting-rows.scss, the words come from #toast-container (base.html.twig).
 *
 * The time is kept here and not by the stylesheet as in _loading.scss: Tom Select draws its list anew at every key, and an
 * animation would start again each time.
 */
const QUIET_MS = 1000;
const LATE_MS = 10000;

/** How much of a long list is drawn: more than the list is high, so that it does not grow when the entries come */
const LONG_LIST = 9;
const FOUND = 3;

const states = new WeakMap();

const bar = (em) => `<i class="ls-bar" style="width: ${em}em"></i>`;
const square = '<i class="ls-block"></i>';
const face = '<i class="ls-face"></i>';
const WIDTHS = [[11, 7], [8, 9], [13, 6]];

// The boxes of the real rows, with bars for words
const ROWS = {
    brand: (name, fact) => pickRow({ kind: 'brand', picture: square, name: bar(name), lines: [[bar(fact)]] }),
    event: (name, fact) => pickRow({ kind: 'event', picture: square, name: bar(name), lines: [[bar(fact)]] }),
    puzzle: (name, fact) => pickRow({ kind: 'puzzle', picture: square, name: bar(name), lines: [[bar(fact)]] }),
    player: (name, fact) => pickRow({ kind: 'player', picture: face, name: bar(name), lines: [[bar(fact)]] }),
    artist: (name, fact) => pickRow({ kind: 'artist', name: bar(name), lines: [[bar(fact)]] }),
    logo: (name) => `<div class="ts-waiting__logo">${square}${bar(name)}</div>`,
    words: (name) => `<div>${bar(name)}</div>`,
    person: (name) => `<div class="ts-waiting__person">${face}${bar(name)}</div>`,
    compared: (name, fact) => `<div class="cmp-option cmp-option--result">${face}<span class="ts-waiting__two">${bar(name)}${bar(fact)}</span></div>`,
};

const greyRows = (kind, count) => `<div aria-hidden="true">${Array.from({ length: count }, (_, i) => `<div class="ts-waiting__row">${ROWS[kind](...WIDTHS[i % WIDTHS.length])}</div>`).join('')}</div>`;

// The pages of the online events stay as they are until March 2027 (docs/TODO.md)
const isAsBefore = () => document.body.classList.contains('links-as-before');

const words = () => {
    const { workingText = '', slowText = '', lostView = '', againText = '' } = document.getElementById('toast-container')?.dataset ?? {};

    return { loading: workingText, slow: slowText, failed: lostView, again: againText };
};

const typed = (tomSelect) => tomSelect.inputValue().trim();

// `failed` = a search, `lost` = the whole list, which no search brings back
const searchFailed = (tomSelect, state) => state.failed !== null
    && (state.isWhole(tomSelect) || state.failed.query.trim() === typed(tomSelect));
const isFailed = (tomSelect, state) => state.lost !== null || searchFailed(tomSelect, state);

// The people offered before anything is typed (fetchFirstRows()): only then somebody waits for them
const waitsForFirst = (tomSelect, state) => state.first?.isOnTheWay === true && typed(tomSelect) === '';
const firstFailed = (tomSelect, state) => state.first?.isFailed === true && typed(tomSelect) === '';

// Typed, asked, and the field emptied again before the answer: nobody waits for it
const isAbandoned = (tomSelect, state) => typed(tomSelect) === '' && state.asked.size > 0 && !state.isWhole(tomSelect)
    && [...state.asked].every((question) => question.query.trim() !== '');

const againButton = (tomSelect, className) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = className;
    button.textContent = words().again;
    // An iPhone takes the cursor out of the field when a button is pressed, and closes the keyboard
    button.addEventListener('mousedown', (event) => event.preventDefault());
    button.addEventListener('click', () => askAgain(tomSelect));

    return button;
};

// Over the rows: "This did not load. Try again", as the puzzles of a brand say it (tom_select_list_failed.js). `what` null takes it away
const line = (tomSelect, what, hasButton) => {
    const { dropdown } = tomSelect;
    const shown = dropdown.querySelector(':scope > .ts-list-late');

    if (shown?.dataset.says === what) {
        return;
    }

    // Asked again, it says "Loading" and keeps its height: nothing moves under the finger
    const height = what === 'loading' ? shown?.offsetHeight ?? 0 : 0;
    shown?.remove();

    if (what === null) {
        return;
    }

    const box = document.createElement('div');
    box.className = 'field-question ts-list-failed ts-list-late';
    box.dataset.says = what;
    box.style.minHeight = height > 0 ? `${height}px` : '';
    const sentence = document.createElement('span');
    sentence.textContent = words()[what];
    box.append(sentence);

    if (hasButton) {
        box.append(againButton(tomSelect, 'field-question-yes'));
    }

    dropdown.prepend(box);
};

const say = (state, tomSelect, what) => {
    if (state.said !== what && tomSelect.isOpen && words()[what] !== '') {
        state.said = what;
        announce(words()[what]);
    }
};

const stopClock = (state) => {
    state.timers.forEach((timer) => clearTimeout(timer));
    state.timers = [];
};

/** `step`: 0 = nothing is shown yet, 1 = grey rows, 2 = "This takes longer than usual" */
const startClock = (tomSelect, state, step) => {
    stopClock(state);
    state.step = step;

    const reach = (next, after) => setTimeout(() => {
        state.step = next;

        if (tomSelect.isOpen) {
            tomSelect.refreshOptions(false);
        }
    }, after);

    state.timers = [...(step === 0 ? [reach(1, QUIET_MS)] : []), reach(2, LATE_MS)];
};

// After every drawing of the list
const show = (tomSelect) => {
    const state = states.get(tomSelect);
    const { dropdown, dropdown_content: content } = tomSelect;
    const root = content.querySelector(':scope > .ts-waiting');
    // "Could not be loaded. Try again" and its "Loading" of the add form's puzzles: they say it themselves
    const isSaid = dropdown.querySelector(':scope > .ts-list-failed:not(.ts-list-late)') !== null;
    const isLeft = isAbandoned(tomSelect, state);
    const searches = tomSelect.loading > 0 && !isLeft;
    const isFirst = !searches && waitsForFirst(tomSelect, state);
    const waits = searches || isFirst;

    if (!waits) {
        stopClock(state);
        Object.assign(state, { isWaiting: false, step: 0, inLine: false });
    } else if (!state.isWaiting) {
        state.isWaiting = true;
        state.failed = null;
        state.said = '';
        startClock(tomSelect, state, 0);
    }

    if (waits && state.isWhole(tomSelect)) {
        state.lost = null;
    }

    const { step } = state;
    const hasRows = content.querySelector('.option') !== null;
    const isWhole = isFirst || state.isWhole(tomSelect);
    const drawsRows = waits && !state.inLine && !isSaid;
    const isEmpty = drawsRows && !hasRows;
    const canAsk = isFirst || state.again !== null || state.asked.size > 0;

    dropdown.classList.toggle('ts-waits-quiet', (isEmpty && step === 0) || (isLeft && !waits && !hasRows));
    dropdown.classList.toggle('ts-waits-empty', isEmpty);
    dropdown.classList.toggle('ts-waits-over', drawsRows && hasRows && !isWhole && step > 0);

    if (root !== null && drawsRows) {
        // From the start, though nothing is seen yet: the scripts that fit the list to its room measure them
        const isDrawn = isEmpty || (isWhole && step > 0);
        const count = isWhole && !isFirst ? LONG_LIST : FOUND;

        if (isDrawn) {
            root.innerHTML = greyRows(state.kind, count);
        }

        if (isEmpty && step === 2) {
            // In place of the last row that is seen
            const late = document.createElement('p');
            late.className = 'ls-words ts-waiting__late';
            late.append(words().slow);

            if (canAsk) {
                late.append(againButton(tomSelect, 'ls-again'));
            }

            root.append(late);
        }

        // Under the rows that are here; "Add as a new …" goes after it (realMatchesFirst)
        content.append(root);

        if (isEmpty) {
            content.scrollTop = 0;
        }
    }

    if (isSaid) {
        line(tomSelect, null);
    } else if (!waits) {
        const failed = isFailed(tomSelect, state) || firstFailed(tomSelect, state);
        line(tomSelect, failed ? 'failed' : null, true);

        if (failed) {
            say(state, tomSelect, 'failed');
        }
    } else if (state.inLine) {
        line(tomSelect, step === 2 ? 'slow' : 'loading', step === 2 && canAsk);
    } else {
        line(tomSelect, hasRows && step === 2 ? 'slow' : null, canAsk);
    }

    if (waits && !isSaid && step > 0) {
        say(state, tomSelect, step === 2 ? 'slow' : 'loading');
    }
};

// One question may be asked twice ("Try again"): whichever answer comes first is the answer
const ask = (tomSelect, state, question) => {
    question.open++;

    state.load.call(tomSelect, question.query, (options, optgroups) => {
        question.open--;

        if (options === undefined || options === null) {
            if (question.isAnswered || question.open > 0) {
                return;
            }

            question.isAnswered = true;
            state.asked.delete(question);
            // Typing the same again asks again
            delete tomSelect.loadedSearches[question.query];

            if (state.isWhole(tomSelect) || question.query.trim() === typed(tomSelect)) {
                state.failed = question;

                if (state.replaces) {
                    tomSelect.clearOptions();
                }
            }

            question.callback();

            return;
        }

        if (question.isAnswered) {
            // Too late: the list has what was asked for since. Where entries only join, they still may
            if (!state.replaces) {
                tomSelect.loading++;
                question.callback(options, optgroups);
            }

            return;
        }

        question.isAnswered = true;
        state.asked.delete(question);

        if (state.isWhole(tomSelect) || question.query.trim() === typed(tomSelect)) {
            // Nobody waits any more for the answers to what was typed before
            state.asked.forEach((other) => {
                other.isAnswered = true;
                tomSelect.loading = Math.max(1, tomSelect.loading - 1);
            });
            state.asked.clear();
        } else if (state.step === 2) {
            startClock(tomSelect, state, 1);
        }

        if (state.replaces) {
            tomSelect.clearOptions();
        }

        question.callback(options, optgroups);
    });
};

function askAgain(tomSelect) {
    const state = states.get(tomSelect);
    const inLine = tomSelect.dropdown.querySelector(':scope > .ts-list-late') !== null;
    // The last one asked: what is typed now
    const question = [...state.asked].pop() ?? (searchFailed(tomSelect, state) ? state.failed : null);
    const isFirst = waitsForFirst(tomSelect, state) || firstFailed(tomSelect, state);
    const again = state.lost?.again ?? (isFirst ? state.first.ask : (question === null ? state.again : null));
    state.lost = null;
    again?.();

    if (question !== null && !isFirst) {
        if (question.isAnswered) {
            question.isAnswered = false;
            state.asked.add(question);
            tomSelect.loading++;
            tomSelect.wrapper.classList.add(tomSelect.settings.loadingClass);
        }

        ask(tomSelect, state, question);
    }

    if (tomSelect.loading > 0 || waitsForFirst(tomSelect, state)) {
        // The answer to the tap is there at once
        Object.assign(state, { isWaiting: true, failed: null, inLine, said: '' });
        startClock(tomSelect, state, 1);
    }

    if (tomSelect.isOpen) {
        tomSelect.refreshOptions(false);
    }
}

/**
 * Call it last, once `options.load` and the pickers' own rows are set: Symfony UX's options at `autocomplete:pre-connect`, or
 * the ones for `new TomSelect()`.
 *
 * @param {Object} options
 * @param {string} kind  the rows that are coming, a key of ROWS
 * @param {boolean|function} whole  the whole list is on its way: rows that are here stay as they are, grey ones stand under them. Else
 *     a search: the rows of the last answer stay and fade
 * @param {boolean} replaces  every answer takes the place of the one before
 * @param {?function} again  asks again where the list does not come through `options.load`
 */
export const showWaitingRows = (options, { kind, whole = false, replaces = false, again = null }) => {
    if (isAsBefore()) {
        if (replaces && options.load) {
            const { load } = options;
            options.load = function (query, callback) {
                load.call(this, query, (found, ...rest) => {
                    if (found) {
                        this.clearOptions();
                    }

                    callback(found, ...rest);
                });
            };
        }

        return;
    }

    const state = {
        kind,
        replaces,
        again,
        isWhole: typeof whole === 'function' ? whole : () => whole,
        load: options.load ?? null,
        asked: new Set(),
        failed: null,
        lost: null,
        first: null,
        isWaiting: false,
        inLine: false,
        step: 0,
        said: '',
        timers: [],
    };

    if (state.load !== null) {
        options.load = function (query, callback) {
            const question = { query, callback, open: 0, isAnswered: false };
            state.asked.add(question);
            ask(this, state, question);
        };
    }

    const { onInitialize } = options;

    options.onInitialize = function (...args) {
        states.set(this, state);
        const { render } = this.settings;

        render.loading = () => '<div class="spinner ts-waiting"></div>';

        // While it is not known what there is, nobody hears that there is nothing
        for (const template of ['no_results', 'not_loading']) {
            const known = render[template];
            render[template] = function (...data) {
                return isFailed(this, state) || firstFailed(this, state) || waitsForFirst(this, state)
                    ? '<div class="ts-waiting"></div>'
                    : known?.apply(this, data);
            };
        }

        this.hook('after', 'refreshOptions', () => show(this));
        this.on('destroy', () => stopClock(state));
        onInitialize?.apply(this, args);
    };
};

/** A list that does not come through `options.load` could not be had. `again` asks for it once more */
export const sayNotLoaded = (tomSelect, again) => {
    const state = states.get(tomSelect);

    if (state) {
        state.lost = { again };
    }
};

/**
 * People offered before anything is typed, beside a search by typing: the picker is there at once and they come into it. Without them
 * the search works all the same.
 *
 * @param {function(boolean): Promise} ask  rejects when they could not be had; true = asked again, so not what a first try left behind
 * @param {function(*): void} take
 */
export const fetchFirstRows = (tomSelect, ask, take) => {
    const state = states.get(tomSelect);
    let open = 0;
    let isAgain = false;

    const first = {
        isOnTheWay: false,
        isFailed: false,
        ask: () => {
            Object.assign(first, { isOnTheWay: true, isFailed: false });
            open++;

            const over = (isFailed, list) => {
                open--;

                // Asked twice: the first answer counts, a failure only when nothing else is on its way
                if (!first.isOnTheWay || (isFailed && open > 0)) {
                    return;
                }

                Object.assign(first, { isOnTheWay: false, isFailed });

                if (!isFailed) {
                    take(list);
                }

                if (tomSelect.isOpen) {
                    tomSelect.refreshOptions(true);
                }
            };

            ask(isAgain).then((list) => over(false, list), () => over(true));
            isAgain = true;
        },
    };

    if (state) {
        state.first = first;
    }

    first.ask();
};
