/**
 * "May other puzzlers see your camera while you puzzle?" (docs/features/online-competitions/call-while-puzzling.md "Who is
 * shown") - the person's answer in a round that shows cameras while people puzzle. One owner for the question on Get ready
 * and in the lobby (ready_todos.js) and for the line with its one button afterwards (CallsLine), on every device of theirs.
 *
 * - **The server's word counts** (the people answer's `callsAnswered` and `callsShown`): another device, or for a pair the
 *   other one's phone, may have answered. Until it is read, what this device knew last, for the same `callsSinceMs`.
 * - **No answer is a no**, and so the line says. It is asked once, where one gets ready; never in the middle of a round.
 * - **Sent at once, not through the outbox**: "Only the hosts see your camera" is said only when the server has it. That also
 *   lets a second screen answer, which records nothing else.
 * - A yes that changes nothing (somebody of the pair or team withdrew): the line goes on saying who sees the camera, the button
 *   goes. Why, nobody is told.
 *
 * No DOM at import (tests/online-ready-todos-harness.mjs).
 */

import { buildEvent, cameraWatchers } from './compete_flow.js';
import { uuidv7 } from './event_outbox.js';
import { CONFIRM_AFTER_MS } from './people.js';

export const CALLS_PREFIX = 'msp-compete-calls:';
// Where the line stands when the question is not there. Done: seen as in every round, nothing to say
export const LINE_SCREENS = Object.freeze(['checklist', 'waiting', 'running', 'second_screen']);

export class CallsConsent {
    /**
     * @param {object} options
     * @param {object} options.api                     compete_api.js
     * @param {function(): object} options.people      the page's PeopleDirectory
     * @param {function(): object} options.stamp       clock_sync.js stamp()
     * @param {boolean} options.video                  the page has live video
     * @param {function()} options.changed             draw again
     */
    constructor({ api, storage = null, participantId, deviceId, video = true, preview = false, people, stamp, changed = () => {}, now = () => Date.now(), timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) } }) {
        Object.assign(this, { api, storage, deviceId, people, stamp, changed, now, timers });
        this.key = CALLS_PREFIX + participantId;
        this.possible = video && !preview;
        this.state = null;
        this.offPeople = null;
        this.confirmTimer = null;
        // What was asked and is waited for (true / false), else null
        this.asking = null;
        // The server has it, until an answer about the people read since then says what came of it: {yes, atMs, question}
        this.sent = null;
        // 'failed' after an answer that did not reach the server
        this.problem = null;
        // The question a yes of this page changed nothing for
        this.without = null;
    }

    /** The page's state, on every render */
    update(state) {
        this.state = state;

        if (this.offered()) {
            this.offPeople ??= this.people().onChange(() => this.changed());
        } else {
            this.close();

            return;
        }

        const read = this.people();

        if (this.sent !== null && (this.sent.question !== this.question() || (read.currentAsOfMs ?? 0) >= this.sent.atMs + CONFIRM_AFTER_MS)) {
            this.without = this.sent.yes && this.sent.question === this.question() && read.callsShown === false ? this.question() : null;
            this.sent = null;
        }

        const known = this.fromServer();

        if (known !== null && this.sent === null && known !== this.kept()) {
            this.keep(known);
        }
    }

    close() {
        this.timers.clear(this.confirmTimer);
        this.offPeople?.();
        this.offPeople = null;
    }

    /** Asked at all: the round shows cameras while people puzzle, and this person takes part in it */
    offered() {
        return this.possible && cameraWatchers(this.state) === 'always' && Boolean(this.state?.entry);
    }

    /** @returns {'yes'|'no'|null} whether others see them while they puzzle - null: not answered, so they do not */
    answer() {
        const said = this.sent?.yes ?? this.fromServer() ?? this.kept();

        if (said === null || said === '') {
            return null;
        }

        return said === true || said === 'yes' ? 'yes' : 'no';
    }

    /** Whoever said yes is seen on a second device: not in a round without the box picture, and not said before it is known */
    othersAreSeen() {
        const { callsAnswered = null, camerasAfterRound = false } = this.people();

        return callsAnswered !== null && !camerasAfterRound;
    }

    /** "Show it to other puzzlers" can do something */
    mayShow() {
        return this.without !== this.question();
    }

    /** @returns {Promise<boolean>} the server has it */
    async ask(yes) {
        if (this.asking !== null || !this.offered()) {
            return false;
        }

        const question = this.question();
        const at = this.stamp();
        const event = buildEvent('consent.given', at, {
            id: uuidv7(at.clientMs),
            roundId: this.state.round.id,
            data: { puzzlers: yes, since: this.state.round.settings.callsSinceMs },
        });
        this.problem = null;
        this.asking = yes;
        let answer = null;

        try {
            answer = await this.api.events({ deviceId: this.deviceId, events: [event] });
        } catch (e) {
            // Told below
        }

        this.asking = null;
        const acks = Array.isArray(answer?.data?.acks) ? answer.data.acks.map((id) => String(id).toLowerCase()) : [];

        if (answer?.kind !== 'ok' || !acks.includes(event.id.toLowerCase())) {
            this.problem = 'failed';

            return false;
        }

        this.sent = { yes, atMs: this.now(), question };
        this.without = null;
        this.keep(yes ? 'yes' : 'no');
        // The server's shared answer may be from before it for as long
        this.timers.clear(this.confirmTimer);
        this.confirmTimer = this.timers.set(() => this.people().changed(), CONFIRM_AFTER_MS);

        return true;
    }

    // ---- internals

    /** Which question: of this round, for this pair or team, since it was turned on */
    question() {
        const { round, team } = this.state ?? {};

        return `${round?.id}:${team?.id ?? ''}:${round?.settings?.callsSinceMs}`;
    }

    /** @returns {'yes'|'no'|''|null} '' not answered, null: not read yet */
    fromServer() {
        const { callsAnswered = null, callsShown = null } = this.people();

        if (callsAnswered === null) {
            return null;
        }

        return callsShown ? 'yes' : (callsAnswered ? 'no' : '');
    }

    kept() {
        try {
            const stored = JSON.parse(this.storage?.getItem?.(this.key) ?? 'null');

            return stored?.question === this.question() && ['yes', 'no', ''].includes(stored.answer) ? stored.answer : null;
        } catch (e) {
            return null;
        }
    }

    keep(answer) {
        try {
            this.storage?.setItem?.(this.key, JSON.stringify({ question: this.question(), answer }));
        } catch (e) {
            // A private window without storage: the server tells it again
        }
    }
}

