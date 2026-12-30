import { Controller } from '@hotwired/stimulus';

/*
 * "Who can see it?" of "Only a puzzle" (docs/features/data-import/unlisted-puzzles.md "Added by hand"): each answer has its own
 * form with its own fields, only the chosen one is shown and sent. What was typed so far goes along to the other one, and so does
 * the photo: the line under it says who will see it.
 */
export default class extends Controller {
    static targets = ['form'];

    // A reload can bring the chosen circle back: the form follows it, else a private puzzle would be sent for everybody
    connect() {
        this.show(this.element.querySelector('[name="who"]:checked')?.value);
    }

    choose(event) {
        this.show(event.target.value);
    }

    show(who) {
        const shown = this.formTargets.find((form) => !form.hidden);
        const chosen = this.formTargets.find((form) => form.dataset.who === who);

        if (!chosen || !shown || chosen === shown) {
            return;
        }

        shown.querySelectorAll('[data-carry]').forEach((field) => {
            const other = chosen.querySelector(`[data-carry="${field.dataset.carry}"]`);

            if (other && field.value !== '') {
                other.value = field.value;
            }
        });

        this.changePhotos(shown.querySelector('.file-drop-area'), chosen.querySelector('.file-drop-area'));

        this.formTargets.forEach((form) => {
            form.hidden = form !== chosen;
        });
    }

    // The two drop areas change places with all they hold (the file, its preview and tools, a photo kept from a refused form).
    // What belongs to the form stays in it: the field's name and the line about who sees the photo
    changePhotos(one, other) {
        const inputs = [one, other].map((area) => area.querySelector('.file-drop-input'));
        const hints = [one, other].map((area) => area.querySelector('.file-drop-hint'));

        ['id', 'name', 'class', 'required', 'aria-describedby', 'aria-required', 'aria-invalid'].forEach((name) => this.exchange(inputs, name));
        this.exchange(hints, 'id');
        [hints[0].textContent, hints[1].textContent] = [hints[1].textContent, hints[0].textContent];

        const place = document.createComment('');
        one.replaceWith(place);
        other.replaceWith(one);
        place.replaceWith(other);

        // A kept photo is sent as a token: the browser would stop the form over the empty file input
        [one, other].forEach((area, index) => {
            if (area.querySelector('[data-kept-photo-target="token"]')?.value) {
                inputs[index].required = false;
            }
        });
    }

    exchange([one, other], name) {
        const values = [one.getAttribute(name), other.getAttribute(name)];

        [[one, values[1]], [other, values[0]]].forEach(([element, value]) => {
            if (value === null) {
                element.removeAttribute(name);
            } else {
                element.setAttribute(name, value);
            }
        });
    }
}
