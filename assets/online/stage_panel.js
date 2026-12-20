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
 * - Typed text (names) is set as textContent only. No DOM at import; reading and timers are injected
 *   (tests/online-stage-harness.mjs).
 */

import { register } from './panels.js';
import { PacedReader } from './paced_reader.js';
import { stageLayout } from './stage_layout.js';

export const SCREENS = Object.freeze(['waiting', 'finished', 'timeup', 'after', 'not_entered']);
export const STAGE_MESSAGE = 'online.stage';
export const URL_ATTRIBUTE = 'data-compete-stage-url';
export const POLL_MS = 30_000;
export const RESULTS_ROWS = 10;
// Read this long after `changesAtMs`: the server's answer is kept 1 s
export const CHANGE_READ_AFTER_MS = 1200;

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

export function createStagePanel({ fetch: request, readerOptions = {}, timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) } } = {}) {
    let context = null;
    let element = null;
    let parts = null;
    let reader = null;
    let poll = null;
    let change = null;
    let refused = null;
    let access = null;
    let stage = null;
    let board = null;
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

        return { card, main, tiles, caption, line, videoBox, mainKey: null };
    };

    const hostName = (ref) => {
        if (ref === null || typeof ref !== 'object' || ref.hidden === true || typeof ref.video !== 'string') {
            return '';
        }

        return people?.host?.(ref.video)?.name ?? '';
    };

    const results = () => {
        const list = make('ol', 'compete-live-stage__results');
        const rows = Array.isArray(board?.rows) ? board.rows : [];

        for (const row of rows) {
            if (list.children.length >= RESULTS_ROWS || !Array.isArray(row?.ids) || row.state !== 'official' && row.state !== 'just_now') {
                continue;
            }

            const names = row.ids.map((id) => people?.personById?.(id)?.name ?? null);

            // Somebody the viewer blocked (or not known yet) - the row is not drawn, the places keep their numbers
            if (names.some((name) => typeof name !== 'string' || name === '')) {
                continue;
            }

            const item = make('li', 'compete-live-stage__result');
            const place = make('span', 'compete-live-stage__place');
            place.textContent = Number.isFinite(row.place) ? String(row.place) : '';
            const who = make('span', 'compete-live-stage__who');
            who.textContent = names.join(' + ');
            item.append(place, who);
            list.append(item);
        }

        if (list.children.length === 0) {
            const empty = make('p', 'compete-live-stage__empty');
            empty.textContent = t('stage_no_results');

            return empty;
        }

        return list;
    };

    const draw = () => {
        if (element === null || parts === null) {
            return;
        }

        const page = video();
        const status = page?.loungeStatus?.() ?? null;
        const layout = stageLayout({ stage, video: status === null ? null : { inHall: status.inHall === true, unreachable: status.unreachable === true } });

        // The page's video receives what the layout shows - and whether the hosts are heard, even when nothing shows
        try {
            page?.stage?.({ cameras: layout.videos.cameras, screen: layout.videos.screen, live: stage?.live === true, container: parts.videoBox });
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

        const mainKey = JSON.stringify([layout.main?.kind, layout.main?.video ?? layout.main?.slide?.id ?? null, layout.scene, board?.rows?.length ?? 0]);

        if (mainKey !== parts.mainKey) {
            parts.mainKey = mainKey;
            const kind = layout.main?.kind ?? 'logo';

            if (kind === 'video') {
                parts.main.replaceChildren(parts.videoBox);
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
                parts.main.replaceChildren(title, results());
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

        // The small cameras stand in the video box too (the page's video puts its tiles there) - only the box moves
        if (layout.main?.kind !== 'video' && layout.tiles.length > 0) {
            if (parts.videoBox.parentNode !== parts.tiles) {
                parts.tiles.replaceChildren(parts.videoBox);
            }
        } else if (layout.main?.kind !== 'video') {
            parts.tiles.replaceChildren();
        }

        const speaker = hostName(stage?.speaker ?? null);
        parts.caption.textContent = speaker === '' ? '' : speaker;
        parts.caption.hidden = speaker === '';
        parts.line.hidden = layout.line === null;
        parts.line.textContent = layout.line === null ? '' : t('stage_video_down');

        // The results scene reads the board once it shows
        if (layout.scene === 'results' && !boardAsked) {
            boardAsked = true;
            readBoard();
        }
    };

    const readBoard = async () => {
        try {
            const read = await context?.api?.board?.();
            board = read?.kind === 'ok' ? read.data : board;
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
            board = null;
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
                    }

                    // Before drawing: whatever happens there, the page asks again
                    arm();

                    if (read !== null) {
                        if (stage?.scene !== 'results') {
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
            draw();
        },

        saved() {
            reader?.readAtOnce();
        },

        received(data) {
            if (data?.type === STAGE_MESSAGE) {
                reader?.signal();
            } else if (data?.type === 'online.board' && stage?.scene === 'results') {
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
            poll = null;
            change = null;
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
            board = null;
        },

        /** For the harness: whether the stage shows now */
        isShown() {
            return shown;
        },
    };
}

register(createStagePanel());
