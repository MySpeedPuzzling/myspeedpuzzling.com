/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * The points editor of a league's settings (docs/features/leagues/moving-divisions.md Part 2): a points list (the points
 * for 1st, 2nd, 3rd … place) drawn as one box per place, a row per division - or one row while every division has the
 * same points - with "+ place" and a "Later places" select (short words; on phones a line per division under the boxes). The plain fields stay what the form sends: every box writes
 * the list back into its text field ("50, 47, 45") and the select ticks the later-places radio, then the field's own
 * `input` / `change` event bubbles, so the live "in words" line (league_rules_controller.js) and the unsaved-changes
 * guard see the change as if it was typed there. Without JavaScript the text fields and radios are the form.
 *
 * Desktop: rows = divisions, columns = places, as an organiser's spreadsheet. Phones (< 576 px, CSS only): places down,
 * divisions across - one grid in the DOM, its flow turned (`_organizer.scss`, `.mng-points`). Pasting a row copied from
 * a spreadsheet (tabs, spaces or commas) into a box fills the row from that box on; several lines fill the rows below.
 *
 * Markup (templates/league_manage/_rules_form.html.twig): the controller on the scoring family's fieldset; each strategy
 * with a points list a `block` target with `data-points-list` / `data-points-later` (its param names); the param rows
 * carry `data-rule-param` and `data-points-scope` (`same`, or a division id inside `[data-points-division]` with its
 * `data-points-label`); the switch "Same points for every division / Each division has its own" is
 * `[data-division-scoring-switch]`.
 */
export default class extends Controller {
    static targets = ['block'];

    static values = {
        place: String,
        later: String,
        add: String,
        paste: String,
        box: String,
        points: String,
        // Short words of the "Later places" choices for the editor's select ({zero: "0", last: "Last again"}) - the
        // radios' own labels are sentences that a phone's column cannot hold; the rules in words keep the sentence
        short: { type: Object, default: {} },
    };

    connect() {
        this.form = this.element.closest('form');
        this.redraw = () => this.draw();
        // A reset puts the plain fields back after its event - read them then
        this.reset = () => setTimeout(this.redraw);
        this.form?.addEventListener('organizer-edit-form:restored', this.redraw);
        this.form?.addEventListener('reset', this.reset);
        this.element.addEventListener('change', this.switched = (event) => {
            if (event.target.closest('[data-division-scoring-switch]')) {
                this.draw();
            }
        });
        this.draw();
    }

    disconnect() {
        this.form?.removeEventListener('organizer-edit-form:restored', this.redraw);
        this.form?.removeEventListener('reset', this.reset);
        this.element.removeEventListener('change', this.switched);
        // Not through the targets: once the controller attribute is gone they find nothing
        this.element.querySelectorAll('[data-points-editor]').forEach((editor) => editor.remove());
        this.element.querySelectorAll('[data-points-hidden]').forEach((row) => {
            row.hidden = false;
            delete row.dataset.pointsHidden;
        });
    }

    perDivision() {
        return this.element.querySelector('[data-division-scoring-switch] input[value="own"]')?.checked === true;
    }

    draw() {
        this.blockTargets.forEach((block) => this.drawBlock(block));
    }

    // The rows shown now: the league's, or one per division
    rowsOf(block) {
        const listName = block.dataset.pointsList;
        const laterName = block.dataset.pointsLater;
        const scopes = this.perDivision()
            ? [...block.querySelectorAll('[data-points-division]')].map((division) => ({ scope: division.dataset.pointsDivision, label: division.dataset.pointsLabel }))
            : [{ scope: 'same', label: this.pointsValue }];

        return scopes.map(({ scope, label }) => ({
            label,
            list: block.querySelector(`[data-rule-param="${listName}"][data-points-scope="${scope}"] input`),
            later: [...block.querySelectorAll(`[data-rule-param="${laterName}"][data-points-scope="${scope}"] input[type="radio"]`)],
        })).filter((row) => row.list !== null);
    }

