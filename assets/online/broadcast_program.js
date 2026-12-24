/**
 * The Broadcast's picture (docs/features/online-competitions/venue-parts.md §3 "As built: B"): the program as the pure
 * stage_layout.js places it - the director's preview (online_broadcast_controller.js) and, from B2, the program page for
 * OBS draw the same thing from the same answer. Every source comes from the hall: this module only receives (muted
 * `<video>`s, the Live scene's puzzle cameras on the small layer) and never publishes anything.
 *
 * programStage(): a commentator seat (`seat`, a `k:` id) is placed like a host's camera - stage_layout.js knows the
 * kinds participant, host and camera only and would leave a seat out. Pure: tests/online-broadcast-harness.mjs.
 */

import { LIVE_PUZZLES_COMPUTER, initialsOf, stageLayout } from './stage_layout.js';
import { keepFresh, patchChildren, patchMain, slidePicture } from './stage_host_draw.js';
import { drawStageResults, stageResults } from './stage_results.js';
import { renderLivePreview, wallRefs } from './stage_scenes_host.js';
import { STRIP_LAYER } from './compete_video.js';

/**
 * The program's slide (ProgramPicture `onAir`): an empty alt, hidden (`data-pending`, online_program.scss) until its
 * picture has loaded - a slide that fails, or is still loading, leaves the frame's calm background, never a broken icon
 */
export function pendingUntilLoaded(img) {
    img.alt = '';

    if (img.complete && img.naturalWidth > 0) {
        return img;
    }

    img.dataset.pending = '';
    img.addEventListener('load', () => {
        delete img.dataset.pending;
    });

    return img;
}

/** A seat as a host's camera, everything else as it is - the answer is never changed */
export function programStage(stage) {
    if (stage === null || typeof stage !== 'object') {
        return stage ?? null;
    }

    const asHost = (ref) => (ref?.kind === 'seat' ? { ...ref, kind: 'host' } : ref);

    return {
        ...stage,
        cameras: Array.isArray(stage.cameras) ? stage.cameras.map(asHost) : stage.cameras,
        speaker: stage.speaker ? asHost(stage.speaker) : stage.speaker,
    };
}

/** The name of whoever speaks (the overlay's pill): a host's or a guest's, by the page's `people` - null: not known */
export function speakerName(stage, people) {
    const video = stage?.speaker?.video;

    if (typeof video !== 'string' || video === '') {
        return null;
    }

    return people.host(video)?.name ?? people.person(video)?.name ?? null;
}

export class ProgramPicture {
    /**
     * @param {object} options
     * @param {HTMLElement} options.box        the picture's element (`.online-stage-preview`)
     * @param {function(string): string} options.t
     * @param {object} options.people          PeopleDirectory (names, the wall's video ids)
     * @param {function(): void} [options.onDrawn]   after every drawing (the overlays follow)
     * @param {boolean} [options.onAir]        the program page itself (what goes to the stream): a slide shows only once
     *                                         loaded, with an empty alt - never a broken picture or its words
     * @param {function(string, string): (MediaStreamTrack|null)} [options.ownTrack]  this page's own camera by its id in
     *                                         the hall (a commentator seat's page, B3) - the room never sends it back
     */
    constructor({ box, t, people, onDrawn = () => {}, onAir = false, ownTrack = () => null }) {
        this.previewTarget = box;
        this.ownTrack = ownTrack;
        this.onAir = onAir;
        this.t = t;
        this.people = people;
        this.onDrawn = onDrawn;
        this.state = null;
        this.session = null;
        this.list = [];
        this.videos = new Map();
        this.hostTiles = new Map();
        this.line = '';
    }

    setSession(session) {
        this.session = session;
        this.renderPreview();
    }

    setList(list) {
        this.list = Array.isArray(list) ? list : [];
        this.renderPreview();
    }

    /** The connection went: every video with it (new ones come with the next session) */
    lost() {
        this.videos.forEach((tile) => tile.detach?.());
        this.videos.clear();
        this.hostTiles.clear();
        this.session = null;
        this.list = [];
        this.renderPreview();
    }

    draw(state) {
        this.state = state;
        this.renderPreview();
    }

    // stage_scenes_host.js renderLivePreview() and wallRefs() call these by these names

