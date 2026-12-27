import test from 'node:test';
import assert from 'node:assert/strict';
import {createBillingAccountClient,checkoutRequestId,stripeUrl} from '../assets/billing-account-client.mjs';
const token='a'.repeat(64),s={plan:'FREE',status:'free',api_access:false,billing_available:true,can_checkout:true,can_portal:false,cancel_at_period_end:false,price_monthly_cents:795,currency:'EUR',max_api_keys:0,max_origins_per_key:0,period_start_utc:null,period_end_utc:null};
const ok=data=>[200,{ok:true,data}],csrf=()=>ok({csrf_token:token});
function mock(replies){
  const calls=[];
  const fetcher=async (url,options)=>{
    calls.push({url,options});
    assert.ok(replies.length);
    const [status,data]=replies.shift();
    return {ok:status>=200&&status<300,status,json:async()=>data};
  };
  return {client:createBillingAccountClient(fetcher),calls};
}
test('Read-only local account status',async()=>{
  const {client,calls}=mock([ok({subscription:s,account_id:17})]);
  assert.deepEqual(await client.status(),{subscription:s,account_id:17});
  assert.equal(calls[0].url,'/api/billing/account.php');
  assert.equal(calls[0].options.method,'GET');
});
for(const action of ['checkout','portal','refresh']){
  test(action+' uses CSRF and sends no account identity',async()=>{
    const result=action==='refresh'?{subscription:s,account_id:17}:{url:action==='checkout'?'https://checkout.stripe.com/c/pay/cs_test_fixture':'https://billing.stripe.com/p/session/test_fixture'};
    const {client,calls}=mock([csrf(),ok(result)]);
    await client[action]('request_id_fixture_123');
    assert.equal(calls[1].options.headers['X-CSRF-Token'],token);
    assert.equal(calls[1].options.credentials,'same-origin');
    assert.equal(calls[1].options.redirect,'error');
    assert.deepEqual(JSON.parse(calls[1].options.body),action==='checkout'?{action,request_id:'request_id_fixture_123'}:{action});
  });
}
test('Reject unsafe Stripe hosts and schemes',()=>{
  for(const url of ['http://checkout.stripe.com/a','https://checkout.stripe.com.example.com/a','https://evil@checkout.stripe.com/a','https://checkout.stripe.com:1234/a'])assert.throws(()=>stripeUrl(url,'checkout'));
  assert.throws(()=>stripeUrl('https://checkout.stripe.com/a','portal'));
});
test('Reject invented subscription state',async()=>{
  const {client}=mock([ok({subscription:{...s,plan:'PRO'},account_id:17})]);
  await assert.rejects(client.status(),{code:'INVALID_RESPONSE'});
});
test('Connection failure does not create FREE status',async()=>{
  const {client}=mock([csrf(),[503,{ok:false,error:{code:'BILLING_UNAVAILABLE'}}]]);
  await assert.rejects(client.refresh(),{code:'BILLING_UNAVAILABLE'});
});
test('Conflict not treated as checkout success',async()=>{
  const {client}=mock([csrf(),[409,{ok:false,error:{code:'BILLING_CONFLICT'}}]]);
  await assert.rejects(client.checkout('request_id_fixture_123'),{code:'BILLING_CONFLICT'});
});
test('Persistent request ID reused per account, renewed only intentionally',()=>{
  const map=new Map(),storage={getItem:k=>map.get(k),setItem:(k,v)=>map.set(k,v)};
  const a=()=> 'first_request_fixture',b=()=> 'other_request_fixture';
  assert.equal(checkoutRequestId(storage,1,a),a());
  assert.equal(checkoutRequestId(storage,1,b),a());
  assert.equal(checkoutRequestId(storage,2,b),b());
  assert.equal(checkoutRequestId(storage,1,b,true),b());
});
test('Hosted key management signal accepts explicit booleans but rejects malformed values',async()=>{
  for(const enabled of [true,false]){
    const {client}=mock([ok({subscription:{...s,api_key_management_available:enabled},account_id:17})]);
    assert.equal((await client.status()).subscription.api_key_management_available,enabled);
  }
  for(const invalid of ['true',1,null]){
    const {client}=mock([ok({subscription:{...s,api_key_management_available:invalid},account_id:17})]);
    await assert.rejects(client.status(),{code:'INVALID_RESPONSE'});
  }
});
