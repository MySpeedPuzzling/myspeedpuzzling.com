/**
 * Webpack loader for @cloudflare/realtimekit (webpack.config.js): gives the SDK a `navigator` of its own that knows no
 * device names (assets/online/realtimekit_navigator.js says why) and marks the module, so that realtimekit_session.js
 * starts no SDK that was built without it.
 *
 * An SDK that reaches the browser's navigator another way stops the build: check again what it sends
 * (docs/features/online-competitions/venue.md §2.7).
 */
const path = require('node:path');

const NAVIGATOR_MODULE = path.resolve(__dirname, '../online/realtimekit_navigator.js');
const MARK = 'WITHOUT_DEVICE_NAMES';
const ANOTHER_WAY = /\b(?:window|globalThis|self|top|parent|frames|defaultView)\s*\??\.?\s*(?:\[\s*["'`])?navigator\b|\bMediaDevices\b\s*\.\s*prototype/;

function withQuietNavigator(source, navigatorModule) {
    const found = ANOTHER_WAY.exec(source);

    if (found !== null) {
        throw new Error(`@cloudflare/realtimekit reads the browser's navigator as "${found[0]}": the names of people's devices could leave the page (venue.md §2.7)`);
    }

    // On the first line, so that the lines of the source stay where they are
    return `import { navigator } from ${JSON.stringify(navigatorModule)}; ${source}\nexport const ${MARK} = true;\n`;
}

module.exports = function realtimekitNavigatorLoader(source) {
    return withQuietNavigator(source, this.utils.contextify(this.context, NAVIGATOR_MODULE));
};
module.exports.withQuietNavigator = withQuietNavigator;
module.exports.NAVIGATOR_MODULE = NAVIGATOR_MODULE;
