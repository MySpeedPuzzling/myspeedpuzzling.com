/**
 * The Stage as a call (docs/features/online-competitions/venue-parts.md §3 "As built: A - Stage", §4.1 "What it
 * shows"), pure: a stageLayout() (stage_layout.js) in, the call's view out - no DOM, no session. Used by the
 * participant's stage panel (stage_panel.js) and the hosts' preview (online_stage_controller.js), so both draw the
 * same.
 *
 * Whenever somebody stands on the Stage (a guest, `tiles[].guest`) and nothing is presented (no slide, no shared
 * screen - layout `call`, scene `host`): everybody on it as equal tiles of one call, the hosts first, then the guests
 * - like a meeting, never a guest as a small picture under the logo (a guest stands there without any host, A0).
 * Without a guest the layout stays as stageLayout() made it (a host big, two hosts as a pair). The live results stand
 * beside the call on a computer and under it on a phone (the page's CSS); the board's rules (stage_results.js).
 *
 * `without`: the viewer's own video id - a guest's own phone draws the others only (the hall never sends a page its own
 * camera; alone on the stage they see the results and their line "You're on the stage").
 *
 * callView(layout, {without}) → null (not a call of people: draw the layout as it is) | {
 *   ...layout,
 *   main: {kind: 'call', people: [{key, video, guest?}]},   // in this order on the page
 *   tiles: [],
 *   videos: {cameras: [ids], screen: null},                  // what the page's video receives, in the call's order
 * }
 */

export function callView(layout, { without = null } = {}) {
    if (layout?.show !== true || layout.layout !== 'call' || layout.scene !== 'host') {
        return null;
    }

    const tiles = Array.isArray(layout.tiles) ? layout.tiles : [];

    if (!tiles.some((tile) => tile?.guest === true)) {
        return null;
    }

    const main = layout.main ?? null;
    const hosts = main?.kind === 'pair'
        ? main.hosts.map((host) => ({ key: host.key, video: host.video }))
        : (main?.kind === 'video' && main.screen !== true ? [{ key: `host:${main.video}`, video: main.video }] : []);
    const people = [];

    for (const person of [...hosts, ...tiles.filter((tile) => tile.guest !== true), ...tiles.filter((tile) => tile.guest === true)]) {
        if (typeof person?.video === 'string' && person.video !== without && !people.some((one) => one.video === person.video)) {
            people.push({ key: person.key, video: person.video, ...(person.guest === true ? { guest: true } : {}) });
        }
    }

    return {
        ...layout,
        main: { kind: 'call', people },
        tiles: [],
        videos: { cameras: people.map((person) => person.video), screen: null },
    };
}
