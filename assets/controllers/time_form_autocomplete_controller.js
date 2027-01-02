import { Controller } from '@hotwired/stimulus';
import * as bootstrap from 'bootstrap';
import { realMatchesFirst, renderCreateOption } from '../tom_select_create_option.js';
import { holdStill } from '../keep_place.js';
import { hideListFailed, isListFailedShown, showListFailed } from '../tom_select_list_failed.js';
import { showListHelp } from '../tom_select_list_help.js';
import { sayNothingFoundInList } from '../tom_select_nothing_found.js';
import { ownIcon, ownIconHtml } from '../own_icon.js';
import { scrollBehavior } from '../reduced_motion.js';
import { focusWithListShut, showThisField } from '../first_wrong_field.js';
import { focusNextField } from '../list_over_keyboard.js';
import { isTouchFirst } from '../datepicker_locale.js';
import { KEYBOARD_UP } from '../native_keyboard_keep.js';
import { checkTypedBarcode, typedDigits } from '../typed_barcode.js';
import { sameBrandName } from '../same_brand_name.js';
import { sayNotLoaded, showWaitingRows } from '../waiting_rows.js';

// Brand and puzzle show an option's `text` as HTML (`options_as_html`): whatever a player typed is escaped first
const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[char]));

// Options built by the server (BrandChoicesBuilder, PuzzleChoicesBuilder) or from server data carry a plain `name`
// and an HTML `text` escaped where it was built. Any other option is text a player typed - a new brand or puzzle,
// also when a refused form comes back with it - and is escaped here.
const isFromServer = (item) => typeof item.name === 'string';

// A list request whose answer has not even started after this long (a mobile connection gone quiet) is given up; once the
// answer is coming, a slow body gets LIST_TOTAL_TIMEOUT_MS in all (the brand list is ~80 KB compressed)
const LIST_TIMEOUT_MS = 10000;
const LIST_TOTAL_TIMEOUT_MS = 60000;
// An Enter in Puzzle is remembered this long while the chosen brand's puzzles are on their way. The request and its loading
// sign go on: a later answer is still taken
const PUZZLE_WAIT_MS = 10000;
// A missed scan asks Open Icecat (docs/features/barcode-scanner/missed-scan-suggestions.md): the server gives up after
// 2.5 s, the page after this - and shows "Looking it up…" only when the answer is not there quickly
const ICECAT_TIMEOUT_MS = 3000;
const ICECAT_SPINNER_DELAY_MS = 250;
// A code on many puzzles (a multipack: up to 44) shows this many, the rest on a tap
const SHARED_CODE_ROWS = 5;
// A new puzzle's name that says there are more in the box: "4 x 500", "2 in 1", "no. 3 of 4"
const SEVERAL_IN_A_BOX = /\b\d{1,2}\s*[x×]\s*\d{2,5}\b|\b\d{1,2}[\s-]*(?:in|v|en|dans)[\s-]*(?:1|one)\b|\b\d{1,2}\s*(?:of|von|de|sur|z)\s*\d{1,2}\b/i;
// A scanned code's lookup (puzzle_by_ean_search, docs/features/barcode-scanner/README.md "The add form after a read"):
// the scanner sheet closes with the read, "Looking up …" shows when the answer is slow, and a lookup without an answer
// after this long is given up and offered again - it stayed open and empty before, for good when the phone had no
// connection (2026-12-18)
const EAN_LOOKUP_TIMEOUT_MS = 15000;
const EAN_LOOKUP_SPINNER_DELAY_MS = 250;
// A barcode typed straight into "EAN code" is looked up once the typing pauses this long (codeTyped())
const TYPED_CODE_PAUSE_MS = 600;

// Codes are the same with and without their leading zeros
const bareCode = (code) => typedDigits(code).replace(/^0+/, '');

const renderOption = (item, escape) => `<div>${isFromServer(item) ? item.text : escape(item.text ?? item.value ?? '')}</div>`;

export default class extends Controller {
    // newPuzzleExtra: what belongs to a new puzzle outside its block - "+ name in another language" on the puzzle's
    // label line and the rows it adds
    static targets = ['brand', 'puzzle', 'newPuzzle', 'newPuzzleExtra', 'scannerModal', 'scannerMessage', 'eanInput', 'eanClear', 'eanErrors', 'sharedStatus', 'sameBox', 'sameBoxLabel', 'hideOptions', 'chosenCard', 'pickerCard', 'searchIcon'];

    static values = {
        eanSearchUrl: String,
        notFoundMessage: String,
        multipleBrandsMessage: String,
        multiplePuzzlesMessage: String,
        addNewBrandMessage: String,
        addNewPuzzleMessage: String,
        puzzleRequiredMessage: String,
        // The edit form moves a result to an existing puzzle only - no new brand, no new puzzle
        allowNew: { type: Boolean, default: true },
        // The edit form's picker stays closed until asked for - its brand's puzzles are fetched only then
        optionsOnDemand: { type: Boolean, default: false },
        // A missed scan's "Is it this one?" + Open Icecat (docs/features/barcode-scanner/missed-scan-suggestions.md):
        // the link sent beside the save when a suggested puzzle is chosen, the Icecat lookup (absent = switched off)
        suggestionLinkUrl: String,
        suggestionLinkToken: String,
        icecatUrl: String,
        suggestionTexts: { type: Object, default: {} },
        // One barcode on several puzzles (brands reuse codes): absent = switched off, a scan fills the pickers as before
        sharedCodeTexts: { type: Object, default: {} },
        // A code no puzzle has, kept for the puzzle picked by name (docs/features/barcode-scanner/typed-barcode.md):
        // absent = switched off, a missed scan is forgotten with the pick as before
        missedCodeTexts: { type: Object, default: {} },
        // The event creation wizard: a picker left empty is "Decide later" - the form goes out without a puzzle
        optional: { type: Boolean, default: false },
        // The edit form: the result's own puzzle ({brand, option}) stays selectable where its brand's list leaves it
        // out - a secret puzzle is never listed
        ownPuzzle: { type: Object, default: {} },
        // The add form after a refused save: the picked puzzle's option (the row its brand's list gives it), so the
        // picker shows its name - not its id - until that list has come
        chosenPuzzle: { type: Object, default: {} },
    };

    uuidRegex= /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

    initialBrandValue = '';
    initialPuzzleValue = '';
    _puzzleOptionsFetchPromise = null; // Track the current fetch promise for puzzle options
    // The number of the latest request for a brand's puzzles - an answer to an older one is ignored
    _puzzleRequest = 0;
    // The player chose a brand and its puzzles are on their way - {enter: {event, text} | null, late, timer}
    _puzzleWait = null;
    // The chosen brand's puzzles could not be loaded: "… Try again" (_showPuzzlesFailed())
    _puzzlesFailed = false;
    // The brand's puzzles are all in the list: only then "Nothing found" is true (tom_select_nothing_found.js)
    _puzzlesKnown = false;
    // The brand being set right now was typed by the player (Enter, Tab or leaving the field), not set by a script
    _brandTyped = false;
    // A scan that found several brands put the cursor into Brand, the player has not typed or tapped there since
    _cursorPutInBrand = false;
    // The page's height without a keyboard - {width, full} - and whether one was up since the cursor came to Brand (_keyboardClosed())
    _viewport = null;
    _keyboardWasUp = false;

    // The add form fetches its brand list after the page has drawn (`data-brand-options-url` on the brand input,
    // AddFormBrandsController) - the page itself carries only the brand it opens with. Every other form embeds the
    // whole list as before and none of this runs. The promise never rejects: it resolves to the list, or to null when
    // the list could not be had - the picker then works as before with what is there, and a typed name still finds its
    // brand on the server (ManufacturerResolver)
    _brandOptions = null;
    _brandOptionsPromise = null;
    _brandOptionsApplied = false;
    // The running request's abort + timers (disconnect() ends it) and its number - an answer to an older one is ignored
    _brandOptionsRequest = null;
    _brandOptionsGeneration = 0;
    // A barcode scan's "which brand?" filter holds the other options back until the player picks or types
    _optionsHeldBack = null;
    // A missed scan: the number of the latest one (an older Icecat answer is ignored) and the suggested puzzle the
    // player picked - {puzzleId, ean}, linked when the form is sent with it still chosen
    _missGeneration = 0;
    _pendingLink = null;
    _brandChanging = false;
    // The brand's list joins the puzzle that is chosen already (_keepPuzzleInList()): nobody chose anything just now
    _listJoinsPuzzle = false;
    // The same where the list had to empty the field first and puts the puzzle back
    _listPutsPuzzleBack = false;
    // The last scan whose code the catalogue knows - {ean, puzzles, rejected}: the player can say the box is another one
    _sharedCode = null;
    // What the last lookup found - {ean, puzzles, boxes, separate}: the boxes its question is drawn with, and whether a new
    // puzzle with the code may come in one box with others (docs/features/multi-box/README.md "The add form")
    _foundByCode = null;
    // The same for what was typed straight into "EAN code", by its digits - null: asked, and nothing to say. Apart from the
    // scan's own answer, which its open question is drawn from
    _foundByField = new Map();
    _fieldLookupTimer = null;
    _fieldLookupAbort = null;
    // The last looked up code no puzzle has - {ean, suggested}: an existing puzzle picked by name gets it proposed.
    // `suggested`: the puzzle taken from "Is it this one?", which has its own link
    _missedCode = null;

    initialize() {
        this._onBrandConnect = this._onBrandConnect.bind(this);
        this._onPuzzleConnect = this._onPuzzleConnect.bind(this);
        this._onTomSelectConnected = this._onTomSelectConnected.bind(this);
        this._handleBarcodeScanned = this._handleBarcodeScanned.bind(this);
        this._onFormSubmit = this._onFormSubmit.bind(this);
        this._onViewportResize = this._onViewportResize.bind(this);
        this._onFieldInvalid = this._onFieldInvalid.bind(this);
        this._linkSuggestedOnSubmit = this._linkSuggestedOnSubmit.bind(this);
    }

    connect() {
        // The controller element is inside the form on the solving-time form, but
        // wraps the form on the add-puzzle-to-round page - support both layouts
        this.formElement = this.element.closest('form') ?? this.element.querySelector('form');
        // initialBrandValue/initialPuzzleValue are captured in handleInitialValues()
        // once Tom Select initializes - capturing here would race browser form restore
        this.brandTarget.addEventListener('autocomplete:pre-connect', this._onBrandConnect);
        this.puzzleTarget.addEventListener('autocomplete:pre-connect', this._onPuzzleConnect);
        this.brandTarget.addEventListener('autocomplete:connect', this._onTomSelectConnected);
        this.puzzleTarget.addEventListener('autocomplete:connect', this._onTomSelectConnected);

        // Listen for barcode scanner events
        document.addEventListener('barcode-scanner:scanned', this._handleBarcodeScanned);

        this._viewport = null;
        this._onViewportResize();
        window.visualViewport?.addEventListener('resize', this._onViewportResize);

        // Right away, not on the first tap: the list is there by the time the picker is opened
        // - except while a puzzle given is shown as a card: its form most often never opens the pickers
        if (!this.hasChosenCardTarget) {
            this._loadBrandOptions();
        }

        // Capture phase so this runs before Turbo, submit-prevention and ppm-validator:
        // a submit must never go out while the puzzle input is disabled or empty
        document.addEventListener('submit', this._onFormSubmit, true);

        // `invalid` does not bubble, hence the capture phase. Brand and puzzle are `required` inputs hidden
        // behind Tom Select: the browser refuses the submit before any submit listener runs and points its
        // own "Fill out this field" bubble at an input nobody can see.
        this.formElement?.addEventListener('invalid', this._onFieldInvalid, true);

        this.formElement?.addEventListener('submit', this._linkSuggestedOnSubmit);
    }

    disconnect() {
        // Remove listeners when the controller is disconnected to avoid side-effects
        this.brandTarget.removeEventListener('autocomplete:pre-connect', this._onBrandConnect);
        this.puzzleTarget.removeEventListener('autocomplete:pre-connect', this._onPuzzleConnect);
        this.brandTarget.removeEventListener('autocomplete:connect', this._onTomSelectConnected);
        this.puzzleTarget.removeEventListener('autocomplete:connect', this._onTomSelectConnected);

        document.removeEventListener('barcode-scanner:scanned', this._handleBarcodeScanned);
        document.removeEventListener('submit', this._onFormSubmit, true);

        // A scanned code's lookup still on its way belongs to this page only
        this._eanLookup = (this._eanLookup ?? 0) + 1;
        this._eanLookupAbort?.abort();
        this._eanLookupAbort = null;
        clearTimeout(this._fieldLookupTimer);
        this._fieldLookupAbort?.abort();
        this.formElement?.removeEventListener('invalid', this._onFieldInvalid, true);
        this.formElement?.removeEventListener('submit', this._linkSuggestedOnSubmit);
        this._missGeneration++;
        this._endPuzzleWait();
        this.element.querySelectorAll('.ts-list-failed').forEach((line) => line.remove());
        window.visualViewport?.removeEventListener('resize', this._onViewportResize);

        // A list request still running ends here; a reconnect starts a new one
        if (this._brandOptionsRequest) {
            this._brandOptionsGeneration++;
            this._endBrandOptionsRequest();
            this._brandOptionsPromise = null;
        }
    }

    _endBrandOptionsRequest() {
        const request = this._brandOptionsRequest;
        this._brandOptionsRequest = null;

        if (request) {
            request.timers.forEach((timer) => clearTimeout(timer));
            request.abort?.abort();
        }
    }

