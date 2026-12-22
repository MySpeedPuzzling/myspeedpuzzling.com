/**
 * The stage on the compete page (docs/features/online-competitions/venue-parts.md §3) - a panel on the seam (panels.js):
 * what the hosts show the whole event day - a host speaking, a slide, a shared screen, the results, a break.
 *
 * - **What it reads**: `GET /api/compete/{token}/stage` (src/Controller/Compete/ApiStageController.php, the URL on its
 *   mount element `data-compete-stage-url`): the same answer for everybody of the day, ids only. At once on mount, on the
 *   data-free signal `online.stage` (spread, ≥ 3 s apart - paced_reader.js), every 20 s without a live stream, POLL_MS after
 *   the last answer anyway, again in resumed(), and at the answer's `changesAtMs` - the moment the last host counts as
 *   gone, which nobody is left to signal. **At once when the server took this page's own Done or its undo** (saved():
 *   the stage waits for the Done there) and when the person's finish or result changed (update()).
 * - **What it shows** = stageLayout() (stage_layout.js, pure): the main part (a camera or the shared screen as a tile of
 *   the page's video, a slide `<img>`, the results, the break) and the smaller cameras. The hosts' names come from
 *   `people` (context.people()) - a host the viewer blocked has neither name nor picture, the voice stays.
 * - **Video** = the page's hall (compete_video_page.js stage()): the cameras and the screen of the layout, `live` = on
 *   air: only then its hosts are heard (host_voices.js), before the first answer nobody. Video down (no hall, the server unreachable): slides, results and
 *   messages go on, with "Video can't be reached. Slides and messages still work."
 * - **Where**: before the start, after Done, after the round, without an entry (SCREENS) - never while solving, never on
 *   a device that only films (context.device().look === 'camera').
 * - **Live** (venue-parts.md §3 "As built: Live"): the hosts' cameras, the puzzle cameras of the answer's `wall` (ids -
 *   their video ids from `people`, which gives one only to a viewer who may watch them) and the live results with the
 *   newest finish marked. LIVE_PUZZLES_PHONE puzzle cameras on a phone, LIVE_PUZZLES_COMPUTER from WIDE_QUERY on; the page's
 *   video receives exactly those, at the small layer, in the panel's own puzzle box. A board signal reads the stage (the
 *   wall: who finished leaves it) and the board again, paced like every signal; so does the round's clock changing
 *   (the round ended: nobody solves), and so does a time limit running out (one read END_READ_AFTER_MS after
 *   `round.endsAtMs` - nothing in the state changes then). No poll of its own. A device that only films asks for none.
 * - Typed text (names) is set as textContent only. No DOM at import; reading and timers are injected
 *   (tests/online-stage-harness.mjs).
 */

import { register } from './panels.js';
import { PacedReader } from './paced_reader.js';
import { initialsOf, LIVE_PUZZLES_COMPUTER, LIVE_PUZZLES_PHONE, stageLayout } from './stage_layout.js';
import { drawStageResults, newestRow, stageResults } from './stage_results.js';

export const SCREENS = Object.freeze(['waiting', 'finished', 'timeup', 'after', 'not_entered']);
export const STAGE_MESSAGE = 'online.stage';
export const URL_ATTRIBUTE = 'data-compete-stage-url';
export const POLL_MS = 30_000;
// Read this long after `changesAtMs`: the server's answer is kept 1 s
export const CHANGE_READ_AFTER_MS = 1200;
// Live: the wall is read this long after a time limit ended the round (the server's clock says ended by then)
export const END_READ_AFTER_MS = 1000;
// From here on the Live scene has room for LIVE_PUZZLES_COMPUTER puzzle cameras (the lounge's computer breakpoint)
export const WIDE_QUERY = '(min-width: 768px)';

function wideByDefault() {
    try {
        return globalThis.matchMedia?.(WIDE_QUERY)?.matches === true;
    } catch (e) {
        return false;
    }
}

/**
 * What of the page's state says the round's clock changed (it ended, a Reset): the Live scene's wall changes with it
 */
export function clockKey(state) {
    const round = state?.round ?? null;

    return JSON.stringify([round?.id ?? null, round?.stopwatchStatus ?? round?.status ?? null, round?.startedAtMs ?? null, round?.stoppedAtMs ?? null]);
}