    drawBlock(block) {
        block.querySelector('[data-points-editor]')?.remove();

        // The plain fields make way - their errors stay readable under the boxes
        block.querySelectorAll(`[data-rule-param="${block.dataset.pointsList}"], [data-rule-param="${block.dataset.pointsLater}"]`).forEach((row) => {
            row.hidden = true;
            row.dataset.pointsHidden = '';
        });

        const rows = this.rowsOf(block);

        if (rows.length === 0) {
            return;
        }

        const lists = rows.map((row) => parsePoints(row.list.value));
        // "+ place" asked for more columns than the lists fill yet (kept while the page lives)
        const places = Math.max(1, Number(block.dataset.pointsPlaces ?? 0), ...lists.map((list) => list.length));
        block.dataset.pointsPlaces = String(places);
        const editor = document.createElement('div');
        editor.dataset.pointsEditor = '';
        editor.className = 'mng-points-editor';

        const grid = document.createElement('div');
        grid.className = 'mng-points';
        grid.setAttribute('role', 'group');
        grid.style.setProperty('--places', String(places));
        grid.style.setProperty('--rows', String(rows.length));

        // The header line (desktop) / column (phones): Place, 1 … N, Later places
        grid.append(cell('mng-points-head', this.placeValue));

        for (let place = 1; place <= places; place++) {
            grid.append(cell('mng-points-head mng-points-place', String(place)));
        }

        grid.append(cell('mng-points-head mng-points-head--later', this.laterValue));

        rows.forEach((row, index) => {
            grid.append(cell('mng-points-label', row.label));

            for (let place = 1; place <= places; place++) {
                const box = document.createElement('input');
                box.type = 'text';
                box.inputMode = 'numeric';
                box.autocomplete = 'off';
                box.className = 'form-control form-control-sm mng-points-box';
                box.value = lists[index][place - 1] ?? '';
                box.dataset.row = String(index);
                box.dataset.place = String(place);
                box.setAttribute('aria-label', this.boxValue.replace('%division%', row.label).replace('%place%', String(place)));
                grid.append(box);
            }

            grid.append(this.laterSelect(row, index, block));
        });

        // Phones: a column per division is too narrow for a select - "Later places" goes under the boxes, a line per
        // division (the grid's own selects are hidden there by CSS; both stay in step through the radio)
        const laterList = document.createElement('div');
        laterList.className = 'mng-points-later-list';
        laterList.append(cell('mng-points-head', this.laterValue));
        rows.forEach((row, index) => {
            const item = document.createElement('label');
            item.className = 'mng-points-later-item';
            item.append(cell('mng-points-later-name', row.label), this.laterSelect(row, index, block));
            laterList.append(item);
        });

        const add = document.createElement('button');
        add.type = 'button';
        add.className = 'btn btn-sm btn-outline-secondary mng-points-add';
        add.textContent = this.addValue;
        add.addEventListener('click', () => {
            // An empty column more for every row - its box is where the next place goes
            block.dataset.pointsPlaces = String(places + 1);
            this.drawBlock(block);
            block.querySelector(`[data-points-editor] input[data-place="${places + 1}"]`)?.focus();
        });

        const help = document.createElement('p');
        help.className = 'mng-points-help form-text mb-0';
        help.textContent = this.pasteValue;

        editor.append(grid, laterList, add, help);

        // A refusal of a list said under the boxes (its own field is hidden)
        rows.forEach((row) => {
            row.list.closest('[data-rule-param]')?.querySelectorAll('.invalid-feedback').forEach((feedback) => {
                const error = document.createElement('div');
                error.className = 'invalid-feedback d-block';
                error.textContent = rows.length > 1 ? `${row.label}: ${feedback.textContent.trim()}` : feedback.textContent.trim();
                editor.append(error);
            });
        });

        grid.addEventListener('input', (event) => {
            if (event.target.matches('.mng-points-box')) {
                event.stopPropagation();
                this.write(block, Number(event.target.dataset.row));
            }
        });
        grid.addEventListener('change', (event) => {
            if (event.target.matches('.mng-points-box')) {
                event.stopPropagation();
            }
        });
        grid.addEventListener('paste', (event) => this.pasted(event, block));

        block.prepend(editor);
    }

