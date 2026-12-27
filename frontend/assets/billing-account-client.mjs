import {createAccountClient,AccountError} from './account-client.mjs';

export function stripeUrl(value,action){
  let url;
  try{url=new URL(value);}catch{throw new AccountError('INVALID_RESPONSE');}
  const host=action==='checkout'?'checkout.stripe.com':'billing.stripe.com';
  if(url.protocol!=='https:'||url.hostname!==host||url.port||url.username||url.password)throw new AccountError('INVALID_RESPONSE');
  return url.href;
}
export function createBillingAccountClient(fetcher=globalThis.fetch){
  const auth=createAccountClient(fetcher);
  async function send(action,requestId){
    const token=action?await auth.token():null;
    let response,result;
    try{
      response=await fetcher('/api/billing/account.php',{method:action?'POST':'GET',credentials:'same-origin',cache:'no-store',redirect:'error',
        headers:{Accept:'application/json',...(action?{'Content-Type':'application/json','X-CSRF-Token':token}:{})},
        ...(action?{body:JSON.stringify({action,...(action==='checkout'?{request_id:requestId}:{})})}:{})});
      result=await response.json();
    }catch{throw new AccountError('CONNECTION_FAILED');}
    if(!response.ok||result?.ok!==true)throw new AccountError(typeof result?.error?.code==='string'?result.error.code:'INVALID_RESPONSE',response.status);
    const data=result.data;
    if(action==='checkout'||action==='portal')return stripeUrl(data?.url,action);
    const s=data?.subscription;
    if(!Number.isInteger(data?.account_id)||data.account_id<1||!s||
        !['FREE','DATA'].includes(s.plan)||
        !['free','cancelled','incomplete','trialing','active','past_due','unpaid','paused'].includes(s.status)||
        !['api_access','billing_available','can_checkout','can_portal','cancel_at_period_end'].every(k=>typeof s[k]==='boolean')||
        (Object.hasOwn(s,'api_key_management_available')&&typeof s.api_key_management_available!=='boolean')||
        !Number.isInteger(s.price_monthly_cents)||s.price_monthly_cents<0||s.currency!=='EUR'||
        !Number.isInteger(s.max_api_keys)||!Number.isInteger(s.max_origins_per_key)||
        ![s.period_start_utc,s.period_end_utc].every(v=>v===null||(typeof v==='string'&&/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(v))))throw new AccountError('INVALID_RESPONSE');
    return data;
  }
  return {status:()=>send(),refresh:()=>send('refresh'),checkout:id=>send('checkout',id),portal:()=>send('portal')};
}
export function checkoutRequestId(storage,accountId,makeId,renew=false){
  const key='3dt:local:checkout:'+accountId;
  let id=renew?null:storage.getItem(key);
  if(!id||! /^[A-Za-z0-9_-]{16,100}$/.test(id)){
    id=makeId();storage.setItem(key,id);
  }
  return id;
}
