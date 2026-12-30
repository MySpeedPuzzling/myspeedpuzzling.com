/**
 * What the stage shows, as a pure function (docs/features/online-competitions/venue-parts.md §3, "Keep the door open"
 * rule 3): state in, layout out - no DOM, no session, no fetch. The participant's stage panel (stage_panel.js) and the
 * hosts' preview (online_stage_controller.js) draw what it returns; a later program page or a broadcast can take the
 * same layout without either.
 *
 * Every source is a typed reference `{kind: "participant"|"host"|"camera", video, hidden?}` (OnlineStageView): the
 * layout never asks which kind it is to place it - a venue camera (`camera`, reserved) is placed like a host's camera.
 * `video` is the source's id in the day's hall; `hidden` = a host the viewer blocked: their voice stays, no tile.
 *
 * stageLayout({stage, video, wall, puzzleSlots}) → {
 *   show,            // false: nothing to show (no stage, Off air without a slide, a draft) - the panel hides
 *   scene,           // 'host' | 'presentation' | 'results' | 'break' | 'live' | null
 *   layout,          // 'call' | 'presentation' | null - the Stage's (A) word for it, null on the Broadcast (LAYOUTS below)
 *   empty,           // true: a Stage call nobody is in (show false)
 *   main,            // {kind: 'video', video} | {kind: 'slide', slide} | {kind: 'results'} | {kind: 'break'} | {kind: 'logo'}
 *                    // | {kind: 'live'} (the hosts' tiles, the puzzle cameras and the live results together)
 *                    // | {kind: 'person', video, away} (the speaker without a picture - `cameraOff` or `away` on the
 *                    //   reference: their initials, initialsOf(); away = "back in a moment")
 *                    // | {kind: 'pair', hosts: [{key, video}, {key, video}]} (two hosts, both with a picture: two equal
 *                    //   tiles - a host and a commentator. Ordered by their video id, never by the server's order, so
 *                    //   neither moves when the other joins again or speaks; who speaks is the page's ring, not the layout)
 *   tiles,           // [{key, video, guest?}] - the smaller cameras beside the main part (hosts', then the spotlight's
 *                    //   guests - `guest: true`), the main one never twice, never one without a picture
 *   heard,           // [{key, id, video}] - the spotlight's guests without a picture (`cameraOff`): heard, never a tile - the
 *                    //   page names them in a small pill (stage_heard.js). None on a break or without the video (no voices)
 *   puzzles,         // [{key, video}] - Live only: the puzzle cameras of people still solving, at most `puzzleSlots`
 *   videos,          // {cameras: [ids], screen: id|null} - what the page's video should receive for this layout
 *   line,            // null | 'video_down' - "Video can't be reached. Slides and messages still work."
 *   logo,            // the event's logo (a link) or null
 * }
 *
 * `video` = what the page's video can do: `{inHall: bool, unreachable: bool, cameras?: [ids]}` (compete_video_page.js
 * loungeStatus(); `cameras` = whose camera the hall has now, absent = not known) or null (no live video on this page) - a
 * layout that needs a camera then shows the logo instead, with the line; slides, results and the break never need it.
 * `noPart: true` = this page has no part in the video and never joins it (loungeStatus() `videoRole` false: a pair's
 * phone that only follows the one that competes, a page without an entry) - the logo without the line: nothing is down
 * there, and "Video can't be reached" would stand on that phone the whole evening (sandbox walk 2026-12-23).
 *
 * **Live** (venue-parts.md §3 "As built: Live"): `wall` = the puzzle cameras the server lets this viewer watch, typed
 * references `{kind: 'participant', video}` in the server's order (LoungeWall; `video` null = no picture for this viewer -
 * left out). The first `puzzleSlots` of them whose camera the hall has fill the grid (LIVE_PUZZLES_PHONE on a phone,
 * LIVE_PUZZLES_COMPUTER on a computer - the page says which); a camera that is not there takes no slot. Every other
 * scene ignores `wall`: no puzzle camera is ever received for it. Video down: the results alone, with the line.
 */

export const MAX_TILES = 4;
export const LIVE_PUZZLES_PHONE = 4;
export const LIVE_PUZZLES_COMPUTER = 9;
// "At most 4 people beside the hosts" (§3 "People on the stage", StageGuests::MAX)
export const MAX_GUESTS = 4;

const KINDS = ['participant', 'host', 'camera'];

