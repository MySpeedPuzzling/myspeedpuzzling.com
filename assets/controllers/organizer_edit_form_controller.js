/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

const SCROLL_KEY = 'organizer-edit-form-scroll';

/**
 * A long organiser form that is read first and edited on demand (docs/features/organizer-pages.md "Save bar").
 * - `is-dirty` on the form while something differs from what the page came with: the save bar says so and offers Undo
 * - `cancel` puts the fields of its <details> panel back and closes it
 * - `move` (param `step` -1 / 1) moves a [data-organizer-edit-form-item] among its siblings and rewrites their order fields
 *   ([data-organizer-edit-form-position]) and numbers ([data-organizer-edit-form-number])
 * - `keepPlace`: a saved page comes back where it was, the message shown as a toast as well
 * An opened panel takes the focus, and its Cancel stands in for the "Close" of its summary (`is-ready`).
 * Without JavaScript every panel opens, every button submits and the bar is always there.
 */
export default class extends Controller {
    static values = { dirty: Boolean, keepPlace: Boolean };

    connect() {
        // A date picker turns its input into a hidden one, whose value IS its default - remembered here
        this.initial = new Map();
        this.element.querySelectorAll('input[type="hidden"], input.date-picker').forEach(field => this.initial.set(field, field.value));
        this.order = this.items().map(item => [item, item.parentElement]);

        this.onInput = () => this.refresh();
        this.onSubmit = () => this.rememberPlace();
        this.onToggle = event => this.opened(event.target);
        this.element.addEventListener('input', this.onInput);
        this.element.addEventListener('change', this.onInput);
        this.element.addEventListener('submit', this.onSubmit);
        this.element.addEventListener('toggle', this.onToggle, true);
        this.element.classList.add('is-ready');
        this.refresh();

        if (this.keepPlaceValue) {
            this.onLoad = () => this.restorePlace();
            document.addEventListener('turbo:load', this.onLoad, { once: true });
        }
    }

    disconnect() {
        this.element.removeEventListener('input', this.onInput);
        this.element.removeEventListener('change', this.onInput);
        this.element.removeEventListener('submit', this.onSubmit);
        this.element.removeEventListener('toggle', this.onToggle, true);
        document.removeEventListener('turbo:load', this.onLoad);
        this.toast?.remove();
    }

    // Only a panel the reader has just opened - not one the page came with
    opened(panel) {
        const summary = panel.firstElementChild;

        if (panel.open && panel.matches('[data-organizer-edit-form-panel]') && document.activeElement === summary) {
            summary.nextElementSibling.tabIndex = -1;
            summary.nextElementSibling.focus({ preventScroll: true });
        }
    }

    cancel(event) {
        const panel = event.currentTarget.closest('details');

        panel.querySelectorAll('input, select, textarea').forEach(field => this.reset(field));
        panel.open = false;
        panel.querySelector('summary')?.focus({ preventScroll: true });
        this.refresh();
    }

    undo() {
        this.order.forEach(([item, parent]) => parent.append(item));
        this.fields().forEach(field => this.reset(field));
        this.element.querySelectorAll('details[data-organizer-edit-form-panel][open]').forEach(panel => { panel.open = false; });
        this.renumber(false);
        this.dirtyValue = false;
        this.refresh();
    }

    move({ currentTarget, params }) {
        const item = currentTarget.closest('[data-organizer-edit-form-item]');
        const items = this.items().filter(other => other.parentElement === item.parentElement);
        const other = items[items.indexOf(item) + params.step];

        if (!other) {
            return;
        }

        params.step < 0 ? other.before(item) : other.after(item);
        this.renumber(true);
        this.refresh();
        item.scrollIntoView({ block: 'nearest' });
        (item.querySelector('summary') ?? item).focus({ preventScroll: true });
    }

    renumber(write) {
        this.items().forEach((item, index) => {
            item.querySelectorAll('[data-organizer-edit-form-number]').forEach(number => { number.textContent = index + 1; });

            if (write) {
                item.querySelectorAll('[data-organizer-edit-form-position]').forEach(field => { field.value = index + 1; });
            }
        });
    }

    items() {
        return [...this.element.querySelectorAll('[data-organizer-edit-form-item]')];
    }

    fields() {
        return [...this.element.elements].filter(field => field.name !== '' && field.type !== 'submit' && field.type !== 'button');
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

    refresh() {
        this.element.classList.toggle('is-dirty', this.dirtyValue || this.fields().some(field => this.changed(field)));
    }

    rememberPlace() {
        if (this.keepPlaceValue) {
            sessionStorage.setItem(SCROLL_KEY, JSON.stringify({ path: location.pathname, y: window.scrollY, at: Date.now() }));
        }
    }

    restorePlace() {
        const stored = JSON.parse(sessionStorage.getItem(SCROLL_KEY) ?? 'null');
        sessionStorage.removeItem(SCROLL_KEY);
        const message = document.querySelector('.alert-success');

        // Only right after a save of this page that went through: an error is read where it stands, at the top
        if (!stored || stored.path !== location.pathname || Date.now() - stored.at > 15000 || !message || stored.y < 200) {
            return;
        }

        window.scrollTo({ top: stored.y, behavior: 'instant' });
        this.toast = document.createElement('div');
        this.toast.className = 'mng-toast';
        this.toast.setAttribute('role', 'status');
        this.toast.textContent = message.textContent.trim();
        document.body.append(this.toast);
        setTimeout(() => this.toast?.remove(), 4000);
    }
}
