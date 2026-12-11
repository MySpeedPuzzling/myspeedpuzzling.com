// Runs assets/build/postcss-hover-only.js (the build's PostCSS step, webpack.config.js) on small stylesheets for
// tests/PostcssHoverOnlyScriptTest.php and prints the CSS it gives back, one string per case, as JSON.
//
// By hand: node tests/postcss-hover-only-harness.mjs

import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const postcss = require('postcss');
const plugin = require('../assets/build/postcss-hover-only.js');

const cases = {
    plain: '.a{color:red}.a:hover{color:blue}',
    list: 'a:hover,a:focus{color:blue}',
    nested: '@media (min-width:992px){.nav .dropdown:hover>.dropdown-menu{display:block}}',
    guarded: '@media (hover:hover) and (pointer:fine){.b:hover{color:blue}}@media (any-hover:hover){.c:hover{color:blue}}',
    optOut: '.d:hover{--hover-on-touch:1;opacity:1}',
    keyframes: '@keyframes k{from{opacity:0}to{opacity:1}}',
    order: '.e{color:red}.e:hover,.e.active{color:blue}.e.later{color:green}',
    notHover: '.f:not(:hover){opacity:.5}.g:focus-visible{outline:1px}',
};

const answers = {};

for (const [name, css] of Object.entries(cases)) {
    answers[name] = postcss([plugin]).process(css, { from: undefined }).css;
}

process.stdout.write(JSON.stringify(answers));