/**
 * In how long the page reads again for the answer's `changesAtMs` - null: nothing to wait for, or no clock yet
 */
export function changeReadDelayMs(stage, serverNowMs) {
    if (!Number.isFinite(stage?.changesAtMs) || !Number.isFinite(serverNowMs)) {
        return null;
    }

    return Math.max(0, stage.changesAtMs - serverNowMs) + CHANGE_READ_AFTER_MS;
}

/**
 * The moment a time limit ends the round by itself - nothing changes in the state then (the clock was not stopped), so
 * the Live scene's wall would stay until the next read: null without a limit, once stopped, or long past
 */
export function roundEndsAtMs(state, serverNowMs) {
    const round = state?.round ?? null;
    const endsAtMs = round?.endsAtMs;

    if (!Number.isFinite(endsAtMs) || Number.isFinite(round?.stoppedAtMs) || !Number.isFinite(serverNowMs) || endsAtMs + END_READ_AFTER_MS <= serverNowMs) {
        return null;
    }

    return endsAtMs;
}

/**
 * What of the page's state decides whether this person may see the stage (StageAccess: solving or not)
 */
export function accessKey(state) {
    const entry = state?.entry ?? null;

    return JSON.stringify([state?.round?.id ?? null, entry?.finish?.eventId ?? null, entry?.taps ?? null, entry?.review ?? null, entry?.confirmedMomentMs ?? null, entry?.decidedByPerson ?? null, entry?.reportedPieces ?? null]);
}

