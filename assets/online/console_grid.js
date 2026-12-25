/**
 * The moderators' console of an online round with live video (docs/features/online-competitions/README.md §5.12 "The
 * moderator console", contract phase-1b.md stream VM) - the grid's pure rules, no DOM, pinned by
 * tests/online-console-harness.mjs:
 *
 * - orderTiles(): what matters first - the finished, the newest finish on top (a Finished tap, or in a round whose
 *   detection is `on` raised hands the phone detected) -, then everybody else in the order given (online_live's: by
 *   name);
 * - pageOf(): one page of PAGE_SIZE tiles, the page asked for kept within the pages there are;
 * - subscriptionPlan(): which puzzle cameras the console receives, and how large - the page's tiles at the smallest
 *   simulcast layer (180p), the spotlight at the top one, nothing else: a camera nobody watches is not sent at all
 *   (the console subscribes to the page only; dynacast pauses the layers nobody receives on the phone);
 * - tileVideoState(): what a tile shows in place of the video, and why;
 * - stepSpotlight(): the camera before / after the spotlit one, in the console's order;
 * - orderHeld(), heldOrder(), movedOnPage(), isFreshTile(): a tile never moves under the host's pointer
 *   (venue-parts.md §3 "As built: the control room's tiles stand still") - while the host is at the grid the tiles
 *   keep their places and only change their state; the new order comes once they are away from it, and a click on a
 *   tile that moved a moment ago does nothing (FreshControls of the venue page, online_venue_live.js).
 */

export const PAGE_SIZE = 25;

// The host was at the grid this recently (pointer, keys, wheel): the order is still held - the rows' HOLD_ORDER_MS
// (online_control_controller.js) and the venue's HeldList QUIET_MS
export const HOLD_ORDER_MS = 3000;
// A tile that moved this recently: a click on it meant what stood there before (FreshControls' FRESH_MS)
export const FRESH_TILE_MS = 700;

// A tile asks for the small layer (realtimekit_session.js cameraLayers())
export const TILE_DIMENSIONS = Object.freeze({ width: 320, height: 180 });

// The spotlight asks for the top layer (the camera's own resolution, at least 720p)
export const SPOTLIGHT_DIMENSIONS = Object.freeze({ width: 1280, height: 720 });

export const LAYER_LOW = 'low';
export const LAYER_HIGH = 'high';

function finishMomentOf(item) {
    if (item?.view?.finished !== true) {
        return null;
    }

    // The view's finish (a detected one counts - review_control.js participantView()), else the tap's
    const moment = item?.view?.finishMomentMs ?? item?.participant?.finish?.momentMs;

    // Finished without a known moment: after every known one
    return typeof moment === 'number' && Number.isFinite(moment) ? moment : -Infinity;
}

/**
 * The console's order of the grid's items ({participant, view}): the finished first, the newest tap on top (a tie keeps
 * the given order), then the rest in the given order.
 *
 * @param {Array<{participant: object, view: object}>} items
 * @returns {Array<{participant: object, view: object}>} a new array
 */
export function orderTiles(items) {
    const finished = [];
    const rest = [];

    (Array.isArray(items) ? items : []).forEach((item, index) => {
        const moment = finishMomentOf(item);

        if (moment === null) {
            rest.push(item);
        } else {
            finished.push({ item, index, moment });
        }
    });

    finished.sort((a, b) => (b.moment === a.moment ? a.index - b.index : (b.moment > a.moment ? 1 : -1)));

    return [...finished.map((entry) => entry.item), ...rest];
}

/**
 * Whether the grid keeps its order now: the pointer is over the grid or the spotlight, the host touched either within
 * HOLD_ORDER_MS (a move, a press, a key, the wheel - leaving counts as a touch), the spotlight is open (← → walk the
 * order the host sees), or a "Bring to the stage" / "Thank you" waits for its answer. Nothing drawn yet = nothing to hold.
 *
 * @param {{drawn?: boolean, pointerInside?: boolean, touchedAtMs?: number, nowMs?: number, spotlightOpen?: boolean, busy?: boolean}} state
 */
export function orderHeld({ drawn = false, pointerInside = false, touchedAtMs = -Infinity, nowMs = 0, spotlightOpen = false, busy = false } = {}) {
    if (drawn !== true) {
        return false;
    }

    return pointerInside === true || spotlightOpen === true || busy === true || nowMs - touchedAtMs < HOLD_ORDER_MS;
}

/**
 * The ids in the order the grid shows while held: every id shown now keeps its place (a finisher stays where they are,
 * somebody a filter would take away stays too while still in the round - `present`), new ones come at the end in the
 * console's order. Nobody moves, so no page boundary moves either. `held` null = the console's order as it is.
 *
 * @param {string[]} orderedIds the console's order now (orderTiles() of the shown tiles)
 * @param {string[]|null} held the ids as drawn last
 * @param {Iterable<string>} present everybody who may still have a tile (the round's participants)
 * @returns {string[]}
 */
export function heldOrder(orderedIds, held, present = orderedIds) {
    const ordered = Array.isArray(orderedIds) ? orderedIds : [];

    if (!Array.isArray(held)) {
        return [...ordered];
    }

    const there = new Set(present);
    ordered.forEach((id) => there.add(id));
    const kept = held.filter((id) => there.has(id));
    const keptSet = new Set(kept);

    return [...kept, ...ordered.filter((id) => !keptSet.has(id))];
}

