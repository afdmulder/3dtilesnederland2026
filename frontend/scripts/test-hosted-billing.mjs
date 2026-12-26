import test from 'node:test';
import assert from 'node:assert/strict';

test('Hosted TEST billing refresh never calls key endpoints, even with DATA entitlement', async()=>{
  const elements=new Map();
  const element=()=>({hidden:false,disabled:false,textContent:'',dataset:{},
    addEventListener(){},removeAttribute(){},replaceChildren(){},querySelectorAll(){return [];}});
  globalThis.document={getElementById(id){if(!elements.has(id))elements.set(id,element());return elements.get(id);},addEventListener(){},visibilityState:'visible'};
  globalThis.window={addEventListener(){}};
  globalThis.location={hostname:'test.3dtilesnederland.nl'};
  globalThis.localStorage={removeItem(){}};
  const calls=[];
  const data={account_id:2,subscription:{plan:'DATA',status:'active',api_access:true,billing_available:true,can_checkout:false,can_portal:true,cancel_at_period_end:false,price_monthly_cents:795,currency:'EUR',max_api_keys:5,max_origins_per_key:10,period_start_utc:'2026-12-26 12:00:00',period_end_utc:'2027-01-26 12:00:00'}};
  globalThis.fetch=async(url,options)=>{
    calls.push([url,options.method]);
    const payload=url==='/api/account/csrf.php'?{csrf_token:'a'.repeat(64)}:data;
    return {ok:true,status:200,json:async()=>({ok:true,data:payload})};
  };
  const billing=await import('../dist/assets/billing-account.js');
  try{
    await billing.startBilling();
    assert.deepEqual(calls,[['/api/billing/account.php','GET'],['/api/account/csrf.php','GET'],['/api/billing/account.php','POST']]);
    assert.match(elements.get('billing-access').textContent,/DATA-recht bevestigd/);
    assert.equal(elements.get('key-panel').hidden,true);
    assert.equal(elements.get('billing-portal').hidden,false);
  }finally{billing.stopBilling();}
});
