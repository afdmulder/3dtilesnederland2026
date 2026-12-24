import test from 'node:test';
import assert from 'node:assert/strict';
import {reserveStripeTab,navigateStripeTab,closeUnusedStripeTab} from '../assets/stripe-tab.mjs';
function fakeTab(){
  const calls=[];
  const tab={opener:{},closed:false,location:{replace:url=>calls.push(url)},close(){this.closed=true;}};
  return {tab,calls};
}
test('Click reserves blank tab and detaches opener before API response',()=>{
  const {tab,calls}=fakeTab();
  assert.equal(reserveStripeTab((url,target)=>{
    assert.equal(url,'about:blank');assert.equal(target,'_blank');return tab;
  }),tab);
  assert.equal(tab.opener,null);assert.deepEqual(calls,[]);
});
test('Popup blocked or throws returns null for fallback',()=>{
  assert.equal(reserveStripeTab(()=>null),null);
  assert.equal(reserveStripeTab(()=>{throw Error('blocked')}),null);
});
test('Cannot detach opener: close blank and fall back',()=>{
  const {tab}=fakeTab();
  Object.defineProperty(tab,'opener',{get:()=>({}),set:()=>{},configurable:true});
  assert.equal(reserveStripeTab(()=>tab),null);assert.equal(tab.closed,true);
});
test('Checkout and portal navigate only to matching validated URLs',()=>{
  for(const [action,url] of [['checkout','https://checkout.stripe.com/c/pay/cs_test_fixture'],['portal','https://billing.stripe.com/p/session/test_fixture']]){
    const {tab,calls}=fakeTab();reserveStripeTab(()=>tab);
    assert.equal(navigateStripeTab(tab,url,action),true);
    assert.deepEqual(calls,[url]);assert.equal(tab.closed,false);
  }
});
test('Closed tab or navigation failure uses existing fallback link',()=>{
  const {tab}=fakeTab();tab.closed=true;
  const url='https://checkout.stripe.com/c/pay/cs_test_fixture';
  assert.equal(navigateStripeTab(tab,url,'checkout'),false);
  assert.equal(navigateStripeTab(null,url,'checkout'),false);
  tab.closed=false;tab.location.replace=()=>{throw Error('blocked')};
  assert.equal(navigateStripeTab(tab,url,'checkout'),false);
});
test('Untrusted URL is rejected before navigation',()=>{
  const {tab,calls}=fakeTab();
  assert.throws(()=>navigateStripeTab(tab,'https://evil.example/','checkout'));
  assert.deepEqual(calls,[]);
});
test('Unused tab can be closed on error or stale account',()=>{
  const {tab}=fakeTab();closeUnusedStripeTab(tab);assert.equal(tab.closed,true);
  closeUnusedStripeTab(null);
});
