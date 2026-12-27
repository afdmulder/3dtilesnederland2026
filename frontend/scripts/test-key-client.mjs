import test from 'node:test';
import assert from 'node:assert/strict';
import {createKeyClient,metadata,tilesetUrl,tilesetTemplate,savedKeyUrl,datasetRows} from '../assets/key-client.mjs';
const u='a1234567-1234-4123-8123-123456789012',raw='Abcdefgh12345678901234',token='a'.repeat(64);
const k={uuid:u,name:'Viewer',description:null,key_prefix:raw.slice(0,8),status:'active',expires_at:null,sync_version:1,synced_version:0};
const ok=data=>[200,{ok:true,data}],csrf=()=>ok({csrf_token:token});
function mock(replies){
  const calls=[];
  const client=createKeyClient(async(url,options)=>{
    calls.push({url,options});assert.ok(replies.length);const [status,data]=replies.shift();
    return {ok:status<300,status,json:async()=>data};
  });
  return {client,calls};
}
test('List uses account ID, no cache, and strips unexpected secret fields',async()=>{
  const {client,calls}=mock([ok({keys:[{...k,key:raw,key_hash:'hidden'}]})]);
  assert.deepEqual(await client.list(17),[k]);
  assert.equal(calls[0].url,'/api/keys/list.php?account_id=17');
  assert.equal(calls[0].options.cache,'no-store');
  assert.equal(calls[0].options.credentials,'same-origin');
});
test('Create exposes original key only in explicit create response',async()=>{
  const {client,calls}=mock([csrf(),ok({key:{...k,key:raw}})]);
  assert.deepEqual(await client.create(17,'Viewer','',null),{metadata:k,raw});
  assert.equal(calls[1].options.headers['X-CSRF-Token'],token);
  assert.deepEqual(JSON.parse(calls[1].options.body),{account_id:17,name:'Viewer',description:null,expires_at:null});
});
test('Create rejects malformed or unrelated original key',async()=>{
  const {client}=mock([csrf(),ok({key:{...k,key:'x'.repeat(22)}})]);
  await assert.rejects(client.create(17,'Viewer','',null),{code:'INVALID_RESPONSE'});
});
test('Update sends scoped metadata without credential',async()=>{
  const {client,calls}=mock([csrf(),ok({key:k})]);await client.update(17,u,'Viewer','new','2027-01-24 10:00:00');
  assert.deepEqual(JSON.parse(calls[1].options.body),{account_id:17,uuid:u,name:'Viewer',description:'new',expires_at:'2027-01-24 10:00:00'});
});
for(const action of ['deactivate','reactivate','revoke'])test('Status '+action+' uses fresh CSRF and scoped UUID',async()=>{
  const {client,calls}=mock([csrf(),ok({key:k})]);await client.status(17,u,action);
  assert.equal(calls[1].url,'/api/keys/'+action+'.php');assert.deepEqual(JSON.parse(calls[1].options.body),{account_id:17,uuid:u});
});
test('Origins and presets use actual API list shape',async()=>{
  const {client,calls}=mock([ok({origins:['https://viewer.example'],presets:[{name:'Local',origin:'http://localhost:5173'}]})]);
  assert.deepEqual(await client.access('origins',17,u),{items:['https://viewer.example'],presets:[{name:'Local',origin:'http://localhost:5173'}]});
  assert.equal(calls[0].url,'/api/keys/origins/list.php?account_id=17&uuid='+u);
});
test('Dataset catalog does not expose storage metadata',async()=>{
  const {client}=mock([ok({datasets:['buildings_nl'],available:[{code:'buildings_nl',entrypoint:'tileset.json',storage_prefix:'private'}]})]);
  assert.deepEqual(await client.access('datasets',17,u),{items:['buildings_nl'],available:[{code:'buildings_nl',entrypoint:'tileset.json'}]});
});
for(const [kind,field,value] of [['origins','origin','https://viewer.example'],['datasets','dataset_code','buildings_nl']])for(const action of ['add','remove'])test(kind+' '+action+' uses scoped CSRF mutation',async()=>{
  const {client,calls}=mock([csrf(),ok({[kind]:[]})]);await client.access(kind,17,u,action,value);
  assert.equal(calls[1].url,'/api/keys/'+kind+'/'+action+'.php');
  assert.deepEqual(JSON.parse(calls[1].options.body),{account_id:17,uuid:u,[field]:value});
});
test('Invalid scope or action sends no request',async()=>{
  const {client,calls}=mock([]);
  await assert.rejects(client.list(0));await assert.rejects(client.status(17,u,'../billing'));await assert.rejects(client.access('invalid',17,u));await assert.rejects(client.status(17,'bad','revoke'));assert.equal(calls.length,0);
});
test('Server error propagated without fake successful state',async()=>{
  const {client}=mock([csrf(),[409,{ok:false,error:{code:'API_KEY_QUOTA_EXCEEDED'}}]]);
  await assert.rejects(client.create(17,'Viewer','',null),{code:'API_KEY_QUOTA_EXCEEDED'});
});
test('Invalid metadata is rejected',()=>{assert.throws(()=>metadata({...k,status:'other'}));assert.throws(()=>metadata({...k,synced_version:2}));});
test('URL points exclusively to documented LOCAL Worker route',()=>{
  assert.equal(tilesetUrl(raw,'buildings_nl','tileset.json'),'https://api-local.3dtiles.nl/v1/'+raw+'/buildings_nl/tileset.json');
  for(const entry of ['../tileset.json','https://evil.example/x','tileset.json?x=1','%2e%2e/x'])assert.throws(()=>tilesetUrl(raw,'buildings_nl',entry));
  assert.throws(()=>tilesetUrl(raw,'../private','tileset.json'));
});


