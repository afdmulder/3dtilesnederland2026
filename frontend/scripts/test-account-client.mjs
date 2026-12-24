import test from 'node:test';
import assert from 'node:assert/strict';
import {createAccountClient,validNewPassword} from '../assets/account-client.mjs';
const token='a'.repeat(64),user={id:1,uuid:'fixture',display_name:'Test',email:'test@example.com'};
function mock(replies){
  const calls=[];
  const fetcher=async (url,options)=>{
    calls.push({url,options});
    assert.ok(replies.length,'Unexpected request');
    const [status,data]=replies.shift();
    return {ok:status>=200&&status<300,status,json:async()=>data};
  };
  return {client:createAccountClient(fetcher),calls};
}
const ok=data=>[200,{ok:true,data}];
const csrf=()=>ok({csrf_token:token});
test('Unauthenticated is not an API failure',async()=>{
  const {client,calls}=mock([[401,{ok:false,error:{code:'UNAUTHENTICATED'}}]]);
  assert.equal(await client.me(),null);assert.equal(calls[0].url,'/api/account/me.php');
});
test('Authenticated account reads server identity',async()=>{
  const {client}=mock([ok({user})]);assert.deepEqual(await client.me(),user);
});
test('Bad server identity rejected',async()=>{
  const {client}=mock([ok({user:{email:'test@example.com'}})]);await assert.rejects(client.me(),{code:'INVALID_RESPONSE'});
});
test('Login with fresh CSRF and same-origin cookies',async()=>{
  const {client,calls}=mock([csrf(),ok({user,csrf_token:'b'.repeat(64)})]);
  assert.deepEqual(await client.login('test@example.com','test-password'),user);
  assert.equal(calls[1].url,'/api/account/login.php');assert.equal(calls[1].options.headers['X-CSRF-Token'],token);
  assert.equal(calls[1].options.credentials,'same-origin');assert.equal(calls[1].options.redirect,'error');
  assert.deepEqual(JSON.parse(calls[1].options.body),{email:'test@example.com',password:'test-password'});
});
test('CSRF invalid blocks mutation',async()=>{
  const {client,calls}=mock([ok({csrf_token:'bad'})]);await assert.rejects(client.logout(),{code:'INVALID_RESPONSE'});assert.equal(calls.length,1);
});
test('Registration sends display name and language, no confirmation or token',async()=>{
  const {client,calls}=mock([csrf(),[202,{ok:true,data:{message:'Registration request received.'}}]]);
  await client.register('test@example.com','test-password','Test');
  assert.deepEqual(JSON.parse(calls[1].options.body),{email:'test@example.com',password:'test-password',display_name:'Test',language:'nl'});
});
for(const [method,endpoint] of [['forgot','forgot-password'],['resend','resend-verification'],['logout','logout']]){
  test(method+' endpoint and CSRF',async()=>{
    const {client,calls}=mock([csrf(),ok({message:'OK'})]);await client[method]('test@example.com');
    assert.equal(calls[1].url,'/api/account/'+endpoint+'.php');
    assert.equal(calls[1].options.headers['X-CSRF-Token'],token);
    assert.deepEqual(JSON.parse(calls[1].options.body),method==='logout'?{}:{email:'test@example.com',language:'nl'});
  });
}
test('Server unavailable is not treated as logout',async()=>{
  const {client}=mock([[503,{ok:false,error:{code:'ME_UNAVAILABLE'}}]]);await assert.rejects(client.me(),{code:'ME_UNAVAILABLE',status:503});
});
test('Invalid credentials are propagated',async()=>{
  const {client}=mock([csrf(),[401,{ok:false,error:{code:'INVALID_CREDENTIALS'}}]]);await assert.rejects(client.login('test@example.com','wrong'),{code:'INVALID_CREDENTIALS',status:401});
});
test('Network or non-JSON response fails closed',async()=>{
  await assert.rejects(createAccountClient(async()=>{throw Error('offline')}).me(),{code:'CONNECTION_FAILED'});
  await assert.rejects(createAccountClient(async()=>({json:async()=>{throw Error('not JSON')}})).me(),{code:'CONNECTION_FAILED'});
});
test('Password count and UTF-8 bytes match backend boundaries',()=>{
  assert.equal(validNewPassword('a'.repeat(11)),false);
  assert.equal(validNewPassword('a'.repeat(12)),true);
  assert.equal(validNewPassword('é'.repeat(36)),true);
  assert.equal(validNewPassword('é'.repeat(37)),false);
  assert.equal(validNewPassword('a'.repeat(12)+'\0'),false);
});
