document.documentElement.classList.add('js');
const menu=document.querySelector('.menu-toggle'), nav=document.querySelector('#primary-nav');
if(menu&&nav){
  menu.addEventListener('click',()=>{const open=nav.classList.toggle('open'); menu.setAttribute('aria-expanded',String(open));});
  document.addEventListener('keydown',event=>{if(event.key==='Escape'&&nav.classList.contains('open')){nav.classList.remove('open');menu.setAttribute('aria-expanded','false');menu.focus();}});
}
document.querySelectorAll('.copy-code').forEach(button=>button.addEventListener('click',async()=>{
  const text=button.closest('.code-block')?.querySelector('code')?.textContent;
  if(!text)return;
  try{await navigator.clipboard.writeText(text);button.textContent='Gekopieerd';}
  catch{button.textContent='Selecteer de code';}
  setTimeout(()=>button.textContent='Kopieer',2000);
}));
const search=document.querySelector('#guide-search');
if(search){
  const cards=[...document.querySelectorAll('[data-guide]')],filters=[...document.querySelectorAll('[data-filter]')];
  let selected='all';
  const norm=s=>s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'');
  const update=()=>{
    const terms=norm(search.value.trim()).split(/\s+/).filter(Boolean);
    let shown=0;
    for(const card of cards){
      const visible=(selected==='all'||card.dataset.category===selected)&&terms.every(t=>norm(card.textContent).includes(t));
      card.hidden=!visible;
      if(visible)shown++;
    }
    for(const section of document.querySelectorAll('.knowledge-category'))section.hidden=!section.querySelector('[data-guide]:not([hidden])');
    document.querySelector('#guide-count').textContent=shown+' '+(shown===1?'instructie':'instructies');
    document.querySelector('#no-results').hidden=shown!==0;
  };
  filters.forEach(button=>button.addEventListener('click',()=>{selected=button.dataset.filter;filters.forEach(b=>b.setAttribute('aria-pressed',String(b===button)));update();}));
  search.addEventListener('input',update);update();
}