    // Real matches first, "Add as a new brand / puzzle" last (assets/tom_select_create_option.js)
    _onTomSelectConnected(event) {
        realMatchesFirst(event.detail?.tomSelect, event.target === this.brandTarget && this._takesSameBrand() ? (typed) => this._sameBrand(typed) : null);
        showListHelp(event.detail?.tomSelect);

        // "Add as a new brand" itself was tapped, or taken with Enter: not the same as a field left with a word in it (_createBrand())
        if (event.target === this.brandTarget) {
            event.detail?.tomSelect?.hook('before', 'onOptionSelect', (by, row) => { this._newBrandChosen = row.classList.contains('create'); });
            event.detail?.tomSelect?.hook('after', 'onOptionSelect', () => { this._newBrandChosen = false; });
        }

        // Left within 300 ms of the last key: Tom Select's delayed list would open and take the cursor back
        event.detail?.tomSelect?.on('blur', () => {
            clearTimeout(event.detail.tomSelect.refreshTimeout);
            event.detail.tomSelect.refreshTimeout = null;
        });

        // On the wrapper, before Tom Select's own listener on the input inside it
        if (event.target === this.brandTarget) {
            const own = () => { this._cursorPutInBrand = false; };
            event.detail?.tomSelect?.wrapper.addEventListener('keydown', (key) => this._takeTypedBrandOnTab(key), true);
            event.detail?.tomSelect?.wrapper.addEventListener('keydown', own, true);
            event.detail?.tomSelect?.control.addEventListener('pointerdown', own, true);
            event.detail?.tomSelect?.on('blur', own);
            event.detail?.tomSelect?.on('focus', () => {
                this._keyboardWasUp = false;
                this._onViewportResize();
            });
        } else if (event.target === this.puzzleTarget) {
            event.detail?.tomSelect?.wrapper.addEventListener('keydown', (key) => this._holdEnter(key), true);
            // Asked for again by coming back, as the brands are - only where the failure is said (add and edit form)
            event.detail?.tomSelect?.on('focus', () => {
                if (this.puzzleTarget.dataset.listFailed && this._puzzlesFailed && (this._puzzleWait === null || this._puzzleWait.late)) {
                    this._loadPuzzlesAgain();
                }
            });
        }

        if (event.target !== this.brandTarget || this._brandOptionsUrl === '') {
            return;
        }

        // The (empty) live region "Did you mean …?" will be shown in
        this._brandSuggestionRegion();

        if (this._brandOptionsPromise) {
            // Opened before the list is here: grey rows instead of an empty list, until _applyBrandOptions()
            const tom = event.detail.tomSelect;
            tom.loading = 1;
            tom.wrapper.classList.add(tom.settings.loadingClass);
        } else {
            // Here already (handed over in _onBrandConnect()) or could not be had before Tom Select was there
            this._applyBrandOptions();
        }
    }

    get _brandOptionsUrl() {
        return this.hasBrandTarget ? (this.brandTarget.dataset.brandOptionsUrl || '') : '';
    }

    /**
     * Starts fetching the brand list once (again after a failure) - resolves when it is applied or could not be had
     */
    _loadBrandOptions() {
        if (this._brandOptionsUrl === '' || this._brandOptions !== null) {
            return Promise.resolve(this._brandOptions);
        }

        if (this._brandOptionsPromise) {
            return this._brandOptionsPromise;
        }

        const tom = this.brandTarget.tomselect;

        if (tom) {
            tom.loading = 1;
            tom.wrapper.classList.add(tom.settings.loadingClass);
        }

        // An expired session answers the sign-in page (HTML) - that is no list either. A request without an answer
        // after LIST_TIMEOUT_MS is aborted; a slow body is not (only after LIST_TOTAL_TIMEOUT_MS in all)
        const abort = typeof AbortController === 'function' ? new AbortController() : null;
        const request = {
            abort,
            timers: [
                setTimeout(() => abort?.abort(), LIST_TIMEOUT_MS),
                setTimeout(() => abort?.abort(), LIST_TOTAL_TIMEOUT_MS),
            ],
        };
        const generation = ++this._brandOptionsGeneration;
        this._brandOptionsRequest = request;

        this._brandOptionsPromise = fetch(this._brandOptionsUrl, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: abort?.signal,
        })
            .then((response) => {
                // The answer is coming: only the total limit is left
                clearTimeout(request.timers[0]);

                return response.ok ? response.json() : null;
            })
            .then((json) => (Array.isArray(json?.options) ? json.options : null))
            .catch(() => null)
            .then((list) => {
                // Disconnected meanwhile (and maybe connected again with a request of its own): not this one's list
                if (generation !== this._brandOptionsGeneration) {
                    return list;
                }

                request.timers.forEach((timer) => clearTimeout(timer));
                this._brandOptionsRequest = null;
                this._brandOptions = list;
                this._brandOptionsPromise = null;
                this._applyBrandOptions();

                return list;
            });

