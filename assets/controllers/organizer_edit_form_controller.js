/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { visit } from '@hotwired/turbo';
import { openFoldedPartsOfInvalidFields } from '../invalid_field_opener.js';
import { LeaveGuard } from '../organizer_leave_guard.js';

// The bar names the first few of many changes
const MAX_NAMES = 4;

/**
 * A long organiser form that is read first and edited on demand (docs/features/organizer-pages.md "Saving"). One Save at a
 * time: changes inside one open panel are that panel's own (its Save and Cancel); changes anywhere else, or in several
 * places, bring the save bar, which names them.
 * - `is-dirty` on the form while something differs from what the page came with, `has-bar` while the bar is the one to save
 * - `cancel` puts the fields of its <details> panel back and closes it - as Escape does in a panel nothing was changed in
 * - `move` (param `step` -1 / 1) moves a [data-organizer-edit-form-item] among its siblings and rewrites their order fields
 *   ([data-organizer-edit-form-position]), numbers ([data-organizer-edit-form-number]) and the placeholders that hold one
 *   ([data-organizer-edit-form-numbered]: the text with %n%, or %letter% for A, B, C …)
 * - `undo` puts everything back; after a refused save (`refused`: the typed values came with the page) it loads what is saved
 *   (from `page`, where the form's own address only takes a save)
 * - `carry` on a link of a panel whose `return` address leads back to it: what was typed in the panel's fields with
 *   `data-organizer-edit-form-carry="name"` goes along as that query parameter of the way back (the page fills them in), and
 *   with nothing else unsaved nobody is asked
 * - `restored` (organizer-edit-form:restored) is told after Cancel and Undo have put fields back, which fires no `change`
 * - fields inside [data-organizer-edit-form-ignore] are no change (a tick that only selects rows for a button)
 * - a button elsewhere on the page that acts on what is saved wears `data-organizer-waits-for="<form id>"`: disabled while
 *   something is unsaved; [data-organizer-waits-hint="<form id>"] beside it says why
 * - leaving with something unsaved asks first (LeaveGuard); `other` = the question when another such form of the page is saved
 * - a field the browser refuses (a wrong number) opens the closed panels it stands in (invalid_field_opener.js)
 * An opened panel takes the focus, and its Cancel stands in for the "Close" of its summary (`is-ready`).
 * Without JavaScript every panel opens, every button submits and the bar is always there.
 */
export default class extends Controller {
    static targets = ['names'];
    static values = { refused: Boolean, page: String, leave: String, other: String, moved: String, order: String };

    connect() {
        // A date picker turns its input into a hidden one, whose value IS its default - remembered here
        this.initial = new Map();
        this.element.querySelectorAll('input[type="hidden"], input.date-picker').forEach(field => this.initial.set(field, field.value));
        this.order = this.items();
        this.refusedPanels = this.refusedValue ? this.panels().filter(panel => panel.open) : [];

        // A form of its own in the panel: its Cancel goes to the page with the saved values too
        if (this.refusedValue && this.pageValue) {
            this.refusedPanels.push(this.element.closest('details[data-organizer-edit-form-panel]'));
        }

        this.onInput = () => this.refresh();
        this.onToggle = event => this.opened(event.target);
        this.onKeydown = event => this.escape(event);
        this.element.addEventListener('input', this.onInput);
        this.element.addEventListener('change', this.onInput);
        this.element.addEventListener('toggle', this.onToggle, true);
        this.element.addEventListener('keydown', this.onKeydown);
        this.stopOpening = openFoldedPartsOfInvalidFields(this.element);
        this.element.classList.add('is-ready');
        this.guard = new LeaveGuard(this.element, () => this.isUnsaved(), this.leaveValue, window, this.otherValue);
        this.refresh();
    }

    disconnect() {
        this.element.removeEventListener('input', this.onInput);
        this.element.removeEventListener('change', this.onInput);
        this.element.removeEventListener('toggle', this.onToggle, true);
        this.element.removeEventListener('keydown', this.onKeydown);
        this.stopOpening();
        this.guard.stop();
        document.documentElement.style.removeProperty('--mng-bar-height');
    }

    // Only a panel the reader has just opened - not one the page came with
    opened(panel) {
        const summary = panel.firstElementChild;

        if (panel.open && panel.matches('[data-organizer-edit-form-panel]') && document.activeElement === summary) {
            summary.nextElementSibling.tabIndex = -1;
            summary.nextElementSibling.focus({ preventScroll: true });
        }

        this.refresh();
    }

    escape(event) {
        const panel = event.key === 'Escape' && !event.defaultPrevented ? event.target.closest('details[data-organizer-edit-form-panel][open]') : null;

        // Escape closes an open calendar first
        if (panel && !document.querySelector('.flatpickr-calendar.open') && !this.isChanged(panel)) {
            this.close(panel);
        }
    }

