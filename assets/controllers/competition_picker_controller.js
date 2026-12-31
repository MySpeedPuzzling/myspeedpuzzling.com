import { Controller } from '@hotwired/stimulus';
import { sayNothingFoundInList } from '../tom_select_nothing_found.js';
import { sayNotLoaded, showWaitingRows } from '../waiting_rows.js';

/**
 * Tunes the TomSelect instance of the "Competition / event" picker (add-time, edit-time, stopwatch finish).
 *
 * Placed on the wrapper of the autocomplete input: the Symfony UX Autocomplete controller dispatches
 * a bubbling `autocomplete:pre-connect` event with the TomSelect config right before instantiation,
 * so the config can be patched here. These settings cannot come from PHP (`tom_select_options`)
 * because ux-autocomplete merges its own `maxOptions`/`render`/`shouldLoad` on top of them for
 * `<input>`-based pickers.
 *
 * S1 (docs/features/events-page/high-frequency-series.md "S1 - typing finds editions"): the page offers one-time
 * events and series only - from two typed characters the editions whose name matches are fetched from
 * `editionsUrl` and shown under their series. ux-autocomplete sets `shouldLoad = () => false` for local pickers,
 * so it is overridden here. Fetched editions leave the list again when the search is cleared, when the dropdown
 * closes, when the value changes and when the next answer arrives - except the chosen one: the default list never
 * grows. They are shown in the server's order (an edition named by every typed word first: "No. 1" is Jam No. 1, not
 * Jam No. 15), after the one-time events and series TomSelect matches itself. Those keep the server's order too while
 * somebody types (live, recent past, upcoming), never TomSelect's own score of the words.
 *
 * The add form fetches the default list itself right after the page has drawn (`data-competition-options-url` on the
 * input, AddFormCompetitionsController) - the page carries only the option it opens with. Arriving options only add:
 * the value stays, nothing is cleared, and they count as offered (kept for good, never "fetched editions"). When the
 * list cannot be had, the picker keeps what the page gave and asks again the next time it is opened. Every other form
 * (edit time) embeds the whole list as before.
 */

// One score for every match: TomSelect then sorts by the order options were added, the server's. Fetched editions stand
// below the one-time events and series - and above 0, which would hide them
const OFFERED_SCORE = 1;
const FETCHED_EDITION_SCORE = 0.5;

export default class extends Controller {
    static values = {
        editionsUrl: { type: String, default: '' },
    };

    initialize() {
        this._onPreConnect = this._onPreConnect.bind(this);
        this._onConnect = this._onConnect.bind(this);
        // {options, optgroups} once fetched; the promise never rejects (null = could not be had)
        this._list = null;
        this._listPromise = null;
        this._listApplied = false;
        // The running request (disconnect() ends it) and its number - an answer to an older one is ignored
        this._listRequest = null;
        this._listGeneration = 0;
        // The words the editions were last found for, null = not asked, no answer, or they left the list again
        this._editionsAnswered = null;
    }

    connect() {
        this.element.addEventListener('autocomplete:pre-connect', this._onPreConnect);
        this.element.addEventListener('autocomplete:connect', this._onConnect);

        // Right away, not on the first tap: the list is there by the time the picker is opened
        this._loadList();
    }

    get _listUrl() {
        return this.element.querySelector('[data-competition-options-url]')?.dataset.competitionOptionsUrl || '';
    }

    _tomSelect() {
        return this.element.querySelector('[data-competition-options-url]')?.tomselect || null;
    }

    _loadList() {
        if (this._listUrl === '' || this._list !== null) {
            return Promise.resolve(this._list);
        }

        if (this._listPromise) {
            return this._listPromise;
        }

        const tomSelect = this._tomSelect();

        if (tomSelect) {
            this._startLoading(tomSelect);
        }

        // An expired session answers the sign-in page (HTML) - that is no list either. A request without an answer
        // after 10 s is aborted, a slow body only after 60 s in all (the picker then keeps what the page gave)
        const abort = typeof AbortController === 'function' ? new AbortController() : null;
        const request = {
            abort,
            timers: [setTimeout(() => abort?.abort(), 10000), setTimeout(() => abort?.abort(), 60000)],
        };
        const generation = ++this._listGeneration;
        this._listRequest = request;

        this._listPromise = fetch(this._listUrl, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: abort?.signal,
        })
            .then((response) => {
                // The answer is coming: only the total limit is left
                clearTimeout(request.timers[0]);

                return response.ok ? response.json() : null;
            })
            .then((json) => (json && Array.isArray(json.options)
                ? { options: json.options, optgroups: Array.isArray(json.optgroups) ? json.optgroups : [] }
                : null))
            .catch(() => null)
            .then((list) => {
                // Disconnected meanwhile (and maybe connected again with a request of its own): not this one's list
                if (generation !== this._listGeneration) {
                    return list;
                }

                request.timers.forEach((timer) => clearTimeout(timer));
                this._listRequest = null;
                this._list = list;
                this._listPromise = null;
                this._applyList();

                return list;
            });

