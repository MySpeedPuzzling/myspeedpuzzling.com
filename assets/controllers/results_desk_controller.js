/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { officialResultsRequest, newClientId, isGone } from '../official_results_api.js';
import { OfficialResultsEvents } from '../official_results_events.js';
import { formatResultTime } from '../official_results_time.js';
import { formatDeskMoment } from '../official_results_desk_moment.js';
import { bindTimeEntry, formatTimeEntry, readTimeEntry } from '../time_entry.js';
import { rankEntries, rankParts } from '../official_results_ranking.js';
import { bestOfEachCountry, overallForRound, qualificationDiff, topN } from '../official_results_qualification.js';
import {
    PendingChanges,
    sameValue,
    openEditor as editorOpened,
    savedMeanwhile,
    keepMineInEditor,
    saveEditor as saveEditorValue,
} from '../official_results_pending_changes.js';
import { chooseTranslation } from '../translation_choice.js';
import { deskEntryFromQuery, deskRecordChips, deskTimeFromQuery, editorOutcome, editorRows, ownTimesLine, pickFormat, puzzleOptions, recordChips, recordText } from '../official_results_desk_puzzles.js';
import { plannedPuzzle, recordOrPlanned } from '../planned_puzzles.js';
import { heldRefs, missingAtPublish } from '../official_results_desk_publish.js';
import { convertTyped, MISSING, PLACED, piecesMode, typedPieces } from '../official_results_missing.js';
import { entryPieces, leagueTimes, looksMissing, shownCount } from '../official_results_desk_unfinished.js';
import { FIELD as MISSING_PIECES, missingOf, missingPiecesChange, parseMissingPieces, withMissing } from '../official_results_finished_missing.js';
import { FIELD as LINE_UP, LINE_UPS, asksLineUp, lineUpChange, lineUpKey, lineUpOf, lineUpWords, playedResult, withLineUp } from '../official_results_line_up.js';
import { tableLabels, tableText } from '../table_labels.js';
import { mostlyFilled, replacedEntries, replaceQuestion, ReplaceTexts } from '../official_results_replace.js';
import { openReplaceDialog } from '../replace_results_dialog.js';

const RESULT = 'result';
const TABLE = 'table_number';
const QUALIFIED = 'qualified';
// A `pick` round's per-puzzle record (competition toolkit A4) - saved with the result as one group (A rule 7)
const PUZZLES = 'puzzles';
// In extra time (docs/features/online-competitions/extra-time.md): a mark on a ranked result, only in a round with extra time
const EXTRA_TIME = 'extra_time';
const RETRY_SECONDS = [2, 5, 10, 20, 30];
const RESYNC_EVERY_MS = 60000;
// Names the publish question lists of those without a result
const PUBLISH_NAMES = 5;
const OWN_WRITE_WINDOW_MS = 5000;
const MAX_CHANGES_PER_REQUEST = 500;

/** A time or pieces placed - what an extra time mark may go with (RoundEntryResult::isRanked()) */
function rankedResult(result) {
    return Number.isInteger(result?.seconds) || Number.isInteger(result?.piecesPlaced);
}

/**
 * The results desk of one round (docs/features/competitions-management/results-desk.md): the ranked table with
 * inline edits of results, table numbers and qualified marks, the qualification helpers and publishing.
 *
 * Every write is a change set to `official_results_record` with the value the organiser saw when they started changing
 * the field as `from` (captured when an editor opens - a live update arriving while it is open is shown next to it,
 * never taken as the new `from`), so a value somebody else saved meanwhile comes back as a conflict (keep mine / take
 * theirs) instead of being overwritten. Unsaved changes live in PendingChanges and stay visibly unsaved until the server answered for
 * exactly that value - a lost connection, a login redirect or a refused change never look saved. One request at a
 * time, in order; offline and 5xx retry with backoff; signed out stops sending until the organiser signed in again.
 *
 * Other devices' saves arrive over the round's private Mercure topic, on the page's own stream with the token its
 * state carries (official_results_events.js: reopened, caught up and renewed with the state); the state is fetched
 * again on `official_results.refresh`, when the tab comes back, when the connection returns and once a minute while
 * shown - the last safety net.
 */
export default class extends Controller {
    static targets = [
        'tbody', 'tableColumn', 'syncPill', 'banner', 'conflictBar', 'counts', 'readiness', 'publication', 'search',
        'filter', 'emptyState', 'helperModal', 'helperBody', 'helperSummary', 'helperApply', 'publishModal',
        'publishModalTitle', 'publishModalBody', 'publishConfirm', 'publishEnter', 'revealMissed', 'divisionFilter', 'qualifiedColumn',
        'table', 'progress', 'publishButton', 'enterLink', 'advanceButton',
    ];

    static values = {
        state: Object,
        urls: Object,
        csrfToken: String,
        texts: Object,
        replaceTexts: Object,
        // Our own `time` icon (docs/design-system/icons.md), drawn by the server for the "In extra time" menu item
        extraTimeIcon: String,
        // The shared label "Extra time" (templates/_label.html.twig, kind extra_time), drawn by the server for a result's row
        extraTimeLabel: String,
        // "Solved offline" (kind offline), beside the name of whoever recorded the round before it
        offlineLabel: String,
        onlineTiming: Boolean,
        // Nobody goes on from this round (an online event without steps or a later round of its category - the page)
        nothingGoesOn: Boolean,
        countries: Object,
        locale: String,
    };

    connect() {
        // Typed times fill from the right, a clicked part is fixed on its own (toolkit/fast-time-entry.md)
        this.unbindTimeEntry = bindTimeEntry(this.element);
        this.pending = new PendingChanges();
        this.competition = this.stateValue.competition;
        this.round = this.stateValue.round;
        this.plannedPuzzles = this.stateValue.plannedPuzzles ?? {};
        // A league night: what a result that did not finish counts as in each league (LeagueUnfinishedTimes) - absent = none
        this.leagueUnfinished = this.stateValue.leagueUnfinished ?? [];
        // A league night of a league that penalises pieces missing from a finished puzzle (LeagueUnfinishedTimes)
        this.leaguePenalisedMissing = this.stateValue.leaguePenalisedMissing === true;
        // A league that does not count a night played with a substitute: its name after "With a substitute" (README "Who played")
        this.substituteNotCountedIn = this.stateValue.substituteNotCountedIn ?? [];
        this.entries = new Map();
        this.rows = new Map();
        this.editor = null;
        this.frozenOrder = null;
        this.transport = 'ok';
        this.flushing = false;
        this.retryIndex = 0;
        this.retryTimer = null;
        this.resyncing = null;
        this.resyncTimer = null;
        this.ownWrites = new Map();
        this.helper = null;
        this.publishAction = null;
        // "Also reveal the hidden puzzles now" of the publish dialog (competition toolkit G3): the list's hash, once loaded
        this.revealOffer = null;
        this.revealOfferRequest = 0;
        this.hiddenSince = null;
        // Counts every merge of newer entries - a state fetched meanwhile may be older than them (resync)
        this.generation = 0;
        // The division chip chosen (a round with divisions): 'all' | a division id | 'none' (entries without one)
        this.divisionFilter = 'all';
        // "Give a table number" of a row's ⋯ menu on a round where nobody has one yet: the column shows from then on
        this.tablesAsked = false;

        this.replaceEntries(this.stateValue.entries ?? []);
        // Replacing saved results (asksBeforeReplacing()): was the round mostly filled when the desk opened, asked since
        this.filledAtOpen = mostlyFilled({ total: this.entries.size, withResult: [...this.entries.values()].filter((entry) => (entry.result ?? null) !== null).length });
        this.replaceConfirmed = false;
        this.replaceDialog = null;

        this.onVisibility = this.onVisibility.bind(this);
        this.onOnline = this.onOnline.bind(this);
        this.onBeforeUnload = this.onBeforeUnload.bind(this);
        this.onBeforeVisit = this.onBeforeVisit.bind(this);
        this.onUnsavedMarks = this.onUnsavedMarks.bind(this);

        this.events = new OfficialResultsEvents({
            subscription: this.stateValue.mercure ?? null,
            onMessage: (data) => this.onMercure({ detail: data }),
            refresh: () => this.resync(),
        });
        document.addEventListener('official-results:unsaved-marks', this.onUnsavedMarks);
        document.addEventListener('visibilitychange', this.onVisibility);
        document.addEventListener('turbo:before-visit', this.onBeforeVisit);
        window.addEventListener('online', this.onOnline);
        window.addEventListener('beforeunload', this.onBeforeUnload);

        this.resyncInterval = setInterval(() => {
            if (document.visibilityState === 'visible') {
                this.resync();
            }
        }, RESYNC_EVERY_MS);

        this.render();
        this.openLinkedEntry();
        this.events.start();
    }

    /**
     * `?entry=<ref>` (the participants sheet's "Edit on the results desk", competition toolkit v2 C5): that entry's
     * editor opens once the state is there - the per-puzzle editor on a `pick` round. An invalid or unknown ref, or a row
     * a search restored by the browser hides, is ignored.
     */
    openLinkedEntry() {
        const ref = deskEntryFromQuery(window.location.search);

        if (ref === null || !this.entries.has(ref) || !this.rows.has(ref)) {
            return;
        }

        this.openEditor(ref, RESULT);
        this.fillLinkedTime(deskTimeFromQuery(window.location.search));
        this.rows.get(ref)?.scrollIntoView({ block: 'center' });
    }

    /**
     * `&time=H:MM:SS` beside `?entry=` ("Use this time" on a puzzler's message to the hosts, venue-parts.md §2): the open
     * total editor gets the time typed in - nothing is saved until the organiser does. The per-puzzle editor is left alone.
     */
    fillLinkedTime(seconds) {
        const form = this.editorForm();

        if (seconds === null || form === null || form.dataset.editor !== 'result') {
            return;
        }

        const mode = form.querySelector('[data-editor-mode]');
        const input = form.querySelector('[data-editor-input]');

        if (mode === null || input === null) {
            return;
        }

        mode.value = 'time';
        input.value = formatTimeEntry(seconds);
        this.editorPreview();
        input.focus();
    }

    disconnect() {
        this.replaceDialog?.close();
        this.unbindTimeEntry?.();
        this.events.close();
        document.removeEventListener('official-results:unsaved-marks', this.onUnsavedMarks);
        document.removeEventListener('visibilitychange', this.onVisibility);
        document.removeEventListener('turbo:before-visit', this.onBeforeVisit);
        window.removeEventListener('online', this.onOnline);
        window.removeEventListener('beforeunload', this.onBeforeUnload);
        clearInterval(this.resyncInterval);
        clearTimeout(this.retryTimer);
        clearTimeout(this.resyncTimer);
        this.modal(this.helperModalTarget)?.hide();
        this.modal(this.publishModalTarget)?.hide();
    }

    // ---------------------------------------------------------------- texts

    t(key, params = {}) {
        let text = this.textsValue[key];

        if (typeof text !== 'string') {
            return key;
        }

        for (const [name, value] of Object.entries(params)) {
            text = text.replaceAll(`%${name}%`, String(value));
        }

        return text;
    }

    tc(key, count, params = {}) {
        const message = this.textsValue[key];
        let text = message && typeof message === 'object'
            ? chooseTranslation(message.message, count, message.locale)
            : null;

        if (text === null) {
            text = typeof message === 'string' ? message : String(count);
        }

        for (const [name, value] of Object.entries({ count, ...params })) {
            text = text.replaceAll(`%${name}%`, String(value));
        }

        return text;
    }

    // ---------------------------------------------------------------- state

    replaceEntries(list) {
        this.entries = new Map(list.map((entry) => [entry.ref, entry]));

        for (const cell of this.pending.list()) {
            if (!this.entries.has(cell.ref)) {
                this.pending.discard(cell.ref, cell.field);
            }
        }
    }

    mergeEntries(list, fromLiveUpdate) {
        const now = Date.now();
        let suspicious = false;

        for (const incoming of list ?? []) {
            const current = this.entries.get(incoming.ref);
            let merged = incoming;

            // An answer or an update that arrives late must not undo a newer result
            if (current !== undefined && current.enteredAt && incoming.enteredAt && Date.parse(incoming.enteredAt) < Date.parse(current.enteredAt)) {
                merged = { ...incoming, result: current.result, inExtraTime: current.inExtraTime === true, solvedOfflineAt: current.solvedOfflineAt, enteredAt: current.enteredAt, enteredBy: current.enteredBy, enteredAutomatically: current.enteredAutomatically === true, ...('puzzles' in current ? { puzzles: current.puzzles } : {}) };
            }

            if (current !== undefined && fromLiveUpdate) {
                const ownWrite = this.ownWrites.get(incoming.ref);
                if (ownWrite !== undefined && now - ownWrite < OWN_WRITE_WINDOW_MS && !sameValue(this.fields(current), this.fields(incoming))) {
                    suspicious = true;
                }
            }

            this.entries.set(incoming.ref, merged);
        }

        this.generation++;

        if (suspicious) {
            // Our own answer and a live update disagree about an entry we just saved - ask the server once more
            clearTimeout(this.resyncTimer);
            this.resyncTimer = setTimeout(() => this.resync(), 1500);
        }
    }

    fields(entry) {
        return 'puzzles' in entry ? [entry.result, entry.tableNumber, entry.qualified, entry.puzzles] : [entry.result, entry.tableNumber, entry.qualified];
    }

    /** The round's `puzzleFormat` when it is a `pick` round (each entrant solves K of its N puzzles), else null. */
    pickFormat() {
        return pickFormat(this.round);
    }

    /**
     * A round with online timing whose clock is over: the control room takes no more times, whoever has none did not finish -
     * the same rule as the page's (`online_over`)
     */
    nobodyEntersTheRest() {
        const { status, startedAt } = this.round.stopwatch ?? {};
        const limit = this.round.minutesLimit;

        return this.onlineTimingValue && (status === 'stopped'
            || (typeof startedAt === 'string' && Number.isFinite(limit) && Date.parse(startedAt) + limit * 60_000 <= Date.now()));
    }

    updateRound(overview) {
        if (overview && overview.id === this.round.id) {
            // The JSON endpoints answer the overview only - keep what the page knows on top (colours, public URL)
            const round = { ...this.round, ...overview };

            // Keys the overview carries only while they apply - gone = not any more: a missed stopwatch reveal
            // (competition toolkit G3), the round's divisions (shared-puzzles-and-divisions.md D2)
            for (const key of ['stopwatchRevealMissed', 'divisions', 'leagueNight', 'extraMinutes']) {
                if (!(key in overview)) {
                    delete round[key];
                }
            }

            this.round = round;
        }
    }

    serverValue(entry, field) {
        if (field === RESULT) {
            return entry.result ?? null;
        }

        if (field === TABLE) {
            return entry.tableNumber ?? null;
        }

        if (field === PUZZLES) {
            return entry.puzzles ?? null;
        }

        if (field === LINE_UP) {
            return entry.lineUp ?? null;
        }

        if (field === MISSING_PIECES) {
            return entry.missingPieces ?? null;
        }

        if (field === EXTRA_TIME) {
            return entry.inExtraTime === true;
        }

        return entry.qualified === true;
    }

    shown(entry, field) {
        return this.pending.value(entry.ref, field, this.serverValue(entry, field));
    }

    usesTableNumbers() {
        return !this.competition.isOnline && !this.round.tableNumbersOff;
    }

    /** The divisions the round uses (shared-puzzles-and-divisions.md D2) - [] for a round without them. */
    divisions() {
        return Array.isArray(this.round.divisions) ? this.round.divisions : [];
    }

    // Only on a page that had divisions when it loaded - divisions added later show after a reload
    usesDivisions() {
        return this.hasDivisionFilterTarget && this.divisions().length > 0;
    }

    rankedEntries() {
        return rankEntries([...this.entries.values()].map((entry) => ({
            ...entry,
            result: this.shown(entry, RESULT),
            tableNumber: this.shown(entry, TABLE),
            qualified: this.shown(entry, QUALIFIED),
            // The ranking puts it after the others of its kind (official_results_ranking.js)
            inExtraTime: this.shown(entry, EXTRA_TIME) === true,
        })));
    }

    // ---------------------------------------------------------------- rendering

    render() {
        this.renderTable();
        this.renderEditorMeanwhile();
        this.renderCounts();
        this.renderSync();
        this.renderPublication();
        this.renderRevealMissed();
    }

    visibleEntries() {
        let ranked = this.rankedEntries();

        if (this.editor !== null && this.frozenOrder !== null) {
            const position = new Map(this.frozenOrder.map((ref, index) => [ref, index]));
            ranked = [...ranked].sort((a, b) => (position.get(a.ref) ?? Infinity) - (position.get(b.ref) ?? Infinity));
        }

        const query = this.hasSearchTarget ? normalise(this.searchTarget.value) : '';
        const filter = this.hasFilterTarget ? this.filterTarget.value : 'all';

        return ranked.filter((entry) => {
            if (this.editor !== null && this.editor.ref === entry.ref) {
                return true;
            }

            return this.matchesFilter(entry, filter) && this.matchesDivision(entry) && this.matchesSearch(entry, query);
        });
    }

    matchesDivision(entry) {
        if (!this.usesDivisions() || this.divisionFilter === 'all') {
            return true;
        }

        const id = entry.division?.id ?? null;

        return this.divisionFilter === 'none' ? id === null : id === this.divisionFilter;
    }

