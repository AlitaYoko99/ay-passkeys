(() => {
    'use strict';
    const cfg=window.aypkFrontendConfig;
    if(!cfg)return;
    class AYPasskeysError extends Error {
        constructor(code,message,flow=null){super(message||code);this.name='AYPasskeysError';this.code=code;this.flow=flow;}
    }
    const request=async(endpoint,body,nonce='')=>{
        const url=new URL(cfg[endpoint],location.href);
        if(url.origin!==location.origin||url.protocol!=='https:')throw new AYPasskeysError('aypk_origin','Invalid API origin');
        const headers={'Content-Type':'application/json','X-AYPK-Client':'1'};
        if(nonce)headers['X-WP-Nonce']=nonce;
        const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',headers,body:JSON.stringify(body)});
        let data;
        try{data=await response.json();}catch(_){throw new AYPasskeysError('aypk_response','Invalid API response');}
        if(!response.ok)throw new AYPasskeysError(data.code||'aypk_request_failed',data.message);
        return data;
    };
    const decode=v=>Uint8Array.from(atob(v.replace(/-/g,'+').replace(/_/g,'/')+'='.repeat((4-v.length%4)%4)),c=>c.charCodeAt(0));
    const encode=b=>btoa(Array.from(new Uint8Array(b),v=>String.fromCharCode(v)).join('')).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
    const beginLogin=({username,password})=>request('begin',{username,password});
    const confirmPasskey=async(flow,{signal}={})=>{
        if(!window.isSecureContext||!window.PublicKeyCredential||!navigator.credentials||!flow?.options?.allowCredentials?.length){
            throw new AYPasskeysError('aypk_passkey_unavailable','Passkey unavailable',flow);
        }
        let credential;
        try{
            const publicKey={...flow.options,challenge:decode(flow.options.challenge),allowCredentials:flow.options.allowCredentials.map(c=>({...c,id:decode(c.id)}))};
            credential=await navigator.credentials.get({publicKey,signal});
            if(!credential||signal?.aborted)throw new Error('Cancelled');
        }catch(_){throw new AYPasskeysError('aypk_passkey_cancelled','Passkey confirmation cancelled',flow);}
        const r=credential.response;
        return request('finish',{user:String(flow.user),token:flow.token,method:'passkey',credential:JSON.stringify({
            id:credential.id,rawId:encode(credential.rawId),type:credential.type,
            response:{clientDataJSON:encode(r.clientDataJSON),authenticatorData:encode(r.authenticatorData),signature:encode(r.signature),userHandle:r.userHandle===null?null:encode(r.userHandle)},
            clientExtensionResults:credential.getClientExtensionResults()
        })});
    };
    const confirmBackupCode=(flow,code)=>request('finish',{user:String(flow.user),token:flow.token,method:'recovery',code:code.trim()});
    const login=async({username,password,onChallenge,signal}={})=>{
        const result=await beginLogin({username,password});
        if(result.status==='authenticated')return result;
        if(result.status!=='passkey_required')throw new AYPasskeysError('aypk_response','Unexpected login state');
        if(onChallenge)onChallenge(result.flow);
        if(!result.flow.options.allowCredentials.length)return result;
        return confirmPasskey(result.flow,{signal});
    };
    window.AYPasskeys=Object.freeze({version:'1',login,beginLogin,confirmPasskey,confirmBackupCode,account:()=>request('account',{},cfg.nonce),Error:AYPasskeysError});
})();