    cancel(event) {
        const panel = event.currentTarget.closest('details');

        // What was typed came with the page: only the server knows the saved values
        if (this.refusedPanels.includes(panel)) {
            this.reload(panel);

            return;
        }

        this.close(panel);
    }

    close(panel) {
        // A form of its own in the panel: what was moved in it goes back too
        if (panel.contains(this.element) && this.order.length > 0) {
            this.order.forEach(item => item.parentElement.append(item));
        }

        panel.querySelectorAll('input, select, textarea').forEach(field => this.reset(field));
        panel.open = false;

        if (panel.contains(this.element)) {
            this.renumber(false);
        }

        panel.querySelector('summary')?.focus({ preventScroll: true });
        this.refresh();
        this.dispatch('restored');
    }

    undo() {
        if (this.refusedValue) {
            this.reload(this.refusedPanels[0]);

            return;
        }

        const first = this.changedItems()[0];

        this.order.forEach(item => item.parentElement.append(item));
        const reset = this.fields().filter(field => this.changed(field));
        reset.forEach(field => this.reset(field));
        // What hangs on a field follows it back: a part shown for a choice, a picker that draws its own box
        reset.forEach(field => { field.tomselect?.sync(); field.dispatchEvent(new Event('change', { bubbles: true })); });
        this.panels().forEach(panel => { panel.open = false; });
        this.renumber(false);
        this.refresh();
        this.dispatch('restored');
        this.focusItem(first);
    }

    // Back to the row the refused panel belongs to (organizer_landing_controller.js takes an address's "#id")
    reload(panel) {
        const url = new URL(this.pageValue || this.element.action, window.location.href);
        url.hash = panel?.parentElement.closest('li[id], section[id], [data-organizer-edit-form-item][id]')?.id ?? '';
        this.guard.leaving = true;
        visit(url, { action: 'replace' });
    }

    carry({ currentTarget: link }) {
        const panel = link.closest('details[data-organizer-edit-form-panel]');
        const carried = [...panel.querySelectorAll('[data-organizer-edit-form-carry]')];
        const url = new URL(link.href);
        const back = new URL(url.searchParams.get('return'), window.location.origin);

        carried.forEach(field => back.searchParams.delete(field.dataset.organizerEditFormCarry));
        carried.filter(field => field.value !== '' && (field.type !== 'checkbox' || field.checked))
            .forEach(field => back.searchParams.append(field.dataset.organizerEditFormCarry, field.value));
        url.searchParams.set('return', back.pathname + back.search);
        link.href = url.href;
        this.guard.carries(!this.refusedValue && this.changes().every(({ field }) => carried.includes(field)) ? link.href : null);
    }

    move({ currentTarget, params }) {
        const item = currentTarget.closest('[data-organizer-edit-form-item]');
        const items = this.siblings(item);
        const other = items[items.indexOf(item) + params.step];

        if (!other) {
            return;
        }

        const top = currentTarget.getBoundingClientRect().top;

        params.step < 0 ? other.before(item) : other.after(item);
        this.renumber(true);
        this.refresh();

        // At the end of the way the pressed button rests: the other one takes the focus
        (currentTarget.disabled ? [...item.querySelectorAll('[data-organizer-edit-form-step-param]')].find(button => !button.disabled) : currentTarget)?.focus({ preventScroll: true });

        const told = item.querySelector('[data-organizer-edit-form-moved]');

        if (told) {
            told.textContent = this.movedValue.replace('%n%', this.siblings(item).indexOf(item) + 1);
        }

        // The pressed button stays under the finger
        window.scrollBy({ top: currentTarget.getBoundingClientRect().top - top, behavior: 'instant' });
    }

    renumber(write) {
        this.items().forEach((item, index) => {
            item.querySelectorAll('[data-organizer-edit-form-number]').forEach(number => { number.textContent = index + 1; });
            // The letter of a place as RoundPuzzleLabel::default() gives it: A to Z, then the number
            const letter = index < 26 ? String.fromCharCode(65 + index) : index + 1;
            item.querySelectorAll('[data-organizer-edit-form-numbered]').forEach(field => { field.placeholder = field.dataset.organizerEditFormNumbered.replace('%n%', index + 1).replace('%letter%', letter); });

            if (write) {
                item.querySelectorAll('[data-organizer-edit-form-position]').forEach(field => { field.value = index + 1; });
            } else {
                item.querySelector('[data-organizer-edit-form-moved]')?.replaceChildren();
            }
        });
    }