function refOf(value) {
    if (value === null || typeof value !== 'object' || !KINDS.includes(value.kind)) {
        return null;
    }

    return {
        kind: value.kind,
        video: typeof value.video === 'string' && value.video !== '' ? value.video : null,
        hidden: value.hidden === true,
        // A host on the stage with no picture now: the camera turned off, or the page coming back after a reload
        noPicture: value.cameraOff === true || value.away === true,
        away: value.away === true,
    };
}

/**
 * A host without a picture is drawn by the initials of their name ("Anna Host" → "AH", "#LXTXPK" → "LX") - '' without
 * a name: the page draws a person's outline instead
 */
export function initialsOf(name) {
    const words = String(name ?? '').replace(/^#/, '').trim().split(/\s+/).filter((word) => word !== '');

    if (words.length === 0) {
        return '';
    }

    const letters = words.length === 1 ? [...words[0]].slice(0, 2) : [[...words[0]][0], [...words[words.length - 1]][0]];

    return letters.join('').toLocaleUpperCase();
}

function slideOf(value) {
    if (value === null || typeof value !== 'object' || typeof value.url !== 'string' || value.url === '') {
        return null;
    }

    return {
        id: typeof value.id === 'string' ? value.id : '',
        url: value.url,
        width: Number.isFinite(value.width) ? value.width : 0,
        height: Number.isFinite(value.height) ? value.height : 0,
    };
}

const visible = (ref) => ref !== null && ref.hidden === false && ref.video !== null;

/**
 * The Live scene's grid: the wall's cameras this viewer may see, in its order, each once, only those the hall has (when
 * the page knows), at most `slots`
 */
function puzzlesOf(wall, video, slots) {
    const inHall = Array.isArray(video?.cameras) ? new Set(video.cameras) : null;
    const max = Number.isInteger(slots) && slots > 0 ? slots : LIVE_PUZZLES_PHONE;
    const seen = new Set();
    const puzzles = [];

    for (const ref of (Array.isArray(wall) ? wall : []).map(refOf)) {
        if (puzzles.length >= max) {
            break;
        }

        if (!visible(ref) || ref.kind !== 'participant' || seen.has(ref.video) || (inHall !== null && !inHall.has(ref.video))) {
            continue;
        }

        seen.add(ref.video);
        puzzles.push({ key: `${ref.kind}:${ref.video}`, video: ref.video });
    }

    return puzzles;
}

/**
 * The Stage (A) of a day (venue-parts.md §3 "As built: A0"): the answer says `layout` 'call' (whoever joined, a
 * Meet-like call) or 'presentation' (a slide or a shared screen, the cameras small) beside `scene`, which stays in the
 * words of the release before ('host' for the call) so pages open at the deploy draw it as before. Absent = the
 * Broadcast (B) or an older answer: null. A call with nobody in it is `empty` - the panel hides as for no stage; how a
 * page says "The stage is empty" is the Stage's builder's (A2), never a new scene.
 */
export const LAYOUTS = ['call', 'presentation'];

const layoutOf = (stage) => (LAYOUTS.includes(stage?.layout) ? stage.layout : null);

export function stageLayout({ stage = null, video = null, wall = [], puzzleSlots = LIVE_PUZZLES_PHONE } = {}) {
    const empty = { show: false, scene: null, layout: null, empty: false, main: null, tiles: [], heard: [], puzzles: [], videos: { cameras: [], screen: null }, line: null, logo: null };

    if (stage === null || typeof stage !== 'object') {
        return empty;
    }

    const scene = ['host', 'presentation', 'results', 'break', 'live'].includes(stage.scene) ? stage.scene : null;
    const logo = typeof stage.logo === 'string' && stage.logo !== '' ? stage.logo : null;
    const layout = layoutOf(stage);

    if (scene === null) {
        return { ...empty, layout, empty: layout === 'call', logo };
    }

    const videoWorks = video !== null && video.inHall === true && video.unreachable !== true;
    const cameras = (Array.isArray(stage.cameras) ? stage.cameras : []).map(refOf).filter(visible);
    const speaker = refOf(stage.speaker ?? null);
    const screen = refOf(stage.screen ?? null);
    const slide = slideOf(stage.slide ?? null);
    // Exactly two hosts on the stage, both seen: side by side as equals (Jan, 2026-12-22: "usually commentator + host").
    // Three or more keep the speaker big; one without a picture keeps the speaker's rule too (their initials)
    // Host + co-host only: a venue camera beside a host stays the host's small tile
    const pair = cameras.length === 2 && cameras.every((ref) => ref.kind === 'host' && !ref.noPicture)
        ? [...cameras].sort((a, b) => (a.video < b.video ? -1 : (a.video > b.video ? 1 : 0)))
        : null;
    let main;
    let mainVideo = null;
    let needsVideo = false;

    if (scene === 'presentation' && visible(screen)) {
        main = { kind: 'video', video: screen.video, screen: true };
        mainVideo = screen.video;
        needsVideo = true;
    } else if (scene === 'presentation' && slide !== null) {
        main = { kind: 'slide', slide };
    } else if (scene === 'results') {
        main = { kind: 'results' };
    } else if (scene === 'break') {
        main = { kind: 'break' };
    } else if (scene === 'live') {
        main = { kind: 'live' };
    } else if (pair !== null) {
        main = { kind: 'pair', hosts: pair.map((ref) => ({ key: `${ref.kind}:${ref.video}`, video: ref.video })) };
        needsVideo = true;
    } else if (visible(speaker) && speaker.noPicture) {
        // Camera off or coming back: their initials, never a frozen or black picture - the voice goes on
        main = { kind: 'person', video: speaker.video, away: speaker.away };
        mainVideo = speaker.video;
    } else if (visible(speaker)) {
        main = { kind: 'video', video: speaker.video, screen: false };
        mainVideo = speaker.video;
        needsVideo = true;
    } else {
        // A host the viewer blocked speaks, or no camera of the speaker yet: the logo, the voice goes on
        main = { kind: 'logo' };
    }

    // The break shows no cameras, the pair has both hosts in the main part; elsewhere every visible camera but the main one
    // People on the stage (§3): the spotlight's guests beside the hosts, at most MAX_GUESTS - the server lists only who
    // stands there now (nobody solving) and only while on air. One whose table nobody may see yet (`cameraOff`) is heard only
    const spotlight = (Array.isArray(stage.spotlight) ? stage.spotlight : [])
        .map((value) => ({ ref: refOf(value), id: typeof value?.id === 'string' ? value.id.toLowerCase() : null }))
        .filter(({ ref }) => ref !== null && ref.kind === 'participant' && visible(ref));
    const guests = spotlight.filter(({ ref }) => !ref.noPicture).map(({ ref }) => ref).slice(0, MAX_GUESTS);
    const heard = scene === 'break' || !videoWorks ? [] : spotlight
        .filter(({ ref }) => ref.noPicture)
        .slice(0, MAX_GUESTS)
        .map(({ ref, id }) => ({ key: `${ref.kind}:${ref.video}`, id, video: ref.video }));
    const tiles = scene === 'break' ? [] : [
        ...(main.kind === 'pair' ? [] : cameras.filter((ref) => ref.video !== mainVideo && !ref.noPicture).slice(0, MAX_TILES)),
        ...guests.filter((ref) => ref.video !== mainVideo),
    ].map((ref) => ({ key: `${ref.kind}:${ref.video}`, video: ref.video, ...(ref.kind === 'participant' ? { guest: true } : {}) }));
    // The puzzle cameras: the Live scene's alone - and never of a camera the hall does not have
    const puzzles = scene === 'live' ? puzzlesOf(wall, video, puzzleSlots) : [];
    needsVideo ||= tiles.length > 0 || puzzles.length > 0;

    if (needsVideo && !videoWorks) {
        return {
            show: true,
            scene,
            layout,
            empty: false,
            main: main.kind === 'video' || main.kind === 'pair' ? { kind: 'logo' } : main,
            tiles: [],
            heard: [],
            puzzles: [],
            videos: { cameras: [], screen: null },
            line: video?.noPart === true ? null : 'video_down',
            logo,
        };
    }

    const videoCameras = [...tiles.map((tile) => tile.video)];

    if (main.kind === 'video' && main.screen === false) {
        videoCameras.unshift(main.video);
    } else if (main.kind === 'pair') {
        // The two hosts first, then the people on the stage (§3) - the page orders the stage's tiles by this list
        videoCameras.unshift(...main.hosts.map((host) => host.video));
    }

    return {
        show: true,
        scene,
        layout,
        empty: false,
        main,
        tiles,
        heard,
        puzzles,
        videos: { cameras: videoCameras, screen: main.kind === 'video' && main.screen ? main.video : null },
        line: null,
        logo,
    };
}
