/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { RoomLink } from '../online/console_room.js';
import { SOURCE_MICROPHONE } from '../online/live_session.js';
import { PeopleDirectory, readPeople } from '../online/people.js';

/**
 * A host's visit to a lounge table (docs/features/online-competitions/venue-parts.md §4 "Tables", "As built: F3") on the
 * moderation page (templates/online_moderation/page.html.twig). It stands OUTSIDE the live lists (they are swapped every
 * few seconds - a controller inside them would leave the room each time): it watches the lists for the visited table
 * (`[data-moderation-visiting]`, _lists.html.twig) and is in that table's room while it is there.
 *
 * The visit itself is the server's (`visit_table` / `leave_table` act forms, everybody at the table sees "A moderator is
 * here" - never silent listening). Here: the table's voices played (the room has only the people sitting there), their
 * cameras as tiles, the host's microphone on a tap (off at every load). Closing the page leaves the table
 * (`sendBeacon` of `leave_table` on `pagehide`), so nobody keeps an announced moderator who went.
 */
export default class extends Controller {
    static targets = ['card', 'line', 'mic', 'tiles', 'audio'];

    static values = {
        tokenUrl: String,
        peopleUrl: String,
        actUrl: String,
        csrfToken: String,
        actToken: String,
        day: String,
        texts: Object,
    };

    connect() {
        this.page = this.element.closest('[data-online-moderation]') ?? this.element.ownerDocument.body;
        this.people = new PeopleDirectory({ load: () => readPeople(this.peopleUrlValue) });
        this.tableId = null;
        this.link = null;
        this.session = null;
        this.micTrack = null;
        this.micPublication = null;
        this.playing = new Map();
        this.status = 'off';
        this.watch = new MutationObserver(() => this.follow());
        this.watch.observe(this.page, { childList: true, subtree: true });
        this.onPageHide = () => this.leaveOnTheServer();
        window.addEventListener('pagehide', this.onPageHide);
        this.follow();
    }

    disconnect() {
        this.watch.disconnect();
        window.removeEventListener('pagehide', this.onPageHide);
        this.leave();
    }

    // ---------------------------------------------------------------- which table, from the lists the server drew

    follow() {
        const visiting = this.page.querySelector('[data-moderation-visiting]')?.dataset.moderationVisiting ?? null;

        if (visiting === this.tableId) {
            return;
        }

        this.leave();
        this.tableId = visiting;

        if (visiting !== null) {
            this.join(visiting);
        }

        this.draw();
    }

    join(tableId) {
        this.link = new RoomLink({
            tokenUrl: this.tokenUrlValue,
            room: 'table',
            tableId,
            csrfToken: this.csrfTokenValue,
            // Everybody in the table's room may be heard - only those sitting there get its key
            joinOptions: { people: this.people, showUnnamed: true, voices: ['*'] },
            onSession: (session) => {
                this.session = session;
                this.offList = session.onParticipants((list) => this.show(list));
                this.draw();
            },
            onLost: () => this.lost(),
            onStatus: (status) => {
                this.status = status;
                this.draw();
            },
        });
        this.link.connect();
    }

    leave() {
        if (this.link === null) {
            return;
        }

        const link = this.link;
        this.link = null;
        this.lost();
        link.close();
        this.status = 'off';
    }

    lost() {
        this.offList?.();
        this.offList = null;
        this.stopMicrophone();
        this.show([]);
        this.session = null;
        this.draw();
    }

    /** The page goes: the server is told at once (the beacon survives the page) */
    leaveOnTheServer() {
        if (this.tableId === null || typeof navigator.sendBeacon !== 'function') {
            return;
        }

        const form = new FormData();
        form.append('_token', this.actTokenValue);
        form.append('day', this.dayValue);
        form.append('act', 'leave_table');
        form.append('table_id', this.tableId);
        navigator.sendBeacon(this.actUrlValue, form);
    }

    // ---------------------------------------------------------------- voices and cameras of the table

    show(list) {
        const wanted = new Map();

        for (const entry of list) {
            for (const [kind, publication] of [['audio', entry.microphone ?? null], ['video', entry.camera ?? null]]) {
                if (publication !== null) {
                    wanted.set(`${kind}:${entry.identity}`, { kind, publication, entry });
                }
            }
        }

        for (const [key, playing] of this.playing) {
            if (wanted.get(key)?.publication !== playing.publication) {
                playing.detach?.();
                playing.node.remove();
                this.playing.delete(key);
            }
        }

        for (const [key, { kind, publication, entry }] of wanted) {
            if (this.playing.has(key) || this.session === null) {
                continue;
            }

            const doc = this.element.ownerDocument;
            const media = doc.createElement(kind);
            media.autoplay = true;
            let node = media;

            if (kind === 'video') {
                media.muted = true;
                media.playsInline = true;
                node = doc.createElement('figure');
                node.className = 'online-table-visit__tile';
                const caption = doc.createElement('figcaption');
                caption.className = 'small';
                caption.textContent = entry.name ?? '';
                node.append(media, caption);
                this.tilesTarget.append(node);
            } else {
                this.audioTarget.append(media);
            }

            try {
                publication.setSubscribed?.(true);
                this.playing.set(key, { publication, node, detach: this.session.attach(publication, media) ?? null });
            } catch (e) {
                node.remove();
            }
        }
    }

    // ---------------------------------------------------------------- the host's microphone at the table

    async toggleMicrophone() {
        if (this.micTrack !== null) {
            this.stopMicrophone();
            this.draw();

            return;
        }

        if (this.session === null) {
            return;
        }

        try {
            const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
            this.micTrack = stream.getAudioTracks()[0] ?? null;

            if (this.micTrack !== null && this.session !== null) {
                this.micPublication = await this.session.publish(this.micTrack, { source: SOURCE_MICROPHONE });
            }

            this.session?.room?.startAudio?.();
        } catch (e) {
            this.stopMicrophone();
            this.micError = true;
        }

        this.draw();
    }

    stopMicrophone() {
        const track = this.micTrack;
        this.micTrack = null;
        this.micPublication = null;

        if (track !== null) {
            this.session?.unpublish?.(track)?.catch?.(() => {});
            track.stop();
        }
    }

    draw() {
        if (!this.hasCardTarget) {
            return;
        }

        this.cardTarget.hidden = this.tableId === null;
        const text = (key) => this.textsValue[key] ?? '';
        const line = this.micError ? 'mic_refused' : ({ connected: 'connected', reconnecting: 'connecting', connecting: 'connecting', unavailable: 'unavailable' }[this.status] ?? 'connecting');
        this.lineTarget.textContent = text(line);
        this.micTarget.hidden = this.session === null;
        this.micTarget.textContent = this.micTrack !== null ? text('mic_off') : text('mic_on');
        this.micTarget.setAttribute('aria-pressed', this.micTrack !== null ? 'true' : 'false');
    }
}
