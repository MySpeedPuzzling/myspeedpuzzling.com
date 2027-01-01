/**
 * Webpack loader for @cloudflare/realtimekit (webpack.config.js): gives the SDK a `navigator` of its own that knows no
 * device names (assets/online/realtimekit_navigator.js says why) and marks the module, so that realtimekit_session.js
 * starts no SDK that was built without it. It also puts the calls of assets/online/realtimekit_layers.js into it (which
 * layer of a camera a tile gets, what our own camera sends - that module says why): the SDK has no setting for them.
 *
 * The built file says that it was modified (MODIFIED), as the SDK's licence asks (Apache-2.0).
 *
 * An SDK that reaches the browser's navigator another way stops the build: check again what it sends
 * (docs/features/online-competitions/venue.md §2.7). So does one whose code changed at one of OUR_CALLS (§2.1 "Layers").
 */
const path = require('node:path');

const NAVIGATOR_MODULE = path.resolve(__dirname, '../online/realtimekit_navigator.js');
const MARK = 'WITHOUT_DEVICE_NAMES';
const ANOTHER_WAY = /\b(?:window|globalThis|self|top|parent|frames|defaultView)\s*\??\.?\s*(?:\[\s*["'`])?navigator\b|\bMediaDevices\b\s*\.\s*prototype/;

const LAYERS_MODULE = path.resolve(__dirname, '../online/realtimekit_layers.js');
// [what it does, the SDK's code, how often it is there, ours]
const OUR_CALLS = [
    [
        'a new subscription\'s layer',
        /(const \{ producingPeerId: \w+, producerId: \w+, producingTransportId: \w+ \} = (\w+), \w+ = \{\s*simulcast: )\{\s*preferredRid: "f",\s*priorityOrdering: "asciibetical",\s*ridNotAvailable: "asciibetical"\s*\}/g,
        1,
        (_, before, producer) => `${before}simulcastOf(${producer})`,
    ],
    [
        'a changed layer',
        /simulcast: \{\s*preferredRid: (\w+) === 0 \? "q" : "h",\s*priorityOrdering: "asciibetical",\s*ridNotAvailable: "asciibetical"\s*\}/g,
        1,
        (_, layer) => `simulcast: simulcastLayer(${layer})`,
    ],
    ['the room\'s controller', /m\(this, "updateConsumerSpatialLayers", /g, 1, (call) => `keepRoom(this), ${call}`],
    ['the sender of a camera', /this\.pc\.addTransceiver\((?=\w+, )/g, 3, () => 'addSender(this.pc, '],
    // Only used, not changed: the module calls them on the controller
    ...['m(this, "videoPeerConsumerMap", ', 'get roomNodeClient() {', 'closeConsumersById(t) {', 'getConsumers() {', '\n  scheduleSyncConsumers(t) {', 'this.peerId = r.producingPeerId'].map((code) => [code.trim(), code, 1, null]),
];

// Apache License 2.0, 4(b): a modified file says so. `@license` keeps it through the minifier, with the SDK's own notices
// (the chunk's .LICENSE.txt)
const MODIFIED = '/*! @license @cloudflare/realtimekit (Apache-2.0) - modified by MySpeedPuzzling: no device names, our own camera layers (assets/build/realtimekit-navigator-loader.js) */';

function withOurCalls(source, layersModule) {
    let built = source;

    for (const [what, code, times, ours] of OUR_CALLS) {
        const found = typeof code === 'string' ? built.split(code).length - 1 : [...built.matchAll(code)].length;

        if (found !== times) {
            throw new Error(`@cloudflare/realtimekit changed at "${what}" (${found} instead of ${times}): read assets/online/realtimekit_layers.js and venue.md §2.1 "Layers" again`);
        }

        built = ours === null ? built : built.replace(code, ours);
    }

    // All on the first line, as above
    return `${MODIFIED} import { addSender, keepRoom, simulcastLayer, simulcastOf } from ${JSON.stringify(layersModule)}; ${built}`;
}

function withQuietNavigator(source, navigatorModule) {
    const found = ANOTHER_WAY.exec(source);

    if (found !== null) {
        throw new Error(`@cloudflare/realtimekit reads the browser's navigator as "${found[0]}": the names of people's devices could leave the page (venue.md §2.7)`);
    }

    // On the first line, so that the lines of the source stay where they are
    return `import { navigator } from ${JSON.stringify(navigatorModule)}; ${source}\nexport const ${MARK} = true;\n`;
}

module.exports = function realtimekitNavigatorLoader(source) {
    return withOurCalls(
        withQuietNavigator(source, this.utils.contextify(this.context, NAVIGATOR_MODULE)),
        this.utils.contextify(this.context, LAYERS_MODULE),
    );
};
module.exports.withQuietNavigator = withQuietNavigator;
module.exports.NAVIGATOR_MODULE = NAVIGATOR_MODULE;
module.exports.withOurCalls = withOurCalls;
module.exports.LAYERS_MODULE = LAYERS_MODULE;
module.exports.MODIFIED = MODIFIED;
