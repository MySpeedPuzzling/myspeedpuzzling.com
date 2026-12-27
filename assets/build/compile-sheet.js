const path = require('path');
const { pathToFileURL } = require('url');

/** One stylesheet through Sass, as sass-loader does it. */
module.exports.compile = (file, style) => {
    const sass = require('sass');
    const modules = path.join(path.dirname(require.resolve('bootstrap/package.json')), '../');

    return sass.compile(file, {
        style,
        loadPaths: [modules],
        importers: [{ findFileUrl: (url) => (url.startsWith('~') ? new URL(url.slice(1), pathToFileURL(modules)) : null) }],
        quietDeps: true,
        logger: sass.Logger.silent,
    }).css;
};