/**
 * The tiles of a page that stand somewhere else than they stood on the same page before (moved, or new there) - empty
 * when the page itself changed (the host turned it: nothing moved under them) or nothing was drawn before
 *
 * @param {{page: number, ids: string[]}|null} before
 * @param {{page: number, ids: string[]}} after
 * @returns {string[]}
 */
export function movedOnPage(before, after) {
    if (!before || !after || before.page !== after.page || !Array.isArray(before.ids) || before.ids.length === 0) {
        return [];
    }

    const ids = Array.isArray(after.ids) ? after.ids : [];

    return ids.filter((id, index) => before.ids[index] !== id);
}

/**
 * A click on this tile is the second half of something aimed at what stood there before (`movedAtMs` = when it moved)
 */
export function isFreshTile(movedAtMs, nowMs) {
    return typeof movedAtMs === 'number' && nowMs - movedAtMs < FRESH_TILE_MS;
}

/**
 * One page of the ordered items. A page out of range is the nearest page there is (the grid shrank meanwhile).
 *
 * @returns {{items: Array, page: number, pages: number, from: number, to: number, total: number}} `from` / `to` count
 *          from 1 (`from` 0 on an empty grid)
 */
export function pageOf(items, page = 0, pageSize = PAGE_SIZE) {
    const list = Array.isArray(items) ? items : [];
    const size = Number.isInteger(pageSize) && pageSize > 0 ? pageSize : PAGE_SIZE;
    const pages = Math.max(1, Math.ceil(list.length / size));
    const current = Math.min(Math.max(0, Number.isInteger(page) ? page : 0), pages - 1);
    const start = current * size;
    const slice = list.slice(start, start + size);

    return {
        items: slice,
        page: current,
        pages,
        from: slice.length === 0 ? 0 : start + 1,
        to: start + slice.length,
        total: list.length,
    };
}

/**
 * The page a participant is on in the ordered ids - null when they are not there
 */
export function pageWith(orderedIds, participantId, pageSize = PAGE_SIZE) {
    const index = Array.isArray(orderedIds) ? orderedIds.indexOf(participantId) : -1;
    const size = Number.isInteger(pageSize) && pageSize > 0 ? pageSize : PAGE_SIZE;

    return index < 0 ? null : Math.floor(index / size);
}

/**
 * Which cameras the console receives: participant id → LAYER_LOW (a tile of the page) or LAYER_HIGH (the spotlight,
 * wherever its tile is). Everybody else: not received.
 *
 * @param {string[]} pageIds
 * @param {string|null} spotlightId
 * @returns {Map<string, string>}
 */
export function subscriptionPlan(pageIds = [], spotlightId = null) {
    const plan = new Map();

    for (const id of Array.isArray(pageIds) ? pageIds : []) {
        if (typeof id === 'string' && id !== '') {
            plan.set(id, LAYER_LOW);
        }
    }

    if (typeof spotlightId === 'string' && spotlightId !== '') {
        plan.set(spotlightId, LAYER_HIGH);
    }

    return plan;
}

/**
 * The video size a layer asks for (the publication's setVideoDimensions())
 */
export function dimensionsFor(layer) {
    return layer === LAYER_HIGH ? { ...SPOTLIGHT_DIMENSIONS } : { ...TILE_DIMENSIONS };
}

/**
 * What a tile shows about its video:
 * - `connecting`: the console is not in the hall (yet, or again);
 * - `unreachable`: it is not, and the video server could not be reached for a while (console_room.js);
 * - `in_studio`: the participant's camera device is not in the hall because it is in the studio (an invitation they
 *   joined - the phone moved there);
 * - `not_joined`: the participant's camera device is not in the hall;
 * - `no_camera`: it is, but publishes no camera (its camera could not be published, or it has none);
 * - `paused`: the camera is muted (a phone's page in the background, say);
 * - `loading`: received, the first frame not there yet;
 * - `playing`.
 *
 * @param {{connected?: boolean, entry?: object|null, playing?: boolean, inStudio?: boolean, unreachable?: boolean}} state `entry`: the
 *        participant's camera device in the room (live_session.js withPeople()), its `camera` a publication or
 *        null; `inStudio`: their invitation to the studio is joined
 */
export function tileVideoState({ connected = false, entry = null, playing = false, inStudio = false, unreachable = false } = {}) {
    if (connected !== true) {
        return unreachable === true ? 'unreachable' : 'connecting';
    }

    if (!entry) {
        return inStudio === true ? 'in_studio' : 'not_joined';
    }

    const camera = entry.camera ?? null;

    if (!camera) {
        return 'no_camera';
    }

    if (camera.isMuted === true) {
        return 'paused';
    }

    return playing === true ? 'playing' : 'loading';
}

/**
 * The camera `step` places after (1) / before (-1) the spotlit one in the console's order - the same one at either
 * end, null when the spotlit one is not in the order (any more)
 */
export function stepSpotlight(orderedIds, currentId, step) {
    const ids = Array.isArray(orderedIds) ? orderedIds : [];
    const index = ids.indexOf(currentId);

    if (index < 0) {
        return null;
    }

    const next = Math.min(ids.length - 1, Math.max(0, index + (step < 0 ? -1 : 1)));

    return ids[next];
}
