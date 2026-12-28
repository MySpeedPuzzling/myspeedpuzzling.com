// Trial, never merged. Every saved page: computed colours of every element with (app.css + dark.css) against (app.css + the whole dark compile);
// and what still looks light or unreadable on it. node trial/pages.js chromium|webkit
const pw=require('playwright'),http=require('http'),fs=require('fs'),path=require('path');const R=process.cwd(),O='trial/out/';fs.mkdirSync(O+'shots',{recursive:true});
const EP=JSON.parse(fs.readFileSync('public/build/entrypoints.json')).entrypoints;const B='http://127.0.0.1:8099';
if(EP.dark.css.length!==1||EP.dark.js&&EP.dark.js.length>1)console.log('UNEXPECTED entry',JSON.stringify(EP.dark));
const dark=fs.readFileSync('public'+EP.dark.css[0],'utf8'),full=fs.readFileSync(O+'full.css','utf8');
const T={'.css':'text/css','.js':'text/javascript','.svg':'image/svg+xml','.png':'image/png','.woff2':'font/woff2','.json':'application/json','.jpg':'image/jpeg','.webp':'image/webp'};
const app=EP.app.css.map(h=>`<link rel="stylesheet" href="${h}">`).join('');
const srv=http.createServer((q,a)=>{const p=decodeURI(q.url.split('?')[0]);const f=p.startsWith('/page/')?'trial/pages/'+path.basename(p)+'.html':path.join(R,'public',path.normalize(p));
 if(!f.startsWith('/')&&fs.existsSync(f)){let h=fs.readFileSync(f,'utf8');h=h.replace(/<link rel="stylesheet" href="\/build\/[^>]*>/g,'').replace(/<script[\s\S]*?<\/script>/g,'').replace('</head>',app+'</head>').replace(/http:\/\/localhost(?=[/"'])/g,'');a.writeHead(200,{'content-type':'text/html; charset=utf-8'});return a.end(h)}
 if(f.startsWith(path.join(R,'public'))&&fs.existsSync(f)&&fs.statSync(f).isFile()){a.writeHead(200,{'content-type':T[path.extname(f)]||'application/octet-stream'});return a.end(fs.readFileSync(f))}a.writeHead(404);a.end()});
const PROPS=['color','backgroundColor','backgroundImage','borderTopColor','borderRightColor','borderBottomColor','borderLeftColor','borderTopWidth','boxShadow','fill','stroke','textDecorationColor','outlineColor','filter','opacity'];
(async()=>{await new Promise(r=>srv.listen(8099,'127.0.0.1',r));const engine=process.argv[2];const b=await pw[engine].launch(engine==='chromium'?{args:['--mute-audio']}:{});const names=fs.readdirSync('trial/pages').map(f=>f.replace('.html',''));let all=0,wrong=0;const places={};
for(const W of [390,1280]){const c=await b.newContext({viewport:{width:W,height:900},reducedMotion:'reduce',serviceWorkers:'block'});const p=await c.newPage();await p.route(/\/\/(?!127\.0\.0\.1:8099)/,r=>r.abort());
 for(const n of names){await p.goto(B+'/page/'+n,{waitUntil:'load'});await p.addStyleTag({content:'*,*::before,*::after{transition:none!important;animation:none!important}.sf-toolbar{display:none!important}'});
  const get=async css=>{await p.evaluate(t=>{let s=document.getElementById('trial');if(!s){s=document.createElement('style');s.id='trial';document.head.append(s)}s.textContent=t},css);await p.waitForTimeout(60);
   return p.evaluate(P=>{const a=[];for(const e of document.querySelectorAll('html,body,body *')){if(['SCRIPT','STYLE','TEMPLATE','NOSCRIPT'].includes(e.tagName))continue;for(const ps of [null,'::before','::after']){const s=getComputedStyle(e,ps);if(ps&&s.content==='none')continue;a.push([e.tagName.toLowerCase()+(typeof e.className==='string'&&e.className?'.'+e.className.trim().split(/\s+/).slice(0,3).join('.'):'')+(ps||''),P.map(k=>s[k])])}}return a},PROPS)};
  const x=await get(full),y=await get(dark);let d=0;const ex=[];x.forEach((v,i)=>{const k=PROPS.filter((_,j)=>v[1][j]!==y[i][1][j]);if(k.length){d++;ex.push(v[0]+' '+k)}});all+=x.length;wrong+=d;if(d||x.length!==y.length)console.log('DIFFERS',n,W,d,ex.slice(0,5).join(' | '));
  if(engine!=='chromium')continue;await p.screenshot({path:`${O}shots/${n}-${W}.png`,fullPage:false});
  const bad=await p.evaluate(()=>{const L=c=>{const m=c.match(/[\d.]+/g);if(!m)return null;const a=m[3]===undefined?1:+m[3];const f=x=>{x/=255;return x<=.03928?x/12.92:((x+.055)/1.055)**2.4};return [.2126*f(+m[0])+.7152*f(+m[1])+.0722*f(+m[2]),a,m.slice(0,3).map(Number)]};const out=[];
   const ground=e=>{const st=[];for(let n=e;n;n=n.parentElement){const s=getComputedStyle(n);if(/url|gradient/.test(s.backgroundImage))return null;const g=L(s.backgroundColor);if(g&&g[1]>0){st.push(g);if(g[1]>=1)break}}let c=[15,21,38];for(const g of st.reverse())c=c.map((v,i)=>v*(1-g[1])+g[2][i]*g[1]);return L(`rgb(${c.join(',')})`)[0]};
   for(const e of document.querySelectorAll('body *')){const q=e.getBoundingClientRect();if(q.width<2||q.height<2)continue;const s=getComputedStyle(e);const g=L(s.backgroundColor);const nm=e.tagName.toLowerCase()+(typeof e.className==='string'&&e.className?'.'+e.className.trim().split(/\s+/).slice(0,3).join('.'):'');if(g&&g[1]>.5&&g[0]>.6)out.push('LIGHT '+nm+' '+s.backgroundColor);
    if([...e.childNodes].some(t=>t.nodeType===3&&t.data.trim())){const w=L(s.color),y=ground(e);if(y!==null&&w){const cr=(Math.max(w[0],y)+.05)/(Math.min(w[0],y)+.05);if(cr<3&&!/255, 255, 255/.test(s.color))out.push('WORD '+nm+' '+s.color+' '+cr.toFixed(1))}}}return out});
  for(const k of new Set(bad)){(places[k]=places[k]||new Set()).add(n)}}
 await c.close()}
console.log(engine,names.length,'pages at 390 and 1280:',all,'elements compared,',wrong,'differ');
if(engine==='chromium'){const e=Object.entries(places).sort((a,b)=>b[1].size-a[1].size);console.log(e.length,'kinds of places still light or unreadable');e.forEach(([k,v])=>console.log(v.size,k.slice(0,130),'|',[...v].slice(0,3).join(' ')))}
await b.close();srv.close()})().catch(e=>{console.error(e);process.exit(1)});