const setHidden = (node, hidden) => {
    if (node !== null && node.hidden !== hidden) {
        node.hidden = hidden;
    }
};

/**
 * The line under the screen (templates/compete/_calls_line.html.twig): who sees the camera while puzzling, and the one button
 * that changes it. Less is one tap; more opens the question, so nobody says yes without having read what it means.
 */
export class CallsLine {
    constructor({ root, calls, changed = () => {} }) {
        this.root = root;
        this.calls = calls;
        this.changed = changed;
        this.line = root.querySelector('[data-compete-calls]');
        this.isOpen = false;
        this.screen = null;
        // A keyboard and a screen reader stay at the line when the button they used is gone
        this.focusNext = null;
        this.onClick = (event) => this.click(event);
        this.line?.addEventListener('click', this.onClick);
    }

    close() {
        this.line?.removeEventListener('click', this.onClick);
    }

    /**
     * On every render, after ReadyTodos.update()
     *
     * @param {object} input
     * @param {string} input.screen
     * @param {boolean} input.team       a pair/team round: "the hosts and your team"
     * @param {boolean} input.asked      the question stands on this screen
     */
    update({ screen, team, asked }) {
        if (screen !== this.screen) {
            this.screen = screen;
            this.isOpen = false;
        }

        for (const node of this.root.querySelectorAll('[data-calls-team]')) {
            setHidden(node, (node.dataset.callsTeam === '1') !== team);
        }

        for (const node of this.root.querySelectorAll('[data-calls-see]')) {
            setHidden(node, !this.calls.offered() || !this.calls.othersAreSeen());
        }

        if (this.line === null) {
            return;
        }

        const shown = this.calls.offered() && !asked && LINE_SCREENS.includes(screen);
        setHidden(this.line, !shown);

        if (!shown) {
            return;
        }

        const said = this.calls.answer() ?? 'no';
        this.isOpen &&= said === 'no' && this.calls.mayShow();

        for (const node of this.line.querySelectorAll('[data-calls-is]')) {
            setHidden(node, node.dataset.callsIs !== said || (node.dataset.callsAct === 'open' && (this.isOpen || !this.calls.mayShow())));
        }

        setHidden(this.line.querySelector('[data-calls-part="question"]'), !this.isOpen);
        // Beside what was tapped: under the two answers, else under the line
        setHidden(this.line.querySelector('[data-calls-note]'), this.calls.problem === null);
        setHidden(this.line.querySelector('[data-calls-part="problem"]'), this.calls.problem === null || this.isOpen);

        for (const button of this.line.querySelectorAll('button')) {
            button.disabled = this.calls.asking !== null;
        }

        if (this.focusNext !== null && this.calls.asking === null) {
            const button = [...this.line.querySelectorAll(this.focusNext)].find((node) => node.closest('[hidden]') === null);
            this.focusNext = null;

            try {
                button?.focus({ preventScroll: true });
            } catch (e) {
                // Only where it shows
            }
        }
    }

    async click(event) {
        const act = event.target?.closest?.('[data-calls-act]')?.dataset.callsAct;

        if (act === undefined) {
            return;
        }

        if (act === 'open') {
            this.isOpen = true;
            this.focusNext = '[data-calls-part="question"] button';
            this.changed();

            return;
        }

        // "Only the hosts" to somebody whom only the hosts see: nothing to send, unless nothing was said yet
        if (act === 'no' && this.calls.answer() === 'no') {
            this.isOpen = false;
            this.focusNext = '[data-calls-act="open"]';
            this.changed();

            return;
        }

        const answering = this.calls.ask(act === 'yes');
        this.changed();

        if (await answering) {
            this.isOpen = false;
        }

        this.focusNext = 'button';
        this.changed();
    }
}
