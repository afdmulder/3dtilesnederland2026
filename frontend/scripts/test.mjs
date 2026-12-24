import fs from 'node:fs/promises';
import path from 'node:path';
const root=path.resolve(import.meta.dirname,'../dist');
async function walk(dir){
 const found=[];
 for(const item of await fs.readdir(dir,{withFileTypes:true})){
  const file=path.join(dir,item.name);
  if(item.isDirectory()) found.push(...await walk(file));
  else if(item.name.endsWith('.html')) found.push(file);
 }
 return found;
}
const pages=await walk(root);
let links=0;
function assert(ok,msg){if(!ok)throw Error(msg);}
for(const page of pages){
 const html=await fs.readFile(page,'utf8');
 assert(html.includes('<html lang="nl">'),page+': taal');
 assert((html.match(/<h1(?:\s|>)/g)||[]).length===1,page+': één H1');
 assert(html.includes('noindex,nofollow'),page+': preview noindex');
 const ids=[...html.matchAll(/\sid="([^"]+)"/g)].map(m=>m[1]);
 assert(new Set(ids).size===ids.length,page+': dubbele ID');
 for(const m of html.matchAll(/(?:href|src)="(\/[^"]*|#[^"]*)"/g)){
  const url=m[1].replace(/&amp;/g,'&');
  if(url==='#') continue;
  const [route,fragment]=url.split('#');
  let file=route?path.join(root,route):page;
  const stat=await fs.stat(file).catch(()=>null);
  assert(stat,page+': gebroken link '+url);
  if(stat.isDirectory())file=path.join(file,'index.html');
  if(fragment){
    const target=await fs.readFile(file,'utf8');
    assert(target.includes('id="'+fragment+'"'),page+': ontbrekend anker '+url);
  }
  links++;
 }
}
const contentFolders=['datasets','kennisbank'];
let expected=7;
for(const folder of contentFolders) expected+=(await fs.readdir(path.resolve(import.meta.dirname,'../content',folder))).filter(name=>/^[a-z0-9-]+\.md$/.test(name)).length;
assert(pages.length===expected,'Onverwacht aantal pagina’s: '+pages.length);
const home=await fs.readFile(path.join(root,'index.html'),'utf8');
assert(home.includes('https://3dcitytour.nl/')&&home.includes('€ 7,95'),'Homepage positionering');
const guide=await fs.readFile(path.join(root,'kennisbank/pg2b3dm/index.html'),'utf8');
assert(guide.includes('copy-code')&&guide.includes('CREATE EXTENSION IF NOT EXISTS postgis;'),'Markdown codeblok');
console.log('PASS | '+pages.length+' pagina’s en '+links+' interne links/assets/ankers');
console.log('PASS | Homepage, Markdown codeblokken, unieke heading-ID’s, noindex in preview');
const account=await fs.readFile(path.join(root,'account/index.html'),'utf8');
assert(account.includes('src="/assets/account.js"'),'Account module ontbreekt');
for(const id of ['account-guest','account-user','login-form','register-form','forgot-form','resend-form','google-login','logout'])assert(account.includes('id="'+id+'"'),'Account element ontbreekt: '+id);
assert(!account.includes('Accountinterface in ontwikkeling'),'Oude accountpreview');
assert(!home.includes('src="/assets/account.js"'),'Account module alleen op de accountpagina');
console.log('PASS | Accountpagina en formulieren');
