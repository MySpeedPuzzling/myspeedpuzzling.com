/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * The list people choose from, as the organiser writes it (templates/registration_questions/_options.html.twig): "+ Add an
 * option", × and "Change the order", which swaps the × of every line for an arrow up and down until "Done". No dragging: arrows
 * work with a finger, a keyboard and in the apps alike. The server takes the lines in the order they stand here.
 */
export default class extends Controller {
    static targets = ['list', 'row', 'template', 'add', 'order', 'done', 'status', 'changed'];

    static values = {
        // The next free number for the name of a line's fields
        index: Number,
        max: Number,
        moved: String,
    };

    connect() {
        // A copy of the page may have been taken in the middle
        this.ordering(false);
        this.saved = this.lines();
        this.update();
    }

    add() {
        if (this.rowTargets.length >= this.maxValue) {
            return;
        }

        const holder = document.createElement('ul');
        holder.innerHTML = this.templateTarget.innerHTML.replaceAll('__name__', String(this.indexValue)).trim();
        this.indexValue += 1;

        const row = holder.firstElementChild;
        this.listTarget.append(row);
        this.input(row).focus();
        this.changed();
    }

    // Enter goes on to the next line, a new one after the last: it would send the form with half a list
    next(event) {
        if (event.isComposing) {
            return;
        }

        event.preventDefault();

        const row = this.rowOf(event);
        const next = row.nextElementSibling;

        if (next) {
            this.input(next).focus();
        } else if (this.input(row).value.trim() !== '') {
            this.add();
        }
    }

    remove(event) {
        const row = this.rowOf(event);
        const near = row.nextElementSibling ?? row.previousElementSibling;

        row.remove();
        (near?.querySelector('.own-option-remove') ?? this.addTarget).focus();
        this.changed();
    }

    move(event) {
        const row = this.rowOf(event);
        const by = event.params.by;
        const other = by < 0 ? row.previousElementSibling : row.nextElementSibling;

        if (other === null) {
            return;
        }

        const button = event.currentTarget;

        if (by < 0) {
            other.before(row);
        } else {
            other.after(row);
        }

        this.changed();
        // At the end of the list the arrow does nothing any more: the other one takes over
        (button.disabled ? row.querySelector('.own-option-move:not(:disabled)') : button).focus();

        this.statusTarget.textContent = this.movedValue
            .replace('%option%', this.input(row).value)
            .replace('%position%', String(this.rowTargets.indexOf(row) + 1))
            .replace('%count%', String(this.rowTargets.length));
    }

    order() {
        this.ordering(true);
        this.doneTarget.focus();
    }

    done() {
        this.ordering(false);
        this.orderTarget.focus();
    }

    ordering(on) {
        this.element.classList.toggle('is-ordering', on);
    }

    changed() {
        this.update();
        // A line moved or taken out changes no field of its own - organizer_edit_form_controller.js reads this one before it lets
        // anybody leave with something not saved
        this.changedTarget.value = this.lines() === this.saved ? '' : this.lines();
        this.listTarget.dispatchEvent(new Event('change', { bubbles: true }));
    }

    update() {
        const rows = this.rowTargets;

        rows.forEach((row, index) => {
            const [up, down] = row.querySelectorAll('.own-option-move');
            up.disabled = index === 0;
            down.disabled = index === rows.length - 1;
        });

        this.addTarget.hidden = rows.length >= this.maxValue;
        this.orderTarget.hidden = rows.length < 2;
    }

    lines() {
        return this.rowTargets.map(row => this.input(row).name).join(' ');
    }

    rowOf(event) {
        return event.currentTarget.closest('[data-option-list-target="row"]');
    }

    input(row) {
        return row.querySelector('input[type="text"]');
    }
}
