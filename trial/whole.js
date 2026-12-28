// Trial: the dark compile as it is, without the build's step
const fs=require('fs'),path=require('path');const {compile}=require('../assets/build/compile-sheet.js');const f=path.resolve('assets/styles/dark.scss');
require('postcss')([...require('../assets/build/postcss-plugins.js')({file:f}),require('cssnano')({preset:'default'})]).process(compile(f,'expanded'),{from:undefined}).then(r=>{fs.writeFileSync('trial/out/full.css',r.css);console.log('whole',r.css.length)});