        return this._brandOptionsPromise;
    }

    /**
     * The fetched list into the brand picker - only ever adds: nothing selected or typed is cleared, no change event
     * (that would clear the puzzle). A brand already there (the one the page opened with, one a scan added) gets its
     * full option and its place in the list's order.
     */
    _applyBrandOptions() {
        const tom = this.hasBrandTarget ? this.brandTarget.tomselect : null;

        // Tom Select not there yet: _onBrandConnect() hands it the list
        if (!tom) {
            return;
        }

        tom.loading = 0;
        tom.wrapper.classList.remove(tom.settings.loadingClass);

        if (this._brandOptions === null) {
            // Could not be had: asked again the next time the picker is opened
            const retry = () => {
                tom.off('focus', retry);
                this._loadBrandOptions();
            };
            tom.on('focus', retry);
            sayNotLoaded(tom, retry);

            // A restored brand the page did not carry keeps its value - with a name instead of "…"
            Object.values(tom.options).forEach((option) => {
                if (option.standIn === true && option.text === '…') {
                    tom.updateOption(option.value, { ...option, text: this.brandTarget.dataset.chosenBrandLabel || '…', $id: option.$id });
                }
            });
        } else if (!this._brandOptionsApplied) {
            this._brandOptionsApplied = true;
            const heldBack = this._optionsHeldBack?.tomSelect === tom ? this._optionsHeldBack.allOptions : null;

            this._brandOptions.forEach((option) => {
                const kept = tom.options[option.value];

                if (kept) {
                    tom.updateOption(option.value, { ...option, $order: ++tom.order, $id: kept.$id });
                } else if (heldBack) {
                    // A scan's filter shows its brands only: the rest comes back with the others when it ends
                    heldBack[option.value] = option;
                } else {
                    tom.addOption(option);
                }
            });

            // Browser form restore set the input after Tom Select read it: show that brand now - silently, like the
            // submit guard does (a change event would clear a restored puzzle too)
            const restored = this.brandTarget.value;

            if (restored && !tom.getValue() && tom.options[restored]) {
                tom.addItem(restored, true);
            }
        }

        // A typed brand a refused submit brought back is kept as typed - the brand it resembles is offered instead
        if (this._brandOptions !== null) {
            const value = tom.getValue();

            if (value && !this.uuidRegex.test(value) && tom.options[value]?.standIn === true) {
                const match = this._matchingBrand(value);

                if (match !== null) {
                    this._suggestBrand(value, match);
                }
            }
        }

        if (tom.isOpen) {
            tom.refreshOptions(false);
        }
    }

    _onBrandConnect(event) {
        event.detail.options.render.option = renderOption;
        event.detail.options.render.item = renderOption;

        if (this._brandOptionsUrl !== '') {
            event.detail.options.options = this._brandOptionsWithEmbedded(event.detail.options.options || []);
        } else {
            // A form with its whole list in the page (add to round, the wizards): a typed new brand a refused submit
            // brought back has no option, and Tom Select would drop it - with it the puzzle, which then is not sent
            const options = event.detail.options.options || [];
            const value = this.brandTarget.value;

            if (value && !this.uuidRegex.test(value) && !options.some((option) => option.value === value)) {
                event.detail.options.options = [...options, { value, text: value, standIn: true }];
            }
        }

        event.detail.options.onChange = (value) => {
            this.onBrandValueChanged(value);
        };

        // After a scan (_optionsHeldBack) only what fits the code is in the list
        sayNothingFoundInList(event.detail.options, this.brandTarget, () => (this._brandOptionsUrl === '' || this._brandOptions !== null) && this._optionsHeldBack === null);
        showWaitingRows(event.detail.options, { kind: 'brand', whole: true });

        if (!this.allowNewValue) {
            return;
        }

        const addNewBrandMessage = this.addNewBrandMessageValue || 'Add as a new brand';
        event.detail.options.render.option_create = (data, escape) => renderCreateOption(addNewBrandMessage, data.input, escape);


        // A typed name that is an existing brand selects it instead of creating a new one. Compared with
        // the plain brand `name` - never `text`, which is the option's HTML incl. the logo and "(123)",
        // where "Pussel" was found inside "Sverigepussel". An exact name wins; otherwise the only
        // brand of that name written differently ("D.Toys" → D-Toys, sameBrandName(), the add form only), then the only one whose name starts with the text
        // ("ravensbur" → Ravensburger; not when "Add as a new brand" itself was chosen); otherwise a new brand.
        // The server matches a typed name against every brand again (ManufacturerResolver).
        event.detail.options.create = (input) => {
            // Its change event comes before this task ends; a brand that was chosen already has none
            this._brandTyped = !this._restoring;
            queueMicrotask(() => { this._brandTyped = false; });

            // The list is still on its way: the typed brand is created at once, as a new brand always was. Once the
            // list is here, the brand it names may take its place - only while nothing depends on the typed brand yet
            // (_replaceTypedBrand())
            if (this._brandOptionsPromise) {
                this._brandOptionsPromise.then(() => this._replaceTypedBrand(input));
            }

            return this._createBrand(input);
        };
    }

    /**
     * The add form's options for Tom Select's start: the fetched list when it is here already (the brand the page
     * embedded included, in the list's place), else what the page embedded - plus a stand-in for a brand the input
     * holds that is not among them, so Tom Select keeps the value (it drops a value it has no option for): a brand the
     * browser restored (the list gives it its name) or a typed new brand a refused submit brought back (shown as
     * typed, never swapped for a brand it resembles - handleInitialValues() opens its new-puzzle fields)
     */
    _brandOptionsWithEmbedded(embedded) {
        const options = this._brandOptions ? [...this._brandOptions] : [];
        const listed = new Set(options.map((option) => option.value));

        embedded.forEach((option) => {
            if (!listed.has(option.value)) {
                options.push(option);
                listed.add(option.value);
            }
        });

        const value = this.brandTarget.value;

        if (value && !listed.has(value)) {
            options.push({ value, text: this.uuidRegex.test(value) ? '…' : value, standIn: true });
        }

        if (this._brandOptions) {
            this._brandOptionsApplied = true;
        }

        return options;
    }

    /** The add form only: elsewhere what is typed may be the brand's name put right */
    _takesSameBrand() {
        return this.brandTarget.dataset.takesSameBrand === 'true';
    }

    _sameBrand(typed) {
        // Options created from typed text carry no `name`
        return sameBrandName(typed, Object.entries(this.brandTarget.tomselect?.options ?? {})
            .filter(([, option]) => typeof option.name === 'string')
            .map(([value, option]) => [value, option.name]));
    }

    /**
     * The existing brand a typed name names: a brand of that name, else (`begun`) the only brand starting with it - null for a new brand
     */
    _matchingBrand(input, begun = true) {
        const tom = this.brandTarget.tomselect;
        const typed = this.normalizeBrandName(input);

        if (typed === '') {
            return null;
        }

        if (this._takesSameBrand()) {
            const { brand, all } = this._sameBrand(input);

            // Several of that name: nobody can know which one is meant, and a longer name is not it either
            if (all.length > 0) {
                return brand;
            }
        }

        let exactMatch = null;
        const prefixMatches = [];

        for (const [value, optionData] of Object.entries(tom.options)) {
            // Options created from typed text carry no `name`
            if (typeof optionData.name !== 'string') {
                continue;
            }

            const name = this.normalizeBrandName(optionData.name);

            if (name === typed) {
                exactMatch = value;
                break;
            }

            if (name.startsWith(typed)) {
                prefixMatches.push(value);
            }
        }

        return exactMatch ?? (begun && prefixMatches.length === 1 ? prefixMatches[0] : null);
    }

    /**
     * What a typed brand name becomes: the existing brand it names (selected, false returned) or a new brand. "Add as a new brand:
     * Harbour" adds Harbour, also beside a Harbour Lane; a field that is left may have half a word in it. Before the list was here
     * nobody could see the longer one: _replaceTypedBrand() looks for it as before
     */
    _createBrand(input) {
        const match = this._matchingBrand(input, this._newBrandChosen !== true);

        if (match !== null) {
            this.brandTarget.tomselect.addItem(match);

            return false;
        }

        return {
            value: input,
            text: input,
        };
    }

    /**
     * A brand typed before the list was here, still the chosen one now that the list is: the existing brand it names
     * (exact name, else the only brand starting with it - as `create` decides) - but the player's input is never changed
     * behind their back. While nothing depends on the typed brand yet - no text in the brand search, no puzzle chosen or
     * typed, no new-puzzle field filled, nobody in another field than the empty Puzzle - it takes the typed brand's place
     * silently, like pickFound(): no change event, the brand's puzzles loaded (their list opens only under the cursor).
     * Otherwise the typed brand stays and "Did you mean Ravensburger?" is offered under the field (_suggestBrand()) -
     * saved without a tap, the typed brand goes as typed (the server matches an exact name, case and spacing ignored -
     * ManufacturerResolver)
     */
    _replaceTypedBrand(input) {
        const tom = this.brandTarget.tomselect;
        const puzzleTom = this.puzzleTarget.tomselect;

        if (!tom || !puzzleTom || tom.getValue() !== input) {
            return;
        }

        const match = this._matchingBrand(input);

        if (match === null) {
            return;
        }

        if (this._typedBrandIsInUse(tom, puzzleTom)) {
            this._suggestBrand(input, match);

            return;
        }

        tom.addItem(match, true);
        this.initialBrandValue = match;
        this.initialPuzzleValue = '';
        this._removeBrandSuggestion();
        // The new-puzzle fields the typed brand opened: an existing brand's puzzle is picked from its list
        this.toggleNewPuzzle(false);
        this.enablePuzzleField();
        this._fetchPuzzlesForPlayer(match);
    }

    /**
     * Whether something the player did already rests on the typed brand - then it is never swapped by itself
     */
    _typedBrandIsInUse(tom, puzzleTom) {
        if (tom.inputValue() !== '') {
            return true;
        }

        if (this.puzzleTarget.value !== '' || puzzleTom.getValue() !== '' || puzzleTom.inputValue() !== '') {
            return true;
        }

        if (this._newPuzzleFieldsFilled()) {
            return true;
        }

        const active = document.activeElement;

        // Puzzle has the cursor right after a brand was typed (_moveOnToPuzzle()); it is empty, as asked above
        return Boolean(active && active !== tom.control_input && active !== puzzleTom.control_input && active.matches?.('input, textarea, select, [contenteditable="true"]'));
    }

    /**
     * Anything typed or picked in the new puzzle's own fields: pieces, barcode, brand code, other names, artists, the box
     * photo (picked, or already uploaded and kept) - `except` one of them
     */
    _newPuzzleFieldsFilled(except = null) {
        const roots = this.hasNewPuzzleTarget ? [this.newPuzzleTarget, ...this.newPuzzleExtraTargets] : [];

        return roots.some((root) => Array.from(root.querySelectorAll('input, textarea, select')).some((field) => {
            if (field === except || field.disabled || field.closest('template')) {
                return false;
            }

            if (field.type === 'file') {
                return (field.files?.length ?? 0) > 0;
            }

            if (field.tagName === 'SELECT') {
                // A single select (a name's language) always holds its default
                return field.multiple && field.selectedOptions.length > 0;
            }

            if (field.type === 'hidden') {
                return field.name.startsWith('photo_stash') && field.value !== '';
            }

            if (['checkbox', 'radio', 'button', 'submit'].includes(field.type)) {
                return false;
            }

            return field.value.trim() !== '';
        }));
    }

    /**
     * The polite live region the suggestion is shown in - in the page, empty, from the moment the brand picker is there
     * (a region inserted together with its text is not announced by every screen reader)
     */
    _brandSuggestionRegion() {
        const tom = this.brandTarget.tomselect;

        if (!tom || !this.brandTarget.dataset.brandSuggestionText) {
            return null;
        }

        const next = tom.wrapper.nextElementSibling;

        if (next?.classList.contains('js-brand-suggestion-region')) {
            return next;
        }

        const region = document.createElement('div');
        region.className = 'js-brand-suggestion-region';
        region.setAttribute('role', 'status');
        region.setAttribute('aria-live', 'polite');
        tom.wrapper.insertAdjacentElement('afterend', region);

        return region;
    }

    /**
     * "Did you mean Ravensburger?" under the brand field: one tap takes that brand (_acceptBrandSuggestion()), "Keep …"
     * closes it. Non-modal - the form stays as it is, saved without a tap the typed brand goes as typed
     */
    _suggestBrand(typed, match) {
        const tom = this.brandTarget.tomselect;
        const template = this.brandTarget.dataset.brandSuggestionText;
        const keepTemplate = this.brandTarget.dataset.brandKeepText;
        const useTemplate = this.brandTarget.dataset.brandUseText || template;
        const brandName = tom?.options[match]?.name;
        const region = this._brandSuggestionRegion();

        if (!tom || !template || !keepTemplate || !brandName || !region) {
            return;
        }

        // Typed text and brand names are plain text here (textContent) - and never a replacement pattern ("$&")
        const fill = (text, placeholder, value) => text.split(placeholder).join(value);

        const box = document.createElement('div');
        box.className = 'field-question js-brand-suggestion';
        box.dataset.testid = 'brand-suggestion';

        const sentence = document.createElement('span');
        const [before, ...rest] = template.split('%brand%');
        const accept = document.createElement('button');
        accept.type = 'button';
        accept.className = 'field-question-yes js-brand-suggestion-accept';
        accept.textContent = brandName;
        accept.setAttribute('aria-label', fill(useTemplate, '%brand%', brandName));
        accept.addEventListener('click', () => this._acceptBrandSuggestion(typed, match));
        sentence.append(document.createTextNode(before), accept, document.createTextNode(rest.join(brandName)));

        const keep = document.createElement('button');
        keep.type = 'button';
        keep.className = 'field-question-no js-brand-suggestion-keep';
        keep.textContent = fill(keepTemplate, '%typed%', typed);
        keep.addEventListener('click', () => this._removeBrandSuggestion());

        box.append(sentence, keep);
        region.replaceChildren(box);
    }

    _removeBrandSuggestion() {
        this.element.querySelectorAll('.js-brand-suggestion').forEach((element) => element.remove());
    }

    /**
     * The new puzzle's pieces input, when the form has one (the add form; add-to-round calls it piecesCount)
     */
    _piecesInput() {
        const roots = this.hasNewPuzzleTarget ? [this.newPuzzleTarget, ...this.newPuzzleExtraTargets] : [];

        for (const root of roots) {
            const input = root.querySelector('input[name$="[puzzlePiecesCount]"], input[name$="[piecesCount]"]');

            if (input) {
                return input;
            }
        }

        return null;
    }

    /**
     * The suggested brand, taken with one tap: set silently (no change event - a typed puzzle is not cleared), its puzzles
     * loaded without opening the picker or moving the focus. A puzzle name typed meanwhile stays a new puzzle of that
     * brand - the list is there for picking - unless exactly ONE puzzle of the brand has exactly that name (trimmed and
     * lowercased, accents kept) and, with pieces filled in, has that many pieces: then that one is chosen
     */
    _acceptBrandSuggestion(typed, match) {
        const tom = this.brandTarget.tomselect;
        const puzzleTom = this.puzzleTarget.tomselect;
        this._removeBrandSuggestion();

        if (!tom || !puzzleTom || tom.getValue() !== typed) {
            return;
        }

        const typedPuzzle = puzzleTom.getValue();
        tom.addItem(match, true);
        this.initialBrandValue = match;
        this.enablePuzzleField();

        // Nothing typed for the new puzzle: an existing brand's puzzle is picked from its list - filled fields stay shown
        if (typedPuzzle === '' && !this._newPuzzleFieldsFilled()) {
            this.toggleNewPuzzle(false);
        }

        this.fetchPuzzleOptions(match, false).then((data) => {
            if (!data || !typedPuzzle || this.uuidRegex.test(typedPuzzle) || this.brandTarget.value !== match) {
                return;
            }

            const existing = this._onlyPuzzleNamed(typedPuzzle, data.results || []);

            if (existing !== null && puzzleTom.options[existing]) {
                puzzleTom.setValue(existing);
            }
        });
    }

    /**
     * The one puzzle of a brand's list with exactly this name (trimmed and lowercased, accents kept) and, with pieces
     * filled in, that many pieces - null otherwise. Two of that name (1000 and 500 pieces are common) are never guessed
     * between - not even by the pieces
     */
    _onlyPuzzleNamed(typed, results) {
        const name = typed.trim().toLowerCase();
        const piecesValue = this._piecesInput()?.value.trim() ?? '';
        const matches = results.filter((option) => typeof option.name === 'string' && option.name.trim().toLowerCase() === name);

        if (matches.length !== 1 || (piecesValue !== '' && Number(matches[0].piecesCount) !== Number(piecesValue))) {
            return null;
        }

        return matches[0].value;
    }

    _cursorIn(target) {
        const input = target.tomselect?.control_input;

        return Boolean(input) && document.activeElement === input;
    }

    /**
     * A brand was chosen with the cursor in Brand: it goes on to Puzzle at once, or the puzzle's name typed next would
     * land in Brand and become a new brand. Once Tom Select is done with the brand, but in the same tap - a phone keeps
     * its keyboard. Not for a brand set by a scan or by leaving the field: the cursor is somewhere else then. On a phone
     * with no keyboard open - one of the several brands a scan found, or the player closed it - the cursor goes away: none
     * may open unasked.
     */
    _moveOnToPuzzle() {
        queueMicrotask(() => {
            const puzzleTom = this.hasPuzzleTarget ? this.puzzleTarget.tomselect : null;

            if (!puzzleTom || !this._cursorIn(this.brandTarget)) {
                return;
            }

            if (isTouchFirst() && (this._cursorPutInBrand || this._keyboardClosed())) {
                // Not only left where it is: with the cursor in a text field Android opens the keyboard after any tap
                this.brandTarget.tomselect.blur();

                return;
            }

            if (this._puzzleWait && !this._puzzleErrorShown()) {
                // The list opens with its loading sign
                focusNextField(puzzleTom.control_input, () => puzzleTom.control_input.focus());
            } else {
                focusNextField(puzzleTom.control_input, () => focusWithListShut(puzzleTom));
            }
        });
    }

    /**
     * Tab after a typed brand: the brand is taken as on leaving the field, but the next field is Puzzle - switched off
     * until this moment, the browser would skip it
     */
    _takeTypedBrandOnTab(event) {
        const brandTom = this.brandTarget.tomselect;

        if (event.key !== 'Tab' || event.shiftKey || event.isComposing || !brandTom?.settings.create
            || !this.puzzleTarget.tomselect || brandTom.inputValue() === '') {
            return;
        }

        const before = this.brandTarget.value;
        brandTom.createItem();

        if (this.brandTarget.value !== before) {
            event.preventDefault();
            event.stopPropagation();
        }
    }

    _onViewportResize() {
        const { width, height, scale } = window.visualViewport ?? {};

        if (height === undefined) {
            return;
        }

        const seen = this._viewport;

        // Another width = the phone was turned
        if (seen === null || Math.abs(seen.width - width * scale) > 1) {
            this._viewport = { width: width * scale, full: height * scale };
            this._keyboardWasUp = false;
        } else {
            seen.full = Math.max(seen.full, height * scale);
            this._keyboardWasUp ||= !this._pageAtFullHeight();
        }
    }

    _pageAtFullHeight() {
        const { height, scale } = window.visualViewport;

        return this._viewport.full - height * scale < KEYBOARD_UP;
    }

    /**
     * Android's Back closes the keyboard and leaves the cursor in the field (an iPhone takes the cursor away too): the page
     * has its full height again. Never measured from the least height: while the keyboard opens, the app's page is lower
     * for a moment than it stays. A tablet with a keyboard of its own changes no height
     */
    _keyboardClosed() {
        return this._keyboardWasUp && this._pageAtFullHeight();
    }

    _puzzleErrorShown() {
        return this.element.querySelector('.js-puzzle-required-error') !== null;
    }

    /**
     * The puzzles of a brand the player chose. Until they are here Puzzle shows the loading sign and Enter waits
     * (_holdEnter()); what is typed meanwhile stays.
     */
    _fetchPuzzlesForPlayer(brandValue) {
        const puzzleTom = this.puzzleTarget.tomselect;
        this._endPuzzleWait();

        const wait = { enter: null, late: false, timer: null };
        wait.timer = setTimeout(() => {
            wait.enter = null;
            wait.late = true;
            this._showPuzzlesFailed('slow');
        }, PUZZLE_WAIT_MS);
        this._puzzleWait = wait;
        this._showPuzzlesLoading(true);

        if (this._cursorIn(this.puzzleTarget)) {
            puzzleTom.refreshOptions(true);
        }

        return this.fetchPuzzleOptions(brandValue, false, wait);
    }

    /**
     * The list looks the same without the brand's puzzles as with none that fits, and the puzzle would be added a second
     * time: the failure is said, in the list and under the field. Not once a puzzle is chosen.
     * `asked`: asked for again, 'loading' or 'slow'.
     */
    _showPuzzlesFailed(asked = '') {
        const puzzleTom = this.hasPuzzleTarget ? this.puzzleTarget.tomselect : null;

        if (!puzzleTom) {
            return;
        }

        const isFailed = this._puzzlesFailed && !this.uuidRegex.test(puzzleTom.getValue());

        // Nothing comes and nothing goes: a page held still while the picker is only being built moves when it is done
        if (!isFailed && !isListFailedShown(puzzleTom)) {
            return;
        }

        holdStill(puzzleTom.wrapper, () => {
            if (isFailed) {
                showListFailed(puzzleTom, () => this._tryPuzzlesAgain(), asked);
            } else {
                hideListFailed(puzzleTom);
            }
        });
    }

    _tryPuzzlesAgain() {
        if (isTouchFirst() || this._cursorIn(this.puzzleTarget)) {
            // On a phone no keyboard opens for it
            this._loadPuzzlesAgain();
        } else {
            // The cursor does the rest, and the list opens with its loading sign
            this.puzzleTarget.tomselect.control_input.focus();
        }
    }

    _loadPuzzlesAgain() {
        const loading = this._fetchPuzzlesForPlayer(this.brandTarget.value);
        this._showPuzzlesFailed('loading');

        return loading;
    }

    /**
     * The wait is over: no loading sign, Enter works at once again. `wait` = only if it is still this one
     */
    _endPuzzleWait(wait = this._puzzleWait) {
        if (!wait || wait !== this._puzzleWait) {
            return;
        }

        clearTimeout(wait.timer);
        wait.enter = null;
        this._puzzleWait = null;

        this._showPuzzlesLoading(false);
    }

    _showPuzzlesLoading(loading) {
        const puzzleTom = this.hasPuzzleTarget ? this.puzzleTarget.tomselect : null;

        if (!puzzleTom) {
            return;
        }

        puzzleTom.loading = loading ? 1 : 0;
        puzzleTom.wrapper.classList.toggle(puzzleTom.settings.loadingClass, loading);
        // "Add as a new puzzle" is not what Enter takes now, so it is not drawn as chosen (_tom-select.scss)
        puzzleTom.wrapper.classList.toggle('ts-enter-waits', loading);

        if (!loading && puzzleTom.isOpen) {
            puzzleTom.refreshOptions(false);
        }
    }

    /**
     * Enter on a typed name while the brand's puzzles are on their way: the list cannot say yet whether the puzzle is
     * there, and Enter would add it a second time. It is done once the list is here (_takePuzzles()) - after
     * PUZZLE_WAIT_MS it does nothing until the list has come or failed: it neither adds, nor chooses, nor sends the form.
     */
    _holdEnter(event) {
        if (event.key !== 'Enter' || event.isComposing || event.keyCode === 229 || !this._puzzleWait) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        const text = this.puzzleTarget.tomselect?.inputValue() ?? '';

        if (text !== '' && !this._puzzleWait.late) {
            this._puzzleWait.enter = { event, text };
        }
    }

    /**
     * The puzzles of the brand the player chose are here: only added, nothing typed or chosen meanwhile is cleared. A name
     * typed and left becomes the puzzle that has exactly it (_onlyPuzzleNamed()) unless more of the new puzzle than its
     * pieces is filled in. The list opens only under the cursor.
     */
    _takePuzzles(data, wait) {
        const puzzleTom = this.puzzleTarget.tomselect;
        const enter = wait.enter;
        const cursorHere = this._cursorIn(this.puzzleTarget);

        puzzleTom.addOptions(data.results);
        this._endPuzzleWait(wait);
        this._fitListToSharedCode();

        const typed = puzzleTom.getValue();

        if (typed && !this.uuidRegex.test(typed) && !this._newPuzzleFieldsFilled(this._piecesInput())) {
            const existing = this._onlyPuzzleNamed(typed, data.results);

            if (existing !== null && puzzleTom.options[existing]) {
                // The fields of the new puzzle go, above the time somebody may be typing
                holdStill(puzzleTom.wrapper, () => {
                    puzzleTom.setValue(existing);
                    puzzleTom.removeOption(typed, true);
                });
            }
        }

        if (!cursorHere || !this._cursorIn(this.puzzleTarget)) {
            return;
        }

        const text = puzzleTom.inputValue();
        // Never over "This field is required!": there the list waits for a tap or a key
        puzzleTom.refreshOptions(text !== '' || !this._puzzleErrorShown());

        if (enter && enter.text === text) {
            puzzleTom.onKeyDown(enter.event);
        }
    }

    _onPuzzleConnect(event) {
        event.detail.options.render.option = renderOption;
        event.detail.options.render.item = renderOption;

        const addNewPuzzleMessage = this.addNewPuzzleMessageValue || 'Add as a new puzzle';
        event.detail.options.render.option_create = (data, escape) => renderCreateOption(addNewPuzzleMessage, data.input, escape);
        sayNothingFoundInList(event.detail.options, this.puzzleTarget, () => this._puzzlesKnown && this._optionsHeldBack === null);

        // Tom Select starts an input without options from a stand-in showing its value as is - the bare id of a puzzle
        // picked before a refused save, until fetchPuzzleOptions() brings the brand's list (seconds on a big brand). The
        // page's option for exactly that value takes the stand-in's place (the edit form's is its result's own puzzle);
        // the list's row replaces it when it comes. Anything else (a typed new puzzle, a value the browser restored)
        // starts as before
        const chosen = [this.chosenPuzzleValue, this.ownPuzzleValue.option]
            .find((option) => option?.value && option.value === this.puzzleTarget.value);

        if (chosen) {
            const options = event.detail.options.options;

            if (options === undefined) {
                event.detail.options.options = [chosen];
            } else if (!options.some((option) => option.value === chosen.value)) {
                event.detail.options.options = [...options, chosen];
            }
        }

        event.detail.options.onChange = (value) => {
            this.onPuzzleValueChanged(value);
        };

        event.detail.options.onInitialize = () => {
            this.handleInitialValues();
        };

        showWaitingRows(event.detail.options, { kind: 'puzzle', whole: true, again: () => this._loadPuzzlesAgain() });
    }

    onBrandValueChanged(value) {
        const byPlayer = this._brandTyped || this._cursorIn(this.brandTarget);
        this._brandTyped = false;
        // What is still on its way belongs to the brand before
        this._puzzleRequest++;
        this._endPuzzleWait();
        this._puzzlesFailed = false;
        this._puzzlesKnown = false;
        this._showPuzzlesFailed();

        // Another brand chosen: a suggestion for the one before is moot
        this._removeBrandSuggestion();

        // Puzzle Tom Select may not be initialized yet (autocomplete is a lazy-loaded
        // controller) - handleInitialValues() picks up the current brand value on init
        if (!this.puzzleTarget.tomselect) {
            return;
        }

        if (value !== this.initialBrandValue) {
            this._brandChanging = true;
            this.puzzleTarget.tomselect.clear();
            this._brandChanging = false;
            this.initialBrandValue = value;

            if (byPlayer) {
                // Typing starts before the new list is here: never among the puzzles of the brand before
                this.puzzleTarget.tomselect.clearOptions();
                this.initialPuzzleValue = '';
            }
        }

        if (this._sharedCode?.rejected && !this._sharedCode.chosen) {
            this._askForName();
        }

        if (value) {
            this.enablePuzzleField();

            if (!this.uuidRegex.test(value)) {
                this.onNewBrandCreated();
            } else if (byPlayer) {
                this._fetchPuzzlesForPlayer(value);
            } else {
                this.fetchPuzzleOptions(value, true);
            }

            if (byPlayer) {
                this._moveOnToPuzzle();
            }
        } else {
            this.disablePuzzleField();
        }
    }

    onPuzzleValueChanged(value) {
        this._showPuzzlesFailed(this._puzzleWait === null ? '' : (this._puzzleWait.late ? 'slow' : 'loading'));

        if (value) {
            this._clearPuzzleRequiredError();

            if (this.uuidRegex.test(value)) {
                this.toggleNewPuzzle(false);

                // Dispatch event with pieces count for PPM validation
                const option = this.puzzleTarget.tomselect.options[value];
                if (option && option.piecesCount) {
                    this.dispatchPiecesCountEvent(option.piecesCount);
                } else {
                    // Existing puzzle but no pieces count data
                    this.dispatchPiecesCountEvent(null);
                }
            } else {
                this.toggleNewPuzzle(true);
                // New puzzle - pieces count will come from input field
                this.dispatchPiecesCountEvent(null);
            }
        } else {
            this.toggleNewPuzzle(false);
            // No puzzle selected - clear pieces count
            this.dispatchPiecesCountEvent(null);

            // Taken out by the player: the name the form came back with does not return with the brand's list
            if (!this._brandChanging) {
                this.initialPuzzleValue = '';
            }
        }

        const askedForName = this._sharedCodePuzzleChanged(value);
        this._missedCodePuzzleChanged(value);
        this.offerSameBox();

        // The cross on a scanned puzzle opened the picker for the right name; the list's coming leaves the cursor alone
        if (!askedForName && !this._listJoinsPuzzle) {
            this.puzzleTarget.tomselect.blur();
        }
    }

    dispatchPiecesCountEvent(piecesCount) {
        // Dispatch to parent form for PPM validator to listen
        const form = this.element.closest('form');
        if (form) {
            form.dispatchEvent(new CustomEvent('ppm:piecesCountUpdated', {
                // `chosen`: by somebody just now, not by the page's start or a list that came
                detail: { piecesCount: piecesCount, chosen: !this._listJoinsPuzzle && !this._listPutsPuzzleBack },
                bubbles: true
            }));
        }
    }

    /**
     * `wait`: the player chose the brand (_fetchPuzzlesForPlayer()) - the list joins what is typed meanwhile
     */
    fetchPuzzleOptions(brandValue, openDropdown, wait = null) {
        const fetchUrl = this.brandTarget.getAttribute('data-fetch-url');

        if (this.uuidRegex.test(brandValue)) {
            // The add-to-round form's URL already carries its competition
            const url = new URL(fetchUrl, window.location.href);
            url.searchParams.set('brand', brandValue);

            const request = ++this._puzzleRequest;
            this._puzzlesKnown = false;
            const isLatest = () => request === this._puzzleRequest && this.brandTarget.value === brandValue;

            // Store the promise so it can be awaited by barcode scan handler
            const promise = fetch(url)
                .then(response => {
                    if (!isLatest()) {
                        return null;
                    }

                    this._puzzlesFailed = !response.ok && response.status !== 404;
                    this._puzzlesKnown = !this._puzzlesFailed;

                    if (response.status === 404) {
                        this.onNewBrandCreated();
                        this._restoreTypedPuzzle();
                        return null;
                    }

                    if (!response.ok) {
                        console.error('Network response was not ok');
                        this._restoreTypedPuzzle();
                        return null;
                    }

                    return response.json();
                })
                .then(data => {
                    if (!isLatest()) {
                        return null;
                    }

                    this._showPuzzlesFailed();

                    if (data && wait) {
                        this._takePuzzles(this.withOwnPuzzle(data, brandValue), wait);
                    } else if (data) {
                        const existingValue = this.puzzleTarget.tomselect.getValue();
                        const list = this.withOwnPuzzle(data, brandValue);

                        if (!this._keepPuzzleInList(existingValue, list)) {
                            const { wrapper } = this.puzzleTarget.tomselect;
                            // Emptied and filled again, the picker gets lower and higher in one go. Safari 27 makes up only for
                            // the second: whoever is further down saw the page slide by the height of the puzzle's picture
                            wrapper.style.minHeight = `${wrapper.offsetHeight}px`;
                            this.updatePuzzleSelectValues(list, openDropdown);

                            if (existingValue && this.puzzleTarget.tomselect.options[existingValue]) {
                                // Not in the brand's list, but among the puzzles of a scanned code
                                this._listPutsPuzzleBack = true;
                                this.puzzleTarget.tomselect.setValue(existingValue);
                                this._listPutsPuzzleBack = false;
                            } else if (existingValue && !this.uuidRegex.test(existingValue)) {
                                // User typed a new puzzle name while the options were being
                                // fetched - recreate it instead of silently dropping the value
                                this.puzzleTarget.tomselect.createItem(existingValue);
                            }

                            if (this.initialPuzzleValue && !this.puzzleTarget.tomselect.options[this.initialPuzzleValue] && !this.uuidRegex.test(this.initialPuzzleValue)) {
                                this.puzzleTarget.tomselect.createItem(this.initialPuzzleValue);
                            }

                            const free = () => { wrapper.style.minHeight = ''; };

                            // Not in the list: the picker stays empty and gets lower now, once
                            if (existingValue && !this.puzzleTarget.tomselect.getValue()) {
                                holdStill(wrapper, free);
                            } else {
                                free();
                            }
                        }

                        this.initialPuzzleValue = '';
                    }
                    return data;
                })
                .catch(error => {
                    console.error('There has been a problem with your fetch operation:', error);

                    if (isLatest()) {
                        this._puzzlesFailed = true;
                        this._restoreTypedPuzzle();
                        this._showPuzzlesFailed();
                    }
                })
                .finally(() => {
                    this._endPuzzleWait(wait);

                    if (this._puzzleOptionsFetchPromise === promise) {
                        this._puzzleOptionsFetchPromise = null;
                    }
                });
            this._puzzleOptionsFetchPromise = promise;

            return promise;
        }

        return Promise.resolve(null);
    }

    /**
     * The brand's puzzles could not be had: a puzzle name the form came back with (a refused submit) is put back as typed
     * instead of being lost
     */
    _restoreTypedPuzzle() {
        const puzzleTom = this.puzzleTarget.tomselect;
        const typed = this.initialPuzzleValue;
        this.initialPuzzleValue = '';

        if (!puzzleTom || !typed || this.uuidRegex.test(typed) || puzzleTom.getValue() !== '') {
            return;
        }

        puzzleTom.createItem(typed);
    }

    withOwnPuzzle(data, brandValue) {
        const ownPuzzle = this.ownPuzzleValue;

        if (!ownPuzzle.option || ownPuzzle.brand !== brandValue || data.results.some((option) => option.value === ownPuzzle.option.value)) {
            return data;
        }

        return { results: [...data.results, ownPuzzle.option] };
    }

    /**
     * The chosen puzzle is in the brand's list, or it is a new one typed by its name: only the options around it change,
     * the puzzle itself is never taken out and put back. The list comes on its own (after a refused save a moment after
     * the page, on a slow line much later), and an iPhone drops the tap of a finger that is down while the picker's shown
     * puzzle is swapped: the date or the hours did not open. False = nothing done: no puzzle, one the list does not have
     */
    _keepPuzzleInList(value, data) {
        const puzzleTom = this.puzzleTarget.tomselect;
        const typed = !this.uuidRegex.test(value);
        const refused = this._sharedCode?.rejected && this._sharedCode.puzzles.some((puzzle) => puzzle.id === value);
        const row = typed ? puzzleTom.options[value] : data.results.find((option) => option.value === value);

        // A form that takes no new names (edit) drops a typed one, as Tom Select does
        if (!row || refused || (typed && !puzzleTom.settings.create)) {
            return false;
        }

        const shown = puzzleTom.options[value]?.text;

        // Opened before it was here, the list shows the chosen puzzle alone: that row stays where it is, marked, and the
        // others come under it - at its own place in the list another puzzle would be under the finger, or under Enter
        if (!puzzleTom.isOpen) {
            // Without the filter Tom Select keeps the chosen puzzle's old option, and the list's row would not get in
            puzzleTom.clearOptions(() => false);
            puzzleTom.clearActiveOption();
        }

        puzzleTom.addOptions(data.results);

        if (typed) {
            // After the brand's puzzles in a closed list, untouched in an open one. Marked as typed: taken out by its
            // cross, it leaves the list as well
            puzzleTom.addOption({ ...row, $order: undefined });
            puzzleTom.userOptions[value] = true;
        }

        this._fitListToSharedCode();

        // A stand-in (the bare id of a puzzle the browser restored) gets the name of the list's row
        if (row.text !== shown) {
            puzzleTom.updateOption(value, row);
        } else if (!typed) {
            Object.assign(puzzleTom.options[value], row);
        }

        // A closed list stays closed
        puzzleTom.refreshOptions(false);

        // Heard as before by the form's checks and hints: the page's start is silent, this is where they learn its pieces
        this._listJoinsPuzzle = true;

        try {
            puzzleTom.trigger('change', value);
        } finally {
            this._listJoinsPuzzle = false;
        }

        return true;
    }

    updatePuzzleSelectValues(data, openDropdown) {
        const puzzleTomSelect = this.puzzleTarget.tomselect;
        // Emptied for a moment by the list, not by the player
        const shared = this._sharedCode;
        this._sharedCode = null;
        puzzleTomSelect.clear();
        this._sharedCode = shared;
        puzzleTomSelect.clearOptions();
        puzzleTomSelect.addOptions(data);
        this._fitListToSharedCode();
        // Never over "This field is required!": there the list waits for a tap or a key
        puzzleTomSelect.refreshOptions(openDropdown && !this._puzzleErrorShown());
    }

    onNewBrandCreated() {
        this.toggleNewPuzzle(true);
    }

    /**
     * A puzzle found by "Find the puzzle" across every brand (puzzle_search_picker, `puzzle-search-picker:picked`):
     * its brand and the puzzle are selected - what the form sends is the brand path's. The brand is set silently and
     * its whole list (megabytes for the largest brands) is fetched only when the puzzle picker is opened.
     */
    pickFound(event) {
        const option = event.detail?.option;
        const brandTom = this.brandTarget.tomselect;
        const puzzleTom = this.puzzleTarget.tomselect;

        if (!option || !option.brand || !brandTom || !puzzleTom) {
            return;
        }

        if (!brandTom.getOption(option.brand)) {
            brandTom.addOption({ value: option.brand, text: escapeHtml(option.brandName), name: option.brandName });
        }

        brandTom.addItem(option.brand, true);
        this.initialBrandValue = option.brand;
        this.initialPuzzleValue = '';
        // A suggestion for the brand typed before is moot now
        this._removeBrandSuggestion();

        this.enablePuzzleField();
        this._puzzlesKnown = false;
        puzzleTom.clear(true);
        puzzleTom.clearOptions();
        puzzleTom.addOption(option);
        puzzleTom.setValue(option.value);

        const brand = option.brand;
        const loadRest = () => {
            puzzleTom.off('dropdown_open', loadRest);

            if (this.brandTarget.value !== brand) {
                return;
            }

            // Added to the picked one - the choice stays, the open list grows
            const url = new URL(this.brandTarget.getAttribute('data-fetch-url'), window.location.href);
            url.searchParams.set('brand', brand);
            fetch(url)
                .then((response) => (response.ok ? response.json() : null))
                .then((data) => {
                    if (data && this.brandTarget.value === brand) {
                        puzzleTom.addOptions(data.results);
                        this._puzzlesKnown = true;
                        this._fitListToSharedCode();
                        puzzleTom.refreshOptions(puzzleTom.isOpen);
                    }
                })
                .catch(() => {});
        };
        puzzleTom.on('dropdown_open', loadRest);
    }

    // The edit form has no new-puzzle fields
    toggleNewPuzzle(show) {
        if (!this.hasNewPuzzleTarget) {
            return;
        }

        this.newPuzzleTarget.classList.toggle('d-none', !show);
        this.newPuzzleExtraTargets.forEach((element) => element.classList.toggle('d-none', !show));
    }

    handleInitialValues() {
        // Re-read the live input values: the browser may have restored form state
        // (back navigation, tab discard/restore) after connect() captured them,
        // without firing any change event. Deciding on the stale captured values
        // used to disable the puzzle field even though a brand was selected.
        this.initialBrandValue = this.brandTarget.value;
        this.initialPuzzleValue = this.puzzleTarget.value;

        // The browser restored another puzzle than the one on the card (back, a discarded tab): never save one puzzle
        // while showing another
        if (this.hasChosenCardTarget && this.optionsOnDemandValue && this.initialPuzzleValue !== this.puzzleTarget.defaultValue) {
            this._showPickers();
        }

        if (this.initialBrandValue && this.optionsOnDemandValue) {
            // The result's own puzzle stays selected; loadPuzzleOptions() fetches the rest when the picker opens
            return;
        }

        if (this.initialBrandValue) {
            // An option in the data (the add form's stand-in for a typed brand) - getOption() only finds rendered ones
            if (!this.brandTarget.tomselect.options[this.initialBrandValue] && !this.uuidRegex.test(this.initialBrandValue)) {
                this._restoring = true;
                this.brandTarget.tomselect.createItem(this.initialBrandValue);
                this._restoring = false;

                if (this.initialPuzzleValue) {
                    this.puzzleTarget.tomselect.createItem(this.initialPuzzleValue);
                }
            } else if (this.uuidRegex.test(this.initialBrandValue)) {
                this.fetchPuzzleOptions(this.brandTarget.value, false);
            } else {
                // Non-UUID brand (new brand name): no options to fetch, show the new-puzzle fields
                this.onNewBrandCreated();
            }
        } else {
            this.disablePuzzleField();
        }
    }

    /**
     * The cross on the card of the puzzle the add form was opened for (docs/features/add-form-change-puzzle.md): the
     * empty pickers take the card's place, everything else filled in stays
     */
    replacePuzzle() {
        this._showPickers();

        const brandTom = this.brandTarget.tomselect;
        const puzzleTom = this.puzzleTarget.tomselect;

        // Before Tom Select is there it starts from the emptied inputs (handleInitialValues())
        if (brandTom) {
            brandTom.clear(true);
        } else {
            this.brandTarget.value = '';
        }

        this.initialBrandValue = '';
        this.initialPuzzleValue = '';

        if (puzzleTom) {
            // With its change event: the first-try, pace and event hints forget the puzzle
            puzzleTom.clear();
            this.disablePuzzleField();
        } else {
            this.puzzleTarget.value = '';
            this.puzzleTarget.dispatchEvent(new Event('change', { bubbles: true }));
        }

        brandTom?.focus();
    }

    _showPickers() {
        this.optionsOnDemandValue = false;
        this.chosenCardTarget.classList.add('hidden');
        this.pickerCardTarget.classList.remove('hidden');

        // The pace warning (ppm-validator) no longer counts with the card's pieces
        if (this.formElement) {
            this.formElement.dataset.ppmValidatorActivePuzzlePiecesValue = '0';
        }

        this._loadBrandOptions();
    }

    loadPuzzleOptions() {
        if (!this.optionsOnDemandValue) {
            return;
        }

        this.optionsOnDemandValue = false;

        // Tom Select not initialized yet: handleInitialValues() fetches them, now that they are wanted
        if (this.puzzleTarget.tomselect && this.uuidRegex.test(this.brandTarget.value)) {
            this.fetchPuzzleOptions(this.brandTarget.value, false);
        }
    }

    enablePuzzleField() {
        const puzzleTomSelect = this.puzzleTarget.tomselect;
        puzzleTomSelect.enable();
        puzzleTomSelect.settings.placeholder = this.puzzleTarget.dataset.choosePuzzlePlaceholder;
        puzzleTomSelect.inputState();
    }

    disablePuzzleField() {
        const puzzleTomSelect = this.puzzleTarget.tomselect;
        puzzleTomSelect.clearOptions();
        puzzleTomSelect.disable();
        puzzleTomSelect.settings.placeholder = this.puzzleTarget.dataset.chooseBrandPlaceholder;
        puzzleTomSelect.inputState();

        this.toggleNewPuzzle(false);
    }

    _onFormSubmit(event) {
        if (event.target !== this.formElement) {
            return;
        }

        const brandTomSelect = this.brandTarget.tomselect;
        const puzzleTomSelect = this.puzzleTarget.tomselect;

        // Tom Select not initialized (lazy chunk not loaded yet) - the plain inputs
        // are untouched, so native and server-side validation handle this submit
        if (!brandTomSelect || !puzzleTomSelect) {
            return;
        }

        // Browser form restore (back navigation, tab discard) can set the hidden
        // brand input without Tom Select noticing - sync the visible control.
        // Silently: a change event here would cascade into onBrandValueChanged
        // and clear the (possibly also restored) puzzle value.
        if (this.brandTarget.value && !brandTomSelect.getValue()) {
            if (!brandTomSelect.getOption(this.brandTarget.value)) {
                brandTomSelect.addOption({ value: this.brandTarget.value, text: this.brandTarget.value });
            }
            brandTomSelect.addItem(this.brandTarget.value, true);
        }

        if (this.puzzleTarget.value && !this.puzzleTarget.disabled) {
            return;
        }

        // Nothing chosen in an optional picker ("Decide later")
        if (this.optionalValue && !this.brandTarget.value && !this.puzzleTarget.value) {
            return;
        }

        // A disabled input is excluded from the submit entirely, so no puzzle would
        // reach the server. Block the submit (before Turbo, submit-prevention and
        // ppm-validator see it) and repair the field instead - the user keeps
        // everything they already filled in, including uploaded photos.
        event.preventDefault();
        event.stopImmediatePropagation();

        // The blocked submit may have been re-fired programmatically by
        // submit-prevention (image compression path) with the button already in
        // "Saving..." state - reset it so the form is not stranded
        this._resetSubmitPrevention();

        if (!this.brandTarget.value) {
            this._showRequiredError(this.brandTarget);
            showThisField(this.brandTarget);
            return;
        }

        this.enablePuzzleField();

        if (this.puzzleTarget.value) {
            // The field was wrongly disabled but still holds the user's choice.
            // Resubmit deferred: a nested requestSubmit() during submit event
            // dispatch is a no-op per the HTML spec ("firing submission events").
            setTimeout(() => this.formElement.requestSubmit(), 0);
            return;
        }

        // Same flow as a fresh brand selection: enable + fetch options / show new-puzzle fields
        this.onBrandValueChanged(this.brandTarget.value);

        this._showPuzzleRequiredError();
        showThisField(this.puzzleTarget);
    }

    _resetSubmitPrevention() {
        const submitButton = this.formElement.querySelector('[data-submit-prevention-target="submit"]');
        if (submitButton) {
            submitButton.removeAttribute('disabled');
            submitButton.classList.remove('is-loading');
        }

        const submitPreventionController = this.application.getControllerForElementAndIdentifier(
            this.formElement,
            'submit-prevention'
        );
        if (submitPreventionController) {
            submitPreventionController.reset();
        }
    }

    /**
     * Our own message under the field instead of the browser's bubble - for the first empty field only,
     * like the browser would: the brand comes before the puzzle, which cannot be chosen without it.
     */
    _onFieldInvalid(event) {
        const field = [this.brandTarget, this.puzzleTarget].find(target => (
            event.target === target || event.target === target.tomselect?.control_input
        ));

        if (!field || !field.tomselect) {
            return;
        }

        event.preventDefault();

        // One Save asks every field, its answer is the first. The next Save says it again, wherever the page is by then
        if (this._saidMissing) {
            return;
        }

        this._saidMissing = true;
        setTimeout(() => { this._saidMissing = false; });

        this._resetSubmitPrevention();
        this._showRequiredError(field);
        showThisField(field);
    }

    _showPuzzleRequiredError() {
        this._showRequiredError(this.puzzleTarget);
    }

    _showRequiredError(field) {
        this._clearPuzzleRequiredError();

        const error = document.createElement('div');
        error.className = 'invalid-feedback d-block js-puzzle-required-error';
        error.textContent = this.puzzleRequiredMessageValue || 'This field is required!';

        // Heard with the field, which takes the cursor right after this
        const input = field.tomselect.control_input;
        error.id = `${field.id}_missing`;
        input.setAttribute('aria-invalid', 'true');
        input.setAttribute('aria-describedby', [error.id, input.getAttribute('aria-describedby')].filter(Boolean).join(' '));

        field.tomselect.wrapper.insertAdjacentElement('afterend', error);

        // Gone as soon as the field gets a value
        this._requiredErrorWatched ??= new WeakSet();

        if (!this._requiredErrorWatched.has(field)) {
            this._requiredErrorWatched.add(field);
            field.tomselect.on('change', () => this._clearPuzzleRequiredError());
        }
    }

    _clearPuzzleRequiredError() {
        this.element.querySelectorAll('.js-puzzle-required-error').forEach((error) => {
            const input = error.id ? this.element.querySelector(`[aria-describedby~="${error.id}"]`) : null;
            error.remove();

            if (input) {
                const others = input.getAttribute('aria-describedby').split(' ').filter((id) => id !== error.id).join(' ');
                input.removeAttribute('aria-invalid');
                others ? input.setAttribute('aria-describedby', others) : input.removeAttribute('aria-describedby');
            }
        });
    }

    toggleHideOptions(event) {
        if (this.hasHideOptionsTarget) {
            if (event.target.checked) {
                this.hideOptionsTarget.classList.remove('d-none');
            } else {
                this.hideOptionsTarget.classList.add('d-none');
            }
        }
    }

    removeDiacritics(str) {
        // normalize and remove "diacritics" characters (e.g. é, ü, etc.)
        return str.normalize('NFD').replace(/\p{M}/gu, '');
    }

    // Diacritics, case and spacing do not tell two brand names apart
    normalizeBrandName(str) {
        return this.removeDiacritics(str).trim().replace(/\s+/g, ' ').toLowerCase();
    }

    // === Barcode Scanner Methods ===

    /**
     * Empties a refused EAN code together with its error - the rest of the form stays as it is.
     */
    clearEan() {
        this.eanInputTarget.value = '';
        this.eanInputTarget.classList.remove('is-invalid');

        if (this.hasEanErrorsTarget) {
            this.eanErrorsTarget.replaceChildren();
        }

        if (this.hasEanClearTarget) {
            this.eanClearTarget.remove();
        }

        this.eanInputTarget.focus();
    }

    openScanner(event) {
        event.preventDefault();

        if (!this.hasScannerModalTarget) {
            console.error('Scanner modal target not found');
            return;
        }

        // Hide any previous messages; a lookup still on its way belongs to the last scan and is not shown any more
        this._eanLookup = (this._eanLookup ?? 0) + 1;
        this._hideScanStatus();

        // Open the modal - one instance for every opening (a new one each time left the old one's handlers behind).
        // While it fades in, Bootstrap ignores hide(): a read in that window closes it once it is shown (_closeScanner())
        const modal = bootstrap.Modal.getOrCreateInstance(this.scannerModalTarget);
        if (this.scannerModalTarget.classList.contains('show')) {
            return;
        }
        this._scannerOpening = true;
        this._closeScannerWhenShown = false;
        this.scannerModalTarget.addEventListener('shown.bs.modal', () => {
            this._scannerOpening = false;
            if (this._closeScannerWhenShown) {
                this._closeScannerWhenShown = false;
                bootstrap.Modal.getInstance(this.scannerModalTarget)?.hide();
            }
        }, { once: true });
        modal.show();

        // Stop camera when modal is closed (by any means: X button, Escape, clicking outside)
        this.scannerModalTarget.addEventListener('hidden.bs.modal', () => {
            window.dispatchEvent(new CustomEvent('barcode-scan:close'));
        }, { once: true });

        // Start the scanner (barcode-scanner controller will handle this via toggle button click)
        const toggleButton = this.scannerModalTarget.querySelector('[data-barcode-scanner-target="toggleButton"]');
        if (toggleButton && !toggleButton.classList.contains('active')) {
            toggleButton.click();
        }
    }

    _handleBarcodeScanned(event) {
        // Only handle if the scanner modal is open
        if (!this.hasScannerModalTarget) {
            return;
        }

        const modalInstance = bootstrap.Modal.getInstance(this.scannerModalTarget);
        if (!modalInstance || !this.scannerModalTarget.classList.contains('show')) {
            return;
        }

        const { code } = event.detail;
        this._searchPuzzleByEan(code);
    }

    // "Type it" (typed_barcode_controller.js): a right number goes the way of a scan
    lookUpTyped(event) {
        this._searchPuzzleByEan(event.detail.code, true);
    }

    // The barcode reader's "Type the number instead": the sheet goes, the field beside the scan button opens
    typeInstead() {
        const open = () => document.dispatchEvent(new CustomEvent('typed-barcode:open'));

        // Once more when the sheet is gone: it keeps the focus while it is shown
        this.scannerModalTarget.addEventListener('hidden.bs.modal', open, { once: true });
        this._closeScanner();
        open();
    }

    async _searchPuzzleByEan(ean, typed = false) {
        if (!this.hasEanSearchUrlValue) {
            console.error('EAN search URL not configured');
            return;
        }

        let url = this.eanSearchUrlValue.replace('__EAN__', encodeURIComponent(ean));

        if (typed) {
            url += `${url.includes('?') ? '&' : '?'}input=typed`;
        }

        // The camera stopped with the read: the sheet closes now, not once the lookup has answered - it stayed open and
        // empty meanwhile, and for good when the lookup failed (no connection), whatever scan button was tapped again
        this._closeScanner();

        const puzzleOfLastCode = this._puzzleOfLastCode();
        // A new scan forgets what the last one suggested
        this._clearMissSuggestions();

        const lookup = this._eanLookup = (this._eanLookup ?? 0) + 1;
        const current = () => lookup === this._eanLookup;
        const spinner = setTimeout(() => {
            if (current()) {
                this._showScanStatus(this._text('eanLookingUp').replace('%ean%', ean), true);
            }
        }, EAN_LOOKUP_SPINNER_DELAY_MS);

        let data;
        try {
            data = await this._lookUpEan(url);
        } catch (error) {
            clearTimeout(spinner);
            if (current()) {
                console.error('Error searching puzzle by EAN:', error);
                this._showEanLookupFailed(ean, typed);
            }
            return;
        }

        clearTimeout(spinner);
        // Another scan (or the scanner opened again) since: this answer is old
        if (!current()) {
            return;
        }
        this._hideScanStatus();

        try {
            // The chosen puzzle came from the last code and this one is on another box: it is not the player's own pick,
            // and the code must not be proposed for it
            if (data.puzzles.length === 0 && this._missedCodeOn(ean) && puzzleOfLastCode !== null && this.puzzleTarget.value === puzzleOfLastCode) {
                this.puzzleTarget.tomselect.clear();
            }

            // Handle response based on number of puzzles and brands found
            // The code on the box, where the server repaired a misread
            const code = data.correctedEan ?? ean;
            this._foundByCode = { ean: code, puzzles: data.puzzles, boxes: data.boxes ?? [], separate: data.separateBoxes === true };

            if (data.puzzles.length > 0 && this._sharedCodeOn() && this._isNamingNewPuzzle()) {
                // A new puzzle is being typed: its name is never thrown away for what the code finds
                this._keepNewPuzzleWithCode(code, data.puzzles);
            } else if (data.puzzles.length > 1 && this._sharedCodeOn()) {
                this._chooseFromSharedCode(code, data.puzzles);
            } else if (data.puzzles.length === 1) {
                // Single puzzle found - auto-select
                this._handlePuzzleFound(data.puzzles[0], data.brands[0])
                    .then(() => current() && this._offerOtherPuzzle(code, data.puzzles));
            } else if (data.puzzles.length > 1) {
                // Multiple puzzles found - let user choose from dropdown
                this._handleMultiplePuzzlesFound(data.puzzles, data.brands, ean);
            } else if (this._missedCodeOn(ean) && this.puzzleTarget.value !== '') {
                // What the player chose or typed stays, brand included - the code only joins it
                this._keepPuzzleWithMissedCode(ean);
            } else if (data.brands.length === 1) {
                // No puzzle but single brand found - auto-select brand
                this._handlePuzzleNotFound(ean, data.brands[0]);
            } else if (data.brands.length > 1) {
                // No puzzle but multiple brands found - let user choose from dropdown
                this._handleMultipleBrandsFound(data.brands, ean);
            } else {
                // Nothing found - show new puzzle form
                this._handlePuzzleNotFound(ean, null);
            }

            this.offerSameBox();

            if (data.puzzles.length === 0) {
                this._rememberMissedCode(ean, typed);
                this._offerMissSuggestions(ean, data);
            }
        } catch (error) {
            console.error('Error searching puzzle by EAN:', error);
        }
    }

    async _handlePuzzleFound(puzzle, brand) {
        const brandTom = this.brandTarget.tomselect;
        const puzzleTom = this.puzzleTarget.tomselect;

        // Add brand option if not exists
        if (!brandTom.getOption(brand.id)) {
            brandTom.addOption({ value: brand.id, text: escapeHtml(brand.name), name: brand.name });
        }

        // Set brand value - this triggers fetchPuzzleOptions via onBrandValueChanged
        brandTom.setValue(brand.id);

        // Wait for puzzle options to be loaded
        if (this._puzzleOptionsFetchPromise) {
            await this._puzzleOptionsFetchPromise;
        }

        // Small delay to ensure Tom Select has finished processing the options
        await new Promise(resolve => setTimeout(resolve, 50));

        // Turned down before ("Not this one?" takes it off the list) and scanned again
        if (this._sharedCodeOn() && !puzzleTom.options[puzzle.id] && puzzle.option) {
            puzzleTom.addOption(puzzle.option);
        }

        // Select the puzzle using setValue (works with options data, not DOM)
        puzzleTom.setValue(puzzle.id);
    }

    _handlePuzzleNotFound(ean, brand) {
        // If brand was matched by EAN prefix, auto-select it
        if (brand) {
            const brandTom = this.brandTarget.tomselect;

            // Add brand option if not exists, then select it
            if (!brandTom.getOption(brand.id)) {
                brandTom.addOption({ value: brand.id, text: escapeHtml(brand.name), name: brand.name });
            }

            // Setting brand value triggers the normal flow
            brandTom.setValue(brand.id);
        }

        // Show new puzzle fields
        this.toggleNewPuzzle(true);

        // Prefill EAN field
        if (this.hasEanInputTarget) {
            this.eanInputTarget.value = ean;
            this.offerSameBox();
        }

        // Show "not found" message
        if (this.hasScannerMessageTarget && this.hasNotFoundMessageValue) {
            const message = this.notFoundMessageValue.replace('%ean%', ean);
            this.scannerMessageTarget.textContent = message;
            this.scannerMessageTarget.classList.remove('d-none');
        }
    }

    async _handleMultiplePuzzlesFound(puzzles, brands, ean) {
        const brandTom = this.brandTarget.tomselect;
        const puzzleTom = this.puzzleTarget.tomselect;
        const brand = brands[0];

        // Add brand option if not exists, then select it
        if (!brandTom.getOption(brand.id)) {
            brandTom.addOption({ value: brand.id, text: escapeHtml(brand.name), name: brand.name });
        }
        brandTom.setValue(brand.id);

        // Wait for puzzle options to be loaded
        if (this._puzzleOptionsFetchPromise) {
            await this._puzzleOptionsFetchPromise;
        }

        // Small delay to ensure Tom Select has finished processing
        await new Promise(resolve => setTimeout(resolve, 50));

        const matchingPuzzleIds = new Set(puzzles.map(p => p.id));
        this._filterOptionsTemporarily(puzzleTom, matchingPuzzleIds, this.multiplePuzzlesMessageValue, ean);
    }

    _handleMultipleBrandsFound(brands, ean) {
        const brandTom = this.brandTarget.tomselect;

        // The add form's list may not be here (yet): the scanned brands are offered either way, like the other scan
        // handlers do; a list arriving meanwhile joins the options the filter holds back (_applyBrandOptions())
        brands.forEach((brand) => {
            if (!brandTom.options[brand.id]) {
                brandTom.addOption({ value: brand.id, text: escapeHtml(brand.name), name: brand.name });
            }
        });

        const matchingBrandIds = new Set(brands.map(b => b.id));
        this._filterOptionsTemporarily(brandTom, matchingBrandIds, this.multipleBrandsMessageValue, ean);
    }

    _filterOptionsTemporarily(tomSelect, matchingIds, messageValue, ean) {
        // Save all options to restore later
        const allOptions = { ...tomSelect.options };
        this._optionsHeldBack = { tomSelect, allOptions };

        // Temporarily remove non-matching options
        Object.keys(tomSelect.options).forEach(key => {
            if (!matchingIds.has(key)) {
                tomSelect.removeOption(key, true); // silent = true
            }
        });

        // Open dropdown with only matching options
        this._cursorPutInBrand = tomSelect === this.brandTarget.tomselect;
        tomSelect.focus();
        tomSelect.refreshOptions(true);

        // Restore all options when user selects or types
        const restoreOptions = () => {
            tomSelect.off('change', restoreOptions);
            tomSelect.off('type', restoreOptions);

            if (this._optionsHeldBack?.allOptions === allOptions) {
                this._optionsHeldBack = null;
            }

            Object.entries(allOptions).forEach(([key, option]) => {
                if (!tomSelect.options[key]) {
                    tomSelect.addOption(option, true); // silent = true
                }
            });
        };

        tomSelect.on('change', restoreOptions);
        tomSelect.on('type', restoreOptions);

        // Prefill EAN field
        if (this.hasEanInputTarget) {
            this.eanInputTarget.value = ean;
            this.offerSameBox();
        }

        // Show message
        if (this.hasScannerMessageTarget && messageValue) {
            const message = messageValue.replace('%ean%', ean);
            this.scannerMessageTarget.textContent = message;
            this.scannerMessageTarget.classList.remove('d-none');
        }
    }

    // ---- A missed scan: "Is it this one?" + Open Icecat (docs/features/barcode-scanner/missed-scan-suggestions.md).
    // Everything here comes on top of today's "not found" (brand chosen, new-puzzle fields, the EAN filled in), which
    // stays exactly as it was when there is nothing to suggest or anything fails.

    _clearMissSuggestions() {
        this._missGeneration++;
        this._pendingLink = null;
        this._missedCode = null;
        this._clearSharedCode();
        this.element.querySelector('[data-scan-suggestions]')?.remove();
    }

    // ---- A code no puzzle has (docs/features/barcode-scanner/typed-barcode.md): it stays with whatever puzzle the player
    // comes to - in a new one's EAN field, or proposed to the moderators for an existing one.

    _missedCodeOn(ean) {
        return this.allowNewValue && this.hasEanInputTarget && this.hasSuggestionLinkUrlValue
            && Boolean(this.missedCodeTextsValue.proposed) && checkTypedBarcode(ean).state === 'complete';
    }

    // The puzzle in the form when the last scan or typed number put it there, not the player
    _puzzleOfLastCode() {
        const value = this.puzzleTarget.value;
        const shared = this._sharedCode;
        const found = shared && !shared.naming && shared.chosen === value && shared.puzzles.some((puzzle) => puzzle.id === value);

        return value !== '' && (found || this._missedCode?.suggested === value) ? value : null;
    }

    _keepPuzzleWithMissedCode(ean) {
        this._fillCode(ean);

        if (!this.uuidRegex.test(this.puzzleTarget.value)) {
            this._showScanStatus(this.notFoundMessageValue.replace('%ean%', ean));
        }
    }

    _rememberMissedCode(ean, typed) {
        if (!this._missedCodeOn(ean)) {
            return;
        }

        this._missedCode = { ean, suggested: null };

        if (typed && this.hasScannerMessageTarget && this.scannerMessageTarget.textContent !== '') {
            const change = this._sharedButton('changeNumber', 'link-button shared-code__link d-block', () => {
                document.dispatchEvent(new CustomEvent('typed-barcode:open', { detail: { number: ean } }));
            });
            change.textContent = this.missedCodeTextsValue.changeNumber ?? '';
            this.scannerMessageTarget.append(change);
        }

        this._missedCodePuzzleChanged(this.puzzleTarget.value);
    }

    // The pick changed after a missed code: an existing puzzle gets it proposed, said right under the puzzle
    _missedCodePuzzleChanged(value) {
        const missed = this._missedCode;

        if (!missed) {
            return;
        }

        const existing = this.uuidRegex.test(value);
        const suggested = existing && value === missed.suggested;
        this._pendingLink = suggested ? { puzzleId: value, ean: missed.ean } : null;
        this._clearSharedCode();

        // "No puzzle has it, search by name" is answered once an existing puzzle is picked
        if (this.hasScannerMessageTarget && this.scannerMessageTarget.textContent !== '') {
            this.scannerMessageTarget.classList.toggle('d-none', existing && !suggested);
        }

        // The EAN field says something else by now: the player did not mean this code
        const kept = typedDigits(this.eanInputTarget.value).replace(/^0+/, '') === missed.ean.replace(/^0+/, '');

        if (!existing || suggested || !kept) {
            return;
        }

        this._pendingLink = { puzzleId: value, ean: missed.ean, proposeOnly: true };
        const text = this.missedCodeTextsValue.proposed.replace('%ean%', missed.ean);
        const panel = this._sharedPanel(this.puzzleTarget.tomselect.wrapper, 'missed-code-proposed');
        const decline = this._sharedButton('decline', 'link-button shared-code__link', () => this._declineMissedCode());
        decline.textContent = this.missedCodeTextsValue.decline ?? '';
        panel.append(this._sharedLine(text, 'small text-muted'), decline);
        this._saySharedCode(text);
    }

    // The code was of another box (or mistyped): it goes nowhere, whatever puzzle is picked next
    _declineMissedCode() {
        this._missedCode = null;
        this._pendingLink = null;
        this._missGeneration++;
        this._clearSharedCode();
        this.element.querySelector('[data-controller~="typed-barcode"]')?.focus({ preventScroll: true });
    }

    // An existing puzzle is the player's answer: Open Icecat has nothing to add
    _missedCodeAnswered() {
        return this._missedCode !== null && this.uuidRegex.test(this.puzzleTarget.value);
    }

    async _offerMissSuggestions(ean, data) {
        // Only the add-time form offers them (its template carries the link + texts) - other forms using this
        // controller (a round's puzzle, the event wizard) keep today's "not found"
        if (!this.hasScannerMessageTarget || !this.hasSuggestionLinkUrlValue) {
            return;
        }

        const generation = this._missGeneration;
        const suggestions = Array.isArray(data.suggestions) ? data.suggestions : [];

        if (suggestions.length > 0) {
            this._missPanel(ean).append(this._suggestionList(ean, suggestions));
            return;
        }

        if (!this.hasIcecatUrlValue || this.icecatUrlValue === '' || this._missedCodeAnswered()) {
            return;
        }

        const abort = new AbortController();
        const timeout = setTimeout(() => abort.abort(), ICECAT_TIMEOUT_MS);
        let spinner = null;
        const spinnerTimer = setTimeout(() => {
            if (generation === this._missGeneration && !this._missedCodeAnswered()) {
                spinner = this._lookingUpLine();
                this._missPanel().append(spinner);
            }
        }, ICECAT_SPINNER_DELAY_MS);

        let answer = null;

        try {
            const response = await fetch(this.icecatUrlValue.replace('__EAN__', encodeURIComponent(ean)), {
                signal: abort.signal,
                headers: { Accept: 'application/json' },
            });

            if (response.ok) {
                answer = await response.json();
            }
        } catch (error) {
            // Slow, offline or refused - today's "not found" is all the player sees
            answer = null;
        } finally {
            clearTimeout(timeout);
            clearTimeout(spinnerTimer);
        }

        if (generation !== this._missGeneration) {
            return;
        }

        spinner?.remove();

        if (this._missedCodeAnswered() || !answer || answer.found !== true || !answer.product) {
            const panel = this.element.querySelector('[data-scan-suggestions]');
            if (panel && panel.childElementCount === 0) {
                panel.remove();
            }
            return;
        }

        this._renderIcecat(ean, answer);
    }

    _renderIcecat(ean, answer) {
        const candidates = Array.isArray(answer.candidates) ? answer.candidates : [];

        if (candidates.length > 0) {
            // Our own puzzle says it all - Icecat's own line would only repeat brand, name and pieces
            this._missPanel(ean).append(this._suggestionList(ean, candidates));
        } else {
            const panel = this._missPanel();
            const product = answer.product;
            const parts = [product.brand, product.name, product.piecesCount ? this._piecesText(product.piecesCount) : null]
                .filter((part) => typeof part === 'string' && part !== '');

            const looksLike = document.createElement('div');
            looksLike.className = 'mb-1';
            looksLike.dataset.testid = 'scan-icecat-product';
            looksLike.append(`${this._text('looksLike')} `);
            const strong = document.createElement('strong');
            strong.textContent = parts.join(' · ');
            looksLike.append(strong);
            panel.append(looksLike);

            const add = document.createElement('button');
            add.type = 'button';
            add.className = 'btn btn-outline-primary btn-sm mb-1';
            add.dataset.testid = 'scan-icecat-add';
            add.innerHTML = ownIconHtml('plus', 'me-1');
            add.append(this._text('addIt'));
            add.addEventListener('click', () => {
                add.disabled = true;
                this._addFromIcecat(answer).finally(() => add.remove());
            });
            panel.append(add);
        }

        // Open Icecat's licence asks for the credit wherever its data is shown (a candidate is found by it too)
        const credit = document.createElement('div');
        credit.className = 'text-muted';
        credit.style.fontSize = '0.75rem';
        credit.textContent = this._text('credit');
        this._missPanel().append(credit);
    }

    _suggestionList(ean, suggestions) {
        const wrapper = document.createElement('div');
        wrapper.className = 'mb-1';
        wrapper.dataset.testid = 'scan-suggestions';

        const title = document.createElement('div');
        title.className = 'fw-semibold mb-1';
        title.textContent = this._text('title');
        wrapper.append(title);

        const list = document.createElement('div');
        list.className = 'shared-code__list';

        suggestions.forEach((suggestion) => {
            const row = document.createElement('button');
            row.type = 'button';
            row.className = 'shared-code__row';
            row.dataset.puzzleId = suggestion.id;

            const image = document.createElement('img');
            image.src = suggestion.imageUrl;
            image.alt = '';
            image.width = 40;
            image.height = 40;
            image.loading = 'lazy';
            image.className = 'rounded-1 flex-shrink-0';
            image.style.objectFit = 'cover';

            const text = document.createElement('span');
            text.className = 'flex-grow-1 min-w-0';
            const name = document.createElement('span');
            name.className = 'd-block text-truncate fw-medium';
            name.textContent = suggestion.name;
            const details = document.createElement('span');
            details.className = 'd-block small text-muted text-truncate';
            details.textContent = [suggestion.brandName, this._piecesText(suggestion.piecesCount), suggestion.brandCode]
                .filter((part) => part).join(' · ');
            text.append(name, details);

            const action = document.createElement('span');
            action.className = 'shared-code__action text-nowrap';
            action.textContent = this._text('thisOne');

            row.append(image, text, action);
            row.addEventListener('click', () => this._chooseSuggestion(ean, suggestion, wrapper));
            list.append(row);
        });

        wrapper.append(list);

        return wrapper;
    }

    async _chooseSuggestion(ean, suggestion, wrapper) {
        const generation = this._missGeneration;
        const selected = await this._selectSuggested(suggestion);

        if (!selected || generation !== this._missGeneration) {
            return;
        }

        if (this._missedCode) {
            this._missedCode.suggested = suggestion.id;
            this._missedCodePuzzleChanged(suggestion.id);
        }

        this._pendingLink = { puzzleId: suggestion.id, ean };

        // The picked row stays, marked; the others go - the picker above now shows the puzzle
        wrapper.querySelectorAll('button[data-puzzle-id]').forEach((row) => {
            if (row.dataset.puzzleId !== suggestion.id) {
                row.remove();
            } else {
                row.disabled = true;
                row.classList.add('shared-code__row--picked');
            }
        });

        const chosen = document.createElement('div');
        chosen.className = 'small mt-1';
        chosen.dataset.testid = 'scan-suggestion-chosen';
        chosen.innerHTML = '<i class="bi-check-circle-fill text-success me-1"></i>';
        chosen.append(this._text('chosen'));
        wrapper.append(chosen);
    }

    async _selectSuggested(suggestion) {
        const brandTom = this.brandTarget.tomselect;
        const puzzleTom = this.puzzleTarget.tomselect;

        if (!brandTom || !puzzleTom) {
            return false;
        }

        if (!brandTom.getOption(suggestion.brandId)) {
            brandTom.addOption({ value: suggestion.brandId, text: escapeHtml(suggestion.brandName), name: suggestion.brandName });
        }

        if (brandTom.getValue() !== suggestion.brandId) {
            brandTom.setValue(suggestion.brandId);
        }

        if (this._puzzleOptionsFetchPromise) {
            await this._puzzleOptionsFetchPromise;
        }

        // As _handlePuzzleFound(): Tom Select finishes taking the brand's options first
        await new Promise((resolve) => setTimeout(resolve, 50));

        if (!puzzleTom.options[suggestion.id] && suggestion.option) {
            puzzleTom.addOption(suggestion.option);
        }

        puzzleTom.setValue(suggestion.id);

        return puzzleTom.getValue() === suggestion.id;
    }

    // "Add it": what Icecat says fills only what the player left empty - the name as a new puzzle, pieces, brand code
    async _addFromIcecat(answer) {
        const brandTom = this.brandTarget.tomselect;
        const puzzleTom = this.puzzleTarget.tomselect;
        const product = answer.product;

        if (!brandTom || !puzzleTom) {
            return;
        }

        if (!brandTom.getValue()) {
            const brand = answer.brand ?? { id: product.brand, name: null };

            if (!brandTom.getOption(brand.id)) {
                // Ours: a server option; else typed text, like a player's new brand (ManufacturerResolver on save)
                brandTom.addOption(brand.name ? { value: brand.id, text: escapeHtml(brand.name), name: brand.name } : { value: brand.id, text: brand.id });
            }

            brandTom.setValue(brand.id);
        }

        if (this._puzzleOptionsFetchPromise) {
            await this._puzzleOptionsFetchPromise;
        }

        await new Promise((resolve) => setTimeout(resolve, 50));

        if (product.name && !puzzleTom.getValue()) {
            if (!puzzleTom.options[product.name]) {
                puzzleTom.addOption({ value: product.name, text: product.name });
            }
            puzzleTom.setValue(product.name);
        }

        if (!this.hasNewPuzzleTarget) {
            return;
        }

        this._fillIfEmpty(this.newPuzzleTarget.querySelector('input[name$="[puzzlePiecesCount]"]'), product.piecesCount);
        this._fillIfEmpty(this.newPuzzleTarget.querySelector('input[name*="[puzzleBrandCodes]"]'), product.brandCode);
    }

    _fillIfEmpty(input, value) {
        if (!input || value === null || value === undefined || input.value.trim() !== '') {
            return;
        }

        input.value = String(value);
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    // ---- A scanned code the catalogue has on another puzzle (docs/features/barcode-scanner/shared-barcodes.md). Brands
    // print one code on different puzzles; the scan stays a guess the player can turn down, and the code stays theirs.

    _sharedCodeOn() {
        return this.allowNewValue && this.hasEanInputTarget && Boolean(this.sharedCodeTextsValue.notThis);
    }

    _isNamingNewPuzzle() {
        const value = this.puzzleTarget.tomselect?.getValue() ?? '';

        return value !== '' && !this.uuidRegex.test(value);
    }

    _clearSharedCode() {
        this._sharedCode = null;
        this._saySharedCode('');
        this.element.querySelectorAll('[data-shared-code]').forEach((panel) => panel.remove());
    }

    _sharedPanel(anchor, testid, where = 'afterend') {
        this.element.querySelectorAll('[data-shared-code]').forEach((panel) => panel.remove());
        const panel = document.createElement('div');
        panel.className = where === 'beforebegin' ? 'shared-code mb-2' : 'shared-code mt-2';
        panel.dataset.sharedCode = '';
        panel.dataset.testid = testid;
        panel.setAttribute('role', 'group');
        anchor.insertAdjacentElement(where, panel);

        return panel;
    }

    // A card asking which puzzle it is: the question, the puzzles (five, the rest behind one tap), the way out
    _sharedCard(panel, title, puzzles, onPick, wayOut) {
        panel.classList.add('shared-code--question', 'mb-3');
        panel.setAttribute('aria-label', title);
        panel.append(this._sharedLine(title, 'fw-semibold mb-2'));
        const list = document.createElement('div');
        list.className = 'shared-code__list';
        const add = (some) => some.forEach((puzzle) => list.append(this._sharedRow(puzzle, () => onPick(puzzle))));
        // Puzzles of a known box are drawn as that box, what is in none of them as rows
        const boxes = this._foundByCode?.boxes ?? [];
        const boxed = new Set(boxes.flatMap((box) => [...box.puzzles, ...box.wholes]).map((tile) => tile.id));
        const rows = puzzles.filter((puzzle) => !boxed.has(puzzle.id));
        boxes.forEach((box) => panel.append(this._sharedBox(box, puzzles, onPick)));
        add(rows.slice(0, SHARED_CODE_ROWS));
        if (rows.length > 0) {
            panel.append(list);
        }
        if (rows.length > SHARED_CODE_ROWS) {
            const more = this._sharedButton('showAll', 'link-button shared-code__link', () => {
                add(rows.slice(SHARED_CODE_ROWS));
                more.remove();
                list.children[SHARED_CODE_ROWS].focus();
            });
            more.textContent = this._sharedText('showAll', { count: puzzles.length });
            panel.append(more);
        }
        // Its own look and an icon: a white box with a line read as one more puzzle
        if (this._sharedCode.naming) {
            wayOut.prepend(ownIcon('plus', 'me-1'));
        } else if (this.hasSearchIconTarget) {
            wayOut.prepend(this.searchIconTarget.content.cloneNode(true));
        }
        panel.append(wayOut);
        this._saySharedCode(title);
        panel.scrollIntoView?.({ behavior: scrollBehavior(), block: 'nearest' });
    }

    // A box with its puzzles: pictures to tap, an advent calendar as numbers with the next unsolved one marked. What the
    // player solved shows their time and stays tappable - people solve a puzzle again
    _sharedBox(box, puzzles, onPick) {
        const byId = new Map(puzzles.map((puzzle) => [puzzle.id, puzzle]));
        const element = (tag, className, text = null) => {
            const node = document.createElement(tag);
            node.className = className;
            if (text !== null) {
                node.textContent = text;
            }

            return node;
        };
        const icon = (name, className = '') => {
            const node = element('i', `bi bi-${name} ${className}`.trim());
            node.setAttribute('aria-hidden', 'true');

            return node;
        };
        const said = (tile) => [tile.label, tile.name, tile.solved ? this._sharedText('solved') : null, tile.time].filter(Boolean).join(', ');
        const button = (tile, className) => {
            const node = element('button', className);
            node.type = 'button';
            node.dataset.puzzleId = tile.id;
            node.addEventListener('click', () => onPick(byId.get(tile.id)));

            return node;
        };
        const here = box.puzzles.filter((tile) => byId.has(tile.id));
        const next = here.some((tile) => tile.solved) ? here.find((tile) => !tile.solved) : null;

        const group = element('div', 'shared-box');
        const head = element('div', 'shared-box__head');
        head.append(ownIcon('several'), element('span', 'shared-box__title', box.name), element('span', 'shared-box__count', box.count));
        const tiles = element('div', box.pictures ? 'shared-box__pictures' : 'puzzle-box-puzzles puzzle-box-numbers');

        here.forEach((tile) => {
            if (!box.pictures) {
                const day = button(tile, `puzzle-box-tile${tile.solved ? ' is-solved' : ''}${tile === next ? ' is-next' : ''}`);
                day.setAttribute('aria-label', said(tile));
                day.append(element('span', '', tile.number));
                if (tile.solved) {
                    day.append(icon('check', 'puzzle-box-solved'));
                }
                tiles.append(day);

                return;
            }

            const card = button(tile, 'shared-box__puzzle');
            const picture = element('span', 'shared-box__picture');
            if (tile.image) {
                picture.style.backgroundImage = `url("${tile.image.replace(/["\\]/g, encodeURIComponent)}")`;
            } else {
                picture.append(icon('puzzle'));
            }
            card.append(picture, element('span', 'shared-box__name', tile.name));
            if (tile.solved) {
                const solved = element('span', 'shared-box__solved', tile.time ?? this._sharedText('solved'));
                solved.prepend(icon('check', 'puzzle-box-solved'));
                card.append(solved);
            }
            tiles.append(card);
        });

        group.append(head, tiles);
        box.wholes.filter((tile) => byId.has(tile.id)).forEach((tile) => {
            const whole = button(tile, 'puzzle-box-whole w-100 border-0 text-start');
            whole.append(icon('grid-3x3-gap'), element('span', '', this._sharedText('wholeAsOne')));
            if (tile.solved) {
                whole.append(icon('check', 'puzzle-box-solved'));
            }
            whole.setAttribute('aria-label', [this._sharedText('wholeAsOne'), said(tile)].join(', '));
            group.append(whole);
        });

        return group;
    }

    // One line for a new puzzle, only when something points to a box: its barcode is on others already, its name says
    // "2 of 4", or the player came from "Add the next puzzle". Hidden = disabled, so it is never sent unseen
    offerSameBox() {
        if (!this.hasSameBoxTarget) {
            return;
        }

        const input = this.sameBoxTarget.querySelector('input[type="checkbox"]');
        const code = this.hasEanInputTarget ? bareCode(this.eanInputTarget.value) : '';
        const scanned = this._foundByCode !== null && bareCode(this._foundByCode.ean) === code;
        const found = scanned ? this._foundByCode : (this._foundByField.get(code) ?? null);
        // "Add the next puzzle" or a refused save: the line came with the page and says what it says
        const given = this.sameBoxTarget.dataset.given === '1';
        const sameCode = found !== null && found.puzzles.length > 0 && !found.separate;
        const named = SEVERAL_IN_A_BOX.test(this.puzzleTarget.value);
        const shown = this._isNamingNewPuzzle() && (given || sameCode || named);

        this.sameBoxTarget.classList.toggle('d-none', !shown);
        input.disabled = !shown;

        if (!given && sameCode && found.boxes.length === 1) {
            this.sameBoxLabelTarget.textContent = this._sharedText('inBox', { box: found.boxes[0].name });
        } else if (!given && sameCode && found.puzzles.length === 1) {
            this.sameBoxLabelTarget.textContent = this._sharedText('withPuzzle', { puzzle: found.puzzles[0].name });
        } else if (!given) {
            this.sameBoxLabelTarget.textContent = this._sharedText('withOthers');
        }
    }

    codeTyped() {
        clearTimeout(this._fieldLookupTimer);
        this._fieldLookupTimer = setTimeout(() => this._lookUpCodeField(), TYPED_CODE_PAUSE_MS);
    }

    codeLeft() {
        this._lookUpCodeField();
    }

    // A barcode typed straight into "EAN code" of a new puzzle: when others have it, the line about the box shows - and
    // nothing else ever happens. What was typed stays, no puzzle is offered, a lookup that fails says nothing and is not
    // tried again. `quiet`: it is no missed scan (docs/features/barcode-scanner/scan-misses.md)
    async _lookUpCodeField() {
        clearTimeout(this._fieldLookupTimer);

        if (!this.hasSameBoxTarget || this.sameBoxTarget.dataset.given === '1' || !this.hasEanInputTarget || !this.hasEanSearchUrlValue || !this._isNamingNewPuzzle()) {
            return;
        }

        const { digits, state } = checkTypedBarcode(this.eanInputTarget.value);
        const code = bareCode(digits);

        if (state !== 'complete' || this._foundByField.has(code) || (this._foundByCode !== null && bareCode(this._foundByCode.ean) === code)) {
            return;
        }

        this._foundByField.set(code, null);
        const url = this.eanSearchUrlValue.replace('__EAN__', encodeURIComponent(digits));
        const abort = this._fieldLookupAbort = new AbortController();

        try {
            const data = await this._lookUpEan(`${url}${url.includes('?') ? '&' : '?'}quiet=1`, abort);

            if (!abort.signal.aborted) {
                this._foundByField.set(code, { ean: digits, puzzles: data.puzzles, boxes: data.boxes ?? [], separate: data.separateBoxes === true });
                this.offerSameBox();
            }
        } catch {
            // Without an answer the form is as it was
        }
    }

    // The always-present polite region: one filled only later is what a screen reader announces
    _saySharedCode(text) {
        if (this.hasSharedStatusTarget) {
            this.sharedStatusTarget.textContent = text;
        }
    }

    _sharedText(key, values = {}) {
        return Object.entries(values).reduce((text, [name, value]) => text.replace(`%${name}%`, () => String(value)), this.sharedCodeTextsValue[key] ?? '');
    }

    _sharedButton(key, className, onClick, values = {}) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = className;
        button.dataset.testid = `shared-code-${key}`;
        button.textContent = this._sharedText(key, values);
        button.addEventListener('click', onClick);

        return button;
    }

    _sharedLine(text, className) {
        const line = document.createElement('div');
        line.className = className;
        line.textContent = text;

        return line;
    }

    // `option.text` is the picker's own row: HTML escaped where the server builds it (PuzzleChoicesBuilder)
    _sharedRow(puzzle, onClick) {
        const row = document.createElement('button');
        row.type = 'button';
        row.className = 'shared-code__row';
        row.dataset.puzzleId = puzzle.id;
        const what = document.createElement('span');
        what.className = 'shared-code__puzzle';
        what.innerHTML = puzzle.option.text;

        // Two brands can share a code too
        if (this._sharedCode.puzzles.some((other) => other.brandId !== puzzle.brandId)) {
            const brand = document.createElement('span');
            brand.className = 'shared-code__brand';
            brand.textContent = puzzle.brandName ?? '';
            what.prepend(brand);
        }

        const action = document.createElement('span');
        action.className = 'shared-code__action';
        action.textContent = this._text('thisOne');
        row.append(what, action);
        row.addEventListener('click', onClick);

        return row;
    }

    // State 1 - one puzzle found and chosen: a quiet way out under it
    _offerOtherPuzzle(ean, puzzles, chosen = puzzles[0]) {
        if (!this._sharedCodeOn() || this.puzzleTarget.value !== chosen.id) {
            return;
        }

        this._sharedCode = { ean, puzzles, chosen: chosen.id };
        const panel = this._sharedPanel(this.puzzleTarget.tomselect.wrapper, 'shared-code-found');
        panel.classList.add('shared-code--found');
        panel.append(this._sharedButton('notThis', 'link-button shared-code__link', () => this._rejectFound()));
    }

    // State 2 - several puzzles carry the code: which one is it, or none of them
    _chooseFromSharedCode(ean, puzzles) {
        const puzzleTom = this.puzzleTarget.tomselect;
        // A puzzle chosen before this scan must not be saved under an open question
        puzzleTom.clear();
        this._sharedCode = { ean, puzzles, chosen: null };
        this._sharedCard(
            // Right at the scan button, before the pickers: they are empty until one is tapped. After the whole notice the
            // message stands in, never into it
            this._sharedPanel(this.scannerMessageTarget.closest('.notice-by-script') ?? this.scannerMessageTarget, 'shared-code-several'),
            this._foundByCode?.boxes.length === 1 && this._foundByCode.boxes[0].puzzles.length + this._foundByCode.boxes[0].wholes.length === puzzles.length
                ? this._sharedText('whichOfBox')
                : this._sharedText('several', { count: puzzles.length }),
            puzzles,
            (puzzle) => this._takeFound(puzzle),
            this._sharedButton('none', 'btn shared-code__button', () => this._rejectFound()),
        );
    }

    // State 3 - the player is adding a new puzzle: the code goes to its field, the name stays; the found puzzle is offered
    _keepNewPuzzleWithCode(ean, puzzles) {
        const typed = this.puzzleTarget.tomselect.getValue();
        // Its open list would lie over the question
        this.puzzleTarget.tomselect.blur();
        this._sharedCode = { ean, puzzles, chosen: typed, naming: true };
        this._fillCode(ean);
        const anchor = this.eanInputTarget.closest('.input-group') ?? this.eanInputTarget;
        const panel = this._sharedPanel(anchor, 'shared-code-new-puzzle');
        this._sharedCard(
            panel,
            this._sharedText(puzzles.length === 1 ? 'alsoOn' : 'alsoOnSeveral'),
            puzzles,
            (puzzle) => this._takeFound(puzzle, { ean, puzzles, typed }),
            this._sharedButton('keepMine', 'btn shared-code__button', () => {
                this._showCodeKept(anchor);
                // The tapped button is gone; the code's field would open a phone's keyboard for nothing
                this.element.querySelector('[data-testid="shared-code-kept"]').focus({ preventScroll: true });
            }),
        );
    }

    _showCodeKept(anchor) {
        const panel = this._sharedPanel(anchor, 'shared-code-kept');
        panel.tabIndex = -1;
        panel.append(this._sharedLine(this._sharedText('kept'), 'small text-muted'));
        this._saySharedCode(this._sharedText('kept'));
    }

    // `back`: the new puzzle the player was typing - one tap brings its name back
    _takeFound(puzzle, back = null) {
        const { ean, puzzles } = this._sharedCode;
        this._clearSharedCode();
        // At once, as "Find the puzzle" does it - the brand's list (seconds on a slow phone) is not waited for
        this.pickFound({ detail: { option: { ...puzzle.option, brand: puzzle.brandId, brandName: puzzle.brandName ?? '' } } });

        if (back === null) {
            this._offerOtherPuzzle(ean, puzzles, puzzle);
        } else if (this.puzzleTarget.value === puzzle.id) {
            this._sharedCode = { ean, puzzles, chosen: puzzle.id };
            const panel = this._sharedPanel(this.puzzleTarget.tomselect.wrapper, 'shared-code-taken');
            panel.append(this._sharedButton('backTo', 'link-button shared-code__link', () => {
                this._clearSharedCode();
                const puzzleTom = this.puzzleTarget.tomselect;
                puzzleTom.addOption({ value: back.typed, text: escapeHtml(back.typed) });
                puzzleTom.setValue(back.typed);
                this._fillCode(ean);
                this._sharedCode = { ean, puzzles, chosen: back.typed, naming: true };
                this._showCodeKept(puzzleTom.wrapper);
            }, { puzzle: back.typed }));
        }
    }

    // "Not this one?" / the cross on the found puzzle / "None of these": the found one goes, brand and code stay, and the
    // puzzle picker opens for the name on the box
    _rejectFound() {
        const { ean, puzzles } = this._sharedCode;
        const brandTom = this.brandTarget.tomselect;
        const puzzleTom = this.puzzleTarget.tomselect;
        const brandIds = [...new Set(puzzles.map((puzzle) => puzzle.brandId))];

        this._sharedCode = { ean, puzzles, chosen: null, rejected: true };
        this._fillCode(ean);

        if (!brandTom.getValue() && brandIds.length === 1) {
            if (!brandTom.options[brandIds[0]]) {
                brandTom.addOption({ value: brandIds[0], text: escapeHtml(puzzles[0].brandName ?? ''), name: puzzles[0].brandName ?? '' });
            }
            brandTom.setValue(brandIds[0]);
        }

        puzzleTom.clear();
        this._fitListToSharedCode();

        this._askForName();
        // Still inside the tap, so a phone opens its keyboard
        (brandTom.getValue() ? puzzleTom : brandTom).focus();
    }

    // The brand's list can come after the answer: what was turned down does not return with it, what was chosen stays
    _fitListToSharedCode() {
        const puzzleTom = this.puzzleTarget.tomselect;
        this._sharedCode?.puzzles.forEach((puzzle) => {
            if (this._sharedCode.rejected) {
                puzzleTom.removeOption(puzzle.id, true);
            } else if (puzzle.id === this._sharedCode.chosen && !puzzleTom.options[puzzle.id]) {
                puzzleTom.addOption(puzzle.option);
            }
        });
    }

    _askForName() {
        const { puzzles } = this._sharedCode;
        const hasBrand = Boolean(this.brandTarget.value);
        // Above the field - the open list would cover it below
        const panel = this._sharedPanel((hasBrand ? this.puzzleTarget : this.brandTarget).tomselect.wrapper, 'shared-code-rejected', 'beforebegin');
        const text = this._sharedText(hasBrand ? 'searchName' : 'chooseBrand');
        panel.append(this._sharedLine(text, 'small text-muted'));
        this._saySharedCode(text);

        if (puzzles.length === 1) {
            panel.append(this._sharedButton('backTo', 'link-button shared-code__link', () => this._takeFound(puzzles[0]), { puzzle: puzzles[0].name }));
        }
    }

    _fillCode(ean) {
        this.eanInputTarget.value = ean;
        this.eanInputTarget.dispatchEvent(new Event('input', { bubbles: true }));
    }

    // The puzzle changed under the notice: it follows. Whatever happens, "the code is right, the puzzle is not" stays
    // possible: the code is kept for a new puzzle, or proposed for the existing one picked instead.
    // True when the player now types the name
    _sharedCodePuzzleChanged(value) {
        const shared = this._sharedCode;

        if (!shared || value === (shared.chosen ?? '')) {
            return false;
        }

        this._pendingLink = null;

        if (value === '') {
            if (this._brandChanging) {
                // Another brand empties the puzzle: the notice asks again, the player stays at the brand
                this._sharedCode = { ean: shared.ean, puzzles: shared.puzzles, chosen: null, rejected: true };
                this._fillCode(shared.ean);
            } else {
                // The cross says the same as "Not this one?"
                this._rejectFound();

                return true;
            }
        } else if (!this.uuidRegex.test(value)) {
            shared.chosen = value;

            if (!shared.naming) {
                this._fillCode(shared.ean);
                this._showCodeKept(this.puzzleTarget.tomselect.wrapper);
            }
        } else if (shared.puzzles.some((puzzle) => puzzle.id === value)) {
            this._clearSharedCode();
            this._offerOtherPuzzle(shared.ean, shared.puzzles, shared.puzzles.find((puzzle) => puzzle.id === value));
        } else {
            // An existing puzzle without this code: sent beside the save, a moderator decides (LinkEanToPuzzle)
            this._sharedCode = { ean: shared.ean, puzzles: shared.puzzles, chosen: value };
            this._pendingLink = { puzzleId: value, ean: shared.ean, alsoOnOtherPuzzles: true };
            this._sharedPanel(this.puzzleTarget.tomselect.wrapper, 'shared-code-proposed')
                .append(this._sharedLine(this._sharedText('proposed'), 'small text-muted'));
            this._saySharedCode(this._sharedText('proposed'));
        }

        return false;
    }

    // The form goes out with the picked suggestion still chosen: the scanned code goes on that puzzle, beside the save
    // (never instead of it - the answer is not even read)
    _linkSuggestedOnSubmit(event) {
        const pending = this._pendingLink;

        if (event.defaultPrevented || !pending || !this.hasSuggestionLinkUrlValue || this.puzzleTarget.value !== pending.puzzleId) {
            return;
        }

        this._pendingLink = null;

        fetch(this.suggestionLinkUrlValue.replace('__PUZZLE__', encodeURIComponent(pending.puzzleId)), {
            method: 'POST',
            keepalive: true,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-Token': this.suggestionLinkTokenValue,
            },
            body: JSON.stringify({ ean: pending.ean, ...(pending.alsoOnOtherPuzzles ? { alsoOnOtherPuzzles: true } : {}), ...(pending.proposeOnly ? { proposeOnly: true } : {}) }),
        }).catch(() => {});
    }

    // With a puzzle to suggest (ean given), the long "not found - search by name or add it" turns into one short line
    _missPanel(ean = null) {
        if (ean !== null && this._text('notFoundShort') !== '') {
            const first = this.scannerMessageTarget.firstChild;

            if (first && first.nodeType === Node.TEXT_NODE) {
                first.textContent = this._text('notFoundShort').replace('%ean%', ean);
            }
        }

        let panel = this.element.querySelector('[data-scan-suggestions]');

        if (!panel) {
            panel = document.createElement('div');
            panel.className = 'mt-1';
            panel.dataset.scanSuggestions = '';
            this.scannerMessageTarget.append(panel);
            this.scannerMessageTarget.classList.remove('d-none');
        }

        return panel;
    }

    _lookingUpLine(text = null) {
        const line = document.createElement('div');
        line.className = 'text-muted';
        line.dataset.testid = text === null ? 'scan-icecat-looking-up' : 'scan-lookup-looking-up';
        line.setAttribute('role', 'status');
        line.textContent = text ?? this._text('lookingUp');

        return line;
    }

    _closeScanner() {
        if (!this.hasScannerModalTarget) {
            return;
        }

        if (this._scannerOpening) {
            this._closeScannerWhenShown = true;
            return;
        }

        bootstrap.Modal.getInstance(this.scannerModalTarget)?.hide();
    }

    /**
     * The scanned code's lookup: the answer's JSON, or an error for no answer within EAN_LOOKUP_TIMEOUT_MS (headers and
     * body), an error status, or a body that is no lookup answer (a sign-in page, a proxy's error page)
     */
    async _lookUpEan(url, abort = this._eanLookupAbort = new AbortController()) {
        const timer = setTimeout(() => abort.abort(), EAN_LOOKUP_TIMEOUT_MS);

        try {
            const response = await fetch(url, { signal: abort.signal, headers: { Accept: 'application/json' } });
            if (!response.ok) {
                throw new Error(`EAN lookup answered ${response.status}`);
            }

            const data = await response.json();
            if (!data || !Array.isArray(data.puzzles) || !Array.isArray(data.brands)) {
                throw new Error('EAN lookup answered no lookup');
            }

            return data;
        } finally {
            clearTimeout(timer);
        }
    }

    // The scanner's message above the form. The notice around it follows whether it is shown
    _showScanStatus(text, busy = false) {
        if (!this.hasScannerMessageTarget) {
            return;
        }

        const box = this.scannerMessageTarget;
        box.textContent = '';
        if (busy) {
            box.append(this._lookingUpLine(text));
        } else {
            box.textContent = text;
        }
        box.classList.remove('d-none');
    }

    _hideScanStatus() {
        if (!this.hasScannerMessageTarget) {
            return;
        }

        const box = this.scannerMessageTarget;
        box.textContent = '';
        box.classList.add('d-none');
    }

    // No answer: the code stays in the message and one tap asks again - the camera is not needed for that
    _showEanLookupFailed(ean, typed = false) {
        if (!this.hasScannerMessageTarget) {
            return;
        }

        this._showScanStatus(this._text('eanLookupFailed').replace('%ean%', ean));

        const again = document.createElement('button');
        again.type = 'button';
        again.className = 'btn btn-outline-secondary d-block mt-2';
        again.dataset.testid = 'scan-lookup-try-again';
        again.textContent = this._text('tryAgain');
        again.addEventListener('click', () => this._searchPuzzleByEan(ean, typed), { once: true });
        this.scannerMessageTarget.append(again);
    }

    _text(key) {
        return this.suggestionTextsValue?.[key] ?? '';
    }

    _piecesText(count) {
        return count ? this._text('pieces').replace('__COUNT__', String(count)) : '';
    }
}