test('Worker URLs isolate LOCAL and hosted TEST and reject unknown hosts',()=>{
  for(const host of ['localhost','127.0.0.1','[::1]']){
    assert.equal(tilesetUrl(raw,'buildings_nl','tileset.json',host),'https://api-local.3dtiles.nl/v1/'+raw+'/buildings_nl/tileset.json');
  }
  const host='test.3dtilesnederland.nl';
  assert.equal(tilesetTemplate('buildings_nl','tileset.json',host),'https://api-test.3dtiles.nl/v1/<API_KEY>/buildings_nl/tileset.json');
  assert.equal(savedKeyUrl(raw,k.key_prefix,'buildings_nl','tileset.json',host),'https://api-test.3dtiles.nl/v1/'+raw+'/buildings_nl/tileset.json');
  for(const bad of ['3dtilesnederland.nl','evil.example','test.3dtilesnederland.nl.evil.example','https://test.3dtilesnederland.nl','']){
    assert.throws(()=>tilesetUrl(raw,'buildings_nl','tileset.json',bad));
    assert.throws(()=>tilesetTemplate('buildings_nl','tileset.json',bad));
  }
});
test('URL template uses placeholder, not a stored credential',()=>{
  const template=tilesetTemplate('buildings_nl','tileset.json');
  assert.equal(template,'https://api-local.3dtiles.nl/v1/<API_KEY>/buildings_nl/tileset.json');
  assert.ok(!template.includes(raw));
  for(const entry of ['../tileset.json','https://evil.example/x','tileset.json?x=1'])assert.throws(()=>tilesetTemplate('buildings_nl',entry));
  assert.throws(()=>tilesetTemplate('bad/code','tileset.json'));
});
test('Saved key URL requires the selected key prefix and valid length',()=>{
  assert.equal(savedKeyUrl(raw,k.key_prefix,'buildings_nl','tileset.json'),tilesetUrl(raw,'buildings_nl','tileset.json'));
  assert.throws(()=>savedKeyUrl('x'.repeat(22),k.key_prefix,'buildings_nl','tileset.json'),{code:'KEY_PREFIX_MISMATCH'});
  assert.throws(()=>savedKeyUrl(k.key_prefix,k.key_prefix,'buildings_nl','tileset.json'));
  assert.throws(()=>savedKeyUrl(raw,k.key_prefix,'buildings_nl','../tileset.json'));
});
test('Catalog joins public descriptive metadata to entitled and assigned codes only',()=>{
  const catalog=[
    {code:'buildings_nl',title:'Gebouwen',href:'/datasets/gebouwen/'},
    {code:'trees_nl',title:'Bomen',href:'/datasets/bomen/'},
    {code:'forests_nl',title:'Bossen',href:'/datasets/bossen/'},
  ];
  const rows=datasetRows(catalog,{items:['buildings_nl','legacy_nl'],available:[{code:'buildings_nl',entrypoint:'tileset.json'},{code:'trees_nl',entrypoint:'other.json'}]});
  assert.deepEqual(rows,[
    {code:'buildings_nl',title:'Gebouwen',href:'/datasets/gebouwen/',assigned:true,available:true,entrypoint:'tileset.json'},
    {code:'legacy_nl',title:'legacy_nl',href:'/documentatie/',assigned:true,available:false,entrypoint:null},
    {code:'trees_nl',title:'Bomen',href:'/datasets/bomen/',assigned:false,available:true,entrypoint:'other.json'},
  ]);
  assert.equal(datasetRows(catalog,{items:[],available:[]}).length,0);
});
test('Generated catalog uses public dataset content and real page routes',async()=>{
  const {default:catalog}=await import('../dist/assets/dataset-catalog.mjs');
  const fs=await import('node:fs/promises');
  const expected={buildings_nl:['Gebouwen','/datasets/gebouwen/'],trees_nl:['Bomen','/datasets/bomen/'],
    streetlights_nl:['Lichtmasten','/datasets/lichtmasten/'],forests_nl:['Bossen','/datasets/bossen/']};
  for(const [code,[title,href]] of Object.entries(expected)){
    assert.deepEqual(catalog.find(d=>d.code===code),{code,title,href});
    await fs.access(new URL('../dist'+href+'index.html',import.meta.url));
  }
});
