(() => {
    'use strict';
    const cfg=window.aypkStepUpConfig;
    if(!cfg)return;
    const decode=v=>Uint8Array.from(atob(v.replace(/-/g,'+').replace(/_/g,'/')+'='.repeat((4-v.length%4)%4)),c=>c.charCodeAt(0));
    const encode=b=>btoa(Array.from(new Uint8Array(b),v=>String.fromCharCode(v)).join('')).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
    window.aypkStepUp=async(operation,roles=[],fields={})=>{
        if(!window.isSecureContext||!window.PublicKeyCredential||new URL(cfg.url).origin!==location.origin)throw new Error('Unavailable');
        const body=new URLSearchParams({action:'aypk_stepup_begin',nonce:cfg.nonce,operation});
        for(const role of roles)body.append('roles[]',role);
        for(const key of ['hash','label'])if(typeof fields[key]==='string')body.set(key,fields[key]);
        const response=await fetch(cfg.url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',body});
        const result=await response.json();
        if(!response.ok||!result.success){const error=new Error(result.data?.message||'Verification unavailable');error.code=result.data?.code||'aypk_stepup_failed';throw error;}
        const {token,options}=result.data;
        options.challenge=decode(options.challenge);
        options.allowCredentials=options.allowCredentials.map(c=>({...c,id:decode(c.id)}));
        const credential=await navigator.credentials.get({publicKey:options});
        if(!credential||!credential.response)throw new Error('Cancelled');
        const r=credential.response;
        return {stepup_token:token,stepup_credential:JSON.stringify({id:credential.id,rawId:encode(credential.rawId),type:credential.type,
            response:{clientDataJSON:encode(r.clientDataJSON),authenticatorData:encode(r.authenticatorData),signature:encode(r.signature),userHandle:r.userHandle===null?null:encode(r.userHandle)},
            clientExtensionResults:credential.getClientExtensionResults()})};
    };
    const form=document.getElementById('aypk-policy-stepup');
    if(form){
        let busy=false;
        form.addEventListener('submit',async e=>{
            e.preventDefault();
            if(busy)return;
            busy=true;
            const submit=form.querySelector('[type=submit]');
            submit.disabled=true;
            try{
                const roles=Array.from(form.querySelectorAll('input[name="roles[]"]:checked'),c=>c.value);
                const proof=await window.aypkStepUp('policy_save',roles);
                for(const [name,value] of Object.entries(proof)){
                    const field=document.createElement('input');field.type='hidden';field.name=name;field.value=value;form.append(field);
                }
                HTMLFormElement.prototype.submit.call(form);
            }catch(_){
                form.querySelector('[name=confirm_password]').value='';
                document.getElementById('aypk-policy-stepup-status').textContent=cfg.failed;
                busy=false;submit.disabled=false;
            }
        });
    }
})();
