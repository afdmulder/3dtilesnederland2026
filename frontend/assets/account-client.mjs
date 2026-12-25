const root='/api/account/';
export class AccountError extends Error {
  constructor(code,status=0){super(code);this.code=code;this.status=status;}
}
export function createAccountClient(fetcher=globalThis.fetch){
  async function request(endpoint,method='GET',body,csrf){
    let response,result;
    try{
      response=await fetcher(root+endpoint+'.php',{
        method,credentials:'same-origin',cache:'no-store',redirect:'error',
        headers:{Accept:'application/json',...(body?{'Content-Type':'application/json','X-CSRF-Token':csrf}:{})},
        ...(body?{body:JSON.stringify(body)}:{})
      });
      result=await response.json();
    }catch{throw new AccountError('CONNECTION_FAILED');}
    if(!response.ok||result?.ok!==true){
      throw new AccountError(typeof result?.error?.code==='string'?result.error.code:'INVALID_RESPONSE',response.status);
    }
    if(!result.data||typeof result.data!=='object'||Array.isArray(result.data))throw new AccountError('INVALID_RESPONSE',response.status);
    return result.data;
  }
  async function token(){
    const data=await request('csrf');
    if(typeof data.csrf_token!=='string'||! /^[a-f0-9]{64}$/.test(data.csrf_token))throw new AccountError('INVALID_RESPONSE');
    return data.csrf_token;
  }
  async function mutate(endpoint,body){return request(endpoint,'POST',body,await token());}
  function user(data){
    const u=data.user;
    if(!u||typeof u.email!=='string'||typeof u.display_name!=='string'||typeof u.uuid!=='string'||!Number.isInteger(u.id))throw new AccountError('INVALID_RESPONSE');
    return u;
  }
  return {
    token,
    async googleAvailable(){try{return (await request('google-login')).available===true;}catch{return false;}},
    async googleStart(){
      const data=await mutate('google-login',{});
      let url;
      try{if(typeof data.authorization_url!=='string')throw Error('Missing URL');url=new URL(data.authorization_url);}catch{throw new AccountError('INVALID_RESPONSE');}
      if(url.origin!=='https://accounts.google.com'||url.pathname!=='/o/oauth2/v2/auth'||url.username||url.password||url.hash||
        url.searchParams.get('redirect_uri')!=='https://test.3dtilesnederland.nl/api/account/google-callback.php'||
        url.searchParams.getAll('redirect_uri').length!==1||url.searchParams.get('response_type')!=='code'||
        url.searchParams.get('code_challenge_method')!=='S256'||! /^[a-f0-9]{64}$/.test(url.searchParams.get('state')||'')||
        ! /^[a-f0-9]{64}$/.test(url.searchParams.get('nonce')||'')||! /^[A-Za-z0-9_-]{43}$/.test(url.searchParams.get('code_challenge')||''))throw new AccountError('INVALID_RESPONSE');
      return url.href;
    },
    async me(){try{return user(await request('me'));}catch(e){if(e.code==='UNAUTHENTICATED'&&e.status===401)return null;throw e;}},
    async login(email,password){return user(await mutate('login',{email,password}));},
    register(email,password,display_name){return mutate('register',{email,password,display_name,language:'nl'});},
    forgot(email){return mutate('forgot-password',{email,language:'nl'});},
    resend(email){return mutate('resend-verification',{email,language:'nl'});},
    logout(){return mutate('logout',{});}
  };
}
export function validNewPassword(value){
  return [...value].length>=12&&new TextEncoder().encode(value).length<=72&&!value.includes('\0');
}
