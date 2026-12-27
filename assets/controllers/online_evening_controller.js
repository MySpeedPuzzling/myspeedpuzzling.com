/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * "An online evening" (templates/event_wizard/online_evening.html.twig): its rounds. "+ Add a round" puts the form's
 * prototype (a `<template>`, `__name__` = a fresh index) under the last round and starts it as the last one (who
 * competes, time limit, team size - the start and the puzzle stay empty); × removes a round; a round switched to Teams
 * shows its team size. The add and remove buttons start `hidden` - without JavaScript the rounds shown are sent as they
 * are.
 */
export default class extends Controller {
    static targets = ['list', 'template', 'add'];
    static values = { max: Number };

    connect() {
        this.rows().forEach((row) => this.showTeamSize(row));
        this.refresh();
    }

    add() {
        if (this.rows().length >= this.maxValue) {
            return;
        }

        const rows = this.rows();
        const last = rows[rows.length - 1];
        const index = `${Date.now()}${Math.floor(Math.random() * 1000)}`;
        const holder = document.createElement('div');
        holder.innerHTML = this.templateTarget.innerHTML.replaceAll('__name__', index);
        const row = holder.querySelector('[data-evening-round]');

        if (last) {
            for (const field of ['category', 'minutesLimit', 'teamSize']) {
                const from = last.querySelector(`[data-evening-field="${field}"]`);
                const to = row.querySelector(`[data-evening-field="${field}"]`);

                if (from && to) {
                    to.value = from.value;
                }
            }
        }

        this.listTarget.appendChild(row);
        this.showTeamSize(row);
        this.refresh();
        row.querySelector('[data-evening-field="startTime"]')?.focus({ preventScroll: true });
        row.scrollIntoView({ block: 'nearest' });
    }

    remove(event) {
        const row = event.target.closest('[data-evening-round]');

        if (row && this.rows().length > 1) {
            row.remove();
            this.refresh();
        }
    }

    category(event) {
        const row = event.target.closest('[data-evening-round]');

        if (row) {
            this.showTeamSize(row);
        }
    }

    showTeamSize(row) {
        const category = row.querySelector('[data-evening-field="category"]');
        const team = row.querySelector('[data-evening-team-size]');

        if (category && team) {
            team.hidden = category.value !== 'team';
        }
    }

    refresh() {
        const rows = this.rows();

        rows.forEach((row) => {
            const remove = row.querySelector('[data-evening-remove]');

            if (remove) {
                remove.hidden = rows.length < 2;
            }
        });

        if (this.hasAddTarget) {
            this.addTarget.hidden = rows.length >= this.maxValue;
        }

        this.showLaterDays(rows);
    }

    /**
     * The server's rule (EventWizardOnlineEveningController::laterDays()): in the rows' order, a start earlier than the
     * row before is the next day - said beside the row's start. A row without a readable time changes nothing.
     */
    showLaterDays(rows) {
        let later = 0;
        let previous = null;

        rows.forEach((row) => {
            const time = clockTime(row.querySelector('[data-evening-field="startTime"]')?.value ?? '');

            if (time !== null) {
                if (previous !== null && time < previous) {
                    later += 1;
                }

                previous = time;
            }

            const note = row.querySelector('[data-evening-next-day]');

            if (note) {
                note.hidden = later === 0;
                note.textContent = later === 0 ? '' : `· ${later > 1
                    ? (this.listTarget.dataset.onlineEveningLaterDays ?? '').replace('%days%', String(later))
                    : (this.listTarget.dataset.onlineEveningNextDay ?? '')}`;
            }
        });
    }

    rows() {
        return [...this.listTarget.querySelectorAll(':scope > [data-evening-round]')];
    }
}

// "19:30" / "9:05" as minutes of the day - what EventWizardBasicsFormType::startTime() reads; null for anything else
function clockTime(value) {
    const match = /^([01]?\d|2[0-3]):([0-5]\d)$/.exec(value.trim());

    return match ? Number(match[1]) * 60 + Number(match[2]) : null;
}
