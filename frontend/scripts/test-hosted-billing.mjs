import test from 'node:test';
import assert from 'node:assert/strict';

test('Hosted TEST key panel follows explicit availability, not entitlement alone', async()=>{
  const elements=new Map();
  const element=()=>({hidden:false,disabled:false,textContent:'',dataset:{},children:[],
    addEventListener(){},removeAttribute(){},replaceChildren(){this.children=[];},
    append(...items){this.children.push(...items);},querySelectorAll(){return [];}});
  globalThis.document={createElement:element,getElementById(id){if(!elements.has(id))elements.set(id,element());return elements.get(id);},addEventListener(){},visibilityState:'visible'};
  globalThis.window={addEventListener(){}};
  globalThis.location={hostname:'test.3dtilesnederland.nl'};
  globalThis.localStorage={removeItem(){}};
  const calls=[];
  const base={plan:'DATA',status:'active',api_access:true,billing_available:true,can_checkout:false,can_portal:true,cancel_at_period_end:false,price_monthly_cents:795,currency:'EUR',max_api_keys:5,max_origins_per_key:10,period_start_utc:'2026-12-26 12:00:00',period_end_utc:'2027-01-26 12:00:00'};
  let status=base,refresh=base,failed=false;
  globalThis.fetch=async(url,options)=>{
    calls.push([url,options.method]);
    if(url==='/api/account/csrf.php')return {ok:true,status:200,json:async()=>({ok:true,data:{csrf_token:'a'.repeat(64)}})};
    if(url==='/api/keys/list.php?account_id=2')return {ok:true,status:200,json:async()=>({ok:true,data:{keys:[]}})};
    assert.equal(url,'/api/billing/account.php');
    if(failed&&options.method==='POST')return {ok:false,status:503,json:async()=>({ok:false,error:{code:'BILLING_UNAVAILABLE'}})};
    return {ok:true,status:200,json:async()=>({ok:true,data:{account_id:2,subscription:options.method==='GET'?status:refresh}})};
  };
  const billing=await import('../dist/assets/billing-account.js');
  const keyCalls=()=>calls.filter(([url])=>url.startsWith('/api/keys/'));
  const settled=()=>new Promise(resolve=>setImmediate(resolve));
  try{
    // Older backend or disabled flag, even with paid DATA access.
    for(const enabled of [undefined,false]){
      status=refresh={...base,...(enabled===undefined?{}:{api_key_management_available:enabled})};
      calls.length=0;await billing.startBilling();await settled();
      assert.deepEqual(calls,[['/api/billing/account.php','GET'],['/api/account/csrf.php','GET'],['/api/billing/account.php','POST']]);
      assert.match(elements.get('billing-access').textContent,/DATA-recht bevestigd/);
      assert.equal(elements.get('key-panel').hidden,true);
      assert.equal(elements.get('key-card').hidden,true);
      assert.equal(elements.get('billing-portal').hidden,false);
    }
    // Explicit enable: synchronize the confirmed account context only.
    status=refresh={...base,api_key_management_available:true};
    calls.length=0;await billing.startBilling();await settled();
    assert.deepEqual(keyCalls(),[['/api/keys/list.php?account_id=2','GET']]);
    assert.equal(elements.get('key-card').hidden,false);
    assert.equal(elements.get('key-panel').hidden,false);
    assert.equal(elements.get('key-quota').textContent,'0 / 5 API-keys in gebruik');
    assert.equal(elements.get('key-create').children.length,1);
    // Expired/no DATA: allow listing/revocation of existing keys, not creation.
    status=refresh={...base,api_key_management_available:true,api_access:false,max_api_keys:0,max_origins_per_key:0};
    calls.length=0;await billing.startBilling();await settled();
    assert.deepEqual(keyCalls(),[['/api/keys/list.php?account_id=2','GET']]);
    assert.equal(elements.get('key-create').children.length,0);
    assert.equal(elements.get('key-quota').textContent,'Geen actieve DATA-toegang');
    // Backend disables the feature during refresh: clear and hide the panel.
    status={...base,api_key_management_available:true};refresh={...base,api_key_management_available:false};
    await billing.startBilling();await settled();
    assert.equal(elements.get('key-panel').hidden,true);
    assert.equal(elements.get('key-card').hidden,true);
    assert.equal(elements.get('key-secret').hidden,true);
    assert.equal(elements.get('key-list').children.length,0);
    // Refresh failure also fails closed, without inventing FREE status.
    status=refresh={...base,api_key_management_available:true};failed=true;
    await billing.startBilling();await settled();
    assert.equal(elements.get('key-card').hidden,true);
    assert.equal(elements.get('key-panel').hidden,true);
    assert.equal(elements.get('billing-plan').textContent,'DATA');
  }finally{billing.stopBilling();}
  assert.equal(elements.get('key-card').hidden,true);
  assert.equal(elements.get('key-secret').hidden,true);
});
