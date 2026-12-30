/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { chosenColor } from '../round_badge_color.js';

/**
 * The round form's preview: the round's name after a dot of its colour, as the event pages will show it
 * (RoundBadgeColor in PHP, assets/round_badge_color.js here). Without a colour of
 * its own the round gets its automatic one (`automaticColor`, worked out on the server from its place in the
 * schedule) and the "picked automatically" note shows. Sits on the form - it follows every input.
 */
export default class extends Controller {
    static targets = ['name', 'color', 'dot', 'words', 'automaticNote'];

    static values = {
        automaticColor: String,
        roundFormDefault: String,
        placeholder: String,
    };

    connect() {
        this.update();
    }

    update() {
        if (!this.hasDotTarget || !this.hasWordsTarget) {
            return;
        }

        const name = this.hasNameTarget ? this.nameTarget.value.trim() : '';
        const chosen = this.hasColorTarget ? chosenColor(this.colorTarget.value, this.roundFormDefaultValue) : null;

        this.wordsTarget.textContent = name !== '' ? name : this.placeholderValue;
        this.dotTarget.style.backgroundColor = chosen ?? this.automaticColorValue;

        if (this.hasAutomaticNoteTarget) {
            this.automaticNoteTarget.hidden = chosen !== null;
        }
    }
}