    matchesFilter(entry, filter) {
        switch (filter) {
            case 'no_result':
                return entry.result === null;
            case 'qualified':
                return entry.qualified === true;
            case 'not_saved':
                return [RESULT, TABLE, QUALIFIED, PUZZLES, EXTRA_TIME].some((field) => this.pending.get(entry.ref, field) !== null);
            default:
                return true;
        }
    }

    /**
     * The round's table labels (table-labels-and-plates.md) as a lookup, null on a round with plain numbers.
     */
    tableLabels() {
        const list = this.round?.tableLabels ?? null;

        if (this.tableLabelsList !== list) {
            this.tableLabelsList = list;
            this.tableLabelsLookup = tableLabels(list);
        }

        return this.tableLabelsLookup ?? null;
    }

    tableName(number) {
        return tableText(this.tableLabels(), number);
    }

    matchesSearch(entry, query) {
        if (query === '') {
            return true;
        }

        if (/^\d+$/.test(query) && String(entry.tableNumber ?? '') === query) {
            return true;
        }

        // A round with table labels: the label typed ("a1 l" finds A1 L)
        const labels = this.tableLabels();

        if (labels !== null && Number.isInteger(entry.tableNumber) && labels.numberOf(query) === entry.tableNumber) {
            return true;
        }

        const haystack = [
            entry.displayName,
            entry.name,
            entry.playerCode ? `#${entry.playerCode}` : '',
            entry.playerName,
            ...(entry.members ?? []).flatMap((member) => [member.name, member.playerCode ? `#${member.playerCode}` : '', member.playerName]),
        ].map(normalise).join(' ');

        return haystack.includes(query);
    }

    renderTable() {
        const usesTables = this.usesTableNumbers();
        this.tableColumnTargets.forEach((column) => { column.hidden = !usesTables; });
        this.renderColumns();
        this.renderDivisionFilter();
        this.renderQualifiedColumn();

        const visible = this.visibleEntries();
        const visibleRefs = new Set(visible.map((entry) => entry.ref));
        const focusKey = this.focusedKey();
        const tbody = this.tbodyTarget;

        for (const [ref, row] of this.rows) {
            if (!visibleRefs.has(ref)) {
                row.remove();
                this.rows.delete(ref);
            }
        }

        let previous = null;
        for (const entry of visible) {
            let row = this.rows.get(entry.ref);

            if (row === undefined) {
                row = document.createElement('tr');
                row.dataset.ref = entry.ref;
                this.rows.set(entry.ref, row);
            }

            if (this.editor === null || this.editor.ref !== entry.ref || row.dataset.editing !== 'true') {
                const html = this.rowHtml(entry, usesTables);

                if (row.dataset.html !== html) {
                    row.innerHTML = html;
                    row.dataset.html = html;
                }
            }

            row.classList.toggle('is-marked', entry.qualified === true);

            const expected = previous === null ? tbody.firstElementChild : previous.nextElementSibling;
            if (expected !== row) {
                tbody.insertBefore(row, expected);
            }

            previous = row;
        }

        if (this.hasEmptyStateTarget) {
            this.emptyStateTarget.hidden = visible.length > 0;
            this.emptyStateTarget.textContent = this.entries.size === 0 ? this.t('empty_round') : this.t('empty_filter');
        }

        this.restoreFocus(focusKey);
    }

    focusedKey() {
        const active = document.activeElement;

        if (!active || !this.tbodyTarget.contains(active)) {
            return null;
        }

        return active.closest('[data-focus-key]')?.dataset.focusKey ?? null;
    }

    restoreFocus(key) {
        if (key === null) {
            return;
        }

        const active = document.activeElement;
        if (active && this.tbodyTarget.contains(active)) {
            return;
        }

        const target = [...this.tbodyTarget.querySelectorAll('[data-focus-key]')].find((element) => element.dataset.focusKey === key);
        target?.focus({ preventScroll: true });
    }

    rowHtml(entry, usesTables) {
        const ref = escapeHtml(entry.ref);
        const name = entry.displayName ?? '';
        const cells = [];

        cells.push(`<td class="is-rank">${this.rankHtml(entry)}</td>`);

        // Under the name - the rank says it in short; a column of its own would leave the names no room
        const division = this.usesDivisions() && entry.division ? `<div class="results-desk-division"><span class="mng-pill">${escapeHtml(entry.division.name)}</span></div>` : '';

        if (usesTables) {
            cells.push(`<td class="is-table">
                <button type="button" class="btn btn-sm btn-link text-reset text-decoration-none results-desk-cell" data-action="results-desk#editTable" data-ref="${ref}" data-focus-key="table:${ref}" aria-label="${escapeHtml(this.t('edit_table_label', { name }))}"><span class="results-desk-edit"><span class="results-desk-phone">${escapeHtml(this.t('table_label'))}\u00a0</span>${entry.tableNumber !== null && entry.tableNumber !== undefined ? escapeHtml(this.tableName(entry.tableNumber)) : '—'}</span></button>
                ${this.cellState(entry, TABLE)}
            </td>`);
        }

        cells.push(`<td class="is-entrant">${this.entrantHtml(entry)}${division}</td>`);
        // "Entered" is a column from 992 px - below it, it stands under the result (real events L1)
        const offline = this.solvedOffline(entry);
        const entered = offline ? '' : this.enteredHtml(this.entries.get(entry.ref));
        cells.push(`<td class="is-result">
            <button type="button" class="btn btn-sm btn-link text-reset text-decoration-none text-nowrap results-desk-cell results-desk-result" data-action="results-desk#editResult" data-ref="${ref}" data-focus-key="result:${ref}" aria-label="${escapeHtml(this.t('edit_result_label', { name }))}"><span class="results-desk-edit${entry.result === null ? ' is-empty' : ''}">${entry.result === null ? escapeHtml(this.t('add_result')) : this.formatResultHtml(entry.result, this.shown(entry, MISSING_PIECES), this.entryPieces(entry))}</span>${this.extraTimeHtml(entry)}</button>
            ${this.leagueSavedHtml(entry)}
            ${this.recordHtml(entry)}
            ${this.lineUpRowHtml(entry)}
            ${this.cellState(entry, RESULT)}
            ${this.pickFormat() !== null ? this.cellState(entry, PUZZLES) : ''}
            ${this.pending.get(entry.ref, MISSING_PIECES) !== null ? this.cellState(entry, MISSING_PIECES) : ''}
            ${this.pending.get(entry.ref, EXTRA_TIME) !== null ? this.cellState(entry, EXTRA_TIME) : ''}
            ${entered !== '' ? `<div class="results-desk-entered">${entered}</div>` : ''}
        </td>`);
        cells.push(`<td class="is-entered">${offline ? this.offlineHtml(entry) : entered}</td>`);
        cells.push(`<td class="is-qualified" data-qualified-cell${this.showsQualified() ? '' : ' hidden'}>
            <label class="results-desk-check">
                <span class="results-desk-phone">${escapeHtml(this.t('qualified_yes'))}</span>
                <input type="checkbox" class="form-check-input m-0" data-action="change->results-desk#toggleQualified" data-ref="${ref}" data-focus-key="qualified:${ref}" ${entry.qualified ? 'checked' : ''} aria-label="${escapeHtml(this.t('qualified_label', { name }))}">
            </label>
            ${this.cellState(entry, QUALIFIED)}
        </td>`);
        cells.push(`<td class="is-menu">${this.rowMenuHtml(entry, usesTables, name)}</td>`);

        return cells.join('');
    }

    /**
     * The rank - in a round with divisions the one within the entry's division first, the overall one after it
     * ("Dev 1 · 3 overall"), written like in the participants sheet (rankParts()).
     */
    rankHtml(entry) {
        const parts = rankParts(this.usesDivisions() ? { ...entry, division: entry.division ?? null } : { rank: entry.rank });

        if (parts === null) {
            return entry.result?.didNotStart ? '<span class="text-body-secondary">–</span>' : '';
        }

        const main = parts.main === null ? '' : (parts.overall === null ? parts.main : `<span data-division-rank title="${escapeHtml(this.t('division_rank', { division: entry.division.name, rank: entry.divisionRank }))}">${escapeHtml(parts.main)}</span>`);

        if (parts.overall === null) {
            return main;
        }

        return `${main}<span class="small fw-normal text-body-secondary" data-overall-rank>${main === '' ? '' : '<span class="d-none d-lg-inline"> · </span><br class="d-lg-none">'}${escapeHtml(this.t('rank_overall', { rank: parts.overall }))}</span>`;
    }

    /**
     * What is done once in a while with one entry: correcting its result, its first table number (a round where nobody has
     * one shows no Table column), taking it out.
     */
    rowMenuHtml(entry, usesTables, name) {
        const items = [
            this.serverValue(this.entries.get(entry.ref) ?? entry, RESULT) !== null ? `<button type="button" class="mng-menu-item" data-action="results-desk#editResult" data-ref="${escapeHtml(entry.ref)}" data-results-desk-correct><i class="bi bi-pencil" aria-hidden="true"></i>${escapeHtml(this.t('correct_result'))}</button>` : '',
            this.extraTimeMenuHtml(entry),
            usesTables && !this.showsTables() ? `<button type="button" class="mng-menu-item" data-action="results-desk#giveTable" data-ref="${escapeHtml(entry.ref)}"><i class="bi bi-123" aria-hidden="true"></i>${escapeHtml(this.t('give_table'))}</button>` : '',
            this.takeOutHtml(entry),
        ].filter((item) => item !== '');

        if (items.length === 0) {
            return '';
        }

        const label = escapeHtml(this.t('row_menu', { name }));

        return `<details class="mng-menu" data-controller="organizer-menu">
            <summary aria-label="${label}" title="${label}" data-focus-key="menu:${escapeHtml(entry.ref)}"><i class="bi bi-three-dots" aria-hidden="true"></i></summary>
            <ul class="mng-menu-list">${items.map((item) => `<li>${item}</li>`).join('')}</ul>
        </details>`;
    }

    showsTables() {
        return this.usesTableNumbers() && (this.tablesAsked || [...this.entries.values()].some((entry) => Number.isInteger(this.shown(entry, TABLE))));
    }

    /** A column nobody has anything in is left out (_results-desk.scss) - its cells stay in every row, an edited one too. */
    renderColumns() {
        if (!this.hasTableTarget) {
            return;
        }

        const entries = [...this.entries.values()];
        this.tableTarget.classList.toggle('no-tables', !this.showsTables());
        this.tableTarget.classList.toggle('no-divisions', !this.usesDivisions() || !entries.some((entry) => entry.division));
        this.tableTarget.classList.toggle('no-entered', !entries.some((entry) => entry.enteredAt));
    }

    giveTable(event) {
        this.tablesAsked = true;
        this.renderTable();
        this.openEditor(event.currentTarget.dataset.ref, TABLE);
    }

    /**
     * "Qualified" has something to say: always, but on a night of a league (`leagueNight` - nobody advances from it) or a
     * round nobody goes on from (`nothingGoesOn`: an online event without steps or a later round of its category) only
     * once somebody is marked - a mark, saved or not, is never hidden. The helpers ("Mark top N") stay the way in.
     */
    showsQualified() {
        return (this.round.leagueNight !== true && this.nothingGoesOnValue !== true) || [...this.entries.values()].some((entry) => entry.qualified === true || this.shown(entry, QUALIFIED) === true);
    }

    renderQualifiedColumn() {
        const shows = this.showsQualified();

        if (this.hasQualifiedColumnTarget) {
            this.qualifiedColumnTarget.hidden = !shows;
        }

        const option = this.hasFilterTarget ? this.filterTarget.querySelector('option[value="qualified"]') : null;

        if (option !== null) {
            option.hidden = !shows;
            option.disabled = !shows;

            if (!shows && this.filterTarget.value === 'qualified') {
                this.filterTarget.value = 'all';
            }
        }
    }

    /**
     * The division chips (All / each division / No division) - only for a round with divisions; a chip of a division
     * the round no longer uses falls back to All.
     */
    renderDivisionFilter() {
        if (!this.hasDivisionFilterTarget) {
            return;
        }

        const divisions = this.divisions();

        if (this.divisionFilter !== 'all' && this.divisionFilter !== 'none' && !divisions.some((division) => division.id === this.divisionFilter)) {
            this.divisionFilter = 'all';
        }

        this.divisionFilterTarget.hidden = divisions.length === 0;

        const chips = [
            { value: 'all', label: this.t('division_all') },
            ...divisions.map((division) => ({ value: division.id, label: division.name })),
            { value: 'none', label: this.t('division_none') },
        ];
        const html = chips.map((chip) => {
            const active = chip.value === this.divisionFilter;

            return `<button type="button" class="mng-chip" data-action="results-desk#chooseDivision" data-division="${escapeHtml(chip.value)}" aria-pressed="${active ? 'true' : 'false'}">${escapeHtml(chip.label)}</button>`;
        }).join('');
        const row = `<div class="mng-chips">${html}</div>`;

        if (this.divisionFilterTarget.dataset.html !== row) {
            this.divisionFilterTarget.innerHTML = row;
            this.divisionFilterTarget.dataset.html = row;
        }
    }

    chooseDivision(event) {
        this.divisionFilter = event.currentTarget.dataset.division ?? 'all';
        this.renderTable();
    }

