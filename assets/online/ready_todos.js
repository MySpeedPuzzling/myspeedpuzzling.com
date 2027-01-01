/**
 * "Four short things, one open at a time" (docs/features/online-competitions/venue-parts.md §2 "As built: four short
 * things"): the questions of Get ready and of the lobby's "Worth a look before the start" - "Can you hear us?", the photo
 * of the empty mat (optional) and "A time-lapse of your puzzle?" - and, in a round that shows cameras while people puzzle,
 * "May other puzzlers see your camera while you puzzle?". Their rows are server-rendered
 * (templates/compete/_todo_row.html.twig); this decides which of them a screen has, which one is open, and what a tap does.
 *
 * - **Nothing here holds "I'm ready"**: that is the camera's and the clock's (compete_flow.js readiness()).
 * - **One open at a time**: the first one without an answer, or the one the person tapped; an answer folds it into one line
 *   ("You can hear us · Play again") and the next one opens.
 * - **The answers**: "I hear it" is the round's progress of this device (like the mat's photo), the time-lapse is
 *   timelapse_consent.js, who sees the camera is calls_consent.js.
 *
 * No DOM at import (tests/online-ready-todos-harness.mjs).
 */

import { paintHearingHelp } from './sound_check.js';

export const QUESTIONS = Object.freeze(['calls', 'sound', 'emptyMat', 'timelapse']);

/**
 * Which rows a screen has.
 *
 * | round | Get ready | lobby |
 * |---|---|---|
 * | camera, with "I'm ready" | camera, sound, mat, time-lapse | sound |
 * | the same, noticing raised hands | camera, sound, mat (and its own hands test) | sound, time-lapse |
 * | camera, without the step | (no such screen) | all of them |
 * | simple timer, or the Done button of a pairing | - | sound |
 *
 * "May other puzzlers see your camera?" (`calls`) stands first wherever the camera's row is, in a round that asks it.
 *
 * The lobby shows only what has no answer yet: whoever went on without "I hear it" is asked there once more - nobody
 * else can find out that they hear nothing.
 *
 * @param {object} input
 * @param {string} input.screen
 * @param {boolean} input.camera      this device films (a round with a camera, not a pairing's Done button)
 * @param {boolean} input.asksReady   the round asks for "I'm ready"
 * @param {boolean} input.hearsHosts  live video is on and this device has the sound - else there is nobody to hear
 * @param {boolean} input.detection   the page notices raised hands: its test is a to-do of Get ready
 * @param {boolean} input.timelapse   the time-lapse is offered (timelapse_consent.js offered())
 * @param {boolean} [input.calls]    the round shows cameras while people puzzle (calls_consent.js offered())
 * @returns {{camera: boolean, calls: boolean, sound: boolean, emptyMat: boolean, timelapse: boolean}}
 */
export function todoPlan({ screen, camera, asksReady, hearsHosts, detection, timelapse, calls = false }) {
    const checklist = screen === 'checklist' && camera;
    const lobby = screen === 'waiting';
    const lobbySetup = lobby && camera && !asksReady;

    return {
        camera: checklist || lobbySetup,
        calls: calls && (checklist || lobbySetup),
        sound: hearsHosts && (checklist || lobby),
        emptyMat: checklist || lobbySetup,
        timelapse: camera && timelapse && ((checklist && !detection) || lobbySetup || (lobby && detection)),
    };
}

/**
 * The one open question: the tapped one (`chosen`), else the first without an answer. `chosen` '' = the person folded
 * the open one.
 *
 * @returns {string|null}
 */
export function openQuestion({ plan, answered, chosen }) {
    if (chosen === '') {
        return null;
    }

    if (plan[chosen] === true) {
        return chosen;
    }

    return QUESTIONS.find((name) => plan[name] === true && answered[name] !== true) ?? null;
}

const setHidden = (node, hidden) => {
    if (node !== null && node.hidden !== hidden) {
        node.hidden = hidden;
    }
};