    renderPreview() {
        const state = this.state;

        if (state === null) {
            return;
        }

        const stage = programStage(state.stage);
        const isLive = stage?.scene === 'live';
        const layout = stageLayout({
            stage,
            video: { inHall: this.session !== null, unreachable: false, ...(isLive ? { cameras: this.list.filter((one) => one.camera).map((one) => one.identity) } : {}) },
            wall: isLive ? wallRefs(this) : [],
            puzzleSlots: LIVE_PUZZLES_COMPUTER,
        });
        this.layout = layout;
        this.line = !layout.show ? '' : (stage?.fallback === true ? this.t('fallback') : (layout.line !== null ? this.t('video_down') : ''));

        if (!layout.show || layout.main.kind === 'live') {
            this.markTiles(false);
        }

        if (!layout.show) {
            this.previewTarget.replaceChildren();
            this.releasePuzzles([]);
            this.onDrawn(layout);

            return;
        }

        if (layout.main.kind === 'live') {
            renderLivePreview(this, layout);
            this.onDrawn(layout);

            return;
        }

        this.releasePuzzles([]);
        this.previewTarget.classList.remove('is-live');

        if (this.mainBox === undefined) {
            this.mainBox = this.previewTarget.ownerDocument.createElement('div');
            this.mainBox.className = 'online-stage-preview-main';
            this.tilesBox = this.previewTarget.ownerDocument.createElement('div');
            this.tilesBox.className = 'online-stage-preview-tiles';
        }

        const main = layout.main;
        const kind = main.kind === 'video' ? (main.screen ? 'screen' : 'camera') : null;
        const results = main.kind === 'results' ? this.resultRows() : null;
        const personName = main.kind === 'person' ? (this.people.host(main.video)?.name ?? this.people.person(main.video)?.name ?? '') : '';
        const key = results !== null ? `results|${JSON.stringify([state.results?.round ?? null, results])}` : main.kind === 'slide' ? `slide|${main.slide.id}`
            : (main.kind === 'video' ? `video|${main.video}|${kind}` : (main.kind === 'person' ? `person|${main.video}|${main.away}|${personName}`
                : (main.kind === 'pair' ? `pair|${main.hosts.map((host) => host.video).join('|')}` : `words|${main.kind}`)));
        this.mainBox.classList.toggle('is-pair', main.kind === 'pair');
        patchMain(this.mainBox, key, () => this.buildMain(main, kind, results, personName));
        this.mainBox.classList.toggle('is-results', results !== null);

        if (main.kind === 'video') {
            this.videoOf(main.video, kind);
        } else if (main.kind === 'pair') {
            main.hosts.forEach((host) => this.hostTile(host.video));
        } else if (main.kind === 'slide') {
            keepFresh(this.mainBox.children[0], main.slide.url);
        }

        patchChildren(this.tilesBox, layout.tiles.map((tile) => this.hostTile(tile.video)));
        patchChildren(this.previewTarget, [this.mainBox, this.tilesBox]);
        this.markTiles(layout.tiles.length > 0);
        this.drawHostTiles();
        this.onDrawn(layout);
    }

    /** The frame knows a row of tiles is under the picture: the program's overlays stand above it (online_program.scss) */
    markTiles(has) {
        this.previewTarget.parentElement?.classList.toggle('has-tiles', has);
    }

    buildMain(main, kind, results, personName) {
        const document = this.previewTarget.ownerDocument;

        if (main.kind === 'pair') {
            const pair = document.createElement('div');
            pair.className = 'online-stage-preview-pair';
            pair.append(...main.hosts.map((host) => this.hostTile(host.video)));

            return [pair];
        }

        if (main.kind === 'person') {
            const initials = document.createElement('span');
            initials.className = 'online-stage-preview-initials';
            initials.textContent = initialsOf(personName);

            if (!main.away) {
                return [initials];
            }

            const words = document.createElement('p');
            words.className = 'online-stage-preview-words';
            words.textContent = this.t('host_away');

            return [initials, words];
        }

        if (main.kind === 'slide') {
            const img = slidePicture(document, main.slide.url);

            if (this.onAir) {
                pendingUntilLoaded(img);
            } else {
                img.alt = this.t('slide');
            }

            return [img];
        }

        if (main.kind === 'video') {
            return [kind === 'camera' ? this.hostTile(main.video) : this.videoOf(main.video, kind)];
        }

        if (results !== null) {
            const title = document.createElement('p');
            title.className = 'online-stage-results-title';
            title.textContent = [this.t('results'), this.state.results?.round ?? ''].filter((part) => part !== '').join(' - ');

            return [title, drawStageResults(document, results, { block: 'online-stage', empty: this.t('no_results') })];
        }

        const words = document.createElement('p');
        words.className = 'online-stage-preview-words';
        words.textContent = this.t(main.kind === 'break' ? 'break' : 'on_air');

        return [words];
    }

