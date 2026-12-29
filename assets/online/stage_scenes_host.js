/**
 * The Broadcast's (B) scene part of the hosts' stage page (venue-parts.md §3 "As built: A0", design §10 "Seams"): the
 * scene buttons and the suggested scene (`online_stage/_scenes.html.twig`), Go live / Off air, the Live scene's preview
 * (the puzzle cameras of the state's `wall` beside the hosts and the results) - and later the overlays. Cut out of
 * online_stage_controller.js so the Stage's builder (A2) and the Broadcast's (B) never edit the same lines: the
 * controller only calls these, each with itself as `host`.
 *
 * The Stage (A) has none of it: no scene to choose, joining is going on air (StageActPolicy refuses `scene`, `go_live`
 * and `off_air` with `scene_retired`), so its page prints no scene buttons and no Go live - every function here is a
 * no-op without its elements.
 */

import { drawStageResults } from './stage_results.js';
import { patchChildren } from './stage_host_draw.js';

/** The answer's kind (OnlineStageView `kind`): an answer of the release before has none and was the broadcast's rule */
export function isBroadcast(state) {
    return (state?.stage?.kind ?? 'broadcast') === 'broadcast';
}

export function sceneAct(host, event) {
    host.act('scene', { scene: event.currentTarget.dataset.onlineStageScene });
}

export function suggestedSceneAct(host, event) {
    const scene = event.currentTarget.dataset.suggested;

    if (typeof scene === 'string' && scene !== '') {
        host.act('scene', { scene });
    }
}

export function goLiveAct(host) {
    host.act('go_live');
}

export function offAirAct(host) {
    host.act('off_air');
}

/**
 * The scene buttons pressed by the state, the one suggested scene (StageHostView `suggested`), Go live / Off air by
 * `live` - returns whether a suggestion stands (the page's one solid button may be it)
 */
export function renderScenes(host, state) {
    if (host.hasGoLiveTarget) {
        host.goLiveTarget.hidden = state.live === true;
    }

    if (host.hasOffAirTarget) {
        host.offAirTarget.hidden = state.live !== true;
    }

    for (const button of host.element.querySelectorAll('[data-online-stage-scene]')) {
        button.setAttribute('aria-pressed', button.dataset.onlineStageScene === state.scene ? 'true' : 'false');
    }

    // One obvious button for what fits now - hidden while it is on already
    if (!host.hasSuggestTarget) {
        return false;
    }

    const suggested = typeof state.suggested === 'string' ? state.suggested : null;
    host.suggestTarget.hidden = suggested === null || suggested === (state.scene ?? 'host');
    host.suggestTarget.dataset.suggested = suggested ?? '';
    host.suggestTarget.textContent = suggested === null ? '' : host.t(`suggest_${suggested}`);

    return !host.suggestTarget.hidden;
}

/**
 * The Live scene as a computer shows it: the hosts' cameras, the puzzle cameras, the results - the same boxes every
 * time, only their children change
 */
export function renderLivePreview(host, layout) {
    if (host.liveBox === undefined) {
        host.liveBox = document.createElement('div');
        host.liveBox.className = 'online-stage-live';
        host.liveHosts = document.createElement('div');
        host.liveHosts.className = 'online-stage-live-hosts';
        host.livePuzzles = document.createElement('div');
        host.livePuzzles.className = 'online-stage-live-puzzles';
        host.liveResults = document.createElement('div');
        host.liveResults.className = 'online-stage-live-results';
        host.liveBox.append(host.liveHosts, host.livePuzzles, host.liveResults);
    }

    patchChildren(host.liveHosts, layout.tiles.map((tile) => host.hostTile(tile.video)));
    patchChildren(host.livePuzzles, layout.puzzles.map((tile) => host.videoOf(tile.video, 'puzzle')));
    host.liveHosts.hidden = layout.tiles.length === 0;
    host.livePuzzles.hidden = layout.puzzles.length === 0;
    host.liveBox.dataset.puzzles = String(layout.puzzles.length);
    host.releasePuzzles(layout.puzzles.map((tile) => tile.video));

    const rows = host.resultRows();
    const key = JSON.stringify([host.state.results?.round ?? null, rows]);

    if (host.liveResults.dataset.key !== key) {
        host.liveResults.dataset.key = key;
        const title = document.createElement('p');
        title.className = 'online-stage-results-title';
        title.textContent = [host.t('results'), host.state.results?.round ?? ''].filter((part) => part !== '').join(' - ');
        host.liveResults.replaceChildren(title, drawStageResults(document, rows, { block: 'online-stage', empty: host.t('no_results') }));
    }

    host.previewTarget.classList.add('is-live');
    // The hosts' preview names who is only heard (its drawHeard()); the program page shows what its director shows
    patchChildren(host.previewTarget, [host.liveBox, ...(host.heardRow ? [host.heardRow.element] : [])]);
    host.drawHostTiles();
}

/** The state's wall with the video ids the page's `people` has for them (an id not known yet is asked for) */
export function wallRefs(host) {
    host.offPeople ??= host.people.onChange(() => host.renderPreview());

    return (Array.isArray(host.state?.wall) ? host.state.wall : [])
        .filter((ref) => ref?.kind === 'participant' && typeof ref.id === 'string')
        .map((ref) => {
            const person = host.people.personById(ref.id.toLowerCase());

            if (person === null) {
                host.people.missedId(ref.id.toLowerCase());
            }

            return { kind: 'participant', video: person?.video ?? null };
        });
}
