import {stripeUrl} from './billing-account-client.mjs';

// Called synchronously from the click handler, before awaiting the API.
// Do not use the noopener feature here: browsers may return no WindowProxy.
// Instead detach the blank tab's opener before ever navigating it to Stripe.
export function reserveStripeTab(open){
  let tab=null;
  try{
    tab=open('about:blank','_blank');
    if(!tab||tab.closed)return null;
    tab.opener=null;
    if(tab.opener!==null)throw new Error('Unable to detach opener');
    return tab;
  }catch{
    closeUnusedStripeTab(tab);
    return null;
  }
}
export function navigateStripeTab(tab,value,action){
  const url=stripeUrl(value,action);
  try{
    if(!tab||tab.closed)return false;
    tab.location.replace(url);
    return true;
  }catch{return false;}
}
export function closeUnusedStripeTab(tab){
  try{if(tab&&!tab.closed)tab.close();}catch{}
}