    /** A camera with its name under it (a host's, a guest's, a seat's) - one per identity, kept for its return */
    hostTile(identity) {
        let tile = this.hostTiles.get(identity);

        if (tile === undefined) {
            const element = this.previewTarget.ownerDocument.createElement('div');
            element.className = 'online-stage-preview-host';
            const name = this.previewTarget.ownerDocument.createElement('span');
            name.className = 'online-stage-preview-host-name';
            element.append(name);
            tile = { element, name };
            this.hostTiles.set(identity, tile);
        }

        const video = this.videoOf(identity, 'camera');

        if (tile.element.firstChild !== video) {
            [...tile.element.querySelectorAll('video')].filter((one) => one !== video).forEach((one) => one.remove());
            tile.element.prepend(video);
        }

        return tile.element;
    }

    drawHostTiles() {
        const speaker = this.state?.stage?.speaker?.video ?? null;

        for (const [identity, tile] of this.hostTiles) {
            const name = this.people.host(identity)?.name ?? this.people.person(identity)?.name ?? '';

            if (tile.name.textContent !== name) {
                tile.name.textContent = name;
            }

            tile.name.hidden = name === '';
            // The name pill names the speaker: only that tile's own label steps back (CSS), a second host keeps theirs
            if (identity === speaker) {
                tile.element.dataset.speaker = '';
            } else {
                delete tile.element.dataset.speaker;
            }
        }
    }

    /** Puzzle cameras no longer in the grid: unsubscribed, never kept (a rotating grid would pile them up) */
    releasePuzzles(shown) {
        for (const [key, tile] of this.videos) {
            if (!key.endsWith('|puzzle') || shown.includes(key.slice(0, -'|puzzle'.length))) {
                continue;
            }

            try {
                tile.detach?.();
                tile.publication?.setSubscribed?.(false);
            } catch (e) {
                // Gone already
            }

            tile.video.remove();
            this.videos.delete(key);
        }
    }

    /** The rows the phones show, by the organiser's names (`people`) */
    resultRows() {
        this.offPeople ??= this.people.onChange(() => this.renderPreview());

        return stageResults(this.state?.results?.board ?? null, (id) => {
            const person = this.people.personById(id);

            if (person === null) {
                this.people.missedId(id);
            }

            return person;
        });
    }

    /** A camera or a screen of the hall, muted - the program's sound is the program page's */
    videoOf(identity, kind) {
        const key = `${identity}|${kind}`;
        let tile = this.videos.get(key);

        if (tile === undefined) {
            const video = this.previewTarget.ownerDocument.createElement('video');
            video.autoplay = true;
            video.muted = true;
            video.playsInline = true;
            tile = { video, detach: null, publication: null };
            this.videos.set(key, tile);
        }

        const own = this.ownTrack(identity, kind);

        if (own !== null && own !== undefined) {
            if (tile.video.srcObject?.getVideoTracks?.()[0] !== own) {
                tile.detach?.();
                tile.detach = null;
                tile.publication = null;
                tile.video.srcObject = new MediaStream([own]);
                tile.own = true;
            }
        } else if (tile.own === true) {
            // Its own camera turned off: no frozen picture of it
            tile.video.srcObject = null;
            tile.own = false;
        }

        if ((own === null || own === undefined) && this.session !== null) {
            const entry = this.list.find((one) => one.identity === identity);
            const publication = kind === 'screen' ? entry?.screen : entry?.camera;

            if (publication && publication !== tile.publication) {
                try {
                    tile.detach?.();
                    publication.setSubscribed?.(true);
                    tile.detach = this.session.attach(publication, tile.video) ?? null;
                    tile.publication = publication;
                } catch (e) {
                    // The next change attaches it again
                }
            }

            if (kind === 'puzzle' && publication) {
                try {
                    publication.setVideoDimensions?.(STRIP_LAYER);
                } catch (e) {
                    // Said again with the next change
                }
            }
        }

        return tile.video;
    }

    stop() {
        this.offPeople?.();
        this.videos.forEach((tile) => tile.detach?.());
        this.videos.clear();
    }
}
