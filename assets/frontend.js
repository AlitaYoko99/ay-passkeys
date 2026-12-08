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
    const assertion=async(flow,{signal}={})=>{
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
        return JSON.stringify({
            id:credential.id,rawId:encode(credential.rawId),type:credential.type,
            response:{clientDataJSON:encode(r.clientDataJSON),authenticatorData:encode(r.authenticatorData),signature:encode(r.signature),userHandle:r.userHandle===null?null:encode(r.userHandle)},
            clientExtensionResults:credential.getClientExtensionResults()
        });
    };
    const confirmPasskey=async(flow,options)=>request('finish',{user:String(flow.user),token:flow.token,method:'passkey',credential:await assertion(flow,options)});
    const confirmBackupCode=(flow,code)=>request('finish',{user:String(flow.user),token:flow.token,method:'recovery',code:code.trim()});
    const login=async({username,password,onChallenge,signal}={})=>{
        const result=await beginLogin({username,password});
        if(result.status==='authenticated')return result;
        if(result.status!=='passkey_required')throw new AYPasskeysError('aypk_response','Unexpected login state');
        if(onChallenge)onChallenge(result.flow);
        if(!result.flow.options.allowCredentials.length)return result;
        return confirmPasskey(result.flow,{signal});
    };
    const account=()=>request('account',{},cfg.nonce);
    const manage=(action,fields={})=>request('manage',{...fields,action},cfg.nonce);
    const stepup=async(operation,fields={},signal)=>{
        const flow=await manage('stepup',{...fields,operation});
        return {stepup_token:flow.token,stepup_credential:await assertion(flow,{signal})};
    };
    const proof=async(operation,fields,signal)=>{
        const state=await account();
        return state.protected&&state.method==='passkey'?stepup(operation,fields,signal):{};
    };
    const registerPasskey=async({password,label='Passkey',signal,setup=false})=>{
        const verified=await proof('credential_add',{},signal);
        const issued=await manage('enroll_begin',{password,setup:setup?'1':'0',...verified});
        const options=issued.options;
        const publicKey={...options,challenge:decode(options.challenge),user:{...options.user,id:decode(options.user.id)},
            excludeCredentials:options.excludeCredentials.map(c=>({...c,id:decode(c.id)}))};
        let credential;
        try{credential=await navigator.credentials.create({publicKey,signal});}
        catch(_){throw new AYPasskeysError('aypk_registration_cancelled','Passkey registration cancelled');}
        if(!credential||signal?.aborted)throw new AYPasskeysError('aypk_registration_cancelled','Passkey registration cancelled');
        const r=credential.response;
        return manage('enroll_finish',{token:issued.token,label,credential:JSON.stringify({
            id:credential.id,rawId:encode(credential.rawId),type:credential.type,
            response:{clientDataJSON:encode(r.clientDataJSON),attestationObject:encode(r.attestationObject),transports:typeof r.getTransports==='function'?r.getTransports():[]},
            clientExtensionResults:credential.getClientExtensionResults()
        })});
    };
    const renamePasskey=async({hash,label,password,signal})=>manage('credential_change',{operation:'rename',hash,label,password,...await proof('credential_rename',{hash,label},signal)});
    const removePasskey=async({hash,password,signal})=>manage('credential_change',{operation:'remove',hash,password,...await proof('credential_remove',{hash},signal)});
    const prepareProtection=async({password,signal})=>manage('personal_prepare',{password,...await stepup('personal_setup',{},signal)});
    const activateProtection=({token})=>manage('personal_activate',{token});
    const deactivateProtection=async({password,signal})=>manage('personal_disable',{password,...await stepup('personal_disable',{},signal)});
    const rotateBackupCodes=async({password,signal})=>manage('recovery_rotate',{password,...await stepup('recovery_rotate',{},signal)});
    window.AYPasskeys=Object.freeze({version:'1',login,beginLogin,confirmPasskey,confirmBackupCode,account,listPasskeys:()=>manage('list'),registerPasskey,renamePasskey,removePasskey,prepareProtection,activateProtection,deactivateProtection,rotateBackupCodes,Error:AYPasskeysError});
})();
