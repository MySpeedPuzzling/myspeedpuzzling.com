/**
 * The Broadcast's overlays (docs/features/online-competitions/venue-parts.md §3 "As built: B", design
 * stage-and-broadcast.md §4.2): a name pill for whoever speaks, the round's clock, the results strip, the event's logo
 * and a "Starting soon" card - drawn as HTML over the program's picture, never burned into a video. The director's
 * preview (online_broadcast_controller.js) and the program page draw the same layer.
 *
 * Which ones are on is the answer's `overlays` (BroadcastOverlays::answer(): name → bool - never whom the director hid).
 * The pure parts (overlaysOn(), clockText(), inExtraTime(), stripRows()) have no DOM: tests/online-broadcast-harness.mjs.
 */

import { formatClock } from './round_state.js';

export const OVERLAYS = ['name', 'clock', 'results', 'logo', 'soon'];

// The results strip: the first places only, one line
export const STRIP_ROWS = 5;

/** The overlays on now, in their drawing order - an answer without them (an older one) shows none */
export function overlaysOn(overlays) {
    if (overlays === null || typeof overlays !== 'object') {
        return [];
    }

    return OVERLAYS.filter((name) => overlays[name] === true);
}

/**
 * The round's clock as the overlay shows it, on the server's time: counting down to a scheduled start, the time since
 * the start while it runs - and on through the extra time (extra-time.md: people still puzzle after the limit) -, the
 * time it ran once it is over - null while nothing is set (the overlay stays empty)
 *
 * @param {{status: string, startedAtMs: number|null, stoppedAtMs: number|null, endsAtMs: number|null, extraEndsAtMs?: number}|null} clock
 * @param {number} nowMs  the server's now
 */
export function clockText(clock, nowMs) {
    const started = Number.isFinite(clock?.startedAtMs) ? clock.startedAtMs : null;

    if (started === null) {
        return null;
    }

    if (clock.status === 'scheduled' || nowMs < started) {
        return `-${formatClock(started - nowMs, { ceil: true })}`;
    }

    if (clock.status === 'running' || inExtraTime(clock, nowMs)) {
        return formatClock(nowMs - started);
    }

    if (clock.status === 'ended') {
        const extraEnd = Number.isFinite(clock.extraEndsAtMs) ? clock.extraEndsAtMs : null;
        const end = Number.isFinite(clock.stoppedAtMs) ? clock.stoppedAtMs : (extraEnd ?? (Number.isFinite(clock.endsAtMs) ? clock.endsAtMs : null));

        return end === null ? null : formatClock(Math.max(0, end - started));
    }

    return null;
}

/**
 * After the time limit, inside the round's extra time (RoundClock::isInExtraTime(): ended at the limit, no host's stop,
 * the extra time's end still ahead) - the overlay says "Extra time" beside the clock
 */
export function inExtraTime(clock, nowMs) {
    return clock?.status === 'ended'
        && !Number.isFinite(clock.stoppedAtMs)
        && Number.isFinite(clock.extraEndsAtMs)
        && nowMs < clock.extraEndsAtMs;
}

/** The strip's rows: the first STRIP_ROWS of the results the page could name (stage_results.js stageResults()) */
export function stripRows(rows) {
    return (Array.isArray(rows) ? rows : []).slice(0, STRIP_ROWS);
}

/**
 * The layer: one element per overlay, made once, filled again only when its words change (no flicker on a 1 s clock)
 */
export class OverlayLayer {
    /**
     * @param {HTMLElement} layer   positioned over the picture (`.online-broadcast-overlays`)
     * @param {function(string): string} t   the page's texts (`soon`, `results`)
     */
    constructor(layer, t) {
        this.layer = layer;
        this.t = t;
        this.parts = new Map();
    }

    part(name) {
        let part = this.parts.get(name);

        if (part === undefined) {
            part = this.layer.ownerDocument.createElement('div');
            part.className = `online-broadcast-overlay is-${name}`;
            part.dataset.overlay = name;
            part.hidden = true;
            this.layer.append(part);
            this.parts.set(name, part);
        }

        return part;
    }

    /**
     * @param {object} facts
     * @param {string[]} facts.on            overlaysOn()
     * @param {boolean} facts.live           the broadcast on air (off air: the logo alone, if on)
     * @param {string|null} facts.speaker    the speaker's name, null = nobody named speaks
     * @param {string|null} facts.clock      clockText()
     * @param {{place: string, who: string, time: string}[]} facts.rows   stripRows()
     * @param {string|null} facts.logo       the event's logo
     */
    draw({ on, live, speaker = null, clock = null, extraTime = false, rows = [], logo = null }) {
        const wanted = new Set(on);
        const words = {
            name: live && wanted.has('name') && typeof speaker === 'string' && speaker !== '' ? speaker : null,
            clock: live && wanted.has('clock') && clock !== null ? (extraTime ? `${this.t('extra_time')} · ${clock}` : clock) : null,
            results: live && wanted.has('results') && rows.length > 0 ? JSON.stringify(rows) : null,
            logo: wanted.has('logo') && typeof logo === 'string' && logo !== '' ? logo : null,
            soon: live && wanted.has('soon') ? this.t('soon') : null,
        };

        for (const name of OVERLAYS) {
            const value = words[name];
            const part = value === null && !this.parts.has(name) ? null : this.part(name);

            if (part === null) {
                continue;
            }

            part.hidden = value === null;

            if (value === null || part.dataset.value === value) {
                continue;
            }

            part.dataset.value = value;
            this.fill(part, name, value, rows);
        }

        // The name pill names the speaker: the tiles' own name labels step back while it shows (CSS on `data-named`)
        if (words.name === null) {
            delete this.layer.dataset.named;
        } else {
            this.layer.dataset.named = '';
        }
    }

    fill(part, name, value, rows) {
        const document = part.ownerDocument;

        if (name === 'logo') {
            const img = document.createElement('img');
            img.src = value;
            img.alt = '';
            part.replaceChildren(img);

            return;
        }

        if (name === 'results') {
            const title = document.createElement('span');
            title.className = 'online-broadcast-overlay-title';
            title.textContent = this.t('results');
            const list = document.createElement('ol');

            for (const row of rows) {
                const item = document.createElement('li');
                const place = document.createElement('span');
                place.className = 'online-broadcast-overlay-place';
                place.textContent = row.place;
                const who = document.createElement('span');
                who.textContent = row.who;
                const time = document.createElement('span');
                time.className = 'online-broadcast-overlay-time';
                time.textContent = row.time;
                item.append(place, who, time);
                list.append(item);
            }

            part.replaceChildren(title, list);

            return;
        }

        part.textContent = value;
    }
}
