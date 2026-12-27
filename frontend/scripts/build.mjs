import fs from 'node:fs/promises';
import path from 'node:path';
import { Marked } from 'marked';
import { accountPage } from './account-page.mjs';

const root=path.resolve(import.meta.dirname,'..');
const output=path.join(root,'dist');
const e=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]);
const categories=['Basiskennis','Zelf tilesets genereren','Data voorbereiden','Visualiseren en publiceren'];
const slugs=['basiskennis','zelf-genereren','data-voorbereiden','visualiseren'];
const slug=s=>String(s).normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'')||'sectie';
const safeHref=url=>{
  if (/^\/(?!\/)/.test(url) || /^#[a-zA-Z0-9_-]+$/.test(url) || /^https:\/\//i.test(url)) return url;
  return '#';
};
async function content(folder){
  const dir=path.join(root,'content',folder);
  const items=[];
  for(const name of (await fs.readdir(dir)).filter(n=>/^[a-z0-9-]+\.md$/.test(n)).sort()){
    const raw=await fs.readFile(path.join(dir,name),'utf8');
    const match=raw.match(/^---\r?\n([\s\S]*?)\r?\n---\r?\n([\s\S]*)$/);
    if (!match) throw Error('Frontmatter ontbreekt: '+name);
    const meta={};
    for(const line of match[1].split(/\r?\n/)){
      if(!line.trim())continue;
      const kv=line.match(/^([a-z][a-z0-9_]*):\s*(.+)$/);
      if(!kv || Object.hasOwn(meta,kv[1]))throw Error('Ongeldig veld: '+name+' '+line);
      meta[kv[1]]=kv[2].trim();
    }
    const id=name.slice(0,-3);
    if(!meta.title || !meta.description)throw Error('Titel/omschrijving ontbreekt: '+name);
    if(folder==='kennisbank' && !categories.includes(meta.category))throw Error('Onbekende categorie: '+name);
    if(meta.order&&!/^\d+$/.test(meta.order))throw Error('Ongeldige volgorde: '+name);
    if(meta.source&&!/^https:\/\//.test(meta.source))throw Error('Ongeldige bron: '+name);
    items.push({...meta,id,body:match[2],order:Number(meta.order||100),href:'/'+folder+'/'+id+'/'});
  }
  return items.sort((a,b)=>a.order-b.order||a.title.localeCompare(b.title,'nl'));
}
function markdown(body){
  const headings=[],used=new Map();
  const parser=new Marked({gfm:true,breaks:false});
  parser.use({renderer:{
    html(token){return e(token.text);},
    link(token){return '<a href="'+e(safeHref(token.href))+'"'+(token.title?' title="'+e(token.title)+'"':'')+'>'+this.parser.parseInline(token.tokens)+'</a>';},
    image(token){const href=safeHref(token.href);return href==='#'?'': '<img src="'+e(href)+'" alt="'+e(token.text)+'" loading="lazy">';},
    heading(token){
      const base=slug(token.text), count=(used.get(base)||0)+1;used.set(base,count);
      const id=count===1?base:base+'-'+count;
      const depth=Math.max(2,Math.min(6,token.depth));
      if(depth<=3)headings.push({id,title:token.text,depth});
      return '<h'+depth+' id="'+e(id)+'">'+this.parser.parseInline(token.tokens)+'</h'+depth+'>';
    },
    code(token){
      const lang=(token.lang||'').split(/\s/)[0];
      return '<div class="code-block"><div class="code-bar"><span>'+e(lang||'Code')+'</span><button type="button" class="copy-code">Kopieer</button></div><pre><code>'+e(token.text)+'</code></pre></div>';
    }
  }});
  return {html:parser.parse(body),headings};
}
const datasets=await content('datasets');
const guides=await content('kennisbank');
const catalog=datasets.map(({code,title,href})=>({code,title,href}));
if(catalog.some(d=>typeof d.code!=='string'||! /^[A-Za-z0-9_-]+$/.test(d.code))||
   new Set(catalog.map(d=>d.code)).size!==catalog.length)throw Error('Ongeldige of dubbele datasetcode in content/datasets.');
const nav=[['Datasets','/datasets/'],['Kennisbank','/kennisbank/'],['Documentatie','/documentatie/'],['Prijzen','/prijzen/']];
const city='https://3dcitytour.nl/';
const img='/assets/hero.webp';
const assetExists=await fs.stat(path.join(root,'assets','hero.webp')).then(()=>true).catch(()=>false);
const heroArt=()=>assetExists?'<figure class="hero-visual"><img src="'+img+'" alt="Illustratieve 3D-weergave van een Nederlandse stadswijk" width="1200" height="800"><figcaption>Illustratieve 3D-visualisatie</figcaption></figure>':'<div class="hero-visual illustration-placeholder" aria-hidden="true"><div class="city-grid"></div></div>';
const brand='<a class="brand" href="/" aria-label="3DTilesNederland home"><span class="brand-symbol" aria-hidden="true"><i></i><i></i><i></i></span><span>3DTiles<span>Nederland</span></span></a>';
const btn=(href,label,style='primary')=>'<a class="button '+style+'" href="'+e(href)+'">'+e(label)+(style==='text'?' <span aria-hidden="true">→</span>':'')+'</a>';
function layout(title,description,active,body,options={}){
  return '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'+e(title)+(options.home?'':' | 3DTilesNederland')+'</title><meta name="description" content="'+e(description)+'"><meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#f5f8fa"><link rel="stylesheet" href="/assets/site.css"><script defer src="/assets/site.js"></script>'+(active==='/account/'?'<script type="module" src="/assets/account.js"></script>':'')+'</head><body><a class="skip" href="#main">Direct naar inhoud</a><header class="site-header"><div class="shell header-inner">'+brand+'<button type="button" class="menu-toggle" aria-controls="primary-nav" aria-expanded="false">Menu</button><nav id="primary-nav" aria-label="Hoofdnavigatie">'+nav.map(([label,href])=>'<a href="'+href+'"'+(active===href?' aria-current="page"':'')+'>'+label+'</a>').join('')+'<a class="city-nav" href="'+city+'">3DCityTour <span aria-hidden="true">↗</span></a><a class="account-nav" href="/account/"'+(active==='/account/'?' aria-current="page"':'')+'>Mijn account</a></nav></div></header><main id="main">'+body+'</main><footer><div class="shell footer-inner"><div>'+brand+'<p>Een initiatief van UrbanPixels.</p></div><div><h2>Ontdek</h2><a href="/datasets/">Datasets</a><a href="/kennisbank/">Kennisbank</a><a href="/prijzen/">Prijzen</a></div><div><h2>UrbanPixels</h2><a href="'+city+'">3DCityTour.nl ↗</a><a href="/over/">Over dit platform</a><a href="mailto:info@3dtilesnederland.nl">Contact</a></div></div></footer></body></html>';
}
function datasetCard(d){return '<article class="dataset-card"><div class="dataset-symbol '+e(d.id)+'" aria-hidden="true"><span></span><span></span><span></span></div><h3><a href="'+d.href+'">'+e(d.title)+'</a></h3><p>'+e(d.description)+'</p><div class="dataset-bottom"><span>Landelijke dataset</span>'+btn(d.href,'Bekijk dataset','text')+'</div></article>';}
function guideCard(d){return '<article class="guide-card" data-guide data-category="'+e(d.category)+'"><span class="guide-category">'+e(d.category)+'</span><h3><a href="'+d.href+'">'+e(d.title)+'</a></h3><p>'+e(d.description)+'</p>'+btn(d.href,'Bekijk instructie','text')+'</article>';}
function heading(title,desc){return '<section class="page-intro shell"><h1>'+e(title)+'</h1><p>'+e(desc)+'</p></section>';}
function cityPanel(){
 return '<section class="city-section shell"><div class="city-panel"><div class="city-copy"><p class="eyebrow">Van data naar beleving</p><h2>Zie de datasets in werking.</h2><p>Verken Nederland in een interactieve 3D-omgeving met gebouwen, bomen, lichtmasten en bossen. Ontdek wat je met 3D Tiles kunt maken.</p>'+btn(city,'Open 3DCityTour ↗','light')+'</div><div class="city-graphic" aria-hidden="true">'+(assetExists?'<img src="'+img+'" alt="" loading="lazy">':'')+'</div></div></section>';
}
function pricePanel(){
 return '<section class="shell price-banner"><div><h2>Zelf maken, of direct gebruiken.</h2><p>De kennisbank blijft gratis. Met DATA krijg je toegang tot de vier landelijke datasets.</p></div><div class="price-amount"><strong>€ 7,95</strong><span>per maand</span></div>'+btn('/prijzen/','Bekijk het abonnement')+'</section>';
}
async function page(route,html){
 const dir=path.join(output,route.replace(/^\//,''));
 await fs.mkdir(dir,{recursive:true});await fs.writeFile(path.join(dir,'index.html'),html);
}
await fs.rm(output,{recursive:true,force:true});await fs.mkdir(output,{recursive:true});await fs.cp(path.join(root,'assets'),path.join(output,'assets'),{recursive:true});
await fs.writeFile(path.join(output,'assets','dataset-catalog.mjs'),'export default '+JSON.stringify(catalog)+';\n');

const home='<section class="hero shell"><div class="hero-copy"><p class="eyebrow">Het dataplatform voor 3D Tiles</p><h1>Nederland<br>in drie dimensies.</h1><p class="hero-lead">Genereer je eigen 3D Tiles of gebruik kant-en-klare landelijke 3D-data in je applicatie. De keuze is aan jou.</p><div class="actions">'+btn('/datasets/','Ontdek de datasets')+btn('/kennisbank/','Zelf 3D Tiles maken','secondary')+'</div><a class="hero-link" href="'+city+'">Bekijk Nederland in 3DCityTour <span aria-hidden="true">↗</span></a></div>'+heroArt()+'</section><section class="shell section"><div class="section-header"><div><h2>Landelijke 3D-datasets</h2><p>Een praktische basis voor je viewer, onderzoek of Digital Twin.</p></div>'+btn('/datasets/','Alle datasets','text')+'</div><div class="dataset-grid">'+datasets.map(datasetCard).join('')+'</div></section>'+cityPanel()+'<section class="shell section knowledge-home"><div class="section-header"><div><h2>Zelf bouwen? Begin hier.</h2><p>Van open geodata tot een eigen 3D Tileset. De instructies blijven voor iedereen toegankelijk.</p></div>'+btn('/kennisbank/','Naar de kennisbank','text')+'</div><div class="guide-grid">'+guides.filter(d=>d.featured==='true').slice(0,3).map(guideCard).join('')+'</div></section>'+pricePanel();
await page('/',layout('3DTilesNederland — Nederland in 3D','Landelijke 3D Tiles datasets en gratis kennisbank.',null,home,{home:true}));
await page('/datasets/',layout('Datasets','Landelijke 3D Tiles voor je eigen toepassing.','/datasets/',heading('Landelijke datasets','Vier datasets voor 3D-viewers, geo-applicaties en Digital Twins.')+'<section class="shell section top-tight"><div class="dataset-grid">'+datasets.map(datasetCard).join('')+'</div></section>'+cityPanel()+pricePanel()));
for(const d of datasets){
 const md=markdown(d.body);
 await page(d.href,layout(d.title,d.description,'/datasets/','<div class="shell breadcrumb"><a href="/datasets/">Datasets</a> <span>/</span> '+e(d.title)+'</div><section class="shell detail-heading"><div><div class="dataset-symbol '+e(d.id)+'" aria-hidden="true"><span></span><span></span><span></span></div><h1>'+e(d.title)+'</h1><p>'+e(d.description)+'</p><div class="actions">'+btn(city,'Bekijk in 3DCityTour ↗')+btn('/prijzen/','Bekijk DATA-abonnement','secondary')+'</div></div><aside class="fact-card"><h2>Datasetinformatie</h2><dl><dt>Datasetcode</dt><dd><code>'+e(d.code)+'</code></dd><dt>Formaat</dt><dd>3D Tiles</dd><dt>Toegang</dt><dd>DATA-abonnement</dd><dt>Dekking</dt><dd>Nederland</dd></dl></aside></section><div class="shell article-layout"><article class="prose">'+md.html+'</article><aside class="toc"><h2>Op deze pagina</h2>'+md.headings.map(h=>'<a href="#'+h.id+'">'+e(h.title)+'</a>').join('')+'<a href="/documentatie/">API-documentatie</a></aside></div>'+cityPanel()));
}
const knowledge='<section class="shell section top-tight"><div class="search-panel"><label for="guide-search">Zoek in de kennisbank</label><input id="guide-search" type="search" placeholder="Zoek op onderwerp, tool of techniek" autocomplete="off"><div class="filter-row" aria-label="Filter op categorie"><button type="button" data-filter="all" aria-pressed="true">Alles</button>'+categories.map(c=>'<button type="button" data-filter="'+e(c)+'" aria-pressed="false">'+e(c)+'</button>').join('')+'</div><p id="guide-count" class="search-result" aria-live="polite"></p></div><div id="no-results" hidden>Geen instructies gevonden. Kies een ander zoekwoord.</div>'+categories.map((c,i)=>'<section class="knowledge-category" id="'+slugs[i]+'"><h2>'+e(c)+'</h2><div class="guide-grid">'+guides.filter(d=>d.category===c).map(guideCard).join('')+'</div></section>').join('')+'</section>';
await page('/kennisbank/',layout('Kennisbank','Gratis instructies over 3D Tiles, datavoorbereiding en visualisatie.','/kennisbank/',heading('Kennisbank','Leer hoe je 3D-data voorbereidt, genereert, publiceert en gebruikt. Alle instructies zijn gratis toegankelijk.')+knowledge));
for(const d of guides){
 const md=markdown(d.body),related=guides.filter(x=>x.category===d.category&&x.id!==d.id).slice(0,3);
 await page(d.href,layout(d.title,d.description,'/kennisbank/','<div class="shell breadcrumb"><a href="/kennisbank/">Kennisbank</a> <span>/</span> <a href="/kennisbank/#'+slugs[categories.indexOf(d.category)]+'">'+e(d.category)+'</a></div><section class="shell article-header"><p class="eyebrow">'+e(d.category)+'</p><h1>'+e(d.title)+'</h1><p>'+e(d.description)+'</p></section><div class="shell article-layout"><article class="prose">'+md.html+(d.source?'<p class="source-note"><strong>Verder lezen:</strong> <a href="'+e(d.source)+'">Oorspronkelijke instructie op 3DTilesNederland.nl ↗</a>. Volledige overname en actualisatie volgt na de inhoudelijke controle.</p>':'')+'</article><aside class="toc"><h2>Inhoud</h2>'+md.headings.map(h=>'<a class="toc-'+h.depth+'" href="#'+h.id+'">'+e(h.title)+'</a>').join('')+'<div class="toc-cta"><strong>Direct met datasets werken?</strong><a href="/datasets/">Bekijk de datasets →</a></div></aside></div>'+(related.length?'<section class="shell section"><h2>Verder lezen</h2><div class="guide-grid">'+related.map(guideCard).join('')+'</div></section>':'')+pricePanel()));
}
await page('/documentatie/',layout('Documentatie','Documentatie voor toegang tot de 3D Tiles datasets.','/documentatie/',heading('Documentatie','Alles wat je nodig hebt om de datasets in je eigen applicatie te gebruiken.')+'<section class="shell article-layout"><article class="prose"><h2 id="api-keys">API-keys</h2><p>Een DATA-abonnement geeft toegang tot API-keybeheer. Je kunt per key de toegestane datasets en origins bepalen. Open Mijn account om een sleutel aan te maken, een origin te registreren en een gepubliceerde dataset te koppelen. Bewaar de volledige sleutel veilig; hij wordt alleen bij het aanmaken getoond.</p><h2 id="origins">Toegestane origins</h2><p>Registreer de web-origin van je applicatie, bijvoorbeeld <code>https://viewer.example.nl</code>. Een origin omvat protocol, domein en indien nodig poort; niet het pad van de pagina.</p><h2 id="tileset">Tileset-URL</h2><p>Kopieer bij een gekoppelde dataset het URL-sjabloon. Voer je bewaarde sleutel tijdelijk in om de volledige URL te kopiëren. Een sleutel wordt niet opnieuw opgehaald bij de server. Gebruik uitsluitend het domein van de omgeving waarin de sleutel is aangemaakt. TEST API-keybeheer wordt pas na afzonderlijke validatie vrijgegeven.</p>'+markdown('\x60\x60\x60text\nLOCAL: https://api-local.3dtiles.nl/v1/[API_KEY]/[DATASET]/tileset.json\nTEST:  https://api-test.3dtiles.nl/v1/[API_KEY]/[DATASET]/tileset.json\n\x60\x60\x60').html+'<h2 id="visualiseren">Visualiseren</h2><p>Bekijk de handleidingen voor het toevoegen van een tileset aan een viewer. Voor een direct interactief voorbeeld open je <a href="'+city+'">3DCityTour.nl</a>.</p></article><aside class="toc"><h2>Inhoud</h2><a href="#api-keys">API-keys</a><a href="#origins">Origins</a><a href="#tileset">Tileset-URL</a><a href="#visualiseren">Visualiseren</a></aside></section>'));
await page('/prijzen/',layout('Prijzen','Gratis kennisbank of DATA-abonnement.','/prijzen/',heading('Gratis kennis. Directe toegang.','Kies zelf hoe je aan de slag gaat met 3D Tiles.')+'<section class="shell plan-grid"><article class="plan"><h2>FREE</h2><strong class="big-price">Gratis</strong><p>Voor iedereen die zelf aan de slag wil.</p><ul><li>Alle instructies in de kennisbank</li><li>Datasetinformatie bekijken</li><li>Voorbeelden in 3DCityTour</li></ul>'+btn('/kennisbank/','Bekijk gratis instructies','secondary')+'</article><article class="plan data-plan"><h2>DATA</h2><strong class="big-price">€ 7,95 <small>/ maand</small></strong><p>Voor wie meteen met de landelijke datasets wil werken.</p><ul><li>Toegang tot alle vier datasets</li><li>Maximaal 5 API-keys</li><li>Maximaal 10 origins per API-key</li><li>Abonnementsbeheer via Stripe</li></ul>'+btn('/account/','Naar mijn account')+'<p class="small-note">Betalen is in deze lokale versie uitsluitend beschikbaar via Stripe TEST.</p></article></section>'+cityPanel()));
await page('/account/',layout('Mijn account','Inloggen en registreren bij 3DTilesNederland.','/account/',heading('Mijn account','Log in of maak een account aan.')+accountPage));
await page('/over/',layout('Over 3DTilesNederland','Kenniscentrum en dataplatform van UrbanPixels.',null,heading('Over 3DTilesNederland','Kennis delen én het gebruik van 3D-data eenvoudiger maken.')+'<section class="shell prose"><h2>De kennis is gratis</h2><p>We willen iedereen helpen om zelf 3D Tiles te genereren, met praktische instructies en voorbeelden. Voor wie de verwerking en hosting liever uit handen geeft, bieden we landelijke datasets aan.</p><h2>Van dataset naar toepassing</h2><p>3DCityTour is de interactieve 3D-omgeving waarin je de datasets in werking kunt zien. De applicaties blijven zelfstandige producten.</p><h2>Contact</h2><p>Vragen over een dataset of instructie? <a href="mailto:info@3dtilesnederland.nl">info@3dtilesnederland.nl</a>.</p></section>'+cityPanel()));
console.log('Gebouwd:',datasets.length,'datasetpagina’s,',guides.length,'instructiepagina’s —',output);
