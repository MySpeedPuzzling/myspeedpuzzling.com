/**
 * The compete page's panels (docs/features/online-competitions/venue-parts.md §0 "The panel seam"): the stage, the live
 * board, the result window, the lounge, the messages, the winner's card, solving in advance - each a module of its own
 * inside the one document of the session.
 * assets/controllers/compete_controller.js only mounts them and passes the state on; it never knows a panel by name.
 *
 * **Adding a panel** (parts E, F, I, J):
 * 1. `assets/online/<name>_panel.js` calls register() below when it is imported. The compete controller imports every
 *    `*_panel.js` of this directory with its own chunk (require.context, synchronous - no request of its own).
 * 2. `templates/compete/_panels.html.twig` has the panel's empty mount element `data-compete-panel="<name>"`, `hidden`
 *    - all seven of venue-parts.md came with the seam.
 * 3. Its own texts, when it has any: `templates/compete/panels/_<name>_texts.html.twig` (one JSON object, like
 *    _texts.html.twig) on its mount element as `data-compete-panel-texts` - the one line of step 2. `context.t` / `tc`
 *    read them first, then the page's texts. CompeteTextsTest checks every t('…') / tc('…') of a `*_panel.js` against
 *    its partial and every text of the partial in all six locales.
 *
 * A panel module is in the compete chunk: what is heavy (an SDK, a big list) it loads with import() inside mount().
 *
 * A panel: `{name, screens, mount(element, context), update(state, {screen}), unmount()}`, optionally `received(data)`:
 * - `screens` = the compete page's screens it may show on (SCREENS: compete_flow.js screenFor() + `practice`);
 * - applies(screen, state), when the panel has it: on one of its screens, whether this state has it at all (the lounge
 *   beside "Get ready" only between two rounds) - false = as on a screen it does not allow;
 * - mount() when the shown screen allows it, then update() at once with the current state; update() on every state
 *   change and screen change while it is mounted (allowed → allowed is no new mount); unmount() when the screen no
 *   longer allows it and when the page goes. unmount() leaves its element as mount() found it;
 * - mount() may be async (a heavy part loaded by import()): the panel counts as mounted - shown, updated, sent stream
 *   messages - only once its promise resolved, then it gets one update() with the newest state and screen. Never two
 *   mount() calls at once: a screen that lets it go and allows it again meanwhile keeps the one in flight. Resolved
 *   after the screen let it go (or the page went): unmount() at once, the element stays hidden. Rejected: as a mount()
 *   that threw;
 * - received(data), when the panel has it: every message of the page's live stream (the round's stopwatch topic -
 *   `online.board`, `online.message`, `online.venue`… data-free signals, venue-parts.md §0) while it is mounted;
 * - resumed({sinceMs, atOnce}), when the panel has it: the page is back - shown again after it was hidden, online again, or its stream
 *   open again after a drop (the controller's visibilityChanged() / cameOnline() / the stream's state refresh) - while
 *   it is mounted: what was sent meanwhile came by no signal, a panel that reads reads again (paced_reader.js
 *   resume()). `sinceMs`: since when the page may have heard nothing (null: unknown), `atOnce`: only this page is back
 *   (it was hidden, asleep), no need to spread the read;
 * - the host shows the element while the panel is mounted and hides it otherwise (`hidden` - never a display utility
 *   on the element, HiddenAttributeDisplayUtilityTest);
 * - saved(), when the panel has it: the server took something this page recorded itself (POST …/events answered: a Done,
 *   its undo, pieces) - while it is mounted: what the server answers this person may be another thing now (the stage,
 *   still_solving until the Done is there);
 * - the context (the controller's panelContext()): `api` (compete_api.js), `clock` (clock_sync.js), `video()` (the
 *   page's live video - compete_video_page.js, which holds the hall room of live_session.js - or null), `t` / `tc`
 *   (its own texts, then the page's), `notify`, `participantId`, `preview` (an organiser's preview records nothing), `refresh()` (asks for
 *   the state now - after a panel changed something the state carries, e.g. the time-lapse switch).
 *
 * **A panel never breaks the page**: every call is caught (a returned promise's rejection too) and reported, the clock,
 * Finished and the other panels go on. A panel whose mount() threw (or rejected) stays down until the screen lets it go and allows
 * it again - render() runs 20 times a second, a retry on every frame would only repeat the error. Nothing here
 * navigates (the one-document rule): a panel changes its own element only.
 */

