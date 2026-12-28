// "Make my time-lapse" (docs/features/online-competitions/venue.md §5, venue-parts.md §2): the switch in the lobby's
// "Change my settings", where an answer given on Get ready can still be changed. The question itself is a to-do
// (ready_todos.js); the answer and its way to the server are one for both (timelapse_consent.js). The pictures are
// timelapse.js.

import { register } from './panels.js';

export default register({
    name: 'timelapse',
    screens: ['waiting'],
    element: null,
    context: null,
    input: null,
    note: null,

    mount(element, context) {
        this.element = element;
        this.context = context;
    },

    update() {
        const consent = this.context.timelapse?.() ?? null;

        if (consent === null || !consent.offered()) {
            this.clear();

            return;
        }

        if (this.input === null) {
            this.build();
        }

        this.input.disabled = consent.asking !== null;
        this.input.checked = consent.asking ?? consent.on();
        this.note.hidden = consent.problem === null;
        this.note.textContent = consent.problem === 'not_possible'
            ? this.context.t('timelapse_not_possible')
            : consent.problem === 'failed' ? this.context.t('timelapse_failed') : '';
    },

    unmount() {
        this.clear();
        this.element = null;
        this.context = null;
    },

    // ---- internals

    build() {
        const { t } = this.context;
        const box = document.createElement('div');
        box.className = 'form-check form-switch compete-timelapse';
        const input = document.createElement('input');
        input.type = 'checkbox';
        input.className = 'form-check-input';
        input.id = 'compete-timelapse-switch';
        input.setAttribute('role', 'switch');
        input.addEventListener('change', () => this.ask(input.checked));
        const label = document.createElement('label');
        label.className = 'form-check-label fw-semibold';
        label.htmlFor = input.id;
        label.textContent = t('timelapse_label');
        const help = document.createElement('div');
        help.className = 'form-text';
        help.textContent = t('timelapse_help');
        const note = document.createElement('div');
        note.className = 'form-text text-danger';
        note.setAttribute('role', 'status');
        note.hidden = true;
        box.append(input, label, help, note);
        this.element.append(box);
        this.input = input;
        this.note = note;
    },

    async ask(on) {
        const asking = this.context.timelapse().ask(on);
        this.update();
        await asking;

        // The page may have gone meanwhile
        if (this.input !== null) {
            this.update();
        }
    },

    clear() {
        if (this.element !== null) {
            this.element.replaceChildren();
        }

        this.input = null;
        this.note = null;
    },
});