    laterSelect(row, index, block) {
        const select = document.createElement('select');
        select.className = 'form-select form-select-sm mng-points-later';
        select.dataset.row = String(index);
        select.setAttribute('aria-label', `${row.label}: ${this.laterValue}`);

        row.later.forEach((radio) => {
            const option = document.createElement('option');
            option.value = radio.value;
            const label = radio.closest('.form-check')?.querySelector('label')?.textContent.trim() ?? radio.value;
            option.textContent = this.shortValue[radio.value] ?? label;
            option.title = label;
            option.selected = radio.checked;
            select.append(option);
        });

        select.addEventListener('change', (event) => {
            event.stopPropagation();
            const radio = row.later.find((candidate) => candidate.value === select.value);

            if (radio) {
                radio.checked = true;
                radio.dispatchEvent(new Event('change', { bubbles: true }));
            }

            // The row's other select (the phone line or the desktop column) shows the same choice
            block.querySelectorAll(`[data-points-editor] select[data-row="${index}"]`).forEach((other) => {
                other.value = select.value;
            });
        });

        return select;
    }

    // Every box of a row back into its text field, as a list "50, 47, 45" - the field's own input event follows
    write(block, index) {
        const row = this.rowsOf(block)[index];

        if (!row) {
            return;
        }

        const boxes = [...block.querySelectorAll(`[data-points-editor] input[data-row="${index}"]`)];
        row.list.value = listText(boxes.map((box) => box.value.trim()));
        row.list.dispatchEvent(new Event('input', { bubbles: true }));
        row.list.dispatchEvent(new Event('change', { bubbles: true }));
    }

    pasted(event, block) {
        const box = event.target;

        if (!box.matches?.('.mng-points-box')) {
            return;
        }

        const lines = pastedRows(event.clipboardData?.getData('text') ?? '');

        // One number is typed as usual
        if (lines.length === 0 || (lines.length === 1 && lines[0].length < 2)) {
            return;
        }

        event.preventDefault();
        const firstRow = Number(box.dataset.row);
        const firstPlace = Number(box.dataset.place);
        const rows = this.rowsOf(block);

        lines.forEach((values, offset) => {
            const row = rows[firstRow + offset];

            if (!row) {
                return;
            }

            const list = parsePoints(row.list.value);
            values.forEach((value, at) => {
                list[firstPlace - 1 + at] = value;
            });
            // Places before the pasted ones the list does not reach yet stay empty (a gap the server refuses)
            row.list.value = listText(Array.from(list, (value) => (value === undefined ? '' : String(value))));
        });

        const places = Math.max(...rows.map((row) => parsePoints(row.list.value).length));
        this.drawBlock(block);

        rows.forEach((row) => {
            row.list.dispatchEvent(new Event('input', { bubbles: true }));
        });
        rows[0]?.list.dispatchEvent(new Event('change', { bubbles: true }));
        block.querySelector(`[data-points-editor] input[data-row="${firstRow}"][data-place="${Math.min(places, firstPlace + lines[0].length - 1)}"]`)?.focus();
    }
}

function cell(className, text) {
    const element = document.createElement('span');
    element.className = className;
    element.textContent = text;

    return element;
}

/**
 * The numbers of a list as the form reads it (LeagueRulesFormType): commas or semicolons part the places - an empty piece
 * is a place left empty ("50, , 45"), kept so the later places never shift up - and spaces or tabs inside a piece part
 * them too; empty places at the end are dropped. Anything else stays as typed, so the server says what is wrong with it.
 */
export function parsePoints(text) {
    const items = [];

    String(text ?? '').trim().split(/[,;]/).forEach((piece) => {
        const words = piece.trim().split(/\s+/).filter((word) => word !== '');
        items.push(...(words.length === 0 ? [''] : words));
    });

    return withoutTrailingEmpty(items);
}

/**
 * A row of boxes as the text of its field: "50, 47, 45" - an empty box in the middle stays a gap ("50, , 45"), so a
 * save says which place has no points instead of moving the later ones up; empty boxes at the end are dropped.
 */
export function listText(values) {
    return withoutTrailingEmpty(values).join(', ');
}

function withoutTrailingEmpty(values) {
    const kept = [...values];

    while (kept.length > 0 && kept[kept.length - 1] === '') {
        kept.pop();
    }

    return kept;
}

/**
 * The rows of a paste from a spreadsheet: a line per row, its cells split by tabs, spaces, commas or semicolons; empty
 * lines left out.
 */
export function pastedRows(text) {
    return String(text ?? '')
        .split(/\r?\n/)
        .map((line) => parsePoints(line))
        .filter((values) => values.length > 0);
}