// Every screen the compete page shows (compete_flow.js screenFor(), and the controller's practice)
export const SCREENS = Object.freeze([
    'welcome',
    'checklist',
    'practice',
    'waiting',
    'countdown',
    'running',
    'finished',
    'timeup',
    'after',
    'no_round',
    'not_entered',
    'taken_over',
    'dead_link',
    'second_screen',
]);

// The mount elements of templates/compete/_panels.html.twig, and their panel's own texts (a JSON object)
export const PANEL_ATTRIBUTE = 'data-compete-panel';
export const PANEL_TEXTS_ATTRIBUTE = 'data-compete-panel-texts';

const NAME = /^[a-z][a-z0-9_]*$/;

/**
 * A list of panels in the order they registered. register() refuses what the host could not run: a missing name or
 * function, an unknown screen, a name taken twice - it throws, so the mistake shows where the panel is written.
 */
export function createRegistry() {
    const panels = new Map();

    return {
        register(panel) {
            if (panel === null || typeof panel !== 'object') {
                throw new TypeError('A panel is an object');
            }

            const { name, screens } = panel;

            if (typeof name !== 'string' || !NAME.test(name)) {
                throw new TypeError(`A panel needs a name of [a-z0-9_]: ${String(name)}`);
            }

            if (panels.has(name)) {
                throw new Error(`The panel "${name}" is registered already`);
            }

            if (!Array.isArray(screens) || screens.length === 0) {
                throw new TypeError(`The panel "${name}" needs the screens it may show on`);
            }

            for (const screen of screens) {
                if (!SCREENS.includes(screen)) {
                    throw new TypeError(`The panel "${name}" names an unknown screen: ${String(screen)}`);
                }
            }

            for (const method of ['mount', 'update', 'unmount']) {
                if (typeof panel[method] !== 'function') {
                    throw new TypeError(`The panel "${name}" needs ${method}()`);
                }
            }

            for (const method of ['received', 'resumed', 'saved', 'applies']) {
                if (panel[method] !== undefined && typeof panel[method] !== 'function') {
                    throw new TypeError(`The panel "${name}" has a ${method} that is not a function`);
                }
            }

            panels.set(name, panel);

            return panel;
        },

        list() {
            return [...panels.values()];
        },
    };
}

// The page's registry - what register() fills
const pageRegistry = createRegistry();

export function register(panel) {
    return pageRegistry.register(panel);
}

export function registeredPanels() {
    return pageRegistry;
}

/**
 * A mount element's own texts (`data-compete-panel-texts`, templates/compete/panels/_<name>_texts.html.twig) - an empty
 * object when it has none or they do not read.
 */
export function readPanelTexts(element) {
    try {
        const json = element?.getAttribute?.(PANEL_TEXTS_ATTRIBUTE) ?? null;
        const texts = json === null || json === '' ? null : JSON.parse(json);

        return texts !== null && typeof texts === 'object' && !Array.isArray(texts) ? texts : {};
    } catch (e) {
        return {};
    }
}

/**
 * A panel's `t` / `tc`: its own texts first, then the page's (`page()`, templates/compete/_texts.html.twig) - the same
 * rules as the controller's: a plain text gets its %placeholders% filled, a plural text ({message, locale},
 * browser_translation()) is chosen by the count; a missing text shows its key (t) or the count (tc).
 *
 * @param {object} own
 * @param {function(): object} page
 * @param {{fill: function(string, object): string, choose: function(string, number, string): (string|null)}} rules
 *        compete_flow.js fill(), translation_choice.js chooseTranslation()
 */
