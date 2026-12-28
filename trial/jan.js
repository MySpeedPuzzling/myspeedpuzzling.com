// Trial, never merged: a few pages as the iPhone app shows them, with app.css + dark.css. node trial/jan.js
const {chromium}=require('playwright'),http=require('http'),fs=require('fs'),path=require('path');const R=process.cwd(),O='trial/out/shots/';fs.mkdirSync(O,{recursive:true});
const EP=JSON.parse(fs.readFileSync('public/build/entrypoints.json')).entrypoints;const css=[...EP.app.css,...EP.dark.css].map(h=>`<link rel="stylesheet" href="${h}">`).join('');
const T={'.css':'text/css','.svg':'image/svg+xml','.png':'image/png','.woff2':'font/woff2','.jpg':'image/jpeg','.webp':'image/webp'};
const window=f=>{const h=fs.readFileSync('trial/app/'+f+'.html','utf8');return h.replace(/<\/?turbo-frame[^>]*>/g,'')};
const srv=http.createServer((q,a)=>{const u=new URL(q.url,'http://x'),p=decodeURI(u.pathname);
 if(p.startsWith('/page/')){let h=fs.readFileSync('trial/app/'+path.basename(p)+'.html','utf8');h=h.replace(/<link rel="stylesheet" href="\/build\/[^>]*>/g,'').replace(/<script[\s\S]*?<\/script>/g,'').replace('</head>',css+'</head>').replace(/http:\/\/localhost(?=[/"'])/g,'');
  const w=u.searchParams.get('w');if(w)h=h.replace(/(<turbo-frame id="modal-frame"[^>]*>)[\s\S]*?(<\/turbo-frame>)/,(_,x,y)=>x+window(w)+y);a.writeHead(200,{'content-type':'text/html; charset=utf-8'});return a.end(h)}
 const f=path.join(R,'public',path.normalize(p));if(fs.existsSync(f)&&fs.statSync(f).isFile()){a.writeHead(200,{'content-type':T[path.extname(f)]||'application/octet-stream'});return a.end(fs.readFileSync(f))}a.writeHead(404);a.end()});
(async()=>{await new Promise(r=>srv.listen(8098,'127.0.0.1',r));const b=await chromium.launch({args:['--mute-audio']});const c=await b.newContext({viewport:{width:390,height:844},deviceScaleFactor:2,isMobile:true,hasTouch:true,reducedMotion:'reduce',serviceWorkers:'block'});const p=await c.newPage();
 for(const [n,u] of [['home','home'],['times','times'],['profile','profile'],['calendar','calendar'],['activity-calendar','activity-calendar'],['form','form'],['add','add'],['puzzle','puzzle'],['window','puzzle?w=window'],['window2','puzzle?w=window2']]){
  await p.goto('http://127.0.0.1:8098/page/'+u,{waitUntil:'load'});await p.addStyleTag({content:'*,*::before,*::after{transition:none!important;animation:none!important}.sf-toolbar{display:none!important}'});
  if(n.startsWith('window'))console.log(n,await p.evaluate(()=>{const f=document.getElementById('modal-frame'),m=f&&f.closest('.modal');if(!m)return 'no window';m.classList.add('show');m.style.display='block';document.body.classList.add('modal-open');const d=document.createElement('div');d.className='modal-backdrop fade show';document.body.append(d);return m.className}));
  await p.waitForTimeout(400);await p.screenshot({path:O+'app-'+n+'.png'});await p.screenshot({path:O+'app-'+n+'-full.png',fullPage:true})}
 await b.close();srv.close()})().catch(e=>{console.error(e);process.exit(1)});
