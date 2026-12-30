/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * The ticks of "Your official times" (docs/features/competitions-management/official-results.md "Several at once"): the
 * button says how many are ticked, "All of them were my first try" ticks the rows' own ticks, and the ticks stay as the
 * player left them when they open a puzzle and come back.
 *
 * Without this script the form sends the same: the boxes are plain ones, and the server saves the times that arrive ticked.
 * `labels` is what the button says for 0, 1, 2 … ticked times, rendered by the server (no plural rules here).
 */
export default class extends Controller {
    static targets = ['time', 'firstTry', 'allFirstTries', 'button', 'label'];

    static values = {
        labels: Array,
        atOnce: Number,
        event: String,
    };

    connect() {
        this.isSending = false;
        this.bringBack();
        this.refresh();
    }

    timeTicked(event) {
        const index = this.timeTargets.indexOf(event.currentTarget);

        if (event.currentTarget.checked && this.hasAllFirstTriesTarget && this.allFirstTriesTarget.checked) {
            this.firstTryTargets[index].checked = true;
        }

        this.changed();
    }

    firstTryTicked() {
        this.changed();
    }

    allFirstTriesTicked() {
        const { checked } = this.allFirstTriesTarget;

        this.timeTargets.forEach((time, index) => {
            if (time.checked) {
                this.firstTryTargets[index].checked = checked;
            }
        });

        this.changed();
    }

    sent() {
        this.isSending = true;
        this.refresh();
    }

    // The answer replaces the whole list; only one that never came leaves the form standing
    answered() {
        this.isSending = false;
        this.refresh();
    }

    changed() {
        if (this.hasAllFirstTriesTarget) {
            const chosen = this.firstTryTargets.filter((_, index) => this.timeTargets[index].checked);

            this.allFirstTriesTarget.checked = chosen.length > 0 && chosen.every((firstTry) => firstTry.checked);
        }

        this.refresh();
        this.remember();
    }

    refresh() {
        const count = this.timeTargets.filter((time) => time.checked).length;
        const isFull = count >= this.atOnceValue;

        this.timeTargets.forEach((time) => {
            time.disabled = isFull && !time.checked;
        });
        this.labelTargets.forEach((label) => {
            label.textContent = this.labelsValue[count] ?? label.textContent;
        });
        this.buttonTargets.forEach((button) => {
            button.disabled = count === 0 || this.isSending;
        });

        // Nothing chosen: there is nothing to say this about
        if (this.hasAllFirstTriesTarget) {
            this.allFirstTriesTarget.disabled = count === 0;
        }
    }

    remember() {
        // Only what differs from the page: a time beyond the first twenty comes ticked once those are saved
        const changed = this.timeTargets.filter((time) => time.checked !== time.defaultChecked).map((time) => time.dataset.key);
        const firstTries = this.firstTryTargets.filter((firstTry) => firstTry.checked).map((firstTry) => firstTry.value);

        try {
            window.sessionStorage.setItem(this.storageKey, JSON.stringify({ changed, firstTries }));
        } catch {
            // No storage (a private window): the ticks start again
        }
    }

    bringBack() {
        let kept = null;

        try {
            kept = JSON.parse(window.sessionStorage.getItem(this.storageKey) ?? 'null');
        } catch {
            return;
        }

        if (!Array.isArray(kept?.changed) || !Array.isArray(kept?.firstTries)) {
            return;
        }

        this.timeTargets.forEach((time, index) => {
            time.checked = kept.changed.includes(time.dataset.key) ? !time.defaultChecked : time.defaultChecked;
            this.firstTryTargets[index].checked = kept.firstTries.includes(this.firstTryTargets[index].value);
        });

        if (this.hasAllFirstTriesTarget) {
            const chosen = this.firstTryTargets.filter((_, index) => this.timeTargets[index].checked);

            this.allFirstTriesTarget.checked = chosen.length > 0 && chosen.every((firstTry) => firstTry.checked);
        }
    }

    get storageKey() {
        return `own-times-together:${this.eventValue}`;
    }
}