export class ReadyTodos {
    /**
     * @param {object} options
     * @param {Element} options.root
     * @param {object} options.sound                       TestSound (sound_check.js)
     * @param {object} options.timelapse                   TimelapseConsent
     * @param {object} [options.calls]                     CallsConsent
     * @param {function(boolean)} options.saveHeard        "I hear it" / "I hear nothing"
     * @param {function(): boolean} options.takePhoto      the empty mat - false when the camera gave no picture
     * @param {function()} [options.changed]               draw again
     */
    constructor({ root, sound, timelapse, calls = null, saveHeard, takePhoto, changed = () => {}, help = undefined }) {
        this.sound = sound;
        this.timelapse = timelapse;
        this.calls = calls;
        this.saveHeard = saveHeard;
        this.takePhoto = takePhoto;
        this.changed = changed;
        this.screen = null;
        this.chosen = null;
        // 'intro' | 'playing' | 'question' | 'help'
        this.soundStep = 'intro';
        // Answered on this screen: their line stays in the lobby, which otherwise shows only what is open
        this.kept = new Set();
        this.focusNext = false;
        this.rows = [...root.querySelectorAll('[data-compete-todo]')].map((row) => ({
            row,
            name: row.dataset.competeTodo,
            open: row.querySelector('[data-todo-part="open"]'),
            body: row.querySelector('[data-todo-part="body"]'),
            done: [...row.querySelectorAll('[data-todo-done]')],
            again: row.querySelector('[data-todo-part="again"]'),
            steps: [...row.querySelectorAll('[data-sound-step]')],
            notes: [...row.querySelectorAll('[data-timelapse-note]')],
            photo: row.querySelector('[data-todo-act="photo"]'),
            problem: row.querySelector('[data-calls-note]'),
            problemFolded: row.querySelector('[data-calls-part="problem"]'),
            answers: [...row.querySelectorAll('[data-todo-act^="timelapse-"], [data-todo-act^="calls-"]')],
        }));
        this.onClick = (event) => this.click(event);

        for (const { row } of this.rows) {
            row.addEventListener('click', this.onClick);
        }

        paintHearingHelp(root, help);
    }

    close() {
        this.sound.stop();

        for (const { row } of this.rows) {
            row.removeEventListener('click', this.onClick);
        }
    }

    /**
     * On every render.
     *
     * @param {object} input
     * @param {string} input.screen        the screen shown
     * @param {object} input.plan          todoPlan()
     * @param {boolean|null} input.heard   "I hear it" / "I hear nothing" for this round, null: not answered
     * @param {boolean} input.emptyMat     the photo was taken
     * @param {boolean} input.mayPhoto     the camera is live and photos are allowed
     */
    update({ screen, plan, heard, emptyMat, mayPhoto }) {
        if (screen !== this.screen) {
            this.screen = screen;
            this.chosen = null;
            this.kept.clear();
            this.soundStep = 'intro';
            this.sound.stop();
        }

        // What was said: the folded row reads accordingly
        const said = { timelapse: this.timelapse.answer(), calls: this.calls?.answer() ?? null };
        const answered = { calls: said.calls !== null, sound: heard === true, emptyMat, timelapse: said.timelapse !== null };
        const open = openQuestion({ plan, answered, chosen: this.chosen });
        this.open = open;

        for (const parts of this.rows) {
            const { row, name } = parts;
            const isOpen = open === name;
            // The camera's level is the page's own check (compete_controller.js paintChecklist())
            const isDone = name === 'camera' ? row.dataset.level === 'ok' : answered[name] && !isOpen;
            // The lobby shows only what is open, and what was answered there just now
            setHidden(row, plan[name] !== true || (screen === 'waiting' && isDone && !this.kept.has(name)));

            if (name === 'camera') {
                continue;
            }

            const level = isDone ? 'ok' : 'info';

            if (row.dataset.level !== level) {
                row.dataset.level = level;
            }

            setHidden(parts.open, isDone);
            setHidden(parts.body, !isOpen);
            setHidden(parts.again, !isDone);

            if (parts.open.getAttribute('aria-expanded') !== String(isOpen)) {
                parts.open.setAttribute('aria-expanded', String(isOpen));
            }

            for (const line of parts.done) {
                setHidden(line, !isDone || (line.dataset.todoDone !== '' && line.dataset.todoDone !== said[name])
                    || (line.dataset.callsShow !== undefined && this.calls?.mayShow() === false));
            }

            for (const step of parts.steps) {
                setHidden(step, step.dataset.soundStep !== this.soundStep);
            }

            for (const note of parts.notes) {
                setHidden(note, note.dataset.timelapseNote !== this.timelapse.problem);
            }

            setHidden(parts.problem, (this.calls?.problem ?? null) === null);
            setHidden(parts.problemFolded, !isDone || (this.calls?.problem ?? null) === null);

            for (const button of parts.answers) {
                button.disabled = (name === 'calls' ? this.calls?.asking ?? null : this.timelapse.asking) !== null;
            }

            if (parts.photo !== null) {
                setHidden(parts.photo, !mayPhoto);
            }

            // A keyboard and a screen reader stay in the row they work in, also when what they tapped is gone
            if (this.focusNext === name) {
                this.focusNext = false;
                this.focus(parts, isOpen);
            }
        }
    }