export function panelTexts(own, page, { fill, choose }) {
    const lookup = (key) => {
        if (own !== null && typeof own === 'object' && Object.prototype.hasOwnProperty.call(own, key)) {
            return own[key];
        }

        return page()?.[key];
    };

    return {
        t(key, params = {}) {
            const text = lookup(key);

            return typeof text === 'string' ? fill(text, params) : key;
        },
        tc(key, count, params = {}) {
            const text = lookup(key);
            const chosen = text !== null && typeof text === 'object' ? choose(text.message, count, text.locale) : null;

            return fill(chosen ?? String(count), params);
        },
    };
}

function defaultReport(error, { panel, phase }) {
    console.error(`Compete panel "${panel}" failed in ${phase}()`, error);
}

/**
 * Runs the panels of a registry on the page.
 *
 * @param {object} options
 * @param {{list: function(): object[]}} [options.registry]   createRegistry() - the page's own by default
 * @param {function(string): (Element|null)} options.element  the mount element of a panel's name, null when the page
 *                                                             has none (that panel then never mounts)
 * @param {function(string, Element): object} options.context  what mount() gets - built per panel when it mounts
 *                                                             (its name, its element: its own texts)
 * @param {function(*, {panel: string, phase: string}): void} [options.report]
 */
export function createPanelHost({ registry = pageRegistry, element, context, report = defaultReport }) {
    // name → slot: {panel, element, phase, keep, failed, latest, state, screen}
    // - phase: 'down' | 'mounting' (mount() resolves later) | 'mounted';
    // - keep: while mounting, whether the screen still allows the panel (false = clean up when the mount resolves);
    // - failed: mount() threw or rejected on this stretch of allowed screens;
    // - latest: the newest {state, screen} seen while mounting - its first update();
    // - state, screen: what the mounted panel was last given
    const slots = new Map();
    let closed = false;

    const tell = (name, phase, error) => {
        try {
            report(error, { panel: name, phase });
        } catch (e) {
            // A report must not break what it reports on
        }
    };

    const isThenable = (value) => value !== null && typeof value === 'object' && typeof value.then === 'function';

    // A panel's call: whatever it throws or rejects with is reported, never passed on
    const call = (panel, phase, run) => {
        try {
            const result = run();

            if (isThenable(result)) {
                result.then(undefined, (error) => tell(panel.name, phase, error));
            }
        } catch (error) {
            tell(panel.name, phase, error);
        }
    };

    // A question that breaks is a no - told once, the page asks on every frame
    const brokenQuestions = new Set();
    const applies = (panel, screen, state) => {
        if (typeof panel.applies !== 'function') {
            return true;
        }

        try {
            return panel.applies(screen, state) === true;
        } catch (error) {
            if (!brokenQuestions.has(panel.name)) {
                brokenQuestions.add(panel.name);
                tell(panel.name, 'applies', error);
            }

            return false;
        }
    };

    const slotOf = (panel) => {
        let slot = slots.get(panel.name);

        if (slot === undefined) {
            let found = null;

            try {
                found = element(panel.name) ?? null;
            } catch (e) {
                found = null;
            }

            slot = { panel, element: found, phase: 'down', keep: false, failed: false, latest: null, state: undefined, screen: undefined };
            slots.set(panel.name, slot);
        }

        return slot;
    };

    const unmount = (slot) => {
        slot.phase = 'down';
        slot.state = undefined;
        slot.screen = undefined;
        call(slot.panel, 'unmount', () => slot.panel.unmount());
        slot.element.hidden = true;
    };

    const update = (slot, screen, state) => {
        slot.state = state;
        slot.screen = screen;
        call(slot.panel, 'update', () => slot.panel.update(state, { screen }));
    };

    // mount() came to an end: mounted and given the newest state - or cleaned up when the screen (or the page) let it
    // go meanwhile, or down until the screen changes when it failed
    const settle = (slot, ok) => {
        const keep = slot.keep && !closed;
        const latest = slot.latest;
        slot.keep = false;
        slot.latest = null;

        if (!ok) {
            slot.phase = 'down';
            slot.failed = keep;
            slot.element.hidden = true;

            return;
        }

        if (!keep) {
            unmount(slot);

            return;
        }

        slot.phase = 'mounted';
        slot.element.hidden = false;
        update(slot, latest.screen, latest.state);
    };

    const mount = (slot, screen, state) => {
        slot.phase = 'mounting';
        slot.keep = true;
        slot.latest = { screen, state };
        let result;

        try {
            result = slot.panel.mount(slot.element, context(slot.panel.name, slot.element));
        } catch (error) {
            tell(slot.panel.name, 'mount', error);
            settle(slot, false);

            return;
        }

        if (!isThenable(result)) {
            settle(slot, true);

            return;
        }

        result.then(
            () => settle(slot, true),
            (error) => {
                tell(slot.panel.name, 'mount', error);
                settle(slot, false);
            },
        ).then(undefined, (error) => tell(slot.panel.name, 'mount', error));
    };

    return {
        /**
         * The shown screen and the current state, on every frame the page draws: panels leave first, then the ones the
         * screen allows mount (and get the state at once - an async mount() once it resolved), then the mounted ones
         * get what changed. Never throws.
         */
        sync(screen, state) {
            if (closed) {
                return;
            }

            let panels;

            try {
                panels = registry.list();
            } catch (e) {
                return;
            }

            const allowed = [];

            for (const panel of panels) {
                const slot = slotOf(panel);

                if (slot.element === null) {
                    continue;
                }

                if (panel.screens.includes(screen) && applies(panel, screen, state)) {
                    allowed.push(slot);
                } else {
                    slot.failed = false;

                    if (slot.phase === 'mounted') {
                        unmount(slot);
                    } else if (slot.phase === 'mounting') {
                        // Cleaned up when its mount() resolves
                        slot.keep = false;
                    }
                }
            }

            for (const slot of allowed) {
                if (slot.phase === 'mounted') {
                    if (slot.state !== state || slot.screen !== screen) {
                        update(slot, screen, state);
                    }
                } else if (slot.phase === 'mounting') {
                    // The one mount() in flight goes on - given the newest state when it resolves
                    slot.keep = true;
                    slot.latest = { screen, state };
                } else if (!slot.failed) {
                    mount(slot, screen, state);
                }
            }
        },

        /**
         * A message of the page's live stream, to every mounted panel with received() - not to one still mounting: the
         * messages are signals to read again, and its first update() comes right after its mount(). Never throws.
         */
        received(data) {
            if (closed) {
                return;
            }

            for (const slot of slots.values()) {
                if (slot.phase === 'mounted' && typeof slot.panel.received === 'function') {
                    call(slot.panel, 'received', () => slot.panel.received(data));
                }
            }
        },

        /**
         * The page is back (shown again, online again): every mounted panel with resumed() - one still mounting reads
         * anyway when its mount() resolves. Never throws.
         */
        resumed(away = {}) {
            if (closed) {
                return;
            }

            for (const slot of slots.values()) {
                if (slot.phase === 'mounted' && typeof slot.panel.resumed === 'function') {
                    call(slot.panel, 'resumed', () => slot.panel.resumed(away));
                }
            }
        },

        /**
         * The server took events of this page: every mounted panel with saved(). Never throws.
         */
        saved() {
            if (closed) {
                return;
            }

            for (const slot of slots.values()) {
                if (slot.phase === 'mounted' && typeof slot.panel.saved === 'function') {
                    call(slot.panel, 'saved', () => slot.panel.saved());
                }
            }
        },

        /**
         * The page goes: every mounted panel is unmounted (one still mounting when its mount() resolves), nothing mounts
         * again.
         */
        close() {
            if (closed) {
                return;
            }

            closed = true;

            for (const slot of slots.values()) {
                if (slot.phase === 'mounted') {
                    unmount(slot);
                } else if (slot.phase === 'mounting') {
                    slot.keep = false;
                }
            }
        },

        mounted() {
            return [...slots.values()].filter((slot) => slot.phase === 'mounted').map((slot) => slot.panel.name);
        },
    };
}
