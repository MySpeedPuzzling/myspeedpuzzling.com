/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { haptic } from '../haptics.js';
import { beganAt } from '../stopwatch_party.js';
import { doneOutbox } from '../stopwatch_sync.js';

/**
 * "Ida is done": the owner's phone stops somebody who has no clock of their own (templates/stopwatch_people/_party_list.html.twig).
 * Like every tap on a stopwatch it reads the clock first and shows at once, and is sent when it can be. It says nothing about the
 * player's own clock
 */
export default class extends Controller {
    static targets = ['button', 'done', 'time'];

    static values = {
        url: String,
        person: String,
        // How long ago the common start was when the server drew this line, less than 0 before it
        runsFor: Number,
        showsTime: Boolean,
    };

    // Before connect(), and again when the list is drawn anew
    runsForValueChanged() {
        this.startedAt = beganAt(this.element, this.runsForValue, Date.now());
    }

    connect() {
        this.outbox = doneOutbox();
        // A tap not sent yet is newer than what the server drew
        const waiting = this.outbox.items().filter((item) => item.stopwatchId === this.personValue).pop();

        if (waiting) {
            this.show(waiting.body.doneAfterMs);
        }
    }

    done() {
        const tappedAt = Date.now();
        haptic('light');

        // Everybody is still being counted down to
        if (tappedAt < this.startedAt) return;

        this.say(tappedAt, tappedAt - this.startedAt);
        this.doneTargets.find((target) => target.matches('button'))?.focus({ preventScroll: true });
    }

    undo() {
        haptic('light');
        this.say(Date.now(), null);
        this.buttonTarget.focus({ preventScroll: true });
    }

    say(at, doneAfterMs) {
        this.show(doneAfterMs);
        this.outbox.add({ action: 'person-done', stopwatchId: this.personValue, at, body: { url: this.urlValue, doneAfterMs } });
    }

    show(doneAfterMs) {
        const isDone = doneAfterMs !== null;
        this.doneTargets.forEach((target) => target.classList.toggle('d-none', !isDone));
        this.buttonTarget.classList.toggle('d-none', isDone);

        if (isDone && this.showsTimeValue) {
            const seconds = Math.floor(doneAfterMs / 1000);
            const two = (number) => String(number).padStart(2, '0');
            const hours = Math.floor(seconds / 3600);
            this.timeTarget.textContent = `${hours > 0 ? `${hours}:${two(Math.floor(seconds / 60) % 60)}` : Math.floor(seconds / 60)}:${two(seconds % 60)}`;
        }
    }
}