export async function readStage(url, { fetch: request = (...args) => globalThis.fetch(...args) } = {}) {
    if (typeof url !== 'string' || url === '') {
        return null;
    }

    try {
        const response = await request(url, { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin' });

        if (!response.ok) {
            return null;
        }

        const data = await response.json();

        return data !== null && typeof data === 'object' && 'stage' in data ? data : null;
    } catch (e) {
        return null;
    }
}

export function createStagePanel({ fetch: request, readerOptions = {}, timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) }, wide = wideByDefault } = {}) {
    let context = null;
    let element = null;
    let parts = null;
    let reader = null;
    let poll = null;
    let change = null;
    // Live: one read at the moment a time limit ends the round (roundEndsAtMs()), for that moment only
    let ending = null;
    let endsAt = null;
    let refused = null;
    let access = null;
    let clock = null;
    let stage = null;
    let wall = [];
    let board = null;
    // The Live scene's newest finish: the result rows met since the first board (who → in which board)
    let seenRows = null;
    let boards = 0;
    let boardAsked = false;
    let offPeople = null;
    let people = null;
    let shown = false;

    const make = (tag, className = '') => {
        const node = element.ownerDocument.createElement(tag);

        if (className !== '') {
            node.className = className;
        }

        return node;
    };

    const t = (key) => {
        try {
            return context?.t?.(key) ?? key;
        } catch (e) {
            return key;
        }
    };

    const video = () => {
        try {
            return context?.video?.() ?? null;
        } catch (e) {
            return null;
        }
    };

    const filmingOnly = () => {
        try {
            return context?.device?.()?.look === 'camera';
        } catch (e) {
            return false;
        }
    };

    const build = () => {
        const card = make('section', 'compete-live-stage');
        card.setAttribute('aria-label', t('stage_title'));
        const main = make('div', 'compete-live-stage__main');
        const tiles = make('div', 'compete-live-stage__tiles');
        const caption = make('p', 'compete-live-stage__caption');
        const line = make('p', 'compete-live-stage__line');
        line.setAttribute('role', 'status');
        line.hidden = true;
        card.append(main, tiles, caption, line);
        element.replaceChildren(card);

        // The page's video puts the stage's tiles here (compete_video_page.js stage()) - one box, moved, never rebuilt
        const videoBox = make('div', 'compete-live-stage__video');
        // The Live scene: the hosts' box, the puzzle cameras' own box and the results - built once, only the results redrawn
        const live = make('div', 'compete-live-stage__live');
        const puzzleBox = make('div', 'compete-live-stage__puzzles');
        puzzleBox.setAttribute('aria-label', t('stage_live_puzzles'));
        const liveResults = make('section', 'compete-live-stage__live-results');

        return { card, main, tiles, caption, line, videoBox, live, puzzleBox, liveResults, mainKey: null, resultsKey: null };
    };

    const hostName = (ref) => {
        if (ref === null || typeof ref !== 'object' || ref.hidden === true || typeof ref.video !== 'string') {
            return '';
        }

        return people?.host?.(ref.video)?.name ?? '';
    };

    const draw = () => {
        if (element === null || parts === null) {
            return;
        }

        const page = video();
        const status = page?.loungeStatus?.() ?? null;
        const isLive = stage?.scene === 'live';
        const videoState = status === null ? null : {
            inHall: status.inHall === true,
            unreachable: status.unreachable === true,
            // Live only: whose camera the hall has now - a puzzle camera that is not there takes no place in the grid
            ...(isLive ? { cameras: hallCameras(page) } : {}),
        };
        const layout = stageLayout({
            stage,
            video: videoState,
            // `people` gives a video id only to a viewer who may watch that person - nobody else's picture is asked for
            wall: isLive ? wall.map((ref) => ({ kind: ref.kind, video: people?.personById?.(ref.id)?.video ?? null })) : [],
            puzzleSlots: safeWide() ? LIVE_PUZZLES_COMPUTER : LIVE_PUZZLES_PHONE,
        });
        // A device that only films shows no stage: nothing of the wall is asked for there either
        const puzzles = filmingOnly() ? [] : layout.puzzles.map((tile) => tile.video);

        // The page's video receives what the layout shows - and whether the hosts are heard, even when nothing shows
        try {
            page?.stage?.({
                cameras: layout.videos.cameras,
                screen: layout.videos.screen,
                live: stage?.live === true,
                container: parts.videoBox,
                puzzles,
                puzzleContainer: puzzles.length > 0 ? parts.puzzleBox : null,
            });
        } catch (e) {
            // The video never breaks the stage
        }

        shown = layout.show && !filmingOnly();
        parts.card.hidden = !shown;
        parts.card.dataset.scene = layout.scene ?? '';
        parts.card.dataset.main = layout.main?.kind === 'video' && layout.main.screen === true ? 'screen' : '';

        if (!shown) {
            return;
        }

        // By what the rows say: a name that arrives after the board, a corrected time
        const results = layout.main?.kind === 'results' ? stageResults(board, (id) => people?.personById?.(id) ?? null) : null;
        const mainKey = JSON.stringify([layout.main?.kind, layout.main?.video ?? layout.main?.slide?.id ?? null, layout.scene, results, layout.main?.kind === 'person' ? hostName(stage?.speaker ?? null) : null]);

        if (mainKey !== parts.mainKey) {
            parts.mainKey = mainKey;
            parts.resultsKey = null;
            const kind = layout.main?.kind ?? 'logo';

            if (kind === 'live') {
                // One structure for the whole scene: the hosts' box and the puzzle box stay (their videos keep playing)
                if (parts.videoBox.parentNode !== parts.live || parts.puzzleBox.parentNode !== parts.live) {
                    parts.live.replaceChildren(parts.videoBox, parts.puzzleBox, parts.liveResults);
                }

                if (parts.live.parentNode !== parts.main) {
                    parts.main.replaceChildren(parts.live);
                }
            } else if (kind === 'video') {
                parts.main.replaceChildren(parts.videoBox);
            } else if (kind === 'person') {
                // The speaker's camera is off, or their page comes back: their initials - never a frozen picture
                const box = make('div', 'compete-live-stage__person');
                const initials = make('span', 'compete-live-stage__initials');
                initials.setAttribute('aria-hidden', 'true');
                initials.textContent = initialsOf(hostName(stage?.speaker ?? null));

                if (initials.textContent === '') {
                    initials.classList.add('is-unnamed');
                }

                box.append(initials);
                parts.main.replaceChildren(box);
            } else if (kind === 'slide') {
                const img = make('img', 'compete-live-stage__slide');
                img.src = layout.main.slide.url;
                img.alt = t('stage_slide');
                img.decoding = 'async';

                if (layout.main.slide.width > 0 && layout.main.slide.height > 0) {
                    img.width = layout.main.slide.width;
                    img.height = layout.main.slide.height;
                }

                parts.main.replaceChildren(img);
            } else if (kind === 'results') {
                const title = make('h2', 'compete-live-stage__title');
                title.textContent = t('stage_results');
                parts.main.replaceChildren(title, drawStageResults(element.ownerDocument, results, { block: 'compete-live-stage', empty: t('stage_no_results') }));
            } else {
                const box = make('div', 'compete-live-stage__card');

                if (layout.logo !== null) {
                    const logo = make('img', 'compete-live-stage__logo');
                    logo.src = layout.logo;
                    logo.alt = '';
                    box.append(logo);
                }

                const words = make('p', 'compete-live-stage__words');
                words.textContent = kind === 'break' ? t('stage_break') : t('stage_on_air');
                box.append(words);
                parts.main.replaceChildren(box);
            }
        }

        if (layout.main?.kind === 'live') {
            drawLive(layout);
        } else {
            parts.videoBox.hidden = false;
        }

        // The small cameras stand in the video box too (the page's video puts its tiles there) - only the box moves
        if (layout.main?.kind === 'live') {
            parts.tiles.replaceChildren();
        } else if (layout.main?.kind !== 'video' && layout.tiles.length > 0) {
            if (parts.videoBox.parentNode !== parts.tiles) {
                parts.tiles.replaceChildren(parts.videoBox);
            }
        } else if (layout.main?.kind !== 'video') {
            parts.tiles.replaceChildren();
        }

        const speaker = hostName(stage?.speaker ?? null);
        parts.caption.textContent = speaker === '' ? '' : speaker;
        parts.caption.hidden = speaker === '';
        const away = layout.line === null && layout.main?.kind === 'person' && layout.main.away === true;
        parts.line.hidden = layout.line === null && !away;
        parts.line.textContent = layout.line !== null ? t('stage_video_down') : (away ? t('stage_host_away') : '');

        // The results scene (and Live) reads the board once it shows
        if ((layout.scene === 'results' || layout.scene === 'live') && !boardAsked) {
            boardAsked = true;
            readBoard();
        }
    };

    const hallCameras = (page) => {
        try {
            const list = page?.loungeCameras?.();

            return Array.isArray(list) ? list.map((entry) => entry?.identity).filter((identity) => typeof identity === 'string') : undefined;
        } catch (e) {
            return undefined;
        }
    };

    const safeWide = () => {
        try {
            return wide() === true;
        } catch (e) {
            return false;
        }
    };

    // The Live scene: the boxes say what they hold (the page's CSS lays them out), the results under or beside them
    const drawLive = (layout) => {
        parts.live.dataset.hosts = String(layout.tiles.length);
        parts.live.dataset.puzzles = String(layout.puzzles.length);
        parts.videoBox.hidden = layout.tiles.length === 0;
        parts.puzzleBox.hidden = layout.puzzles.length === 0;

        const rows = stageResults(board, (id) => people?.personById?.(id) ?? null);
        const newest = newestRow(rows, seenRows);
        const key = JSON.stringify([rows, newest]);

        if (key === parts.resultsKey) {
            return;
        }

        parts.resultsKey = key;
        const title = make('h2', 'compete-live-stage__title');
        title.textContent = t('stage_results');
        parts.liveResults.replaceChildren(title, drawStageResults(element.ownerDocument, rows, { block: 'compete-live-stage', empty: t('stage_no_results'), newest }));
    };

    // Which rows this page met in which board - the first board's are nobody's news
    const meetRows = () => {
        boards += 1;
        seenRows ??= new Map();

        for (const row of stageResults(board, (id) => people?.personById?.(id) ?? null)) {
            if (!seenRows.has(row.who)) {
                seenRows.set(row.who, boards === 1 ? 0 : boards);
            }
        }
    };

    const readBoard = async () => {
        try {
            const read = await context?.api?.board?.();

            if (read?.kind === 'ok') {
                board = read.data;
                meetRows();
            }
        } catch (e) {
            // The last answer stays
        }

        parts && (parts.mainKey = null);
        draw();
    };

    const serverNow = () => {
        try {
            return context?.clock?.serverNow?.() ?? null;
        } catch (e) {
            return null;
        }
    };

    // One timer after each answer: POLL_MS, or sooner at the moment the answer says it changes by itself
    const arm = () => {
        timers.clear(poll);
        timers.clear(change);
        const wait = changeReadDelayMs(stage, serverNow());
        poll = timers.set(() => reader?.signal(), POLL_MS);
        change = wait === null || wait >= POLL_MS ? null : timers.set(() => reader?.signal(), wait);
    };

    const url = () => element?.getAttribute?.(URL_ATTRIBUTE) ?? null;

    return {
        name: 'stage',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            stage = null;
            refused = null;
            access = null;
            clock = null;
            endsAt = null;
            wall = [];
            board = null;
            seenRows = null;
            boards = 0;
            boardAsked = false;
            parts = build();
            parts.card.hidden = true;
            people = typeof context.people === 'function' ? context.people() : null;
            offPeople = people?.onChange?.(() => draw()) ?? null;
            reader = new PacedReader({
                load: () => readStage(url(), request === undefined ? {} : { fetch: request }),
                onAnswer: (read) => {
                    if (read !== null) {
                        stage = read.stage ?? null;
                        refused = typeof read.refused === 'string' ? read.refused : null;
                        // The Live scene's puzzle cameras - each answer says them anew, none with a refusal or another scene
                        wall = stage?.scene === 'live' && refused === null && Array.isArray(read.wall)
                            ? read.wall.filter((ref) => ref?.kind === 'participant' && typeof ref.id === 'string').map((ref) => ({ kind: 'participant', id: ref.id.toLowerCase() }))
                            : [];
                    }

                    // Before drawing: whatever happens there, the page asks again
                    arm();

                    if (read !== null) {
                        if (stage?.scene !== 'results' && stage?.scene !== 'live') {
                            boardAsked = false;
                        }

                        draw();
                    }
                },
                streamLive: () => context?.streamLive?.() === true,
                ...readerOptions,
            });
            reader.start();
        },

        // The screen or the device changed (another device took the camera) - and the video's own state
        update(state) {
            const key = accessKey(state);

            // A finish, its undo or a result arrived with the state (another device, the host): may the person see it now?
            if (access !== null && key !== access) {
                reader?.readAtOnce();
            }

            access = key;

            // Live: the round's clock changed (it ended - nobody solves now): its wall, paced like a signal
            const nextClock = clockKey(state);

            if (clock !== null && nextClock !== clock && stage?.scene === 'live') {
                reader?.signal();
            }

            clock = nextClock;

            // ... and a time limit ends it with no change in the state: one read just after that moment
            const nextEnd = roundEndsAtMs(state, serverNow());

            if (nextEnd !== endsAt) {
                const now = serverNow();
                // An update seen past the end before the timer fired (a late timer, a throttled tab) still reads
                const endPassed = ending !== null && nextEnd === null && endsAt !== null && Number.isFinite(now) && endsAt + END_READ_AFTER_MS <= now;
                timers.clear(ending);
                ending = null;
                endsAt = nextEnd;

                if (endPassed && stage?.scene === 'live') {
                    reader?.signal();
                }

                if (nextEnd !== null && Number.isFinite(now)) {
                    ending = timers.set(() => {
                        ending = null;

                        if (stage?.scene === 'live') {
                            reader?.signal();
                        }
                    }, Math.max(0, nextEnd - now) + END_READ_AFTER_MS);
                }
            }

            draw();
        },

        saved() {
            reader?.readAtOnce();
        },

        received(data) {
            if (data?.type === STAGE_MESSAGE) {
                reader?.signal();
            } else if (data?.type === 'online.board' && (stage?.scene === 'results' || stage?.scene === 'live')) {
                boardAsked = false;
                reader?.signal();
            } else if (data?.type === 'online.board' && refused === 'still_solving') {
                // The board moved: it may be this person's own result
                reader?.signal();
            }
        },

        resumed() {
            reader?.resume();
        },

        unmount() {
            reader?.stop();
            reader = null;
            timers.clear(poll);
            timers.clear(change);
            timers.clear(ending);
            poll = null;
            change = null;
            ending = null;
            endsAt = null;
            offPeople?.();
            offPeople = null;

            try {
                video()?.stage?.({});
            } catch (e) {
                // Gone already
            }

            element?.replaceChildren();
            element = null;
            parts = null;
            context = null;
            people = null;
            stage = null;
            wall = [];
            board = null;
            seenRows = null;
        },

        /** For the harness: whether the stage shows now */
        isShown() {
            return shown;
        },
    };
}

register(createStagePanel());
