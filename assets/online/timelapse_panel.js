// "Make my time-lapse" (docs/features/online-competitions/venue.md §5, venue-parts.md §2 "Get ready"): the person's own
// switch for the time-lapse pictures, apart from the evidence's consent - on the Get ready screen and in the lobby, only
// in a camera round (a simple-timer round never asks), never in an organiser's preview. Kept on the server
// (`POST …/timelapse`, the state's participant.timelapse); the pictures themselves are timelapse.js.

import { register } from './panels.js';
import { CAMERA_NONE, cameraModeOf } from './compete_flow.js';

export default register({
    name: 'timelapse',
    screens: ['checklist', 'waiting'],
    element: null,
    context: null,
    input: null,
    note: null,
    // The answer being waited for: what was asked (true / false), else null
    asking: null,
    shown: null,

    mount(element, context) {
        this.element = element;
        this.context = context;
    },

    update(state) {
        const applies = !this.context.preview && state?.participant !== undefined && state?.participant !== null && cameraModeOf(state) !== CAMERA_NONE;

        if (!applies) {
            this.clear();

            return;
        }

        if (this.input === null) {
            this.build();
        }

        if (this.asking === null) {
            this.show(state.participant.timelapse === true);
        }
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

    show(on) {
        this.shown = on;
        this.input.checked = on;
    },

    async ask(on) {
        this.asking = on;
        this.input.disabled = true;
        this.note.hidden = true;
        let answer = null;

        try {
            answer = await this.context.api.timelapse({ consent: on });
        } catch (e) {
            answer = null;
        }

        // The page went meanwhile
        if (this.input === null) {
            return;
        }

        this.asking = null;
        this.input.disabled = false;

        if (answer?.kind === 'ok' && typeof answer.data?.timelapse === 'boolean') {
            this.show(answer.data.timelapse);

            if (on && answer.data.timelapse === false) {
                // The media consent is withdrawn: no pictures of any kind
                this.say(this.context.t('timelapse_not_possible'));
            }

            // The capture reads the state - asked again at once, not at the next beat
            this.context.refresh?.();

            return;
        }

        this.show(this.shown === true);
        this.say(this.context.t('timelapse_failed'));
    },

    say(text) {
        this.note.textContent = text;
        this.note.hidden = false;
    },

    clear() {
        if (this.element !== null) {
            this.element.replaceChildren();
        }

        this.input = null;
        this.note = null;
        this.asking = null;
        this.shown = null;
    },
});
