import {createKeyClient,tilesetTemplate,savedKeyUrl,datasetRows} from './key-client.mjs';
import catalog from './dataset-catalog.mjs';
const client=createKeyClient();
const $=id=>document.getElementById(id);
const panel=$('key-panel');
let context=null,epoch=0,busy=false,listKnown=false,keys=[],selected=null,origins=null,datasets=null,raw=null;
const el=(tag,text,cls)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(cls)n.className=cls;return n;};
function button(text,action,disabled=false,cls='button secondary'){
  const b=el('button',text,cls);b.type='button';b.disabled=disabled;b.addEventListener('click',action);return b;
}
function notice(text='',error=false){$('key-notice').textContent=text;$('key-notice').hidden=!text;$('key-notice').dataset.kind=error?'error':'info';}
function clearReentry(){for(const input of panel.querySelectorAll('.key-reentry'))input.value='';}
function forget(){clearReentry();raw=null;$('key-secret').replaceChildren();$('key-secret').hidden=true;}
function errorText(e){
  const messages={API_KEY_QUOTA_EXCEEDED:'Het maximum aantal API-keys is bereikt.',ORIGIN_QUOTA_EXCEEDED:'Het maximum aantal origins is bereikt.',
    API_ACCESS_DENIED:'Je hebt geen geldige DATA-toegang.',DATASET_ACCESS_DENIED:'Deze dataset is niet beschikbaar voor je abonnement.',
    API_KEY_EXPIRED:'Deze API-key is verlopen.',API_KEY_REVOKED:'Deze API-key is definitief ingetrokken.',
    INVALID_REQUEST:'Controleer de ingevulde gegevens (origin inclusief protocol, zonder pad).',UNAUTHENTICATED:'Log opnieuw in.',
    INVALID_CSRF_TOKEN:'Je sessie is verlopen. Log opnieuw in.',
    API_KEYS_UNAVAILABLE:'API-keybeheer is tijdelijk niet beschikbaar.'};
  return messages[e.code]||'De actie is niet bevestigd. Ververs de lijst voordat je opnieuw probeert.';
}
function expired(k){return k.expires_at!==null&&Date.parse(k.expires_at.replace(' ','T')+'Z')<=Date.now();}
function selectedKey(){return keys.find(k=>k.uuid===selected);}
function canAdd(k){return listKnown&&context?.access&&k?.status!=='revoked'&&k&&!expired(k);}
function syncLabel(k){return k.synced_version===k.sync_version?'Gesynchroniseerd':'Synchronisatie wacht ('+k.synced_version+'/'+k.sync_version+')';}
function datetime(value){return value?value.replace('T',' ')+(value.length===16?':00':''):null;}
async function copy(value){
  try{await navigator.clipboard.writeText(value);notice('Gekopieerd naar het klembord.');}
  catch{notice('Kopiëren is niet gelukt. Selecteer de tekst en kopieer handmatig.',true);}
}
function showSecret(){
  const target=$('key-secret');target.replaceChildren();target.hidden=!raw;
  if(!raw)return;
  target.append(el('h3','Bewaar je nieuwe API-key'),el('p','De volledige sleutel is alleen nu zichtbaar. Bewaar hem veilig voordat je hem verbergt; je kunt hem niet opnieuw ophalen.'));
  const code=el('code',raw.value,'key-value');
  target.append(code,button('Kopieer API-key',()=>{if(raw)copy(raw.value);}),button('Sleutel verbergen',()=>{forget();render();}));
}
function datasetCard(d,k,removeAllowed){
  const card=el('div',undefined,'key-dataset-card');
  const head=el('div',undefined,'key-dataset-head');
  const name=el('div');name.append(el('strong',d.title),el('code',d.code,'key-dataset-code'));
  const tag=el('span',d.assigned?(d.available?'Gekoppeld':'Niet beschikbaar'):'Niet gekoppeld','key-dataset-tag');
  tag.dataset.state=d.assigned&&d.available?'linked':'other';
  head.append(name,tag);card.append(head);
  const links=el('div',undefined,'key-dataset-actions');
  const link=el('a','Datasetinformatie');link.href=d.href;link.target='_blank';link.rel='noopener noreferrer';
  links.append(link);
  if(d.assigned){
    links.append(button('Verwijder',()=>mutate('datasets','remove',d.code),busy||!removeAllowed));
  }else if(d.available){
    links.append(button('Dataset toevoegen',()=>mutate('datasets','add',d.code),busy||!canAdd(k)));
  }
  card.append(links);
  if(!d.assigned||!d.available)return card;
  let template;
  try{template=tilesetTemplate(d.code,d.entrypoint);}catch{return card;}
  card.append(el('code',template,'key-url-template'));
  const urlActions=el('div',undefined,'key-url-actions');
  const feedback=el('p','','key-copy-feedback');feedback.hidden=true;feedback.setAttribute('role','status');
  function report(message,error=false){
    feedback.textContent=message;feedback.hidden=false;feedback.dataset.kind=error?'error':'info';
  }
  async function copyHere(text,secret=false){
    try{await navigator.clipboard.writeText(text);report(secret?'Volledige URL gekopieerd.':'URL-sjabloon gekopieerd.');}
    catch{report(secret?'Kopiëren niet gelukt. Gebruik het sjabloon en vervang de placeholder zelf.':'Kopiëren niet gelukt. Selecteer de tekst van het sjabloon.',true);}
  }
  urlActions.append(button('Kopieer URL-sjabloon',()=>copyHere(template),busy||!listKnown));
  const usable=listKnown&&context?.access&&k.status==='active'&&!expired(k);
  if(usable&&raw?.uuid===k.uuid){
    urlActions.append(button('Kopieer volledige URL',()=>{
      if(raw?.uuid!==k.uuid||selected!==k.uuid)return;
      try{copyHere(savedKeyUrl(raw.value,k.key_prefix,d.code,d.entrypoint),true);}
      catch{report('De sleutel of URL is ongeldig.',true);}
    },busy,'button primary'));
  }
  card.append(urlActions);
  if(usable&&raw?.uuid!==k.uuid){
    const details=el('details',undefined,'key-url-reentry');
    details.append(el('summary','Volledige URL kopiëren'));
    const field=el('input');field.type='password';field.className='key-reentry';field.autocomplete='off';field.spellcheck=false;field.maxLength=22;
    field.setAttribute('aria-label','Bewaarde API-key voor '+d.title);field.placeholder='Bewaarde API-key';field.disabled=busy;
    const hint=el('p','Plak je bewaarde sleutel. Deze wordt alleen in deze browser gebruikt.');
    details.append(hint,field,button('Kopieer volledige URL',()=>{
      const entered=field.value.trim();field.value='';
      if(selected!==k.uuid||busy)return;
      try{copyHere(savedKeyUrl(entered,k.key_prefix,d.code,d.entrypoint),true);}
      catch{report('Controleer de sleutel: deze moet 22 tekens hebben en beginnen met '+k.key_prefix+'.',true);}
    },busy,'button primary'));
    details.addEventListener('toggle',()=>{if(!details.open)field.value='';});
    card.append(details);
  }
  if(!usable)card.append(el('p','Deze API-key heeft momenteel geen actieve toegang.','auth-hint'));
  card.append(feedback);
  return card;
}
function formField(form,label,name,value='',max=150,type='text'){
  const id='key-'+form.dataset.editor+'-'+name;
  const l=el('label',label);l.htmlFor=id;
  const input=el('input');input.id=id;input.name=name;input.type=type;input.value=value;input.maxLength=max;
  input.disabled=busy;form.append(l,input);return input;
}
function editor(k){
  const form=el('form');form.dataset.editor=k?'edit':'create';const f=formField(form,'Naam','name',k?.name||'');f.required=true;
  formField(form,'Omschrijving (optioneel)','description',k?.description||'',500);
  // UTC input with explicit labelling; no implicit timezone conversion.
  const exp=formField(form,'Vervaldatum (optioneel, UTC)','expiry',k?.expires_at?.replace(' ','T').slice(0,16)||'',150,'datetime-local');
  exp.step='60';
  const btn=el('button',k?'Wijzigingen opslaan':'API-key aanmaken','button primary');btn.type='submit';btn.disabled=busy;form.append(btn);
  form.addEventListener('submit',e=>{
    e.preventDefault();
    const fd=new FormData(form),name=String(fd.get('name')).trim(),description=String(fd.get('description')).trim();
    // preserve existing seconds if unchanged
    const input=String(fd.get('expiry')||'');
    const expiry=k?.expires_at&&input===k.expires_at.replace(' ','T').slice(0,16)?k.expires_at:datetime(input);
    if(!name)return;
    if(k)run(async(a,my)=>{await client.update(a,k.uuid,name,description,expiry);if(my===epoch)await load(a,k.uuid);},'API-key bijgewerkt.');
    else run(async(a,my)=>{
      const result=await client.create(a,name,description,expiry);
      if(my!==epoch)return;
      forget();raw={uuid:result.metadata.uuid,value:result.raw};
      // Keep the new key visible even if metadata reload fails.
      keys=[result.metadata,...keys];selected=result.metadata.uuid;origins=null;datasets=null;showSecret();
      await load(a,selected);
    },'API-key aangemaakt. Stel nu de origins en datasets in.');
  });
  return form;
}
function render(){
  panel.hidden=!context;
  if(!context)return;
  const count=keys.filter(k=>k.status!=='revoked').length;
  $('key-quota').textContent=context.access?(listKnown?count+' / '+context.max+' API-keys in gebruik':'API-keylijst niet bevestigd'):'Geen actieve DATA-toegang';
  $('key-reload').disabled=busy;
  const create=$('key-create');create.replaceChildren();
  if(listKnown&&context.access&&count<context.max&&!raw&&!busy){
    const details=el('details');details.append(el('summary','Nieuwe API-key aanmaken'));details.append(editor(null));create.append(details);
  }
  const list=$('key-list');list.replaceChildren();
  if(!keys.length)list.append(el('p',busy?'API-keys ophalen…':listKnown?'Nog geen API-keys.':'API-keylijst niet beschikbaar.'));
  for(const k of keys){
    const item=el('div',undefined,'key-row');const info=el('div');
    info.append(el('strong',k.name),el('p',k.key_prefix+'… · '+({active:'Actief',inactive:'Gedeactiveerd',revoked:'Ingetrokken'}[k.status])+(expired(k)?' · Verlopen':'')),el('p',syncLabel(k),'auth-hint'));
    item.append(info,button(selected===k.uuid?'Geselecteerd':'Beheren',()=>{if(raw&&raw.uuid!==k.uuid&&!confirm('De volledige nieuwe sleutel wordt niet meer getoond. Verdergaan?'))return;if(raw&&raw.uuid!==k.uuid)forget();run(a=>load(a,k.uuid));},busy||selected===k.uuid));list.append(item);
  }
  const detail=$('key-detail');detail.replaceChildren();const k=selectedKey();detail.hidden=!k;
  if(!k){showSecret();return;}
  detail.append(el('h3',k.name),el('p',k.description||'Geen omschrijving.'),el('p','Vervaldatum (UTC): '+(k.expires_at||'Geen eigen einddatum; abonnementsrechten blijven gelden.')));
  const actions=el('div',undefined,'key-actions');
  if(listKnown&&k.status!=='revoked'){
    if(k.status==='active')actions.append(button('Deactiveren',()=>changeStatus(k,'deactivate'),busy));
    if(k.status==='inactive')actions.append(button('Heractiveren',()=>changeStatus(k,'reactivate'),busy||!canAdd(k)));
    actions.append(button('Definitief intrekken',()=>changeStatus(k,'revoke'),busy,'button secondary key-danger'));
    if(context.access){const edit=el('details');edit.append(el('summary','Naam, omschrijving of vervaldatum aanpassen'),editor(k));detail.append(edit);}
  }
  detail.append(actions);
  const grid=el('div',undefined,'key-rights');
  if(origins&&datasets){
    const removeAllowed=listKnown&&k.status!=='revoked';
    const originBox=el('section');originBox.append(el('h3','Toegestane origins'),el('p',origins.items.length+' / '+context.origins+' · Exacte herkomst van de viewer.'));
    for(const value of origins.items){const row=el('div',undefined,'key-right-row');row.append(el('code',value),button('Verwijder',()=>mutate('origins','remove',value),busy||!removeAllowed));originBox.append(row);}
    if(!origins.items.length)originBox.append(el('p','Nog geen origins. Zonder origin geen toegang.'));
    if(canAdd(k)&&origins.items.length<context.origins){
      const f=el('form'),input=el('input');input.placeholder='https://mijnviewer.nl';input.required=true;input.setAttribute('aria-label','Origin');const preset=el('select');preset.setAttribute('aria-label','Voorbeeld-origin');
      preset.append(new Option('Kies een voorbeeld…',''));for(const p of origins.presets)preset.append(new Option(p.name,p.origin));
      preset.addEventListener('change',()=>{if(preset.value)input.value=preset.value;});
      const b=el('button','Origin toevoegen','button secondary');b.type='submit';for(const n of [input,preset,b])n.disabled=busy;
      f.append(preset,input,b);f.addEventListener('submit',e=>{e.preventDefault();mutate('origins','add',input.value.trim());});originBox.append(f);
    }
    const datasetBox=el('section');datasetBox.append(el('h3','Datasets'));
    const rows=datasetRows(catalog,datasets);
    if(!rows.length)datasetBox.append(el('p','Er zijn nog geen gepubliceerde datasets beschikbaar.'));
    else for(const row of rows)datasetBox.append(datasetCard(row,k,removeAllowed));
    const guide=el('a','Gebruiksinstructies voor 3D Tiles');guide.href='/documentatie/';guide.target='_blank';guide.rel='noopener noreferrer';
    datasetBox.append(guide);
    grid.append(originBox,datasetBox);detail.append(grid);
  }else detail.append(el('p','Origin- en datasetgegevens ophalen of verversen.'));
  showSecret();
}
async function load(a,u=selected){
  const my=epoch;
  listKnown=false;const list=await client.list(a);if(my!==epoch)return;
  listKnown=true;keys=list;selected=keys.some(k=>k.uuid===u)?u:null;origins=null;datasets=null;
  if(selected){const [o,d]=await Promise.all([client.access('origins',a,selected),client.access('datasets',a,selected)]);if(my!==epoch)return;origins=o;datasets=d;}
}
async function run(fn,success=''){
  if(!context||busy)return;
  const my=epoch,a=context.id;busy=true;notice();render();
  try{await fn(a,my);if(my===epoch&&success)notice(success);}
  catch(e){if(my===epoch){listKnown=false;if(e.status===401||e.code==='UNAUTHENTICATED')forget();notice(errorText(e),true);}}
  finally{if(my===epoch){busy=false;render();}}
}
function mutate(kind,action,value){
  const u=selected;if(!u)return;
  run(async(a,my)=>{await client.access(kind,a,u,action,value);if(my===epoch)await load(a,u);},'Wijziging opgeslagen. Synchronisatie kan even duren.');
}
function changeStatus(k,action){
  if(action==='revoke'&&!confirm('Deze API-key wordt definitief ingetrokken. Dit kan niet ongedaan worden gemaakt. Doorgaan?'))return;
  if(action==='revoke'&&raw?.uuid===k.uuid)forget();
  run(async(a,my)=>{await client.status(a,k.uuid,action);if(my===epoch)await load(a,k.uuid);},'Status gewijzigd. Cloudflare moet de wijziging nog verwerken.');
}
$('key-reload').addEventListener('click',()=>run(a=>load(a)));
export function stopKeys(){
  epoch++;context=null;busy=false;listKnown=false;keys=[];selected=null;origins=null;datasets=null;forget();notice();
  $('key-list').replaceChildren();$('key-detail').replaceChildren();$('key-create').replaceChildren();panel.hidden=true;
}
export function setKeyContext(id,access,max,originLimit){
  if(context?.id===id&&context.access===access&&context.max===max&&context.origins===originLimit)return;
  stopKeys();context={id,access,max,origins:originLimit};run(a=>load(a));
}
window.addEventListener('pagehide',forget);