    refresh() {
        this.items().forEach(item => {
            const items = this.siblings(item);

            item.querySelectorAll('[data-organizer-edit-form-step-param]').forEach(button => {
                button.disabled = items[items.indexOf(item) + Number(button.dataset.organizerEditFormStepParam)] === undefined;
            });
        });

        const changes = this.changes();
        const places = new Set(changes.map(change => change.panel ?? change.field));
        const [only] = changes;
        // A refused save counts the panels it came back with
        this.refusedPanels.forEach(panel => places.add(panel));
        const panel = places.size === 1 ? [...places][0] : null;
        const own = panel !== null && panel.tagName === 'DETAILS' && panel.open && (only === undefined || only.panel === panel);

        const bar = this.element.querySelector('.mng-savebar');

        this.element.classList.toggle('is-dirty', this.isUnsaved());
        // Without a bar in the form its own Save stays, there is no other one
        this.element.classList.toggle('has-bar', bar !== null && this.isUnsaved() && !own);

        if (this.hasNamesTarget) {
            const names = [...new Set([...changes, ...this.refusedPanels.map(refused => ({ panel: refused }))].map(change => this.nameOf(change)).filter(name => name !== ''))];
            this.namesTarget.textContent = names.length > 0 ? `: ${names.slice(0, MAX_NAMES).join(', ')}${names.length > MAX_NAMES ? ` +${names.length - MAX_NAMES}` : ''}` : '';
        }

        // Never `element.id`: a field named "id" would answer for it
        const id = this.element.getAttribute('id');

        if (id) {
            document.querySelectorAll(`[data-organizer-waits-for="${id}"]`).forEach(button => { button.disabled = this.isUnsaved(); });
            document.querySelectorAll(`[data-organizer-waits-hint="${id}"]`).forEach(hint => { hint.hidden = !this.isUnsaved(); });
        }

        // What sticks to the bottom of a list stands above the bar, not on it (_organizer.scss)
        document.documentElement.style.setProperty('--mng-bar-height', `${this.element.classList.contains('has-bar') ? bar.offsetHeight : 0}px`);

        this.guard.remember();
    }

    isUnsaved() {
        return this.refusedValue || this.changes().length > 0;
    }

    /** Every changed field with the panel it stands in - the order of the items is a change of its own, of each moved one */
    changes() {
        return this.fields().filter(field => this.changed(field)).map(field => ({
            field,
            panel: field.matches('[data-organizer-edit-form-position]') ? null : field.closest('details[data-organizer-edit-form-panel]'),
        }));
    }

    changedItems() {
        return this.changes().map(({ field }) => field.closest('[data-organizer-edit-form-item]')).filter(item => item !== null);
    }

    nameOf({ field, panel }) {
        // One move shifts its neighbours too: "New order of the weeks"
        if (this.orderValue !== '' && field?.matches('[data-organizer-edit-form-position]')) {
            return this.orderValue;
        }

        const item = (panel ?? field).closest('[data-organizer-edit-form-item]');

        return (item?.querySelector('[data-organizer-edit-form-title]')?.textContent ?? panel?.dataset.organizerEditFormName ?? '').trim();
    }

    isChanged(panel) {
        return this.refusedPanels.includes(panel) || [...panel.querySelectorAll('input, select, textarea')].some(field => field.name !== '' && this.changed(field));
    }

    focusItem(item) {
        item?.querySelector('[data-organizer-edit-form-panel] > summary')?.focus({ preventScroll: true });
    }

    items() {
        return [...this.element.querySelectorAll('[data-organizer-edit-form-item]')];
    }

    siblings(item) {
        return this.items().filter(other => other.parentElement === item.parentElement);
    }

    panels() {
        return [...this.element.querySelectorAll('details[data-organizer-edit-form-panel]')];
    }

    fields() {
        return [...this.element.elements].filter(field => field.name !== '' && field.type !== 'submit' && field.type !== 'button' && field.tagName !== 'FIELDSET' && !field.closest('[data-organizer-edit-form-ignore]'));
    }

    changed(field) {
        if (field.type === 'checkbox' || field.type === 'radio') {
            return field.checked !== field.defaultChecked;
        }

        if (field.tagName === 'SELECT') {
            const options = [...field.options];

            return options.some(option => option.defaultSelected)
                ? options.some(option => option.selected !== option.defaultSelected)
                : field.selectedIndex > 0;
        }

        return field.value !== (this.initial.get(field) ?? field.defaultValue);
    }

    reset(field) {
        if (!this.changed(field)) {
            return;
        }

        if (field.type === 'checkbox' || field.type === 'radio') {
            field.checked = field.defaultChecked;
        } else if (field.tagName === 'SELECT') {
            const index = [...field.options].findIndex(option => option.defaultSelected);
            field.selectedIndex = Math.max(index, 0);
        } else if (field._flatpickr) {
            field._flatpickr.setDate(this.initial.get(field) ?? '', false);
        } else {
            field.value = this.initial.get(field) ?? field.defaultValue;
        }
    }
}
