/** What every stylesheet goes through after Sass: the build (webpack.config.js) and the comparison of the sheets (compare-styles.js) share it. */
module.exports = () => [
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