        return this._listPromise;
    }

    _startLoading(tomSelect) {
        if (this._loadingShown) {
            return;
        }

        this._loadingShown = true;
        tomSelect.loading++;
        tomSelect.wrapper.classList.add(tomSelect.settings.loadingClass);
    }

    _stopLoading(tomSelect) {
        if (!this._loadingShown) {
            return;
        }

        this._loadingShown = false;
        tomSelect.loading = Math.max(tomSelect.loading - 1, 0);

        if (tomSelect.loading === 0) {
            tomSelect.wrapper.classList.remove(tomSelect.settings.loadingClass);
        }
    }

    /**
     * The fetched list into the picker - only ever adds (TomSelect not there yet: _onPreConnect() hands it the list)
     */
    _applyList() {
        const tomSelect = this._tomSelect();

        if (!tomSelect) {
            return;
        }

        this._stopLoading(tomSelect);

        if (this._list === null) {
            const retry = () => {
                tomSelect.off('focus', retry);
                this._loadList();
            };
            tomSelect.on('focus', retry);
            sayNotLoaded(tomSelect, retry);
        } else if (!this._listApplied) {
            this._listApplied = true;

            this._list.optgroups.forEach((optgroup) => {
                if (!tomSelect.optgroups[optgroup.value]) {
                    tomSelect.addOptionGroup(optgroup.value, optgroup);
                }
            });

            this._list.options.forEach((option) => {
                this._offered?.add(option.value);

                const kept = tomSelect.options[option.value];

                if (kept) {
                    tomSelect.updateOption(option.value, { ...option, $order: ++tomSelect.order, $id: kept.$id });
                } else {
                    tomSelect.addOption(option);
                }
            });
        }

        if (tomSelect.isOpen) {
            tomSelect.refreshOptions(false);
        }
    }

    disconnect() {
        this.element.removeEventListener('autocomplete:pre-connect', this._onPreConnect);
        this.element.removeEventListener('autocomplete:connect', this._onConnect);

        // A list request still running ends here; a reconnect starts a new one
        if (this._listRequest) {
            this._listGeneration++;
            this._listRequest.timers.forEach((timer) => clearTimeout(timer));
            this._listRequest.abort?.abort();
            this._listRequest = null;
            this._listPromise = null;
            this._loadingShown = false;
        }
    }

    _onPreConnect(event) {
        const options = event.detail.options;

        // The add form's list is here already: TomSelect starts with it, the page's own option in the list's place
        if (this._list !== null && this._listUrl !== '') {
            const listed = new Set(this._list.options.map((option) => option.value));
            const groups = new Set(this._list.optgroups.map((optgroup) => optgroup.value));

            options.options = [
                ...this._list.options,
                ...(options.options || []).filter((option) => !listed.has(option.value)),
            ];
            options.optgroups = [
                ...this._list.optgroups,
                ...(options.optgroups || []).filter((optgroup) => !groups.has(optgroup.value)),
            ];
            this._listApplied = true;
        }

        // ux-autocomplete forces 50 for <input>-based pickers; the whole set must be browsable
        options.maxOptions = null;

        options.render = options.render || {};
        options.render.optgroup_header = (data, escape) =>
            '<div class="optgroup-header d-flex align-items-center fw-semibold">'
            + (data.logo
                ? '<img alt="" class="rounded-1 me-2 competition-optgroup-logo" src="' + escape(data.logo) + '" loading="lazy" width="24" height="24">'
                : '')
            // One span: in the flex header a search highlight would split the name and swallow its spaces
            + '<span>' + escape(data.label) + '</span>'
            + '</div>';

        // Blur on select so the dropdown closes and the keyboard goes away on mobile
        options.onChange = () => {
            const tomSelect = event.target.tomselect;

            if (tomSelect) {
                tomSelect.blur();
            }
        };

        // One letter asks for no editions, so nothing is said about it
        sayNothingFoundInList(options, event.target, (query) => (this._listUrl === '' || this._list !== null)
            && (this.editionsUrlValue === '' || this._editionsAnswered === query));

        // The page's events, or the editions that are searched for
        const rows = { kind: 'event', whole: () => this._loadingShown };

        if (this.editionsUrlValue === '') {
            showWaitingRows(options, rows);

            return;
        }

        const url = this.editionsUrlValue;

        options.shouldLoad = (query) => query.trim().length >= 2;
        options.loadThrottle = 300;
        // The callback adds the options and their series' optgroups. Each fetched option remembers the words it was
        // fetched for: the server already chose and ranked it for them (whole-token matches first, then nearest to
        // today) - TomSelect's own scoring would drop "#160" or re-sort the answer
        options.load = (query, callback) => {
            const typed = query.trim();

            fetch(url + (url.includes('?') ? '&' : '?') + 'q=' + encodeURIComponent(typed), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            })
                .then((response) => (response.ok ? response.json() : null))
                .then((json) => {
                    const tomSelect = event.target.tomselect;

                    // An answer to words no longer typed (a slower, older request) is dropped
                    if (tomSelect && tomSelect.inputValue().trim() !== typed) {
                        callback([], []);

                        return;
                    }

                    const fetched = (json?.options || []).map((option) => ({ ...option, fetchedFor: typed }));

                    if (tomSelect) {
                        // The previous answer's editions go, so this one's are added - and ordered - as answered
                        this._forgetFetched(tomSelect);
                        // The chosen edition stays and is answered again - it belongs to this answer too (an edition
                        // the page offered keeps TomSelect's own scoring)
                        fetched.forEach((option) => {
                            const kept = tomSelect.options[option.value];

                            if (kept && kept.fetchedFor !== undefined) {
                                kept.fetchedFor = typed;
                            }
                        });
                    }

                    this._editionsAnswered = json ? typed : null;

                    if (json) {
                        callback(fetched, json.optgroups || []);
                    } else {
                        callback();
                    }
                })
                .catch(() => {
                    this._editionsAnswered = null;
                    callback();
                });
        };

        // Fetched editions keep the server's choice and order: one score for the current answer, nothing for an older one.
        // For one-time events and series TomSelect only says whether they match
        const scoreOffered = options.score;
        options.score = function (search) {
            const score = scoreOffered ? scoreOffered.call(this, search) : this.getScoreFunction(search);
            const typed = String(search).trim();

            return (item) => {
                if (item.fetchedFor === undefined) {
                    return score(item) > 0 ? OFFERED_SCORE : 0;
                }

                return item.fetchedFor === typed ? FETCHED_EDITION_SCORE : 0;
            };
        };

        showWaitingRows(options, rows);
    }

    _onConnect(event) {
        const tomSelect = event.detail.tomSelect;

        // Opened before the add form's list is here: grey rows instead of an empty list, until _applyList(); here
        // already (handed over in _onPreConnect()) or could not be had before TomSelect was there: settled now
        if (tomSelect && this._listUrl !== '') {
            if (this._listPromise) {
                this._startLoading(tomSelect);
            } else {
                this._applyList();
            }
        }

        if (!tomSelect || this.editionsUrlValue === '') {
            return;
        }

        // What the page offered: one-time events, series and an included edition (the current one) stay for good
        this._offered = new Set(Object.keys(tomSelect.options));
        const forgetFetched = () => this._forgetFetched(tomSelect);

        tomSelect.on('dropdown_close', forgetFetched);
        tomSelect.on('change', forgetFetched);
        tomSelect.on('type', (query) => {
            if (query.trim().length < 2 && forgetFetched() && tomSelect.isOpen) {
                tomSelect.refreshOptions(false);
            }
        });
    }

    /**
     * Removes every fetched edition except the chosen one; true when something went
     */
    _forgetFetched(tomSelect) {
        const offered = this._offered;

        if (!offered) {
            return false;
        }

        const selected = new Set(tomSelect.items);
        let removed = false;

        Object.keys(tomSelect.options).forEach((value) => {
            if (!offered.has(value) && !selected.has(value)) {
                tomSelect.removeOption(value, true);
                removed = true;
            }
        });

        // Typing the same words again must fetch again
        tomSelect.loadedSearches = {};

        if (removed) {
            this._editionsAnswered = null;
        }

        return removed;
    }
}
