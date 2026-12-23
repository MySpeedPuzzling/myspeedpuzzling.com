/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { dateLocale, visitorTime, zoneLabel } from '../events_index.js';

/**
 * Times in the puzzler's own zone on the venue's pages (docs/features/online-competitions/venue.md "As built: A1"): every
 * `<time datetime="…Z" data-venue-own-time data-event-zone="America/Chicago">` the server wrote in the round's zone
 * (online_venue/_event_moment.html.twig) is written again in the browser's zone, the zone named - only when that gives
 * another wall time. One time, never two side by side. Nothing else: no timers.
 */
export default class extends Controller {
    connect() {
        let visitorZone;

        try {
            visitorZone = Intl.DateTimeFormat().resolvedOptions().timeZone;
        } catch {
            return;
        }

        const locale = dateLocale(document.documentElement.lang);

        this.element.querySelectorAll('time[data-venue-own-time]').forEach((time) => {
            const iso = time.getAttribute('datetime');

            if (visitorTime(iso, time.dataset.eventZone, locale, visitorZone) === null) {
                return;
            }

            try {
                const moment = new Intl.DateTimeFormat(locale, {
                    weekday: 'short',
                    day: 'numeric',
                    month: 'short',
                    year: 'numeric',
                    hour: '2-digit',
                    minute: '2-digit',
                    hourCycle: 'h23',
                    timeZone: visitorZone,
                }).format(new Date(iso));
                time.textContent = `${moment} (${zoneLabel(visitorZone, locale, iso)})`;
            } catch {
                // The server's words stay
            }
        });
    }
}
