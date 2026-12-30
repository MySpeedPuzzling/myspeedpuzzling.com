const path = require('path');

/**
 * What every stylesheet goes through after Sass: the build (webpack.config.js) and the comparison of the sheets
 * (compare-styles.js) share it.
 *
 * @param {{file: string, whole?: boolean}} sheet `whole` = a dark sheet stays as it is: right as well, only large, and a
 *     development build does not compile the site's styles a third time.
 */
module.exports = ({ file, whole = false }) => [
    ...(!whole && /^dark(?:-coral)?\.scss$/.test(path.basename(file)) ? [require('./only-what-turns.js')({ file })] : []),
    // Replace font-display:block with swap for faster text rendering
    {
        postcssPlugin: 'font-display-swap',
        Declaration: {
            'font-display': (decl) => {
                if (decl.value === 'block') {
                    decl.value = 'swap';
                }
            },
        },
    },
    // Hover styles only where something hovers: a tap on a touch screen left :hover stuck (assets/build/postcss-hover-only.js)
    require('./postcss-hover-only.js'),
    require('autoprefixer'),
];
