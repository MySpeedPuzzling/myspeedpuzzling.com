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
 * - mount() when the shown screen allows it, then update() at once with the current state; update() on every state
 *   change and screen change while it is mounted (allowed → allowed is no new mount); unmount() when the screen no
 *   longer allows it and when the page goes. unmount() leaves its element as mount() found it;
 * - received(data), when the panel has it: every message of the page's live stream (the round's stopwatch topic -
 *   `online.board`, `online.message`, `online.venue`… data-free signals, venue-parts.md §0) while it is mounted;
 * - the host shows the element while the panel is mounted and hides it otherwise (`hidden` - never a display utility
 *   on the element, HiddenAttributeDisplayUtilityTest);
 * - the context (the controller's panelContext()): `api` (compete_api.js), `clock` (clock_sync.js), `video()` (the
 *   page's live video - compete_video_page.js, which holds the hall room of live_session.js - or null), `t` / `tc`
 *   (its own texts, then the page's), `notify`, `participantId`, `preview` (an organiser's preview records nothing).
 *
 * **A panel never breaks the page**: every call is caught (a returned promise's rejection too) and reported, the clock,
 * Finished and the other panels go on. A panel whose mount() threw stays down until the screen lets it go and allows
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

            if (panel.received !== undefined && typeof panel.received !== 'function') {
                throw new TypeError(`The panel "${name}" has a received that is not a function`);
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
        if (own !== null && typeof own === 'object' && Object.hasOwn(own, key)) {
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
    // name → {element, mounted, failed, state, screen} - `failed`: mount() threw on this stretch of allowed screens
    const slots = new Map();
    let closed = false;

    const tell = (name, phase, error) => {
        try {
            report(error, { panel: name, phase });
        } catch (e) {
            // A report must not break what it reports on
        }
    };

    // A panel's call: whatever it throws or rejects with is reported, never passed on
    const call = (panel, phase, run) => {
        try {
            const result = run();

            if (result !== null && typeof result === 'object' && typeof result.then === 'function') {
                result.then(undefined, (error) => tell(panel.name, phase, error));
            }

            return true;
        } catch (error) {
            tell(panel.name, phase, error);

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

            slot = { panel, element: found, mounted: false, failed: false, state: undefined, screen: undefined };
            slots.set(panel.name, slot);
        }

        return slot;
    };

    const unmount = (slot) => {
        slot.mounted = false;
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

    return {
        /**
         * The shown screen and the current state, on every frame the page draws: panels leave first, then the ones the
         * screen allows mount (and get the state at once), then the mounted ones get what changed. Never throws.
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

                if (panel.screens.includes(screen)) {
                    allowed.push(slot);
                } else {
                    slot.failed = false;

                    if (slot.mounted) {
                        unmount(slot);
                    }
                }
            }

            for (const slot of allowed) {
                if (slot.mounted) {
                    if (slot.state !== state || slot.screen !== screen) {
                        update(slot, screen, state);
                    }

                    continue;
                }

                if (slot.failed) {
                    continue;
                }

                if (!call(slot.panel, 'mount', () => slot.panel.mount(slot.element, context(slot.panel.name, slot.element)))) {
                    slot.failed = true;
                    slot.element.hidden = true;

                    continue;
                }

                slot.mounted = true;
                slot.element.hidden = false;
                update(slot, screen, state);
            }
        },

        /**
         * A message of the page's live stream, to every mounted panel with received(). Never throws.
         */
        received(data) {
            if (closed) {
                return;
            }

            for (const slot of slots.values()) {
                if (slot.mounted && typeof slot.panel.received === 'function') {
                    call(slot.panel, 'received', () => slot.panel.received(data));
                }
            }
        },

        /**
         * The page goes: every mounted panel is unmounted, nothing mounts again.
         */
        close() {
            if (closed) {
                return;
            }

            closed = true;

            for (const slot of slots.values()) {
                if (slot.mounted) {
                    unmount(slot);
                }
            }
        },

        mounted() {
            return [...slots.values()].filter((slot) => slot.mounted).map((slot) => slot.panel.name);
        },
    };
}