    entrantHtml(entry) {
        // A named pair/team lists its members with their flags - no second set before its name (spws-demo-ux-leftovers.md §7)
        const membersFlagged = entry.kind !== 'person' && entry.name !== null && (entry.members ?? []).length > 0;
        const flags = membersFlagged ? '' : this.flagsHtml(entry.countries ?? []);
        const offline = this.solvedOffline(entry);
        const lines = [`<div class="results-desk-name">${flags !== '' ? `${flags} ` : ''}${escapeHtml(entry.displayName ?? '')}${offline ? ` ${this.offlineLabelValue}` : ''}</div>`];

        if (entry.kind === 'person') {
            if (entry.playerCode) {
                const playerName = entry.playerName && entry.playerName !== entry.name ? ` ${escapeHtml(entry.playerName)}` : '';
                lines.push(`<div class="results-desk-people">#${escapeHtml(String(entry.playerCode).toUpperCase())}${playerName}</div>`);
            }
        } else if (entry.name !== null && (entry.members ?? []).length > 0) {
            const members = entry.members.map((member) => `${this.flagsHtml(member.country ? [member.country] : [])} ${escapeHtml(member.name)}${member.playerCode ? ` <span class="results-desk-code">#${escapeHtml(String(member.playerCode).toUpperCase())}</span>` : ''}`);
            lines.push(`<div class="results-desk-people">${members.join(', ')}</div>`);
        }

        if (this.round?.category === 'duo' && (entry.members ?? []).length === 1) {
            lines.push(`<div class="results-desk-partner">${escapeHtml(this.t('partner_missing'))}</div>`);
        }

        if (offline) {
            // Where the column "Entered" has no room
            const checked = entry.enteredBy?.name ?? '';
            const day = this.formatDay(entry.solvedOfflineAt);
            lines.push(`<div class="results-desk-offline">${escapeHtml(checked === '' ? this.t('offline_solved', { date: day }) : this.t('offline_line', { date: day, name: checked }))}</div>`);
        }

        return lines.join('');
    }

    /** Recorded with a camera before the round and checked by a host (venue-parts.md §7) - as long as its result stands */
    solvedOffline(entry) {
        return typeof entry.solvedOfflineAt === 'string' && rankedResult(this.shown(entry, RESULT));
    }

    /** "Entered" of a solve recorded offline: its day and who checked it - the moment it came in says nothing */
    offlineHtml(entry) {
        const checked = entry.enteredBy?.name ?? '';

        return `${escapeHtml(this.t('offline_solved', { date: this.formatDay(entry.solvedOfflineAt) }))}${checked === '' ? '' : `<small>${escapeHtml(this.t('offline_checked', { name: checked }))}</small>`}`;
    }

    /**
     * "Take out of this round" - only for an entry without a result or a qualified mark (saved or on its way): a
     * mistaken advance, the wrong group. Official data is never removed this way (the server refuses it too).
     */
    takeOutHtml(entry) {
        const server = this.entries.get(entry.ref);

        if (!server || server.result !== null || server.qualified === true || [RESULT, QUALIFIED, PUZZLES].some((field) => this.pending.get(entry.ref, field) !== null)) {
            // Said why, or an organiser looks for it exactly here and finds nothing
            return `<span class="mng-menu-item is-off" aria-disabled="true"><i class="bi bi-box-arrow-left" aria-hidden="true"></i><span>${escapeHtml(this.t('take_out'))}<small>${escapeHtml(this.t('take_out_off'))}</small></span></span>`;
        }

        return `<button type="button" class="mng-menu-item mng-menu-item--danger results-desk-take-out" data-action="results-desk#takeOut" data-ref="${escapeHtml(entry.ref)}" data-focus-key="take-out:${escapeHtml(entry.ref)}">
            <i class="bi bi-box-arrow-left" aria-hidden="true"></i>${escapeHtml(this.t('take_out'))}
        </button>`;
    }

    flagsHtml(countries) {
        return countries
            .filter((country) => /^[a-z]{2}$/.test(country))
            .map((country) => {
                const label = escapeHtml(this.countriesValue[country] ?? country.toUpperCase());

                return `<span class="fi fi-${country} shadow-custom" role="img" aria-label="${label}" title="${label}"></span>`;
            })
            .join(' ');
    }

    enteredHtml(entry) {
        if (!entry || !entry.enteredAt) {
            return '';
        }

        // A result online timing recorded by itself (the puzzler's own tap) - nobody at the desk entered it
        const who = entry.enteredAutomatically ? this.t('entered_automatically') : (entry.enteredBy?.name ?? '');

        // No result and nobody's write: an automatic result taken back by its puzzler ("Keep puzzling", venue.md §4) -
        // the moment it went says nothing on the desk
        if ((entry.result ?? null) === null && who === '') {
            return '';
        }
        const when = this.formatTime(entry.enteredAt).replace(/ /g, '\u00a0');

        return escapeHtml(who !== '' ? this.t('entered_by', { name: who, time: when }) : when);
    }

    cellState(entry, field) {
        const cell = this.pending.get(entry.ref, field);

        if (cell === null) {
            return '';
        }

        // The group's other cell already says what happened (both were refused together) - one line, not two
        if (cell.status === 'error' && cell.reason === 'group_refused') {
            const partner = this.pending.get(entry.ref, field === PUZZLES ? RESULT : PUZZLES);

            if (partner !== null && (partner.status === 'error' || partner.status === 'conflict') && partner.reason !== 'group_refused') {
                return '';
            }
        }

        // Both of a group in conflict: one line - the result's, naming the record saved meanwhile too
        if (field === PUZZLES && cell.status === 'conflict' && this.pending.get(entry.ref, RESULT)?.status === 'conflict') {
            return '';
        }

        // One spinner per result cell - the record travels with the result
        if (field === PUZZLES && this.pending.get(entry.ref, RESULT) !== null && (cell.status === 'sending' || cell.status === 'queued')) {
            return '';
        }

        const ref = escapeHtml(entry.ref);
        const fieldAttr = escapeHtml(field);

        if (cell.status === 'sending' || (cell.status === 'queued' && this.transport === 'ok')) {
            return `<span class="spinner-border spinner-border-sm text-secondary align-middle ms-1" role="status"><span class="visually-hidden">${escapeHtml(this.t('status_saving'))}</span></span>`;
        }

        if (cell.status === 'queued') {
            const key = this.transport === 'auth' ? 'status_sign_in' : (this.transport === 'forbidden' ? 'status_forbidden' : 'status_waiting');

            return `<i class="bi bi-cloud-slash text-warning ms-1 align-middle" role="img" aria-label="${escapeHtml(this.t(key))}" title="${escapeHtml(this.t(key))}"></i>`;
        }

        if (cell.status === 'error' && field === TABLE && cell.reason === 'table_number_taken') {
            const holder = this.tableHolder(cell.to, entry.ref);

            if (holder !== null) {
                return `<div class="small text-danger mt-1" role="alert">
                    <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>${escapeHtml(this.t('table_taken_by', { number: this.tableName(cell.to), name: holder.displayName ?? '' }))}
                    <span class="d-inline-flex gap-1 ms-1">
                        <button type="button" class="btn btn-sm btn-outline-primary py-0" data-action="results-desk#swapTables" data-ref="${ref}" data-holder="${escapeHtml(holder.ref)}">${escapeHtml(this.t('swap_tables'))}</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary py-0" data-action="results-desk#discardCell" data-ref="${ref}" data-field="${fieldAttr}">${escapeHtml(this.t('discard'))}</button>
                    </span>
                </div>`;
            }
        }

        if (cell.status === 'error') {
            return `<div class="small text-danger mt-1" role="alert">
                <i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>${escapeHtml(this.t('status_not_saved'))}${cell.message ? `: ${escapeHtml(cell.message)}` : ''}
                <span class="d-inline-flex gap-1 ms-1">
                    <button type="button" class="btn btn-sm btn-outline-secondary py-0" data-action="results-desk#retryCell" data-ref="${ref}" data-field="${fieldAttr}">${escapeHtml(this.t('retry'))}</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary py-0" data-action="results-desk#discardCell" data-ref="${ref}" data-field="${fieldAttr}">${escapeHtml(this.t('discard'))}</button>
                </span>
            </div>`;
        }

        // Conflict: somebody else saved another value meanwhile
        let theirs = this.formatField(field, cell.conflict?.current ?? null);
        const record = field === RESULT ? this.pending.get(entry.ref, PUZZLES) : null;

        if (record !== null && record.status === 'conflict') {
            theirs = `${theirs} (${this.formatField(PUZZLES, record.conflict?.current ?? null)})`;
        }

        const who = cell.conflict?.enteredBy?.name;
        const text = who ? this.t('conflict_by', { name: who, value: theirs }) : this.t('conflict', { value: theirs });

        return `<div class="small text-danger mt-1" role="alert">
            <i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(text)}
            <span class="d-inline-flex gap-1 ms-1">
                <button type="button" class="btn btn-sm btn-outline-danger py-0" data-action="results-desk#keepMine" data-ref="${ref}" data-field="${fieldAttr}">${escapeHtml(this.t('keep_mine'))}</button>
                <button type="button" class="btn btn-sm btn-outline-secondary py-0" data-action="results-desk#takeTheirs" data-ref="${ref}" data-field="${fieldAttr}">${escapeHtml(this.t('take_theirs'))}</button>
            </span>
        </div>`;
    }

    formatField(field, value) {
        if (field === RESULT) {
            return value === null ? this.t('no_result') : this.formatResult(value);
        }

        if (field === TABLE) {
            return value === null ? this.t('no_table') : this.tableName(value);
        }

        if (field === PUZZLES) {
            const text = recordText(this.pickFormat(), value, { pieces: this.t('pieces_placed') });

            return text === '' ? this.t('puzzles_no_record') : text;
        }

        if (field === MISSING_PIECES) {
            return missingOf(value) === null ? this.t('missing_none') : this.tc('missing_pieces', value);
        }

        if (field === LINE_UP) {
            return this.lineUpText(value);
        }

        if (field === EXTRA_TIME) {
            return value ? this.t('extra_time_tag') : this.t('extra_time_none');
        }

        return value ? this.t('qualified_yes') : this.t('qualified_no');
    }

    /**
     * @param {number|null|undefined} pieces the pieces an unfinished result is counted against (entryPieces()) -
     *     undefined = the round's one puzzle
     */
    formatResult(result, missing = null, pieces = undefined) {
        if (result === null || result === undefined) {
            return '';
        }

        if (Number.isInteger(result.seconds)) {
            // Finished with pieces missing (competition toolkit T6): "1:23:45 · 1 piece missing"
            return withMissing(formatResultTime(result.seconds), result, missing, (count) => this.tc('missing_pieces', count));
        }

        if (Number.isInteger(result.piecesPlaced)) {
            const of = pieces === undefined ? (this.round.piecesCount ?? null) : pieces;

            // Did not finish, read both ways (results-desk.md "Didn't finish"): "457 of 500 pieces · 43 missing"
            return Number.isInteger(of) && result.piecesPlaced < of
                ? `${this.t('unfinished_of', { placed: result.piecesPlaced, pieces: of })} · ${this.t('unfinished_missing', { missing: of - result.piecesPlaced })}`
                : this.t('pieces_placed', { placed: result.piecesPlaced });
        }

        return result.didNotStart ? this.t('did_not_start') : '';
    }

    /**
     * formatResult() for the row: "457 of 500 pieces · 43 missing" with the dot in a span of its own - a narrow row puts
     * "43 missing" on its own line without the dot (_results-desk.scss)
     */
    formatResultHtml(result, missing, pieces) {
        const text = this.formatResult(result, missing, pieces);
        const of = Number.isInteger(result?.piecesPlaced) && Number.isInteger(pieces) && result.piecesPlaced < pieces ? this.t('unfinished_of', { placed: result.piecesPlaced, pieces }) : null;

        if (of === null || !text.startsWith(`${of} · `)) {
            return escapeHtml(text);
        }

        return `${escapeHtml(of)}<span class="results-desk-result-dot"> · </span><span class="results-desk-result-missing">${escapeHtml(text.slice(of.length + 3))}</span>`;
    }

    /**
     * A finished time's "pieces missing" box only where they cost a penalty - a standing's rule (the round's
     * `penalisedMissing`) or a league's
     */
    get penalisedMissing() {
        return this.round.penalisedMissing === true || this.leaguePenalisedMissing === true;
    }

    /** The pieces an entry's unfinished result is counted against - null when not known exactly (entryPieces()) */
    entryPieces(entry) {
        return entryPieces(this.pickFormat(), this.round.piecesCount ?? null, this.shown(entry, PUZZLES));
    }

    /**
     * A league night: "counts as 1:37:10 in the league" for `missing` pieces missing - one line per league when the
     * night is in several (each named); '' when no league gives a result that did not finish a time of its own
     */
    leagueLine(missing) {
        const times = leagueTimes(this.leagueUnfinished, missing);

        if (times.length === 1) {
            return this.t('league_counts', { time: formatResultTime(times[0].seconds) });
        }

        return times.map((one) => this.t('league_counts_in', { time: formatResultTime(one.seconds), league: one.name })).join(' · ');
    }

    /** Under a saved result that did not finish: what it counts as in the league */
    leagueSavedHtml(entry) {
        const result = this.shown(entry, RESULT);
        const pieces = this.entryPieces(entry);

        if (!Number.isInteger(result?.piecesPlaced) || !Number.isInteger(pieces) || result.piecesPlaced >= pieces) {
            return '';
        }

        const line = this.leagueLine(pieces - result.piecesPlaced);

        return line === '' ? '' : `<div class="results-desk-league" data-league-counts>${escapeHtml(line)}</div>`;
    }

    /** "43 missing → 457 placed of 500" (+ what it counts as in the league) - both ways, whichever was typed */
    unfinishedPreview(placed, pieces) {
        return [this.t('preview_unfinished', { missing: pieces - placed, placed, pieces }), this.leagueLine(pieces - placed)].filter(Boolean).join(' · ');
    }

    /**
     * "Didn't finish" opens on Missing every time on the desk (an organiser typed 43 meaning missing on a remembered
     * Placed - review 2026-12-18); the remembered choice is the live entry's only
     */
    countPref() {
        return MISSING;
    }

    /** The Missing / Placed switch of "Didn't finish" (like the live entry's) - shown only in that outcome */
    countSwitchHtml(mode, shown) {
        const button = (key, label) => `<button type="button" class="btn ${key === mode ? 'btn-dark' : 'btn-outline-secondary'}" data-count-mode="${key}" aria-pressed="${key === mode ? 'true' : 'false'}" data-action="results-desk#setCountMode">${escapeHtml(label)}</button>`;

        return `<div class="btn-group btn-group-sm results-desk-count-switch" role="group" aria-label="${escapeHtml(this.t('count_switch'))}" data-editor-count-switch${shown ? '' : ' hidden'}>${button(MISSING, this.t('count_missing'))}${button(PLACED, this.t('count_placed'))}</div>`;
    }

    /** The round puzzles' piece counts, by round puzzle id (lower case) */
    puzzlePieces() {
        return new Map((this.pickFormat()?.puzzles ?? []).map((puzzle) => [String(puzzle.roundPuzzleId).toLowerCase(), puzzle.piecesCount ?? null]));
    }

    /** Missing ↔ Placed: every count typed keeps what it meant - 43 missing of 500 becomes 457 placed */
    setCountMode(event) {
        const form = this.editorForm();
        const mode = event.currentTarget.dataset.countMode === PLACED ? PLACED : MISSING;
        const was = form?.dataset.countMode === PLACED ? PLACED : MISSING;

        if (form === null || mode === was) {
            return;
        }

        const piecesOf = this.puzzlePieces();
        const fields = form.dataset.editor === 'puzzles'
            ? [...form.querySelectorAll('[data-puzzle-row]')].map((row) => [row.querySelector('[data-row-pieces]'), piecesOf.get(row.querySelector('[data-row-puzzle]').value.toLowerCase()) ?? null])
            : [[form.querySelector('[data-editor-input]'), this.round.piecesCount ?? null]];

        for (const [input, pieces] of fields) {
            input.value = convertTyped(input.value, piecesMode(was, pieces), piecesMode(mode, pieces), pieces);
        }

        this.markCountMode(form, mode);
        // Not an error yet when nothing was typed: switching is not typing
        this.editorPreview();
        (fields.map(([input]) => input).find((input) => !input.hidden) ?? null)?.focus();
    }

    markCountMode(form, mode) {
        form.dataset.countMode = mode;
        form.querySelectorAll('[data-editor-count-switch] [data-count-mode]').forEach((button) => {
            const on = button.dataset.countMode === mode;
            button.classList.toggle('btn-dark', on);
            button.classList.toggle('btn-outline-secondary', !on);
            button.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }

    /**
     * "Yes, 43 missing": the count typed on Placed stays as typed and is read as missing - never converted (the switch
     * would turn it into 5957)
     */
    readAsMissing() {
        const form = this.editorForm();

        if (form === null) {
            return;
        }

        // A pick night's other puzzles keep what they meant (900 placed of 1000 becomes 100 missing); only the counts
        // under half - the ones the line asked about - are read as typed
        if (form.dataset.editor === 'puzzles') {
            const piecesOf = this.puzzlePieces();

            form.querySelectorAll('[data-puzzle-row]').forEach((row) => {
                const input = row.querySelector('[data-row-pieces]');
                const pieces = piecesOf.get(row.querySelector('[data-row-puzzle]').value.toLowerCase()) ?? null;
                if (Number.isInteger(pieces) && input.value.trim() !== '' && looksMissing(Number(input.value.trim()), pieces) === null) {
                    input.value = convertTyped(input.value, piecesMode(PLACED, pieces), piecesMode(MISSING, pieces), pieces);
                }
            });
        }

        this.markCountMode(form, MISSING);
        this.editorPreview(true);
        (form.querySelector('[data-editor-input]:not([hidden])') ?? null)?.focus();
    }

    /** "43 placed = 5957 missing. Did you mean 43 missing?" + the one button that reads it so */
    didYouMeanHtml(didYouMean) {
        return `<i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>${escapeHtml(this.t('did_you_mean', { placed: didYouMean.placed, missing: didYouMean.missing }))}
            <button type="button" class="btn btn-sm btn-outline-secondary py-0 ms-1" data-action="results-desk#readAsMissing">${escapeHtml(this.t('did_you_mean_yes', { placed: didYouMean.placed }))}</button>`;
    }

    /** A time (or pieces) without the puzzle it belongs to - asked only where the round leaves a choice of puzzles */
    lacksPuzzle(entry) {
        const format = this.pickFormat();

        if (format === null || format.puzzles.length <= format.toSolve) {
            return false;
        }

        const result = this.shown(entry, RESULT);
        const record = this.shown(entry, PUZZLES);

        return (Number.isInteger(result?.seconds) || Number.isInteger(result?.piecesPlaced)) && (!Array.isArray(record) || record.length === 0);
    }

    /**
     * A `pick` round row's record under its result: the chosen puzzles in solving order - label (the name only of a
     * puzzle that is out), ✓ + the time it was finished at (+ its own time on a K ≥ 2 round, real events W4), or the
     * pieces of a puzzle not finished. Unsaved values show.
     */
    recordHtml(entry) {
        const format = this.pickFormat();

        if (format === null) {
            return '';
        }

        const chips = deskRecordChips(format, this.shown(entry, PUZZLES), { pieces: this.t('pieces_placed'), own: this.t('puzzles_own_time') });

        if (chips.length === 0) {
            return this.lacksPuzzle(entry)
                ? `<div class="results-desk-no-puzzle" data-record data-puzzle-missing><i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>${escapeHtml(this.t('puzzle_missing'))}</div>`
                : '';
        }

        // Compact at 375 px (real events L1): label | ✓ split | own time are three pieces that wrap one under the other
        // only when the column is narrow; a long label is cut short with the whole text in the chip's title
        const html = chips.map((chip) => {
            const name = chip.name !== null ? ` <span class="text-body-secondary">${escapeHtml(chip.name)}</span>` : '';
            let state = '';
            let own = '';

            if (chip.single) {
                // One puzzle each: its time is the result above
            } else if (chip.done) {
                state = `<span class="text-nowrap"><i class="bi bi-check-lg text-success" aria-hidden="true"></i><span class="visually-hidden">${escapeHtml(this.t('puzzles_status_done'))}</span>${chip.atSeconds !== null ? ` ${escapeHtml(formatResultTime(chip.atSeconds))}` : ''}</span>`;

                // Its own time next to the split (real events W4) - K ≥ 2, not the first (its own time is its split)
                if (chip.own !== null) {
                    own = `<span class="text-nowrap text-body-secondary" data-record-own="${chip.own}">(${escapeHtml(this.t('puzzles_own_time', { time: formatResultTime(chip.own) }))})</span>`;
                }
            } else if (chip.piecesPlaced !== null) {
                state = `<span class="text-nowrap">${escapeHtml(this.t('pieces_placed', { placed: chip.piecesPlaced }))}</span>`;
            }

            return `<span class="badge text-bg-light border fw-normal text-start results-desk-chip" data-record-chip title="${escapeHtml(chip.title)}"><span class="results-desk-chip-label">${escapeHtml(chip.label)}${name}</span>${state}${own}</span>`;
        });

        return `<div class="d-flex flex-wrap gap-1 mt-1 small" data-record aria-label="${escapeHtml(this.t('puzzles_record_label'))}">${html.join('')}</div>`;
    }

    /**
     * "entered at" / "published since" - formatDeskMoment(): the round's zone, the date along unless the moment is on
     * the round's own day and that is today
     */
    formatTime(iso) {
        return formatDeskMoment(iso, {
            now: new Date(),
            zone: this.round.timezone,
            locale: this.localeValue,
            roundStartsAt: this.round.startsAt ?? null,
        });
    }

    /** The day alone, in the round's zone: "14 Apr" */
    formatDay(iso) {
        return formatDeskMoment(iso, { now: new Date(), zone: this.round.timezone, locale: this.localeValue, dayOnly: true }).replace(/ /g, '\u00a0');
    }

    renderCounts() {
        const ranked = this.rankedEntries();
        const total = ranked.length;
        const withResult = ranked.filter((entry) => entry.result !== null).length;
        const qualified = ranked.filter((entry) => entry.qualified === true).length;

        if (this.hasCountsTarget) {
            const withoutPuzzle = ranked.filter((entry) => this.lacksPuzzle(entry)).length;
            const withoutDivision = this.usesDivisions() ? ranked.filter((entry) => !entry.division).length : 0;

            this.countsTarget.textContent = [
                this.t('count_entered', { done: withResult, total }),
                ...(this.showsQualified() ? [this.tc('count_qualified', qualified)] : []),
                ...(withoutPuzzle > 0 ? [this.tc('count_without_puzzle', withoutPuzzle)] : []),
                // A round with divisions: entries without one have the overall rank only
                ...(withoutDivision > 0 ? [this.tc('count_without_division', withoutDivision)] : []),
            ].join(' · ');
        }

        const allIn = total > 0 && withResult >= total;

        if (this.hasProgressTarget) {
            this.progressTarget.classList.toggle('mng-progress--done', allIn);
            this.progressTarget.querySelector('.mng-progress-bar > span').style.width = `${total > 0 ? Math.round((withResult / total) * 100) : 0}%`;
        }

        const published = this.round.resultsPublished === true;
        this.allIn = allIn;

        // The one solid button: times missing = enter them, also after publishing; all in, or nobody enters the rest = publish
        const publishFirst = allIn || (!published && this.nobodyEntersTheRest());

        if (this.hasPublishButtonTarget) {
            this.publishButtonTarget.classList.toggle('btn-primary', publishFirst);
            this.publishButtonTarget.classList.toggle('btn-outline-primary', !publishFirst);
        }

        if (this.hasEnterLinkTarget) {
            this.enterLinkTarget.hidden = (published && allIn) || this.waitsForAdvance();
            this.enterLinkTarget.classList.toggle('btn-primary', !publishFirst);
            this.enterLinkTarget.classList.toggle('btn-outline-secondary', publishFirst);
        }

        if (this.hasAdvanceButtonTarget) {
            this.advanceButtonTarget.hidden = !this.waitsForAdvance();
        }

        if (this.hasReadinessTarget) {
            // The server's one rule (SeatingReadiness, `tablesReadiness`) decides whether it shows - the numbers follow
            // what the desk shows, unsaved table numbers included
            const seated = ranked.filter((entry) => Number.isInteger(entry.tableNumber)).length;
            const shows = this.usesTableNumbers() && total > 0 && this.round.tablesReadiness === true;

            this.readinessTarget.hidden = !shows;

            if (shows) {
                const done = seated >= total;
                this.readinessTarget.innerHTML = `<div class="small ${done ? 'text-success' : 'text-warning-emphasis'}" data-seating-readiness><i class="bi ${done ? 'bi-check-circle' : 'bi-exclamation-circle'} me-1" aria-hidden="true"></i>${escapeHtml(this.t('readiness_progress', { assigned: seated, total }))} <span class="text-body-secondary">- ${escapeHtml(this.t(done ? 'readiness_done' : 'readiness_recommended'))}</span></div>`;
            }
        }
    }

    /** Entries with something not saved yet - a result and its puzzle are two changes of one pair */
    entriesWith(status = null) {
        return new Set(this.pending.list().filter((cell) => status === null || cell.status === status).map((cell) => cell.ref)).size;
    }

    renderSync() {
        const counts = this.pending.counts();
        let tone = 'ok';
        let text = this.t('pill_all_saved');
        let banner = null;

        if (this.transport === 'gone') {
            tone = 'danger';
            text = this.t('pill_gone');
            banner = 'gone';
        } else if (this.transport === 'auth') {
            tone = 'danger';
            text = this.t('pill_sign_in');
            banner = 'auth';
        } else if (this.transport === 'forbidden') {
            tone = 'danger';
            text = this.t('pill_forbidden');
            banner = 'forbidden';
        } else if (counts.conflict > 0) {
            tone = 'warn';
            text = this.tc('pill_conflicts', this.entriesWith('conflict'));
        } else if (counts.error > 0) {
            tone = 'danger';
            text = this.tc('pill_not_saved', this.entriesWith('error'));
        } else if ((this.transport === 'offline' || this.transport === 'server') && counts.total > 0) {
            tone = 'warn';
            text = this.tc('pill_waiting', this.entriesWith());
            banner = 'offline';
        } else if (counts.total > 0) {
            tone = 'info';
            text = this.t('pill_saving');
        }

        if (this.hasSyncPillTarget) {
            // Saved is the rule: a tick says it on a phone, words come with everything else (_results-desk.scss)
            this.syncPillTarget.className = `mng-pill mng-pill--${tone} results-desk-sync`;
            this.syncPillTarget.innerHTML = tone === 'ok' ? `<i class="bi bi-check-lg" aria-hidden="true"></i><span>${escapeHtml(text)}</span>` : escapeHtml(text);
        }

        if (this.hasBannerTarget) {
            this.bannerTarget.querySelectorAll('[data-banner]').forEach((element) => {
                element.hidden = element.dataset.banner !== banner;
            });
            this.bannerTarget.hidden = banner === null;
        }

        if (this.hasConflictBarTarget) {
            this.conflictBarTarget.hidden = this.entriesWith('conflict') < 2;
            const label = this.conflictBarTarget.querySelector('[data-conflict-count]');

            if (label) {
                label.textContent = this.tc('conflicts_bar', this.entriesWith('conflict'));
            }
        }
    }

    renderPublication() {
        if (!this.hasPublicationTarget) {
            return;
        }

        const published = this.round.resultsPublished === true;
        this.publicationTarget.querySelectorAll('[data-published]').forEach((element) => {
            element.hidden = (element.dataset.published === 'true') !== published;
        });

        if (this.hasPublishButtonTarget && this.waitsForAdvance()) {
            this.publishButtonTarget.hidden = true;
        }

        const missing = [...this.entries.values()].filter((entry) => this.shown(entry, RESULT) === null).length;
        this.publicationTarget.querySelectorAll('[data-published-missing]').forEach((element) => {
            const shows = published && (element.dataset.publishedMissing === 'true') === missing > 0;
            element.hidden = !shows;

            if (shows && missing > 0) {
                element.textContent = this.tc('published_missing', missing);
            }
        });

        const since = this.publicationTarget.querySelector('[data-published-since]');
        if (since) {
            since.textContent = published && this.round.resultsPublishedAt ? this.t('published_since', { time: this.formatTime(this.round.resultsPublishedAt) }) : '';
        }
    }

    /**
     * "Still hidden: the stopwatch was never started with Reveal" (competition toolkit G3) - only on a desk that has the
     * notice (a round using the stopwatch reveal)
     */
    renderRevealMissed() {
        if (!this.hasRevealMissedTarget) {
            return;
        }

        const missed = this.revealMissedCount();
        this.revealMissedTarget.hidden = missed === 0;
        const text = this.revealMissedTarget.querySelector('[data-reveal-missed-text]');

        if (text && missed > 0) {
            text.textContent = this.tc('reveal_missed_text', missed);
        }
    }

    revealMissedCount() {
        const missed = this.round.stopwatchRevealMissed;

        return Number.isInteger(missed) && missed > 0 ? missed : 0;
    }

    // ---------------------------------------------------------------- editing

    editResult(event) {
        this.openEditor(event.currentTarget.dataset.ref, RESULT);
    }

    editTable(event) {
        this.openEditor(event.currentTarget.dataset.ref, TABLE);
    }

    openEditor(ref, field, { totalOnly = false } = {}) {
        const entry = this.entries.get(ref);

        if (entry === undefined) {
            return;
        }

        if (this.editor !== null) {
            this.closeEditor(false);
        }

        this.frozenOrder = this.visibleEntries().map((visible) => visible.ref);
        // What the organiser sees now is the `from` of the save - never the server's value at save time
        this.editor = editorOpened(this.pending, ref, field, this.serverValue(entry, field));

        // Finished with pieces missing (toolkit T6): the count the editor shows is its `from` too (reliability F2)
        if (field === RESULT) {
            this.editor.missing = editorOpened(this.pending, ref, MISSING_PIECES, this.serverValue(entry, MISSING_PIECES));
            // Who played (official-results.md "Who played"): what the editor shows is its `from` too
            this.editor.lineUp = editorOpened(this.pending, ref, LINE_UP, this.serverValue(entry, LINE_UP));
        }

        // A `pick` round's result cell opens the per-puzzle editor: the result and the record are saved as one group,
        // both with what the organiser saw when it opened. The plain total editor only for an entry without a record.
        if (field === RESULT && this.pickFormat() !== null) {
            this.editor.puzzles = editorOpened(this.pending, ref, PUZZLES, this.serverValue(entry, PUZZLES));
            this.editor.pick = !(totalOnly && this.editor.puzzles.seen === null);
        }

        const row = this.rows.get(ref);
        if (row === undefined) {
            return;
        }

        row.dataset.editing = 'true';
        row.dataset.html = '';
        const cell = row.querySelector(field === RESULT ? '.results-desk-result' : `[data-focus-key="table:${CSS.escape(ref)}"]`)?.closest('td');

        if (!cell) {
            return;
        }

        cell.closest('tr').querySelector('.mng-menu[open]')?.removeAttribute('open');
        cell.innerHTML = field === RESULT ? (this.editor.pick ? this.puzzlesEditorHtml(entry) : this.resultEditorHtml(entry)) : this.tableEditorHtml(entry);
        this.editorPreview();
        this.renderEditorMeanwhile();
        // The planned puzzle stands there already: the time is what is missing
        // (Rows with a planned one looked up here: `:has()` in querySelector() ends the script in Safari before 15.4)
        const first = [...cell.querySelectorAll('[data-puzzle-row]')]
            .filter((row) => row.querySelector('[data-planned]') !== null)
            .map((row) => row.querySelector('[data-row-at]:not([hidden])'))
            .find((field) => field !== null) ?? cell.querySelector('[data-editor-input]:not([hidden])');
        first?.focus();
        first?.select?.();
    }

    resultEditorHtml(entry) {
        const shown = this.shown(entry, RESULT);
        const mode = shown === null ? 'time' : (Number.isInteger(shown.seconds) ? 'time' : (Number.isInteger(shown.piecesPlaced) ? 'pieces' : (shown.didNotStart ? 'dns' : 'time')));
        // "Didn't finish" counts what is missing or what is placed (this device's choice): a saved result shows in it
        const pieces = this.round.piecesCount ?? null;
        const countMode = piecesMode(this.countPref(), pieces);
        const value = shown === null ? '' : (Number.isInteger(shown.seconds) ? formatTimeEntry(shown.seconds) : (Number.isInteger(shown.piecesPlaced) ? shownCount(shown.piecesPlaced, countMode, pieces) : ''));
        const missing = missingOf(this.shown(entry, MISSING_PIECES));
        const option = (key, label) => `<option value="${key}" ${key === mode ? 'selected' : ''}>${escapeHtml(label)}</option>`;
        // Who played comes right after the time and before Save, as on the judge card (UX review of #1027)
        const lineUp = this.lineUpEditorHtml(entry);
        const buttons = `<button type="submit" class="btn btn-sm btn-primary" data-editor-save>${escapeHtml(this.t('save'))}</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-action="results-desk#cancelEditor">${escapeHtml(this.t('cancel'))}</button>`;

        return `<form class="results-desk-editor" data-editor="result" data-count-mode="${countMode}" novalidate data-action="submit->results-desk#saveEditor keydown->results-desk#editorKeydown">
            ${this.editorRoundHtml()}
            ${this.savedHtml(entry)}
            <div class="d-flex flex-wrap gap-1 align-items-center">
                <select class="form-select form-select-sm w-auto" data-editor-mode aria-label="${escapeHtml(this.t('editor_kind'))}" data-action="change->results-desk#editorPreview">
                    ${option('time', this.t('mode_time'))}
                    ${option('pieces', this.t('mode_pieces'))}
                    ${option('dns', this.t('mode_dns'))}
                    ${option('none', this.t('mode_none'))}
                </select>
                ${Number.isInteger(pieces) && pieces > 1 ? this.countSwitchHtml(countMode, mode === 'pieces') : ''}
                <input type="text" class="form-control form-control-sm results-desk-input" data-editor-input ${mode === 'time' ? 'data-time-entry' : ''} inputmode="numeric" autocomplete="off" value="${escapeHtml(value)}" aria-label="${escapeHtml(this.t('editor_value'))}" aria-describedby="results-desk-preview" data-action="input->results-desk#editorPreview">
                ${lineUp === '' ? buttons : ''}
            </div>
            ${lineUp === '' ? '' : `${lineUp}<div class="d-flex flex-wrap gap-1 align-items-center mt-2">${buttons}</div>`}
            ${this.penalisedMissing || missing !== null ? `<label class="d-flex flex-wrap align-items-center gap-1 small mt-1" data-editor-missing-row ${mode === 'time' ? '' : 'hidden'}>
                <span class="text-body-secondary">${escapeHtml(this.t('missing_label'))}</span>
                <input type="text" class="form-control form-control-sm" style="max-width: 5rem;" data-editor-missing inputmode="numeric" autocomplete="off" value="${missing !== null ? missing : ''}" data-action="input->results-desk#editorPreview">
                ${this.penalisedMissing ? `<span class="text-body-secondary" data-editor-missing-help>${escapeHtml(this.t('missing_penalty_help'))}</span>` : ''}
            </label>` : ''}
            <div class="small mt-1" id="results-desk-preview" data-editor-preview aria-live="polite"></div>
            <div class="small mt-1 results-desk-did-you-mean" data-editor-did-you-mean role="status" hidden></div>
            <div class="small text-danger mt-1" data-editor-meanwhile role="alert" hidden></div>
        </form>`;
    }

    /**
     * Who played (official-results.md "Who played") - a pair's/team's result: "Both played" is chosen unless saved
     * otherwise, so the usual Save needs nothing here. Hidden while the result is did not start or none (editorPreview).
     */
    lineUpEditorHtml(entry) {
        if (!asksLineUp(entry, this.round.category ?? null)) {
            return '';
        }

        const shown = lineUpOf(this.shown(entry, LINE_UP));
        // The same switch as the judge card's (its short words) and the editor's Missing | Placed: one tap, dark when chosen
        const choices = LINE_UPS.map((value) => {
            const chosen = lineUpOf(value) === shown;

            return `<button type="button" class="btn ${chosen ? 'btn-dark' : 'btn-outline-secondary'}" data-editor-line-up="${escapeHtml(value ?? '')}" aria-pressed="${chosen ? 'true' : 'false'}" data-action="results-desk#chooseLineUp">${escapeHtml(this.t(`line_up.short.${lineUpKey(value, this.round.category ?? null)}`))}</button>`;
        }).join('');

        return `<div class="results-desk-line-up" data-editor-line-up-row>
            <div class="results-desk-line-up-label" id="results-desk-line-up-label">${escapeHtml(this.t('line_up_label'))}</div>
            <div class="btn-group btn-group-sm results-desk-line-up-switch" role="group" aria-labelledby="results-desk-line-up-label">${choices}</div>
        </div>`;
    }

    /** A tap on the editor's who-played switch: that one pressed, the preview follows */
    chooseLineUp(event) {
        const button = event.currentTarget;

        for (const other of button.parentElement.querySelectorAll('[data-editor-line-up]')) {
            const chosen = other === button;
            other.setAttribute('aria-pressed', chosen ? 'true' : 'false');
            other.classList.toggle('btn-dark', chosen);
            other.classList.toggle('btn-outline-secondary', !chosen);
        }

        this.editorPreview();
    }

    /** The row's quiet note under a result played with somebody missing or with a substitute */
    lineUpRowHtml(entry) {
        if (!asksLineUp(entry, this.round.category ?? null)) {
            return '';
        }

        const value = lineUpOf(this.shown(entry, LINE_UP));
        const note = value !== null && playedResult(this.shown(entry, RESULT)) ? `<div class="results-desk-line-up-note" data-line-up-note>${escapeHtml(this.lineUpText(value))}</div>` : '';

        // One spinner per result cell - who played travels with the result; its own line only for a problem or alone
        const cell = this.pending.get(entry.ref, LINE_UP);
        const withResult = cell !== null && this.pending.get(entry.ref, RESULT) !== null && (cell.status === 'sending' || cell.status === 'queued');

        return `${note}${cell !== null && !withResult ? this.cellState(entry, LINE_UP) : ''}`;
    }

    lineUpText(value) {
        return lineUpWords(value, this.substituteNotCountedIn, (mark) => this.t(`line_up.${lineUpKey(mark, this.round.category ?? null)}`), (leagues) => this.t('line_up_not_counted_in', { league: leagues }));
    }

    /** The editor's chosen line-up - undefined when the editor does not ask (a person, or nothing played) */
    editorLineUp(form) {
        const chosen = form?.querySelector('[data-editor-line-up][aria-pressed="true"]') ?? null;

        return chosen === null ? undefined : lineUpOf(chosen.dataset.editorLineUp || null);
    }

    /**
     * Which round the result goes into, as its heading writes it: two divisions at once look alike and the heading is
     * scrolled away
     */
    editorRoundHtml() {
        const name = this.element.querySelector('[data-round-switch]') ? this.element.querySelector('.mng-round-title .mng-round-name') : null;

        return name ? `<p class="results-desk-editor-round">${name.outerHTML}</p>` : '';
    }

    /**
     * The per-puzzle editor of a `pick` round entry: the outcome (finished / didn't finish / did not start / no result),
     * then K rows in solving order - the puzzle by its label (the name only of a puzzle that is out), finished or not,
     * the time it was finished at (the last one's = the result's time) or its pieces placed. The total is computed by
     * official_results_puzzles.js.
     */
    puzzlesEditorHtml(entry) {
        const format = this.pickFormat();
        const shown = this.shown(entry, RESULT);
        const record = this.shown(entry, PUZZLES);
        const mode = shown === null ? (record === null ? 'time' : 'none') : (Number.isInteger(shown.seconds) ? 'time' : (Number.isInteger(shown.piecesPlaced) ? 'pieces' : (shown.didNotStart ? 'dns' : 'time')));
        const option = (key, label) => `<option value="${key}" ${key === mode ? 'selected' : ''}>${escapeHtml(label)}</option>`;
        const puzzles = puzzleOptions(format);
        // "Didn't finish" counts what is missing or what is placed per puzzle (this device's choice, Placed where a
        // puzzle's piece count is not known): a saved count shows in it
        const countMode = this.countPref();
        const piecesOf = this.puzzlePieces();
        // A league night: an entry without a record starts from its planned puzzle (planned_puzzles.js)
        const planned = plannedPuzzle(format, this.plannedPuzzles, entry.ref);
        const rows = editorRows(format, recordOrPlanned(format, this.plannedPuzzles, entry.ref, record)).map((row, index) => {
            const choices = puzzles.map((puzzle) => `<option value="${escapeHtml(puzzle.id)}" ${puzzle.id === row.id ? 'selected' : ''}>${escapeHtml(puzzle.name !== null ? `${puzzle.label} - ${puzzle.name}` : puzzle.label)}${puzzle.id === planned ? ` (${escapeHtml(this.t('puzzles_planned'))})` : ''}</option>`).join('');
            const position = index + 1;

            return `<li class="d-flex flex-wrap gap-1 align-items-center mb-1" data-puzzle-row>
                ${format.toSolve > 1 ? `<span class="small text-body-secondary results-desk-puzzle-position">${position}.</span>` : ''}
                <select class="form-select form-select-sm w-auto" data-row-puzzle ${planned !== null && record === null ? `data-planned="${escapeHtml(planned)}"` : ''} ${index === 0 ? 'data-editor-input' : ''} aria-label="${escapeHtml(this.t('puzzles_row', { position }))}" data-action="change->results-desk#editorPreview">
                    <option value="">${escapeHtml(this.t('puzzles_choose'))}</option>${choices}
                </select>
                <select class="form-select form-select-sm w-auto" data-row-status aria-label="${escapeHtml(this.t('puzzles_row_status', { position }))}" data-action="change->results-desk#editorPreview">
                    <option value="done" ${row.done ? 'selected' : ''}>${escapeHtml(this.t('puzzles_status_done'))}</option>
                    <option value="open" ${row.done ? '' : 'selected'}>${escapeHtml(this.t('puzzles_status_open'))}</option>
                </select>
                <input type="text" class="form-control form-control-sm results-desk-input" data-row-at data-time-entry inputmode="numeric" autocomplete="off" value="${row.at !== null ? escapeHtml(formatTimeEntry(row.at)) : ''}" placeholder="${escapeHtml(this.t('puzzles_placeholder_at'))}" aria-label="${escapeHtml(this.t('puzzles_row_at', { position }))}" data-action="input->results-desk#editorPreview">
                <input type="text" class="form-control form-control-sm results-desk-input" data-row-pieces inputmode="numeric" autocomplete="off" value="${row.pieces !== null ? escapeHtml(shownCount(row.pieces, piecesMode(countMode, piecesOf.get(String(row.id ?? '').toLowerCase()) ?? null), piecesOf.get(String(row.id ?? '').toLowerCase()) ?? null)) : ''}" placeholder="${escapeHtml(this.t('placeholder_pieces'))}" aria-label="${escapeHtml(this.t('puzzles_row_pieces', { position }))}" data-action="input->results-desk#editorPreview">
            </li>`;
        }).join('');
        const clear = record !== null ? `<button type="button" class="mng-quiet mng-quiet--danger results-desk-clear" data-action="results-desk#clearRecord">${escapeHtml(this.t('puzzles_clear'))}</button>` : '';
        const totalOnly = record === null ? `<button type="button" class="btn btn-sm btn-link" data-action="results-desk#totalOnly">${escapeHtml(this.t('puzzles_total_only'))}</button>` : '';

        return `<form class="results-desk-editor results-desk-puzzles-editor" data-editor="puzzles" data-count-mode="${countMode}" novalidate data-action="submit->results-desk#saveEditor keydown->results-desk#editorKeydown">
            ${this.editorRoundHtml()}
            ${this.savedHtml(entry)}
            <div class="d-flex flex-wrap gap-1 align-items-center mb-1">
                <select class="form-select form-select-sm w-auto" data-editor-mode aria-label="${escapeHtml(this.t('editor_kind'))}" data-action="change->results-desk#editorPreview">
                    ${option('time', this.t('mode_time'))}
                    ${option('pieces', this.t('mode_pieces'))}
                    ${option('dns', this.t('mode_dns'))}
                    ${option('none', this.t('mode_none'))}
                </select>
                ${[...piecesOf.values()].some((count) => Number.isInteger(count) && count > 1) ? this.countSwitchHtml(countMode, mode === 'pieces') : ''}
                <span class="small text-body-secondary"${format.toSolve === 1 ? ' hidden' : ''}>${escapeHtml(this.t(format.toSolve >= format.puzzles.length ? 'puzzles_format_all' : 'puzzles_format', { count: format.toSolve, total: format.puzzles.length }))}</span>
            </div>
            <ol class="list-unstyled mb-1" data-puzzle-rows>${rows}</ol>
            ${this.lineUpEditorHtml(entry)}
            <div class="d-flex flex-wrap gap-1 align-items-center${this.lineUpEditorHtml(entry) === '' ? '' : ' mt-2'}">
                <button type="submit" class="btn btn-sm btn-primary" data-editor-save>${escapeHtml(this.t('save'))}</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-action="results-desk#cancelEditor">${escapeHtml(this.t('cancel'))}</button>
                ${totalOnly}
            </div>
            <div class="small mt-1" id="results-desk-preview" data-editor-preview aria-live="polite"></div>
            <div class="small mt-1 results-desk-did-you-mean" data-editor-did-you-mean role="status" hidden></div>
            <div class="small text-danger mt-1" data-editor-meanwhile role="alert" hidden></div>
            ${clear}
        </form>`;
    }

    /**
     * The per-puzzle editor's rows as typed - {rows} or {error} (a split or pieces that cannot be read). Shows the inputs
     * the outcome uses: status not for a finished result (all finished), the split of a finished puzzle, the pieces of
     * one not finished (didn't finish only), no rows for did not start.
     */
    puzzlesEditorRows(form, mode) {
        const rows = [];
        let error = null;
        const rowsTarget = form.querySelector('[data-puzzle-rows]');
        rowsTarget.hidden = mode === 'dns';
        const all = [...form.querySelectorAll('[data-puzzle-row]')];
        const lastChosen = all.map((row) => row.querySelector('[data-row-puzzle]').value !== '').lastIndexOf(true);
        // Didn't finish: per puzzle the count typed is what is missing (placed = its pieces − missing) or what is placed -
        // the switch's choice, Placed where the puzzle's piece count is not known (results-desk.md "Didn't finish")
        const unfinished = mode === 'pieces';
        const preferred = form.dataset.countMode === PLACED ? PLACED : MISSING;
        const piecesOf = this.puzzlePieces();
        const counted = [];
        // The pieces missing in all, for the league line - null once one of them is not known
        let missingAll = unfinished ? 0 : null;
        // The placed counts the per-puzzle lines say, and the first count on Placed that reads like a missing one
        let countedPlaced = 0;
        let didYouMean = null;

        all.forEach((row, index) => {
            const status = row.querySelector('[data-row-status]');
            const at = row.querySelector('[data-row-at]');
            const pieces = row.querySelector('[data-row-pieces]');
            const id = row.querySelector('[data-row-puzzle]').value;
            const done = mode === 'time' || status.value === 'done';

            status.hidden = mode === 'time';
            at.hidden = !done;
            const count = piecesOf.get(id.toLowerCase()) ?? null;
            const rowMode = piecesMode(preferred, count);
            pieces.hidden = done || !unfinished;
            pieces.placeholder = Number.isInteger(count) ? this.t(rowMode === MISSING ? 'row_missing' : 'row_placed', { pieces: count }) : this.t('placeholder_pieces');
            // A finished result's time is the last puzzle's "finished at"
            at.placeholder = mode === 'time' && index === lastChosen ? this.t('puzzles_placeholder_time') : this.t('puzzles_placeholder_at');

            const atText = at.value.trim();
            const piecesText = pieces.value.trim();
            let atSeconds = null;
            let piecesPlaced = null;

            if (done && atText !== '') {
                const parsed = readTimeEntry(atText);

                if (parsed.error || parsed.empty) {
                    error ??= `${this.t('puzzles_error_split', { position: index + 1 })} ${this.timeErrorText(parsed.error, '')}`.trim();
                } else {
                    atSeconds = parsed.seconds;
                }
            }

            if (!done && unfinished && piecesText !== '') {
                const read = typedPieces(piecesText, rowMode, count, { allowNone: true });

                if (read.error) {
                    error ??= rowMode === MISSING
                        ? this.t('error_missing_row', { position: index + 1, max: count ?? '?' })
                        : this.t('puzzles_error_pieces', { position: index + 1 });
                } else {
                    piecesPlaced = read.placed > 0 ? read.placed : null;

                    if (Number.isInteger(read.missing)) {
                        counted.push(this.t('preview_unfinished', { missing: read.missing, placed: read.placed, pieces: count }));
                        countedPlaced += read.placed;
                    }

                    if (rowMode === PLACED) {
                        didYouMean ??= looksMissing(read.placed, count);
                    }
                }

                missingAll = missingAll !== null && Number.isInteger(read.missing) ? missingAll + read.missing : null;
            } else if (!done && unfinished) {
                missingAll = null;
            } else if (id === '') {
                missingAll = null;
            }

            rows.push({ id, done, at: atSeconds, pieces: piecesPlaced });
        });

        return error !== null ? { error } : { rows, counted, countedPlaced, missing: missingAll, didYouMean };
    }

    /**
     * What the per-puzzle editor would save: {value: {result, puzzles}, preview} or {error}.
     */
    puzzlesEditorValue(form) {
        const format = this.pickFormat();
        const mode = form.querySelector('[data-editor-mode]').value;
        const typed = this.puzzlesEditorRows(form, mode);

        if (typed.error !== undefined) {
            return { error: typed.error };
        }

        // "No result" with the planned puzzle still there: nothing was chosen, so nothing is recorded
        const untouched = mode === 'none' && form.querySelector('[data-row-puzzle][data-planned]')?.dataset.planned === typed.rows[0]?.id;
        const outcome = editorOutcome(format, mode, untouched ? [] : typed.rows);

        if (outcome.error !== null) {
            return { error: this.t(outcome.error === 'time_missing' && format.toSolve === 1 ? 'error_time_one' : `puzzles_error_${outcome.error}`, { count: format.toSolve }) };
        }

        if (outcome.refusal !== null) {
            return { error: this.t(`reason_${outcome.refusal}`) };
        }

        let preview = this.t('preview_none');

        if (outcome.result?.didNotStart) {
            preview = this.t('preview_dns');
        } else if (Number.isInteger(outcome.result?.seconds)) {
            preview = this.t('preview_time', { time: formatResultTime(outcome.result.seconds) });
        } else if (Number.isInteger(outcome.result?.piecesPlaced)) {
            // One puzzle not finished and nothing else placed: its own line says it all ("43 missing → 957 placed of
            // 1000"); "… in total" only where several puzzles add up
            const totalSaid = typed.counted.length === 1 && typed.countedPlaced === outcome.result.piecesPlaced;
            preview = [totalSaid ? '' : this.tc('puzzles_preview_pieces', outcome.result.piecesPlaced, { placed: outcome.result.piecesPlaced }), ...typed.counted, this.leagueLine(typed.missing)].filter(Boolean).join(' · ');
        }

        // A solve-all block's challenge times (real events W4): each puzzle's own time, split minus the previous one
        const ownTimes = ownTimesLine(format, typed.rows);

        if (ownTimes !== '') {
            preview = `${preview} · ${this.t('puzzles_preview_own_times', { times: ownTimes })}`;
        }

        return { value: { result: outcome.result, puzzles: outcome.record }, preview, didYouMean: Number.isInteger(outcome.result?.piecesPlaced) ? typed.didYouMean : null };
    }

    /**
     * "Clear the per-puzzle record": the record alone goes (the result stays) - from = what the editor showed when it
     * opened. The plain total editor works again afterwards.
     */
    clearRecord() {
        if (this.editor === null || !this.editor.pick) {
            return;
        }

        const entry = this.entries.get(this.editor.ref);

        if (entry === undefined || !this.asksBeforeReplacing({ result: this.shown(entry, RESULT), puzzles: null }, undefined, () => this.clearRecordNow())) {
            this.clearRecordNow();
        }
    }

    clearRecordNow() {
        const ref = this.editor.ref;

        if (this.entries.has(ref)) {
            saveEditorValue(this.pending, this.editor.puzzles, null);
        }

        this.closeEditor(true);
        this.flush();
        this.toast(this.t('puzzles_cleared', { name: this.entries.get(ref)?.displayName ?? '' }), 'info');
    }

    /** "Total only" (an entry without a record): the plain result editor instead of the per-puzzle one. */
    totalOnly() {
        if (this.editor === null || !this.editor.pick || this.editor.puzzles.seen !== null) {
            return;
        }

        this.openEditor(this.editor.ref, RESULT, { totalOnly: true });
    }

    /** What is saved now, over the fields that replace it: "Saved: 0:42:10 · Ada Novak · 19:42" */
    savedHtml(entry) {
        const saved = this.serverValue(entry, RESULT);

        if (saved === null) {
            return '';
        }

        const entered = this.enteredHtml(entry);

        return `<p class="results-desk-saved" data-editor-saved>${escapeHtml(this.t('editor_saved', { result: this.formatResult(saved, this.serverValue(entry, MISSING_PIECES), entryPieces(this.pickFormat(), this.round.piecesCount ?? null, this.serverValue(entry, PUZZLES))) }))}${entered !== '' ? ` <span>· ${entered}</span>` : ''}</p>`;
    }

    tableEditorHtml(entry) {
        const shown = this.shown(entry, TABLE);

        return `<form class="results-desk-editor" data-editor="table" novalidate data-action="submit->results-desk#saveEditor keydown->results-desk#editorKeydown">
            <div class="d-flex flex-wrap gap-1 align-items-center">
                <input type="text" class="form-control form-control-sm results-desk-input results-desk-input-table" data-editor-input ${this.tableLabels() !== null ? 'inputmode="text" autocapitalize="characters"' : 'inputmode="numeric"'} autocomplete="off" value="${shown === null ? '' : escapeHtml(this.tableName(shown))}" aria-label="${escapeHtml(this.t('editor_table'))}" aria-describedby="results-desk-preview" data-action="input->results-desk#editorPreview">
                <button type="submit" class="btn btn-sm btn-primary" data-editor-save>${escapeHtml(this.t('save'))}</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-action="results-desk#cancelEditor">${escapeHtml(this.t('cancel'))}</button>
            </div>
            <div class="small mt-1" id="results-desk-preview" data-editor-preview aria-live="polite"></div>
            <div class="small text-danger mt-1" data-editor-meanwhile role="alert" hidden></div>
        </form>`;
    }

    editorForm() {
        if (this.editor === null) {
            return null;
        }

        return this.rows.get(this.editor.ref)?.querySelector('form[data-editor]') ?? null;
    }

    /**
     * What the open editor would save: {value} or {error}.
     */
    editorValue() {
        const form = this.editorForm();

        if (form === null) {
            return { error: '' };
        }

        if (form.dataset.editor === 'puzzles') {
            return this.puzzlesEditorValue(form);
        }

        const input = form.querySelector('[data-editor-input]');
        const text = input.value.trim();

        if (form.dataset.editor === 'table') {
            if (text === '') {
                return { value: null, preview: this.t('preview_no_table') };
            }

            const labels = this.tableLabels();

            // A round with table labels takes a label of its list ("A1 L") - table-labels-and-plates.md
            if (labels !== null) {
                const number = labels.numberOf(text);

                return number === null ? { error: this.t('error_table_label', { table: text }) } : { value: number, preview: labels.labelOf(number) };
            }

            if (!/^\d{1,4}$/.test(text) || Number(text) < 1) {
                return { error: this.t('error_table') };
            }

            return { value: Number(text), preview: '' };
        }

        const mode = form.querySelector('[data-editor-mode]').value;
        input.hidden = mode === 'dns' || mode === 'none';
        const missingRow = form.querySelector('[data-editor-missing-row]');

        if (missingRow !== null) {
            missingRow.hidden = mode !== 'time';
        }
        const pieces = this.round.piecesCount ?? null;
        const countMode = piecesMode(form.dataset.countMode === PLACED ? PLACED : MISSING, pieces);
        input.placeholder = this.t(mode === 'pieces' ? (countMode === MISSING ? 'placeholder_missing' : 'placeholder_pieces') : 'placeholder_time');

        if (mode === 'dns') {
            return { value: { didNotStart: true }, preview: this.t('preview_dns') };
        }

        if (mode === 'none') {
            return { value: null, preview: this.t('preview_none') };
        }

        if (mode === 'pieces' && countMode === MISSING) {
            // Didn't finish, counted as missing pieces (results-desk.md "Didn't finish"): placed = the round's pieces −
            // missing, both shown
            const read = typedPieces(text, MISSING, pieces);

            if (read.empty || read.error) {
                return { error: this.t('error_missing', { max: pieces - 1 }) };
            }

            return { value: { piecesPlaced: read.placed }, preview: this.unfinishedPreview(read.placed, pieces) };
        }

        if (mode === 'pieces') {
            // A `pick` round entry without a record: K × the biggest puzzle − 1 (official_results_puzzles.js)
            const max = Number.isInteger(pieces) ? pieces - 1 : null;

            if (!/^\d{1,6}$/.test(text) || Number(text) < 1 || (max !== null && Number(text) > max)) {
                return { error: max !== null ? this.t('error_pieces_max', { max }) : this.t('error_pieces') };
            }

            const placed = Number(text);
            // Under half the pieces placed reads like a count of the missing ones (43 placed of 6000)
            const didYouMean = looksMissing(placed, pieces);

            return { value: { piecesPlaced: placed }, preview: Number.isInteger(pieces) && pieces > 1 ? this.unfinishedPreview(placed, pieces) : this.formatResult({ piecesPlaced: placed }), didYouMean };
        }

        const parsed = readTimeEntry(text);

        if (parsed.empty) {
            return { error: this.t('error_time_one') };
        }

        if (parsed.error) {
            return { error: this.timeErrorText(parsed.error, this.t('error_time')) };
        }

        // Finished with pieces missing (competition toolkit T6): the optional count next to the time
        const missingInput = form.querySelector('[data-editor-missing]');
        const missing = missingInput === null ? { empty: true } : parseMissingPieces(missingInput.value, this.round.piecesCount ?? null);

        if (missing.error) {
            return { error: this.t('missing_error') };
        }

        const value = { seconds: parsed.seconds };

        return {
            value,
            missing: missing.empty ? null : missing.value,
            preview: withMissing(this.t('preview_time', { time: formatTimeEntry(parsed.seconds) }), value, missing.value ?? null, (count) => this.tc('missing_pieces', count)),
        };
    }

    /** A typed time's error said precisely (fast-time-entry.md) - `fallback` for anything else */
    timeErrorText(error, fallback) {
        const key = { minutes: 'error_time_minutes', seconds: 'error_time_seconds', too_long: 'error_time_too_long', out_of_range: 'error_time_range' }[error];

        return key === undefined ? fallback : this.t(key);
    }

    /**
     * The outcome chosen: a time typed never becomes a count, nor back; the Missing / Placed switch shows with "Didn't
     * finish" only (setCountMode() converts the counts).
     */
    convertCounts(form) {
        const select = form.querySelector('[data-editor-mode]');
        const was = form.dataset.counts ?? select?.querySelector('[selected]')?.value;
        const mode = select?.value;
        form.dataset.counts = mode ?? '';

        // The one field of the result editor is a time only in time mode: a time never becomes a count, nor back
        const field = form.dataset.editor === 'result' ? form.querySelector('[data-editor-input]') : null;

        // (the time typed comes back when the organiser returns to time mode)
        if (field !== null && select !== null && was !== mode && (was === 'time') !== (mode === 'time')) {
            field.toggleAttribute('data-time-entry', mode === 'time');

            if (mode === 'time') {
                field.value = form.dataset.typedTime ?? '';
            } else {
                form.dataset.typedTime = field.value;
                field.value = '';
            }
        }

        form.querySelector('[data-editor-count-switch]')?.toggleAttribute('hidden', mode !== 'pieces');
    }

    /** `event` = the organiser typed or chose; null = the editor has just opened: what is missing then is a hint, not an error */
    editorPreview(event = null) {
        const form = this.editorForm();

        if (form === null) {
            return;
        }

        if (event !== null) {
            form.dataset.touched = '';
        }

        this.convertCounts(form);
        const outcome = this.editorValue();
        const preview = form.querySelector('[data-editor-preview]');
        const input = form.querySelector('[data-editor-input]');

        const wrong = outcome.error !== undefined && 'touched' in form.dataset;
        preview.className = `small mt-1 ${wrong ? 'text-danger' : 'text-body-secondary'}`;
        preview.textContent = outcome.error ?? this.withEditorLineUp(form, outcome) ?? '';
        input.setAttribute('aria-invalid', wrong ? 'true' : 'false');

        const hint = form.querySelector('[data-editor-did-you-mean]');

        if (hint !== null) {
            const didYouMean = outcome.error === undefined ? (outcome.didYouMean ?? null) : null;
            hint.hidden = didYouMean === null;
            hint.innerHTML = didYouMean === null ? '' : this.didYouMeanHtml(didYouMean);
        }
    }

    /**
     * Who played next to the preview - and its choice only while the result is one somebody played (a time, or pieces
     * of a puzzle not finished): did not start and no result say nothing about it
     */
    withEditorLineUp(form, outcome) {
        const row = form.querySelector('[data-editor-line-up-row]');
        const mode = form.querySelector('[data-editor-mode]')?.value ?? null;

        if (row !== null) {
            row.hidden = mode === 'dns' || mode === 'none';
        }

        const result = this.editor?.pick ? outcome.value?.result : outcome.value;

        return outcome.preview === undefined || row === null || row.hidden ? outcome.preview : withLineUp(outcome.preview, result, this.editorLineUp(form), (value) => this.lineUpText(value));
    }

    editorKeydown(event) {
        if (event.key === 'Escape') {
            event.preventDefault();
            this.cancelEditor();
        }
    }

    saveEditor(event) {
        event.preventDefault();
        this.saveEditorNow();
    }

    /**
     * @param {boolean} confirmed the organiser said yes to the saved result it replaces
     */
    saveEditorNow(confirmed = false) {
        if (this.editor === null) {
            return;
        }

        const outcome = this.editorValue();

        if (outcome.error !== undefined) {
            this.editorPreview(true);
            this.editorForm()?.querySelector('[data-editor-input]')?.focus();

            return;
        }

        const meanwhile = this.editorMeanwhile();

        if (meanwhile !== null) {
            if (sameValue(meanwhile.field === PUZZLES ? outcome.value.puzzles : (this.editor.pick ? outcome.value.result : outcome.value), meanwhile.current)) {
                // Both typed the same - nothing to decide
                this.editorTakeTheirs();

                return;
            }

            // Somebody else saved this field while the editor was open: the organiser decides, nothing goes silently
            this.renderEditorMeanwhile();
            this.editorForm()?.querySelector('[data-editor-keep-mine]')?.focus();

            return;
        }

        if (!confirmed && this.asksBeforeReplacing(outcome.value, outcome.missing, () => this.saveEditorNow(true))) {
            return;
        }

        this.commitEditor(outcome.value, outcome.missing);
    }

    /**
     * Nobody replaces a saved result by accident (official_results_replace.js, results-desk.md "Replacing a saved
     * result"): while the round's results are published every replaced or cleared one is asked about; before that only
     * the first one of a round that was mostly filled when the desk opened. "Go back" leaves the editor open as typed.
     * "Keep mine" over somebody else's value never comes here - it is that answer already. Guards the editor's Save and
     * "Clear the per-puzzle record"; `perform` runs after "Replace".
     */
    asksBeforeReplacing(value, missing, perform) {
        const { ref, field, pick } = this.editor;
        const entry = this.entries.get(ref);
        const published = this.round.resultsPublished === true;

        if (entry === undefined || field !== RESULT || this.replaceDialog !== null || (!published && (!this.filledAtOpen || this.replaceConfirmed))) {
            return false;
        }

        const result = pick ? value.result : value;
        const missingSaved = this.shown(entry, MISSING_PIECES);
        const missingChange = pick ? null : missingPiecesChange(result, missing, missingSaved);
        const replaced = replacedEntries([
            { ref, field: RESULT, from: this.shown(entry, RESULT), to: result },
            { ref, field: PUZZLES, from: this.shown(entry, PUZZLES), to: pick ? value.puzzles : this.shown(entry, PUZZLES) },
            // Only a finished result has a count of its own - one cleared with the result is no second change
            { ref, field: MISSING_PIECES, from: missingSaved, to: missingChange === null ? missingSaved : missingChange.to },
        ]);

        if (replaced.length === 0) {
            return false;
        }

        const labels = (puzzles) => (this.pickFormat() === null ? '' : recordChips(this.pickFormat(), puzzles).map((chip) => chip.label).join(' + '));
        this.replaceDialog = openReplaceDialog(replaceQuestion(new ReplaceTexts(this.replaceTextsValue), {
            replaced,
            roundName: this.round.name ?? '',
            published,
            existing: [...this.entries.values()].filter((candidate) => (candidate.result ?? null) !== null).length,
            describe: (values) => [this.formatResult(values.result, values.missing_pieces, entryPieces(this.pickFormat(), this.round.piecesCount ?? null, values.puzzles ?? null)), labels(values.puzzles)].filter(Boolean).join(' · '),
            nameOf: () => entry.displayName ?? '',
        }));
        this.replaceDialog.result.then((answer) => {
            this.replaceDialog = null;

            if (!this.element.isConnected || this.editor === null || this.editor.ref !== ref) {
                return;
            }

            if (answer === 'replace') {
                this.replaceConfirmed = true;
                perform();
            } else if (document.activeElement === document.body) {
                // (The dialog gives the focus back by itself - unless a live update redrew the row under it)
                this.editorForm()?.querySelector('[data-editor-input]')?.focus();
            }
        });

        return true;
    }

    commitEditor(value, missing = undefined) {
        const entry = this.entries.get(this.editor.ref);
        // A result online timing recorded by itself: the organiser's save makes it theirs, the same value too (venue.md §4)
        const adopt = this.editor.field === RESULT && entry?.enteredAutomatically === true;
        // Who played (official-results.md "Who played"): after the result, in its group when the result changes too
        const lineUpChanged = entry !== undefined && this.editor.field === RESULT && asksLineUp(entry, this.round.category ?? null)
            ? lineUpChange(this.editor.pick ? value.result : value, this.editorLineUp(this.editorForm()), this.editor.lineUp?.seen ?? this.shown(entry, LINE_UP))
            : null;
        // `from` = what the editor showed when it opened; an own unsent value replaced here starts from the server's (as
        // the pieces missing below) - taken out before the result is set, so its old group never takes the new result along
        const lineUpFrom = lineUpChanged === null ? null : (this.pending.get(this.editor.ref, LINE_UP) === null && this.editor.lineUp !== undefined ? this.editor.lineUp.seen : this.serverValue(entry, LINE_UP));

        if (lineUpChanged !== null) {
            this.pending.discard(this.editor.ref, LINE_UP);
        }

        const queueLineUp = (group) => {
            if (lineUpChanged !== null) {
                this.pending.set(this.editor.ref, LINE_UP, lineUpChanged.to, lineUpFrom, group);
            }
        };
        const missingChange = entry !== undefined && !this.editor.pick && this.editor.field === RESULT
            ? missingPiecesChange(value, missing, this.editor.missing?.seen ?? this.shown(entry, MISSING_PIECES))
            : null;

        if (missingChange !== null) {
            // Finished with pieces missing (toolkit T6): with a changed time one group, the result first - the server checks
            // the entry is finished at that point; alone (the time stays) just the count
            const group = `missing:${this.editor.ref}`;
            const resultChanges = !sameValue(value, this.shown(entry, RESULT));
            // `from` = the count the editor showed when it opened, never the one merged in since (reliability F2, D7); an
            // own unsent count replaced here starts from the server's, as before
            const missingFrom = this.pending.get(this.editor.ref, MISSING_PIECES) === null && this.editor.missing !== undefined
                ? this.editor.missing.seen
                : this.serverValue(entry, MISSING_PIECES);
            this.pending.discard(this.editor.ref, MISSING_PIECES);
            this.pending.set(this.editor.ref, RESULT, value, this.editor.seen, resultChanges ? group : null, adopt);
            this.pending.set(this.editor.ref, MISSING_PIECES, missingChange.to, missingFrom, resultChanges ? group : null);
            queueLineUp(resultChanges ? group : null);
            this.closeEditor(true);
            this.flush();

            return;
        }

        if (this.entries.has(this.editor.ref)) {
            if (this.editor.pick) {
                // One group: the server applies the result and the record together or not at all (A rule 7), and
                // the desk never sends one without the other
                const group = `puzzles:${this.editor.ref}`;
                this.pending.set(this.editor.ref, RESULT, value.result, this.editor.seen, group, adopt);
                this.pending.set(this.editor.ref, PUZZLES, value.puzzles, this.editor.puzzles.seen, group);
                queueLineUp(group);
            } else if (lineUpChanged !== null && !sameValue(value, this.shown(entry, RESULT))) {
                // A changed result and who played: one group, the result first
                const group = `line_up:${this.editor.ref}`;
                this.pending.set(this.editor.ref, RESULT, value, this.editor.seen, group, adopt);
                queueLineUp(group);
            } else {
                saveEditorValue(this.pending, { ...this.editor, adopt }, value);
                queueLineUp(null);
            }
        }

        this.closeEditor(true);
        this.flush();
    }

    /**
     * Somebody else's value of the edited field that arrived while the editor was open (a live update, or a conflict
     * answer to the organiser's earlier value) - or null.
     */
    editorMeanwhile() {
        if (this.editor === null) {
            return null;
        }

        const entry = this.entries.get(this.editor.ref);

        if (entry === undefined) {
            return null;
        }

        const result = savedMeanwhile(this.pending, this.editor, {
            value: this.serverValue(entry, this.editor.field),
            enteredBy: this.editor.field === RESULT ? (entry.enteredBy ?? null) : null,
        });

        if (result !== null || this.editor.puzzles === undefined) {
            return result === null ? null : { ...result, field: this.editor.field };
        }

        // The record of a `pick` round entry changed meanwhile (a judge chose the puzzles) - the organiser decides too
        const puzzles = savedMeanwhile(this.pending, this.editor.puzzles, { value: this.serverValue(entry, PUZZLES), enteredBy: entry.enteredBy ?? null });

        return puzzles === null ? null : { ...puzzles, field: PUZZLES };
    }

    renderEditorMeanwhile() {
        const slot = this.editorForm()?.querySelector('[data-editor-meanwhile]');

        if (!slot) {
            return;
        }

        const meanwhile = this.editorMeanwhile();
        const key = meanwhile === null ? '' : JSON.stringify(meanwhile);

        if (slot.dataset.shown === key) {
            return;
        }

        slot.dataset.shown = key;
        slot.hidden = meanwhile === null;

        if (meanwhile === null) {
            slot.replaceChildren();

            return;
        }

        const theirs = this.formatField(meanwhile.field ?? this.editor.field, meanwhile.current);
        const who = meanwhile.enteredBy?.name;
        const text = who ? this.t('conflict_by', { name: who, value: theirs }) : this.t('conflict', { value: theirs });

        slot.innerHTML = `<i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(text)}
            <span class="d-inline-flex gap-1 ms-1">
                <button type="button" class="btn btn-sm btn-outline-danger py-0" data-editor-keep-mine data-action="results-desk#editorKeepMine">${escapeHtml(this.t('keep_mine'))}</button>
                <button type="button" class="btn btn-sm btn-outline-secondary py-0" data-action="results-desk#editorTakeTheirs">${escapeHtml(this.t('take_theirs'))}</button>
            </span>`;
    }

    /**
     * "Keep mine" next to the editor: the organiser saw the other value and saves theirs over it.
     */
    editorKeepMine() {
        if (this.editor === null) {
            return;
        }

        const outcome = this.editorValue();

        if (outcome.error !== undefined) {
            this.editorPreview(true);
            this.editorForm()?.querySelector('[data-editor-input]')?.focus();

            return;
        }

        const entry = this.entries.get(this.editor.ref);

        if (entry !== undefined) {
            const puzzles = this.editor.puzzles;
            this.editor = keepMineInEditor(this.pending, this.editor, this.serverValue(entry, this.editor.field));

            if (puzzles !== undefined) {
                this.editor.puzzles = keepMineInEditor(this.pending, puzzles, this.serverValue(entry, PUZZLES));
            }
        }

        this.commitEditor(outcome.value);
    }

    /**
     * "Take theirs" next to the editor: the organiser's value is dropped, the other one stays.
     */
    editorTakeTheirs() {
        if (this.editor === null) {
            return;
        }

        for (const field of this.editor.puzzles !== undefined ? [this.editor.field, PUZZLES] : [this.editor.field]) {
            const cell = this.pending.get(this.editor.ref, field);

            if (cell !== null && cell.status === 'conflict') {
                this.pending.discard(this.editor.ref, field);
            }
        }

        this.closeEditor(true);
    }

    cancelEditor() {
        this.closeEditor(true);
    }

    closeEditor(refocus) {
        if (this.editor === null) {
            return;
        }

        const { ref, field } = this.editor;
        const row = this.rows.get(ref);

        if (row !== undefined) {
            delete row.dataset.editing;
            row.dataset.html = '';
        }

        this.editor = null;
        this.frozenOrder = null;
        this.render();

        if (refocus) {
            const key = `${field === RESULT ? 'result' : 'table'}:${ref}`;
            const cell = [...this.tbodyTarget.querySelectorAll('[data-focus-key]')].find((element) => element.dataset.focusKey === key);
            cell?.focus({ preventScroll: true });

            // Corrected, it may stand at another rank now: the page goes along
            const place = row?.getBoundingClientRect();

            if (place && (place.bottom < 0 || place.top > window.innerHeight)) {
                row.scrollIntoView({ block: 'center' });
            }
        }
    }

    /**
     * The "Extra time" label after a ranked result marked so (extra-time.md) - shown values, so an unsent switch shows. The
     * shared label the server drew (`extraTimeLabel`), never markup of its own
     */
    extraTimeHtml(entry) {
        const result = this.shown(entry, RESULT);

        return this.shown(entry, EXTRA_TIME) === true && rankedResult(result) ? this.extraTimeLabelValue : '';
    }

    /**
     * The row menu's switch of the mark - only in a round with extra time and for a time or pieces placed: the online
     * confirmation sets it, a host corrects it here (extra-time.md "The desk")
     */
    extraTimeMenuHtml(entry) {
        if (!Number.isInteger(this.round.extraMinutes) || !rankedResult(this.shown(entry, RESULT))) {
            return '';
        }

        const marked = this.shown(entry, EXTRA_TIME) === true;

        return `<button type="button" class="mng-menu-item" data-action="results-desk#toggleExtraTime" data-ref="${escapeHtml(entry.ref)}" data-results-desk-extra-time="${marked ? 'on' : 'off'}">${this.extraTimeIconValue}${escapeHtml(this.t(marked ? 'extra_time_unmark' : 'extra_time_mark'))}</button>`;
    }

    toggleExtraTime(event) {
        const ref = event.currentTarget.dataset.ref;
        const entry = this.entries.get(ref);

        if (entry === undefined) {
            return;
        }

        // `from` = the mark the menu showed
        const marked = this.shown(entry, EXTRA_TIME) === true;
        this.pending.set(ref, EXTRA_TIME, !marked, marked);
        this.render();
        this.flush();
    }

    toggleQualified(event) {
        const ref = event.currentTarget.dataset.ref;
        const entry = this.entries.get(ref);

        if (entry === undefined) {
            return;
        }

        // `from` = the mark the organiser saw before the click (a row with an open editor is not redrawn meanwhile)
        this.pending.set(ref, QUALIFIED, event.currentTarget.checked, !event.currentTarget.checked);
        this.render();
        this.flush();
    }

    keepMine(event) {
        this.pending.keepMine(event.currentTarget.dataset.ref, event.currentTarget.dataset.field);
        this.render();
        this.flush();
    }

    takeTheirs(event) {
        this.pending.discard(event.currentTarget.dataset.ref, event.currentTarget.dataset.field);
        this.render();
    }

    keepAllMine() {
        this.pending.list().filter((cell) => cell.status === 'conflict').forEach((cell) => this.pending.keepMine(cell.ref, cell.field));
        this.render();
        this.flush();
    }

    takeAllTheirs() {
        this.pending.list().filter((cell) => cell.status === 'conflict').forEach((cell) => this.pending.discard(cell.ref, cell.field));
        this.render();
    }

    retryCell(event) {
        this.pending.retry(event.currentTarget.dataset.ref, event.currentTarget.dataset.field);
        this.render();
        this.flush();
    }

    discardCell(event) {
        this.pending.discard(event.currentTarget.dataset.ref, event.currentTarget.dataset.field);
        this.render();
    }

    filterChanged() {
        this.renderTable();
    }

    /**
     * The entry the desk shows at a table number, other than `exceptRef`.
     */
    tableHolder(number, exceptRef) {
        if (!Number.isInteger(number)) {
            return null;
        }

        for (const entry of this.entries.values()) {
            if (entry.ref !== exceptRef && this.shown(entry, TABLE) === number) {
                return entry;
            }
        }

        return null;
    }

    /**
     * "Swap them": the refused table number goes to this entry and the holder gets this entry's number - both changes
     * in one request, checked by the server after the whole set (review2-b m6).
     */
    swapTables(event) {
        const ref = event.currentTarget.dataset.ref;
        const holder = this.entries.get(event.currentTarget.dataset.holder);
        const entry = this.entries.get(ref);
        const cell = this.pending.get(ref, TABLE);

        if (!holder || !entry || cell === null || cell.status !== 'error') {
            return;
        }

        // The holder's number is the one the refusal named - what the organiser saw them hold
        this.pending.set(holder.ref, TABLE, cell.base ?? null, cell.to);
        this.pending.retry(ref, TABLE);
        this.render();
        this.flush();
    }

    async takeOut(event) {
        const ref = event.currentTarget.dataset.ref;
        const entry = this.entries.get(ref);

        if (entry === undefined || !window.confirm(this.t('take_out_confirm', { name: entry.displayName ?? '' }))) {
            return;
        }

        const answer = await officialResultsRequest(this.urlsValue.takeOut, {
            method: 'POST',
            body: { entry: ref },
            csrfToken: this.csrfTokenValue,
        });

        if (answer.kind === 'ok') {
            this.entries.delete(ref);
            [RESULT, TABLE, QUALIFIED, PUZZLES, EXTRA_TIME].forEach((field) => this.pending.discard(ref, field));
            this.generation++;
            this.updateRound(answer.data.round);
            this.render();
            this.toast(this.t('take_out_done', { name: entry.displayName ?? '' }), 'success');

            return;
        }

        if (answer.kind === 'auth') {
            this.transport = 'auth';
            this.renderSync();
        } else if (isGone(answer)) {
            this.goneAway();
        }

        this.toast(answer.data?.message ?? this.t(answer.kind === 'offline' ? 'publish_offline' : 'error_request'), 'error');
        this.resync();
    }

    // ---------------------------------------------------------------- saving

    async flush() {
        if (this.flushing || this.transport === 'auth' || this.transport === 'forbidden' || this.transport === 'gone') {
            this.renderSync();

            return;
        }

        const changes = this.pending.take(newClientId, MAX_CHANGES_PER_REQUEST);

        if (changes.length === 0) {
            this.render();

            return;
        }

        clearTimeout(this.retryTimer);
        this.flushing = true;
        this.render();

        const answer = await officialResultsRequest(this.urlsValue.record, {
            method: 'POST',
            body: { changes },
            csrfToken: this.csrfTokenValue,
        });

        this.flushing = false;

        if (answer.kind === 'ok') {
            this.transport = 'ok';
            this.retryIndex = 0;

            const now = Date.now();
            const corrected = changes.filter((change) => change.field === RESULT && (change.from ?? null) !== null).map((change) => change.entry);
            for (const outcome of answer.data.outcomes ?? []) {
                this.pending.settle(outcome);

                if (outcome.entry) {
                    this.ownWrites.set(outcome.entry, now);
                }
            }

            // Anything the answer did not mention was not saved - shown as such, never sent in a loop
            this.pending.failInFlight(this.t('error_request'));
            this.mergeEntries(answer.data.entries ?? [], false);
            this.sayCorrected(corrected);
        } else if (answer.kind === 'auth') {
            this.pending.retryInFlight();
            this.transport = 'auth';
        } else if (answer.kind === 'forbidden') {
            this.pending.retryInFlight();
            this.transport = 'forbidden';
        } else if (isGone(answer)) {
            this.pending.failInFlight(answer.data?.message ?? this.t('error_request'));
            this.goneAway();
        } else if (answer.kind === 'client') {
            this.pending.failInFlight(answer.data?.message ?? this.t('error_request'));
        } else {
            this.pending.retryInFlight();
            this.transport = answer.kind;
            this.scheduleRetry();
        }

        this.render();

        if (this.transport === 'ok' && this.pending.hasQueued()) {
            this.flush();
        }
    }

    /** A corrected result moves its row to another rank: which one it was, and where it is now */
    sayCorrected(refs) {
        const entry = this.rankedEntries().find((candidate) => refs.includes(candidate.ref) && this.pending.get(candidate.ref, RESULT) === null && candidate.result !== null);

        if (entry === undefined) {
            return;
        }

        const rank = rankParts(this.usesDivisions() ? { ...entry, division: entry.division ?? null } : { rank: entry.rank });
        const result = this.formatResult(entry.result, this.shown(entry, MISSING_PIECES), this.entryPieces(entry));
        this.toast(rank === null
            ? this.t('corrected', { name: entry.displayName ?? '', result })
            : this.t('corrected_rank', { name: entry.displayName ?? '', result, rank: rank.main ?? rank.overall }), 'success');
    }

    scheduleRetry() {
        clearTimeout(this.retryTimer);
        const seconds = RETRY_SECONDS[Math.min(this.retryIndex, RETRY_SECONDS.length - 1)];
        this.retryIndex++;
        this.retryTimer = setTimeout(() => this.flush(), seconds * 1000);
    }

    retryNow() {
        if (this.transport === 'gone') {
            return;
        }

        this.transport = 'ok';
        this.retryIndex = 0;
        this.flush();
        this.resync();
    }

    /**
     * The round's state again - one request at a time (a call meanwhile gets that one). Resolves to the answer's kind.
     */
    resync() {
        // The round is gone - nothing to ask for any more
        if (this.transport === 'gone') {
            return Promise.resolve('client');
        }

        if (this.resyncing === null) {
            this.resyncing = this.fetchState().finally(() => {
                this.resyncing = null;
            });
        }

        return this.resyncing;
    }

    async fetchState() {
        let answer;

        for (let attempt = 0; ; attempt++) {
            const generation = this.generation;
            answer = await officialResultsRequest(this.urlsValue.state);

            // Newer entries arrived while the state was on its way - it may be older than them: ask again
            if (answer.kind !== 'ok' || this.generation === generation || attempt >= 3) {
                break;
            }
        }

        if (!this.element.isConnected) {
            return answer.kind;
        }

        if (answer.kind === 'ok') {
            this.replaceEntries(answer.data.entries ?? []);
            this.plannedPuzzles = answer.data.plannedPuzzles ?? {};
            this.substituteNotCountedIn = answer.data.substituteNotCountedIn ?? [];
            this.updateRound(answer.data.round);
            // A fresh token: the stream is renewed with it in its last minutes, or opened again if it is down
            this.events.update(answer.data.mercure ?? null);

            if (this.transport === 'offline' || this.transport === 'server') {
                // The server answers again - send what waits
                this.transport = 'ok';
                this.flush();
            }

            this.render();
        } else if (answer.kind === 'auth' || answer.kind === 'forbidden') {
            // A token is only for whoever may still edit the event: no stream until a state answers again
            this.events.suspend();

            if (answer.kind === 'auth') {
                this.transport = 'auth';
                this.renderSync();
            }
        } else if (isGone(answer)) {
            this.goneAway();
        }

        return answer.kind;
    }

    /**
     * The round was deleted (or never existed): nothing of it can be read or saved any more - the page says so and
     * stops asking (no stream, no minute refresh, no retries).
     */
    goneAway() {
        if (this.transport === 'gone') {
            return;
        }

        this.transport = 'gone';
        this.events.close();
        clearInterval(this.resyncInterval);
        clearTimeout(this.retryTimer);
        clearTimeout(this.resyncTimer);
        this.renderSync();
    }

    // ---------------------------------------------------------------- events

    onMercure(event) {
        const detail = event.detail;

        if (!detail || detail.roundId !== this.round.id || typeof detail.type !== 'string') {
            return;
        }

        if (detail.type === 'official_results.entries') {
            this.mergeEntries(detail.entries ?? [], true);
            this.updateRound(detail.round);
            this.render();
        } else if (detail.type === 'official_results.refresh') {
            this.resync();
        } else if (detail.type === 'official_results.round') {
            this.updateRound(detail.round);
            this.render();
        }
    }

    onVisibility() {
        if (document.visibilityState === 'hidden') {
            this.hiddenSince = Date.now();

            return;
        }

        if (this.hiddenSince !== null && Date.now() - this.hiddenSince > 10000) {
            this.resync();
        }

        this.hiddenSince = null;
    }

    onOnline() {
        if (this.transport === 'offline' || this.transport === 'server') {
            this.transport = 'ok';
        }

        this.retryIndex = 0;
        this.flush();
        this.resync();
    }

    /**
     * The advance dialog asks before planning: qualified marks of this page that are not saved yet are not in the plan.
     */
    onUnsavedMarks(event) {
        if (event.detail && typeof event.detail.count === 'number') {
            event.detail.count += this.pending.list().filter((cell) => cell.field === QUALIFIED).length;
        }
    }

    onBeforeUnload(event) {
        if (!this.pending.isEmpty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    }

    onBeforeVisit(event) {
        if (!this.pending.isEmpty() && !window.confirm(this.t('leave_unsaved'))) {
            event.preventDefault();
        }
    }

    switchRound(event) {
        const url = event.currentTarget.value;

        if (url) {
            window.location.assign(url);
        }
    }

    // ---------------------------------------------------------------- qualification helpers

    /**
     * "Advance the qualified" of a ⋯ menu: its dialog stands outside the menu (advance_qualified_controller.js)
     */
    openAdvance({ params }) {
        window.dispatchEvent(new CustomEvent('advance-qualified:open', { detail: { step: params?.step ?? null } }));
    }

    /** An empty final somebody is marked for: "Advance the qualified" is the one thing to do until they are in */
    waitsForAdvance() {
        return this.hasAdvanceButtonTarget && this.entries.size === 0 && this.round.resultsPublished !== true;
    }

    openHelper(event) {
        const button = event.currentTarget;
        const mode = button.dataset.helper;
        // An advancement step's "Mark top N" (competition toolkit A8) brings its N - and for "top N over all its rounds"
        // the address of the server's proposal; the review dialog and "Apply" are the same as by hand
        const preset = Math.floor(Number(button.dataset.helperCount) || 0);
        const presetUrl = mode === 'top' ? (button.dataset.helperPresetUrl ?? null) : null;
        this.helper = {
            mode,
            count: preset > 0 ? preset : (mode === 'top' ? Math.max(1, this.rankedEntries().filter((entry) => entry.qualified).length || 10) : 1),
            keepOthers: mode === 'country',
            include: new Map(),
            overall: presetUrl ? { url: presetUrl, answer: null, failed: false, requestId: 0 } : null,
        };

        this.helperBodyTarget.querySelectorAll('[data-helper-section]').forEach((section) => {
            section.hidden = section.dataset.helperSection !== mode;
        });

        const countInput = this.helperBodyTarget.querySelector(`[data-helper-section="${mode}"] [data-helper-count]`);
        if (countInput) {
            countInput.value = String(this.helper.count);
        }

        const keep = this.helperBodyTarget.querySelector('[data-helper-keep]');
        if (keep) {
            keep.checked = this.helper.keepOthers;
            keep.closest('[data-helper-keep-row]').hidden = mode === 'clear';
        }

        this.helperModalTarget.querySelector('[data-helper-title]').textContent = this.t(`helper_title_${mode}`);
        this.renderHelper();
        this.modal(this.helperModalTarget).show();

        if (this.helper.overall !== null) {
            this.loadOverallProposal();
        }
    }

    /**
     * "Top N over all the step's rounds" (competition toolkit A8): the server ranks every source round together by the
     * advancement seed (saved results); the dialog shows this round's part of it. The latest request wins.
     */
    async loadOverallProposal() {
        const helper = this.helper;
        const overall = helper?.overall;

        if (!overall) {
            return;
        }

        const requestId = ++overall.requestId;
        overall.answer = null;
        overall.failed = false;
        this.renderHelper();

        const separator = overall.url.includes('?') ? '&' : '?';
        const answer = await officialResultsRequest(`${overall.url}${separator}count=${encodeURIComponent(String(helper.count))}`);

        if (this.helper !== helper || overall.requestId !== requestId) {
            return;
        }

        if (answer.kind === 'ok') {
            overall.answer = answer.data;
        } else {
            overall.failed = true;
        }

        this.renderHelper();
    }

    helperChanged(event) {
        if (this.helper === null) {
            return;
        }

        const target = event.target;

        if (target.matches('[data-helper-count]')) {
            this.helper.count = Math.max(0, Math.floor(Number(target.value) || 0));
            this.helper.include = new Map();

            if (this.helper.overall !== null) {
                this.loadOverallProposal();

                return;
            }
        } else if (target.matches('[data-helper-keep]')) {
            this.helper.keepOthers = target.checked;
        } else if (target.matches('[data-helper-include]')) {
            // Only the summary changes - the list being ticked stays as it is (and keeps the focus)
            this.helper.include.set(target.dataset.ref, target.checked);
            this.renderHelper(false);

            return;
        }

        this.renderHelper();
    }

    /**
     * The helper's proposal for the current inputs: {selected: Set, decide: [{ref, why, proposed}], countries}.
     */
    helperProposal() {
        const ranked = this.rankedEntries();
        const helper = this.helper;

        if (helper.mode === 'clear') {
            return { selected: new Set(), decide: [], countries: [] };
        }

        if (helper.mode === 'top') {
            const proposal = helper.overall !== null ? overallForRound(helper.overall.answer, ranked) : topN(ranked, helper.count);
            const tied = new Set(proposal.tiedAtCut);

            return {
                selected: new Set(proposal.selected.filter((ref) => !tied.has(ref) || helper.include.get(ref) !== false)),
                decide: proposal.tiedAtCut.map((ref) => ({ ref, why: 'tie', proposed: helper.include.get(ref) !== false })),
                countries: [],
            };
        }

        const proposal = bestOfEachCountry(ranked, helper.count);
        const tied = new Set(proposal.tiedAtCut);
        const selected = new Set(proposal.selected.filter((ref) => !tied.has(ref) || helper.include.get(ref) !== false));

        for (const ref of proposal.withoutCountry) {
            if (helper.include.get(ref) === true) {
                selected.add(ref);
            }
        }

        return {
            selected,
            decide: [
                ...proposal.tiedAtCut.map((ref) => ({ ref, why: 'tie', proposed: helper.include.get(ref) !== false })),
                ...proposal.withoutCountry.map((ref) => ({ ref, why: 'no_country', proposed: helper.include.get(ref) === true })),
            ],
            countries: proposal.countries,
        };
    }

    renderHelper(withLists = true) {
        // An advancement step's overall proposal is on its way (or failed): nothing to review or apply yet
        if (this.helper.overall !== null && this.helper.overall.answer === null) {
            const decide = this.helperBodyTarget.querySelector('[data-helper-decide]');
            if (decide) {
                decide.innerHTML = '';
            }

            this.helperSummaryTarget.innerHTML = `<p class="text-body-secondary mb-0">${escapeHtml(this.t(this.helper.overall.failed ? 'step_overall_failed' : 'step_overall_loading'))}</p>`;
            this.helperApplyTarget.disabled = true;

            return;
        }

        const ranked = this.rankedEntries();
        const byRef = new Map(ranked.map((entry) => [entry.ref, entry]));
        const proposal = this.helperProposal();
        const diff = qualificationDiff(ranked, proposal.selected, this.helper.mode !== 'clear' && this.helper.keepOthers);
        this.helper.diff = diff;

        const label = (ref) => {
            const entry = byRef.get(ref);

            return entry ? `${entry.rank ?? '–'}. ${escapeHtml(entry.displayName)}${entry.result ? ` <span class="text-body-secondary">${escapeHtml(this.formatResult(entry.result))}</span>` : ''}` : '';
        };

        const decideTarget = this.helperBodyTarget.querySelector('[data-helper-decide]');
        if (decideTarget && withLists) {
            const ties = proposal.decide.filter((item) => item.why === 'tie');
            const noCountry = proposal.decide.filter((item) => item.why === 'no_country');
            const list = (items) => items.map((item) => `<div class="form-check">
                <input class="form-check-input" type="checkbox" id="helper-${escapeHtml(item.ref)}" data-helper-include data-ref="${escapeHtml(item.ref)}" ${item.proposed ? 'checked' : ''}>
                <label class="form-check-label" for="helper-${escapeHtml(item.ref)}">${label(item.ref)}</label>
            </div>`).join('');

            decideTarget.innerHTML = [
                ties.length > 0 ? `<div class="alert alert-warning py-2 mb-2"><div class="fw-semibold mb-1">${escapeHtml(this.tc('helper_ties', ties.length))}</div>${list(ties)}</div>` : '',
                noCountry.length > 0 ? `<div class="alert alert-secondary py-2 mb-2"><div class="fw-semibold mb-1">${escapeHtml(this.tc('helper_no_country', noCountry.length))}</div>${list(noCountry)}</div>` : '',
            ].join('');
        }

        const countriesTarget = this.helperBodyTarget.querySelector('[data-helper-countries]');
        if (countriesTarget && withLists) {
            countriesTarget.hidden = this.helper.mode !== 'country' || proposal.countries.length === 0;
            countriesTarget.innerHTML = proposal.countries.map((country) => `<li class="mb-1">${this.flagsHtml([country.country])} <span class="fw-semibold">${escapeHtml(this.countriesValue[country.country] ?? country.country.toUpperCase())}</span>: ${country.selected.map((ref) => escapeHtml(byRef.get(ref)?.displayName ?? '')).join(', ')}</li>`).join('');
        }

        const listOf = (refs) => refs.map((ref) => `<li>${label(ref)}</li>`).join('');
        const qualifiedNow = ranked.filter((entry) => entry.qualified === true).length;
        const total = qualifiedNow + diff.mark.length - diff.unmark.length;
        this.helperSummaryTarget.innerHTML = `${this.helper.overall !== null ? `<p class="small text-body-secondary mb-2">${escapeHtml(this.t('step_overall_note'))}</p>` : ''}<p class="fw-semibold mb-2">${escapeHtml(this.t('helper_diff', { mark: diff.mark.length, unmark: diff.unmark.length, total }))}</p>
            ${diff.mark.length > 0 ? `<details><summary>${escapeHtml(this.tc('helper_will_mark', diff.mark.length))}</summary><ul class="small mb-2">${listOf(diff.mark)}</ul></details>` : ''}
            ${diff.unmark.length > 0 ? `<details><summary>${escapeHtml(this.tc('helper_will_unmark', diff.unmark.length))}</summary><ul class="small mb-2">${listOf(diff.unmark)}</ul></details>` : ''}`;

        this.helperApplyTarget.disabled = diff.mark.length + diff.unmark.length === 0;
    }

    applyHelper() {
        if (this.helper?.diff === undefined) {
            return;
        }

        const { mark, unmark } = this.helper.diff;

        for (const [refs, to] of [[mark, true], [unmark, false]]) {
            for (const ref of refs) {
                const entry = this.entries.get(ref);

                if (entry !== undefined) {
                    // The helper's diff only lists marks it showed the other way round: that is what the organiser saw
                    this.pending.set(ref, QUALIFIED, to, !to);
                }
            }
        }

        this.modal(this.helperModalTarget).hide();
        this.helper = null;
        this.render();
        this.flush();
        this.toast(this.t('helper_applied', { mark: mark.length, unmark: unmark.length }), 'info');
    }

    /**
     * An advancement step's "Advance" (competition toolkit A8): the Advance dialog on this page opens prefilled from
     * the step (advance_qualified_controller.js `openStep`) - the dry run, plan hash and apply are unchanged.
     */
    advanceStep(event) {
        let step;

        try {
            step = JSON.parse(event.currentTarget.dataset.step ?? 'null');
        } catch {
            return;
        }

        window.dispatchEvent(new CustomEvent('advance-qualified:open-step', { detail: { step } }));
    }

    // ---------------------------------------------------------------- publishing

    openPublish(event) {
        this.publishAction = event.currentTarget.dataset.publishAction === 'unpublish' ? 'unpublish' : 'publish';
        const ranked = this.rankedEntries();
        const uncheckedLine = this.element.querySelector('[data-advance-unchecked-entries]');
        const { missing, held, unchecked } = missingAtPublish(ranked, heldRefs(this.element.querySelector('[data-advance-held-entries]')?.dataset.advanceHeldEntries), heldRefs(uncheckedLine?.dataset.advanceUncheckedEntries));
        const withoutResult = missing.length + unchecked.length;
        const unsaved = this.pending.counts().total;
        const lines = [];

        if (this.publishAction === 'publish') {
            // Who is missing comes first: the one thing that may still be done before everybody sees it
            if (missing.length > 0) {
                lines.push(`<div class="results-desk-missing" data-publish-missing><strong>${escapeHtml(this.tc('publish_missing', missing.length, { total: ranked.length, names: this.namesOf(missing) }))}</strong> ${escapeHtml(this.t('publish_missing_later'))}</div>`);
            }

            // Solved in advance and sent: there is a time, nobody has looked at it yet
            if (unchecked.length > 0) {
                lines.push(`<div class="results-desk-missing" data-publish-unchecked><strong>${escapeHtml(this.tc('publish_unchecked', unchecked.length, { names: this.namesOf(unchecked) }))}</strong> <a href="${escapeHtml(uncheckedLine.dataset.advanceUncheckedUrl)}">${escapeHtml(uncheckedLine.textContent.trim())}</a></div>`);
            }

            if (held > 0) {
                lines.push(`<p class="mb-2" data-publish-held><i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>${escapeHtml(this.tc('publish_held', held))}</p>`);
            }

            const withoutPuzzle = ranked.filter((entry) => this.lacksPuzzle(entry));

            if (withoutPuzzle.length > 0) {
                lines.push(`<div class="results-desk-missing" data-publish-no-puzzle><strong>${escapeHtml(this.tc('publish_no_puzzle', withoutPuzzle.length, { names: this.namesOf(withoutPuzzle) }))}</strong></div>`);
            }

            lines.push(`<p class="mb-2">${escapeHtml(this.t('publish_public'))} ${escapeHtml(this.round.resultsFirstPublishedAt ? this.t('publish_no_new_notification') : this.t('publish_notification'))}</p>`);

            if (this.competition.isPubliclyVisible === false) {
                lines.push(`<div class="alert alert-info py-2 mb-2"><i class="bi bi-eye-slash me-1" aria-hidden="true"></i>${escapeHtml(this.t('publish_not_public'))}</div>`);
            }

            if (withoutResult > 0) {
                // A standing scores them as no-shows once this is published (world-series-rules.md W1-b)
                if (Array.isArray(this.round.noShowStandings) && this.round.noShowStandings.length > 0) {
                    lines.push(`<div class="alert alert-warning py-2 mb-2" data-publish-no-shows><i class="bi bi-person-x me-1" aria-hidden="true"></i>${escapeHtml(this.tc('publish_no_shows', withoutResult, { standing: this.round.noShowStandings.join(', ') }))}</div>`);
                }
            }

            if (this.revealMissedCount() > 0 && typeof this.urlsValue.missedReveal === 'string') {
                lines.push(`<div class="border rounded p-2 mb-2" data-reveal-missed-offer><span class="small text-body-secondary">${escapeHtml(this.t('reveal_missed_loading'))}</span></div>`);
            }
        } else {
            lines.push(`<p>${escapeHtml(this.t('unpublish_intro'))}</p>`);
        }

        if (unsaved > 0) {
            lines.push(`<div class="alert alert-danger py-2 mb-0"><i class="bi bi-cloud-slash me-1" aria-hidden="true"></i>${escapeHtml(this.tc('publish_unsaved', unsaved))}</div>`);
        }

        const missingSome = this.publishAction === 'publish' && withoutResult > 0;
        this.publishModalTitleTarget.textContent = this.t(this.publishAction === 'publish' ? 'publish_title' : 'unpublish_title', { round: this.round.name ?? '' });
        this.publishModalBodyTarget.innerHTML = lines.join('');
        this.publishConfirmTarget.textContent = this.t(this.publishAction === 'unpublish' ? 'unpublish_confirm' : (missingSome ? 'publish_confirm_missing' : 'publish_confirm'), { done: ranked.length - withoutResult - held, total: ranked.length });
        this.publishConfirmTarget.className = `btn ${this.publishAction === 'unpublish' ? 'btn-outline-danger' : (missingSome && !this.nobodyEntersTheRest() ? 'btn-outline-primary' : 'btn-primary')}`;

        if (this.hasPublishEnterTarget) {
            this.publishEnterTarget.hidden = !missingSome || missing.length === 0;
            this.publishEnterTarget.classList.toggle('btn-primary', !this.nobodyEntersTheRest());
            this.publishEnterTarget.classList.toggle('btn-outline-secondary', this.nobodyEntersTheRest());
        }
        this.publishConfirmTarget.disabled = false;
        this.revealOffer = null;
        this.modal(this.publishModalTarget).show();
        this.loadRevealOffer();
    }

    /** The first five of them, with their tables: "Interlock (table 12), Nina Frost and 3 more" */
    namesOf(missing) {
        const names = missing.slice(0, PUBLISH_NAMES).map((entry) => (this.showsTables() && Number.isInteger(entry.tableNumber)
            ? this.t('publish_at_table', { name: entry.displayName ?? '', table: this.tableName(entry.tableNumber) })
            : (entry.displayName ?? '')));

        return names.join(', ') + (missing.length > names.length ? ` ${this.tc('publish_more_names', missing.length - names.length)}` : '');
    }

    /**
     * The hidden puzzles the publish may reveal too - names and how far each comes out (the same preview "Reveal now"
     * confirms against): asked when the dialog opens, never before. The box is UNTICKED, always: publishing alone
     * reveals nothing, and an early reveal is the one thing that must never happen.
     */
    async loadRevealOffer() {
        const box = this.publishModalBodyTarget.querySelector('[data-reveal-missed-offer]');

        if (box === null) {
            return;
        }

        this.revealOfferRequest += 1;
        const request = this.revealOfferRequest;
        const answer = await officialResultsRequest(this.urlsValue.missedReveal);

        if (request !== this.revealOfferRequest || !box.isConnected) {
            return;
        }

        const puzzles = answer.kind === 'ok' && Array.isArray(answer.data?.puzzles) ? answer.data.puzzles : null;

        if (puzzles === null || typeof answer.data.hash !== 'string') {
            box.innerHTML = `<span class="small text-body-secondary">${escapeHtml(this.t('reveal_missed_failed'))}</span>`;

            return;
        }

        if (puzzles.length === 0) {
            box.remove();

            return;
        }

        const items = puzzles.map((puzzle) => {
            const scope = this.t(`reveal_scope_${puzzle.scope}`);
            const until = typeof puzzle.hiddenElsewhereUntil === 'string' ? ` (${this.t('reveal_missed_elsewhere', { time: this.formatTime(puzzle.hiddenElsewhereUntil) })})` : '';

            return `<li data-reveal-missed-item>${escapeHtml(puzzle.name)} – <span class="text-body-secondary">${escapeHtml(scope + until)}</span></li>`;
        });

        box.innerHTML = `<div class="form-check mb-1">`
            + `<input class="form-check-input" type="checkbox" id="results-desk-reveal-missed" data-reveal-missed-checkbox>`
            + `<label class="form-check-label fw-semibold" for="results-desk-reveal-missed">${escapeHtml(this.tc('reveal_missed_checkbox', puzzles.length))}</label>`
            + `</div><ul class="small mb-1 ps-4">${items.join('')}</ul>`
            + `<div class="form-text mt-0">${escapeHtml(this.t('reveal_missed_help'))}</div>`;
        this.revealOffer = { hash: answer.data.hash };
    }

    async confirmPublish() {
        const action = this.publishAction;

        if (action === null) {
            return;
        }

        const revealTicked = action === 'publish'
            && this.revealOffer !== null
            && this.publishModalBodyTarget.querySelector('[data-reveal-missed-checkbox]')?.checked === true;
        const body = revealTicked ? { revealMissed: true, revealHash: this.revealOffer.hash } : {};

        this.publishConfirmTarget.disabled = true;
        const answer = await officialResultsRequest(action === 'publish' ? this.urlsValue.publish : this.urlsValue.unpublish, {
            method: 'POST',
            body,
            csrfToken: this.csrfTokenValue,
        });
        this.publishConfirmTarget.disabled = false;

        if (answer.kind === 'ok') {
            this.updateRound(answer.data.round);
            this.modal(this.publishModalTarget).hide();
            this.publishAction = null;
            this.render();
            this.revealOffer = null;

            if (answer.data.reveal === 'revealed') {
                this.toast(this.t('reveal_missed_revealed'), 'success');
            } else if (answer.data.reveal === 'changed') {
                this.toast(this.t('reveal_missed_changed'), 'warning');
            } else {
                this.toast(this.t(action === 'publish' ? 'published_toast' : 'unpublished_toast'), 'success');
            }

            return;
        }

        if (answer.kind === 'auth') {
            this.transport = 'auth';
            this.renderSync();
        } else if (isGone(answer)) {
            this.modal(this.publishModalTarget).hide();
            this.publishAction = null;
            this.goneAway();
            this.toast(answer.data.message, 'error');

            return;
        }

        this.toast(this.t(answer.kind === 'auth' ? 'pill_sign_in' : (answer.kind === 'offline' ? 'publish_offline' : 'publish_failed')), 'error');
    }

    // ---------------------------------------------------------------- helpers

    modal(element) {
        return element ? Modal.getOrCreateInstance(element) : null;
    }

    toast(message, type) {
        document.dispatchEvent(new CustomEvent('toast:show', { detail: { message, type, duration: 4000 } }));
    }
}


function escapeHtml(value) {
    return String(value ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');
}

function normalise(value) {
    return String(value ?? '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .trim();
}
