// The Broadcast's program page for OBS (templates/online_program/page.html.twig, docs/features/online-competitions/
// venue-parts.md §3 "As built: B") - the Encore entry `online_program`: no Stimulus, no Turbo, nothing of the site,
// never precached for every visitor (service worker PRECACHE_SKIP_ENTRIES). The page adapter is assets/online/program_page.js.

import './styles/online_program.scss';
import { ProgramPage } from './online/program_page.js';
import { SeatPage } from './online/seat_page.js';

function start() {
    const root = document.getElementById('msp-program');

    if (root !== null) {
        new ProgramPage(root).start();
    }

    // A commentator seat's page (templates/online_broadcast_seat/page.html.twig) - the same picture, the seat's camera and microphone
    const seat = document.getElementById('msp-broadcast-seat');

    if (seat !== null) {
        new SeatPage(seat).start();
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
} else {
    start();
}
