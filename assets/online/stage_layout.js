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
 * stageLayout({stage, video, results}) → {
 *   show,            // false: nothing to show (no stage, Off air without a slide, a draft) - the panel hides
 *   scene,           // 'host' | 'presentation' | 'results' | 'break' | null
 *   main,            // {kind: 'video', video} | {kind: 'slide', slide} | {kind: 'results'} | {kind: 'break'} | {kind: 'logo'}
 *   tiles,           // [{key, video, guest?}] - the smaller cameras beside the main part (hosts', then the spotlight's
 *                    //   guests - `guest: true`), the main one never twice
 *   videos,          // {cameras: [ids], screen: id|null} - what the page's video should receive for this layout
 *   line,            // null | 'video_down' - "Video can't be reached. Slides and messages still work."
 *   logo,            // the event's logo (a link) or null
 * }
 *
 * `video` = what the page's video can do: `{inHall: bool, unreachable: bool}` (compete_video_page.js loungeStatus()) or
 * null (no live video on this page) - a layout that needs a camera then shows the logo instead, with the line; slides,
 * results and the break never need it.
 */

export const MAX_TILES = 4;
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
    };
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

export function stageLayout({ stage = null, video = null } = {}) {
    const empty = { show: false, scene: null, main: null, tiles: [], videos: { cameras: [], screen: null }, line: null, logo: null };

    if (stage === null || typeof stage !== 'object') {
        return empty;
    }

    const scene = ['host', 'presentation', 'results', 'break'].includes(stage.scene) ? stage.scene : null;
    const logo = typeof stage.logo === 'string' && stage.logo !== '' ? stage.logo : null;

    if (scene === null) {
        return { ...empty, logo };
    }

    const videoWorks = video !== null && video.inHall === true && video.unreachable !== true;
    const cameras = (Array.isArray(stage.cameras) ? stage.cameras : []).map(refOf).filter(visible);
    const speaker = refOf(stage.speaker ?? null);
    const screen = refOf(stage.screen ?? null);
    const slide = slideOf(stage.slide ?? null);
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
    } else if (visible(speaker)) {
        main = { kind: 'video', video: speaker.video, screen: false };
        mainVideo = speaker.video;
        needsVideo = true;
    } else {
        // A host the viewer blocked speaks, or no camera of the speaker yet: the logo, the voice goes on
        main = { kind: 'logo' };
    }

    // The break shows no cameras; elsewhere every visible camera but the one already in the main part
    // People on the stage (§3): the spotlight's guests beside the hosts, at most MAX_GUESTS - the server lists only who
    // stands there now (nobody solving) and only while on air
    const guests = (Array.isArray(stage.spotlight) ? stage.spotlight : [])
        .map(refOf)
        .filter((ref) => ref !== null && ref.kind === 'participant' && visible(ref))
        .slice(0, MAX_GUESTS);
    const tiles = scene === 'break' ? [] : [
        ...cameras.filter((ref) => ref.video !== mainVideo).slice(0, MAX_TILES),
        ...guests.filter((ref) => ref.video !== mainVideo),
    ].map((ref) => ({ key: `${ref.kind}:${ref.video}`, video: ref.video, ...(ref.kind === 'participant' ? { guest: true } : {}) }));
    needsVideo ||= tiles.length > 0;

    if (needsVideo && !videoWorks) {
        return {
            show: true,
            scene,
            main: main.kind === 'video' ? { kind: 'logo' } : main,
            tiles: [],
            videos: { cameras: [], screen: null },
            line: 'video_down',
            logo,
        };
    }

    const videoCameras = [...tiles.map((tile) => tile.video)];

    if (main.kind === 'video' && main.screen === false) {
        videoCameras.unshift(main.video);
    }

    return {
        show: true,
        scene,
        main,
        tiles,
        videos: { cameras: videoCameras, screen: main.kind === 'video' && main.screen ? main.video : null },
        line: null,
        logo,
    };
}
