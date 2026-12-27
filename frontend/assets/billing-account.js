import {setKeyContext,stopKeys} from './key-account.js';
import {createBillingAccountClient,checkoutRequestId} from './billing-account-client.mjs';
import {reserveStripeTab,navigateStripeTab,closeUnusedStripeTab} from './stripe-tab.mjs';
const client=createBillingAccountClient();
const hostedTest=location.hostname==='test.3dtilesnederland.nl';
const $=id=>document.getElementById(id);
let generation=0,active=false,busy=false,state=null,waiting=0,waitingMode=null,linkMode=null,timer=null,localRequest=null;
const statusLabels={free:'Gratis',cancelled:'Opgezegd',incomplete:'Betaling nog niet afgerond',trialing:'Proefperiode',active:'Actief',past_due:'Betaling achterstallig',unpaid:'Onbetaald',paused:'Gepauzeerd'};
function notice(text=''){
  $('billing-notice').textContent=text;$('billing-notice').hidden=!text;
}
function clearLink(){
  const link=$('billing-stripe-link');link.hidden=true;link.removeAttribute('href');
}
function controls(){
  const s=state?.subscription;
  $('billing-checkout').hidden=!s?.can_checkout;
  $('billing-portal').hidden=!s?.can_portal;
  $('billing-refresh').hidden=!s?.billing_available;
  $('billing-test-note').hidden=!s?.billing_available;
  for(const id of ['billing-checkout','billing-portal','billing-refresh','billing-new-request'])$(id).disabled=busy;
}
// Old backend responses lack the flag; hosted TEST then remains closed.
function keyManagementAvailable(s){return !hostedTest||s?.api_key_management_available===true;}
function render(data){
  state=data;const s=data.subscription;
  $('billing-plan').textContent=s.plan;
  $('billing-status').textContent=statusLabels[s.status]+(s.cancel_at_period_end?' · Opzegging ingepland':'');
  $('billing-price').textContent=new Intl.NumberFormat('nl-NL',{style:'currency',currency:s.currency}).format(s.price_monthly_cents/100)+' / maand';
  $('billing-period').textContent=s.period_end_utc??'—';
  const keyAvailable=keyManagementAvailable(s);
  $('billing-access').textContent=hostedTest&&!keyAvailable?(s.api_access?'DATA-recht bevestigd · API-keybeheer niet beschikbaar':'Geen DATA-recht'):s.api_access?'Actief':'Geen toegang';
  $('billing-keys-summary').textContent=s.api_access?('Maximaal '+s.max_api_keys+' API-keys, '+s.max_origins_per_key+' origins per key.'):'Beschikbaar met een geldig DATA-abonnement.';
  $('billing-details').hidden=false;
  $('key-card').hidden=!keyAvailable;
  if(keyAvailable)setKeyContext(data.account_id,s.api_access,s.max_api_keys,s.max_origins_per_key);
  else stopKeys();
  if(s.plan==='DATA'){
    try{localStorage.removeItem('3dt:local:checkout:'+data.account_id);}catch{}
    localRequest=null;
    $('billing-new-request').hidden=true;
  }
  controls();
}
function errorText(e){
  if(e.code==='UNAUTHENTICATED')return 'Je sessie is verlopen. Log opnieuw in.';
  if(e.code==='BILLING_QUARANTINED')return 'Het abonnement moet worden gecontroleerd. De laatst bekende gegevens zijn mogelijk niet actueel.';
  if(e.status===409)return 'Er bestaat mogelijk al een betaalaanvraag of abonnement. Ververs eerst de status.';
  if(e.status===429)return 'Te veel aanvragen. Probeer het over enkele minuten opnieuw.';
  return 'Billing is tijdelijk niet bereikbaar. Controleer de TEST-configuratie of probeer later opnieuw.';
}
function newId(renew=false){
  try{return checkoutRequestId(localStorage,state.account_id,()=>crypto.randomUUID(),renew);}
  catch{if(!localRequest||renew)localRequest=crypto.randomUUID();return localRequest;}
}
async function run(action,renew=false){
  if(!active||busy)return;
  const my=generation;busy=true;controls();
  const opensStripe=action==='checkout'||action==='portal';
  let tab=null,navigated=false;
  if(opensStripe){
    clearLink();
    tab=reserveStripeTab((url,target)=>window.open(url,target));
    notice('Stripe openen…');
  }
  try{
    if(action==='status'||action==='refresh'){
      const data=await client[action]();if(my!==generation)return;
      render(data);
      notice(data.subscription.billing_available?'':'Billing TEST is nog niet geconfigureerd.');
      if(action==='refresh'&&data.subscription.plan==='FREE'&&waiting>Date.now())notice('Nog geen betaald abonnement bevestigd. Na betaling kan verwerking even duren.');
      if(waitingMode==='checkout'&&data.subscription.plan==='DATA'&&data.subscription.api_access&&waiting>Date.now()){
        waiting=0;clearLink();notice(keyManagementAvailable(data.subscription)?'Je DATA-toegang is bevestigd.':'Je DATA-abonnement is bevestigd. API-keybeheer is momenteel niet beschikbaar.');
      }
    }else{
      const url=action==='checkout'?await client.checkout(newId(renew)):await client.portal();
      if(my!==generation)return;
      $('billing-new-request').hidden=true;
      linkMode=action;
      navigated=navigateStripeTab(tab,url,action);
      if(navigated){
        beginWaiting(action);
        notice('Stripe is geopend in een nieuw tabblad. Keer daarna terug naar dit account.');
      }else{
        const link=$('billing-stripe-link');
        link.href=url;
        link.textContent=action==='checkout'?'Open Stripe Checkout (test)':'Open Stripe-klantenportaal (test)';
        link.hidden=false;
        notice('Stripe kon niet automatisch openen. Gebruik de knop om verder te gaan.');
      }
    }
  }catch(e){
    if(my!==generation)return;
    notice(errorText(e));
    if(hostedTest&&(action==='status'||action==='refresh')){
      stopKeys();$('key-card').hidden=true;
    }
    if(action==='checkout'&&e.status===409&&state?.subscription.can_checkout)$('billing-new-request').hidden=false;
    if(action==='status'){$('billing-status').textContent='Abonnement niet beschikbaar';$('billing-refresh').hidden=false;}
  }finally{if(!navigated)closeUnusedStripeTab(tab);if(my===generation){busy=false;controls();if(!state)$('billing-refresh').hidden=false;}}
}
function beginWaiting(mode){waitingMode=mode;waiting=Date.now()+5*60*1000;}
function tick(){
  if(active&&waiting>Date.now()&&document.visibilityState==='visible'&&!busy)run('refresh');
}
$('billing-checkout').addEventListener('click',()=>run('checkout'));
$('billing-portal').addEventListener('click',()=>run('portal'));
$('billing-refresh').addEventListener('click',()=>run('refresh'));
$('billing-new-request').addEventListener('click',()=>run('checkout',true));
$('billing-stripe-link').addEventListener('click',()=>beginWaiting(linkMode));
window.addEventListener('focus',tick);
document.addEventListener('visibilitychange',tick);
export function stopBilling(){
  stopKeys();$('key-card').hidden=true;
  generation++;active=false;busy=false;state=null;waiting=0;waitingMode=null;linkMode=null;localRequest=null;
  clearInterval(timer);clearLink();notice();
  $('billing-details').hidden=true;$('billing-plan').textContent='';
  $('billing-status').textContent='Abonnement ophalen…';$('billing-keys-summary').textContent='Abonnement ophalen…';
  $('billing-new-request').hidden=true;controls();
}
export async function startBilling(){
  stopBilling();active=true;
  const my=generation;
  await run('status');if(my!==generation)return;
  if(state?.subscription.billing_available)await run('refresh');
  if(my!==generation)return;
  timer=setInterval(tick,15000);
}