    /** A row of this question stands on the screen now */
    shows(name) {
        return this.rows.some((parts) => parts.name === name && !parts.row.hidden);
    }

    // ---- internals

    focus(parts, isOpen) {
        const within = [...(isOpen ? parts.body : parts.row).querySelectorAll('button')].find((button) => button.closest('[hidden]') === null);

        try {
            (within ?? parts.open).focus({ preventScroll: true });
        } catch (e) {
            // Only where it shows
        }
    }

    click(event) {
        const button = event.target?.closest?.('[data-todo-act]');

        if (button === null || button === undefined || button.disabled) {
            return;
        }

        const name = event.currentTarget.dataset.competeTodo;

        switch (button.dataset.todoAct) {
            case 'open':
                this.chosen = this.open === name ? '' : name;
                this.leaveSound(name);
                break;
            case 'again':
                this.chosen = name;
                this.leaveSound(name);

                if (name === 'sound') {
                    this.play();
                }

                this.focusNext = name;
                break;
            case 'play':
                this.play();
                break;
            case 'heard':
                this.saveHeard(true);
                this.answeredHere('sound');
                break;
            case 'nothing':
                this.saveHeard(false);
                this.chosen = 'sound';
                this.soundStep = 'help';
                this.focusNext = 'sound';
                break;
            case 'photo':
                if (this.takePhoto() === true) {
                    this.answeredHere('emptyMat');
                }

                break;
            case 'timelapse-yes':
            case 'timelapse-no':
                this.answerAsked('timelapse', this.timelapse, button.dataset.todoAct === 'timelapse-yes');
                break;
            case 'calls-yes':
            case 'calls-no':
                this.answerAsked('calls', this.calls, button.dataset.todoAct === 'calls-yes');
                break;
            default:
                return;
        }

        this.changed();
    }

    /** Another question opened: the sound's own steps begin anew */
    leaveSound(name) {
        if (name !== 'sound' || this.chosen !== 'sound') {
            this.sound.stop();
            this.soundStep = 'intro';
        }
    }

    play() {
        this.chosen = 'sound';
        this.soundStep = 'playing';
        this.sound.play();
    }

    /** The test sound is over (TestSound `done`) */
    played() {
        if (this.soundStep === 'playing') {
            this.soundStep = 'question';
            this.focusNext = 'sound';
            this.changed();
        }
    }

    answeredHere(name) {
        this.kept.add(name);
        this.chosen = null;
        this.focusNext = name;

        if (name === 'sound') {
            this.soundStep = 'intro';
        }
    }

    async answerAsked(name, owner, yes) {
        // One tap on a folded row leaves it folded: while that does not reach the server, the row goes on saying what is so
        const isFolded = this.open !== name;

        if (!isFolded) {
            this.chosen = name;
        }

        const { chosen } = this;
        const answering = owner.ask(yes);
        this.changed();

        // Unless the person went on to another question meanwhile
        if (await answering && this.chosen === chosen) {
            this.answeredHere(name);

            if (isFolded) {
                this.chosen = chosen;
            }
        }

        this.changed();
    }
}
