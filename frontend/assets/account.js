import {createAccountClient,validNewPassword} from './account-client.mjs';
import {startBilling,stopBilling} from './billing-account.js';

const client=createAccountClient();
const $=id=>document.getElementById(id);
const guest=$('account-guest'),profile=$('account-user'),retry=$('account-retry');
const status=$('account-status'),forms=[...document.querySelectorAll('[data-auth-form]')];
const buttons=[...document.querySelectorAll('[data-auth-view]')];
let busy=false;
const hostedTest=location.hostname==='test.3dtilesnederland.nl';
let googleAvailable=!hostedTest;
function message(text='',kind=''){
  status.textContent=text;status.dataset.kind=kind;status.hidden=!text;
}
function errorText(e){
  if(e.code==='GOOGLE_UNAVAILABLE')return 'Inloggen met Google is tijdelijk niet beschikbaar.';
  if(e.code==='INVALID_CREDENTIALS')return 'Inloggen is niet gelukt. Controleer je gegevens en bevestig zo nodig eerst je e-mailadres.';
  if(e.code==='INVALID_REGISTRATION'||e.code==='INVALID_EMAIL')return 'Controleer je naam, e-mailadres en wachtwoord.';
  if(e.status===429)return 'Te veel pogingen. Probeer het later opnieuw.';
  if(e.code==='INVALID_CSRF_TOKEN')return 'Je sessie is verlopen. Probeer opnieuw.';
  if(e.code==='CONNECTION_FAILED'||e.status===503)return hostedTest?'De TEST-account-API is tijdelijk niet beschikbaar.':'De account-API is niet bereikbaar. Start de lokale PHP-server via npm run dev en open http://127.0.0.1:8080/.';
  return 'De actie is niet gelukt. Probeer opnieuw.';
}
function setBusy(value){
  busy=value;
  for(const button of document.querySelectorAll('#account-guest button, #logout, #account-retry'))button.disabled=value;
}
function view(name,clear=true){
  if(clear)message();
  for(const form of forms){
    form.hidden=form.dataset.authForm!==name;
    if(form.hidden)for(const password of form.querySelectorAll('input[type=password]'))password.value='';
  }
  for(const button of buttons)if(button.hasAttribute('aria-pressed'))button.setAttribute('aria-pressed',String(button.dataset.authView===name));
  $('google-option').hidden=!googleAvailable||!['login','register'].includes(name);
}
function showUser(user){
  guest.hidden=true;profile.hidden=false;retry.hidden=true;
  for(const form of forms)form.reset();
  $('account-name').textContent=user.display_name||'Mijn account';
  $('account-email').textContent=user.email;
  message('Je bent ingelogd.','success');
  const intro=document.querySelector('.page-intro p');if(intro)intro.textContent=hostedTest?'TEST: accountbeheer. Abonnementen en API-keys volgen in de volgende fase.':'Beheer je abonnement en toegang tot datasets.';
  if(hostedTest){document.querySelector('.billing-card').hidden=true;document.querySelector('.key-card').hidden=true;}
  if(!hostedTest)startBilling();
}
function showGuest(){
  stopBilling();
  const intro=document.querySelector('.page-intro p');if(intro)intro.textContent='Log in of maak een account aan.';
  profile.hidden=true;guest.hidden=false;retry.hidden=true;
  $('account-name').textContent='';$('account-email').textContent='';
  view('login');
}
async function refresh(){
  if(busy)return;
  setBusy(true);stopBilling();guest.hidden=true;profile.hidden=true;retry.hidden=true;
  message('Accountverbinding controleren…');
  try{const user=await client.me();if(user)showUser(user);else {if(hostedTest)googleAvailable=await client.googleAvailable();showGuest();}}
  catch(e){message(errorText(e),'error');retry.hidden=false;}
  finally{setBusy(false);}
}
for(const button of buttons)button.addEventListener('click',()=>{if(!busy)view(button.dataset.authView);});
for(const form of forms)form.addEventListener('submit',async e=>{
  e.preventDefault();if(busy)return;
  const mode=form.dataset.authForm;
  const data=new FormData(form),email=String(data.get('email')||'').trim();
  const password=String(data.get('password')||'');
  if(mode==='register'&&(password!==data.get('confirm')||!validNewPassword(password))){
    message('De wachtwoorden moeten gelijk zijn en minimaal 12 tekens en maximaal 72 UTF-8 bytes bevatten.','error');return;
  }
  setBusy(true);message('Even geduld…');
  try{
    if(mode==='login'){showUser(await client.login(email,password));}
    else if(mode==='register'){
      await client.register(email,password,String(data.get('display_name')||'').trim());
      form.reset();view('login',false);$('login-email').value=email;
      message('Je aanvraag is ontvangen. Als registratie mogelijk is, ontvang je een verificatiemail. Bevestig eerst je e-mailadres en log daarna in.','success');
    }else{
      await client[mode](email);form.reset();view('login',false);$('login-email').value=email;
      message(mode==='forgot'?'Als dit e-mailadres bij een account hoort, ontvang je een herstellink.':'Als verificatie nodig is, ontvang je een nieuwe verificatiemail.','success');
    }
  }catch(err){message(errorText(err),'error');}
  finally{for(const input of form.querySelectorAll('input[type=password]'))input.value='';setBusy(false);}
});
$('logout').addEventListener('click',async()=>{
  if(busy)return;setBusy(true);stopBilling();message('Uitloggen…');
  try{await client.logout();if(hostedTest)googleAvailable=await client.googleAvailable();showGuest();message('Je bent uitgelogd.','success');}
  catch(e){message(errorText(e),'error');if(!hostedTest)startBilling();}
  finally{setBusy(false);}
});
$('google-login').addEventListener('click',async()=>{
  if(busy)return;setBusy(true);message('Google openen…');
  try{
    if(hostedTest){location.assign(await client.googleStart());return;}
    const token=await client.token();
    const form=document.createElement('form');form.method='post';form.action='/api/account/google-login.php';form.hidden=true;
    const field=document.createElement('input');field.type='hidden';field.name='csrf';field.value=token;form.append(field);
    document.body.append(form);form.submit();
  }catch(e){message(errorText(e),'error');setBusy(false);}
});
retry.addEventListener('click',refresh);
window.addEventListener('pageshow',event=>{if(event.persisted){setBusy(false);refresh();}});
refresh();
