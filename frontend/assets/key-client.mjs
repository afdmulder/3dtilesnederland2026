import {createAccountClient,AccountError} from './account-client.mjs';
const uuidPattern=/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
const keyPattern=/^[A-Za-z0-9_-]{22}$/;
const codePattern=/^[a-zA-Z0-9_-]+$/;
const invalid=()=>{throw new AccountError('INVALID_RESPONSE');};
const isArrayOfStrings=v=>Array.isArray(v)&&v.every(s=>typeof s==='string');
export function metadata(k){
  if(!k||!uuidPattern.test(k.uuid)||typeof k.name!=='string'||
    !(k.description===null||typeof k.description==='string')||
    !/^[A-Za-z0-9_-]{8}$/.test(k.key_prefix)||!['active','inactive','revoked'].includes(k.status)||
    !(k.expires_at===null||typeof k.expires_at==='string')||
    !Number.isSafeInteger(k.sync_version)||k.sync_version<1||
    !Number.isSafeInteger(k.synced_version)||k.synced_version<0||k.synced_version>k.sync_version)invalid();
  // Never retain unexpected response fields, including secret material.
  return {uuid:k.uuid,name:k.name,description:k.description,key_prefix:k.key_prefix,status:k.status,
    expires_at:k.expires_at,sync_version:k.sync_version,synced_version:k.synced_version};
}
function datasetPath(code,entrypoint){
  if(typeof code!=='string'||!codePattern.test(code)||
    typeof entrypoint!=='string'||!entrypoint.split('/').every(p=>/^[A-Za-z0-9_-][A-Za-z0-9_.-]*$/.test(p)))invalid();
  return code+'/'+entrypoint;
}
// Never derive a Worker origin from user input or an arbitrary website origin.
function workerBase(host=globalThis.location?.hostname ?? 'localhost'){
  if(['localhost','127.0.0.1','[::1]'].includes(host))return 'https://api-local.3dtiles.nl/v1/';
  if(host==='test.3dtilesnederland.nl')return 'https://api-test.3dtiles.nl/v1/';
  return invalid();
}
// Placeholder is not a credential. PROD and unknown hosts fail closed.
export function tilesetTemplate(code,entrypoint,host){
  return workerBase(host)+'<API_KEY>/'+datasetPath(code,entrypoint);
}
export function tilesetUrl(raw,code,entrypoint,host){
  if(typeof raw!=='string'||!keyPattern.test(raw))invalid();
  return workerBase(host)+raw+'/'+datasetPath(code,entrypoint);
}
export function savedKeyUrl(raw,prefix,code,entrypoint,host){
  // Prefix and format check catches most paste mistakes, not proof of identity.
  if(typeof prefix!=='string'||! /^[A-Za-z0-9_-]{8}$/.test(prefix)||
     typeof raw!=='string'||!raw.startsWith(prefix))throw new AccountError('KEY_PREFIX_MISMATCH');
  return tilesetUrl(raw,code,entrypoint,host);
}
export function datasetRows(catalog,access){
  const publicInfo=new Map(catalog.map(d=>[d.code,d]));
  const entitled=new Map(access.available.map(d=>[d.code,d]));
  const assigned=new Set(access.items);
  // Show assigned-but-unavailable datasets too, so access can still be removed.
  const codes=[...new Set([...assigned,...entitled.keys()])];
  return codes.map(code=>{
    const info=publicInfo.get(code),d=entitled.get(code);
    return {code,title:info?.title||code,href:info?.href||'/documentatie/',
      assigned:assigned.has(code),available:!!d,entrypoint:d?.entrypoint??null};
  });
}
export function createKeyClient(fetcher=globalThis.fetch){
  const auth=createAccountClient(fetcher);
  async function send(path,account,uuid,fields=null){
    if(!Number.isSafeInteger(account)||account<1||(uuid!==null&&!uuidPattern.test(uuid)))invalid();
    const params={account_id:account,...(uuid?{uuid}:{})};
    const post=fields!==null;
    const token=post?await auth.token():null;
    let response,result;
    try{
      response=await fetcher('/api/keys/'+path+'.php'+(post?'':'?'+new URLSearchParams(params)),{
        method:post?'POST':'GET',credentials:'same-origin',cache:'no-store',redirect:'error',
        headers:{Accept:'application/json',...(post?{'Content-Type':'application/json','X-CSRF-Token':token}:{})},
        ...(post?{body:JSON.stringify({...params,...fields})}:{})});
      result=await response.json();
    }catch{throw new AccountError('CONNECTION_FAILED');}
    if(!response.ok||result?.ok!==true)throw new AccountError(typeof result?.error?.code==='string'?result.error.code:'INVALID_RESPONSE',response.status);
    return result.data;
  }
  async function access(kind,a,u,action='list',value){
    if(!['origins','datasets'].includes(kind)||!['list','add','remove'].includes(action))invalid();
    const d=await send(kind+'/'+action,a,u,action==='list'?null:{[kind==='origins'?'origin':'dataset_code']:value});
    if(!isArrayOfStrings(d?.[kind]))invalid();
    if(action!=='list')return d[kind];
    if(kind==='origins'){
      if(!Array.isArray(d.presets)||!d.presets.every(p=>typeof p?.name==='string'&&typeof p.origin==='string'))invalid();
      return {items:d.origins,presets:d.presets.map(({name,origin})=>({name,origin}))};
    }
    if(!Array.isArray(d.available)||!d.available.every(p=>typeof p?.code==='string'&&codePattern.test(p.code)&&typeof p.entrypoint==='string'))invalid();
    return {items:d.datasets,available:d.available.map(({code,entrypoint})=>({code,entrypoint}))};
  }
  const fields=(name,description,expires_at)=>({name,description:description||null,expires_at:expires_at||null});
  return {
    list:async a=>{const d=await send('list',a,null);if(!Array.isArray(d?.keys))invalid();return d.keys.map(metadata);},
    create:async(a,n,d,e)=>{const response=await send('create',a,null,fields(n,d,e));const k=metadata(response?.key);const raw=response.key.key;if(typeof raw!=='string'||!keyPattern.test(raw)||!raw.startsWith(k.key_prefix))invalid();return {metadata:k,raw};},
    update:async(a,u,n,d,e)=>metadata((await send('update',a,u,fields(n,d,e)))?.key),
    status:async(a,u,action)=>{if(!['deactivate','reactivate','revoke'].includes(action))invalid();return metadata((await send(action,a,u,{}))?.key);},
    access
  };
}
