const path = require('path');
const { pathToFileURL } = require('url');

/** One stylesheet through Sass, as the build does it (Encore: always 'expanded', the minifier comes after). */
module.exports.compile = (file) => {
    const sass = require('sass');
    const modules = path.join(path.dirname(require.resolve('bootstrap/package.json')), '../');

    return sass.compile(file, {
        style: 'expanded',
        loadPaths: [modules],
        importers: [{ findFileUrl: (url) => (url.startsWith('~') ? new URL(url.slice(1), pathToFileURL(modules)) : null) }],
        quietDeps: true,
        logger: sass.Logger.silent,
    }).css;
};
