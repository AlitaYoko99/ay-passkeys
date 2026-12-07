(() => {
    'use strict';
    const root=document.getElementById('aypk-login');
    if(!root)return;
    const button=document.getElementById('aypk-verify');
    const status=document.getElementById('aypk-login-status');
    const title=document.getElementById('aypk-login-title');
    const intro=document.getElementById('aypk-passkey-intro');
    const show=document.getElementById('aypk-show-recovery');
    const panel=document.getElementById('aypk-recovery-panel');
    const back=document.getElementById('aypk-back-passkey');
    const recovery=document.getElementById('aypk-use-recovery');
    const code=document.getElementById('aypk-recovery-code');
    const flow=JSON.parse(root.dataset.flow);
    let controller=null, submitting=false, exhausted=false, mode=button?'passkey':'recovery';
    const decode=value=>Uint8Array.from(atob(value.replace(/-/g,'+').replace(/_/g,'/')+'='.repeat((4-value.length%4)%4)),c=>c.charCodeAt(0));
    const encode=buffer=>btoa(Array.from(new Uint8Array(buffer),b=>String.fromCharCode(b)).join('')).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
    const lock=()=>{
        if(button)button.disabled=true;
        if(show)show.disabled=true;
        if(back)back.disabled=true;
        if(recovery)recovery.disabled=true;
    };
    const finish=async fields=>{
        submitting=true;lock();status.textContent=aypkLoginText.confirming;
        try{
            if(new URL(flow.url).origin!==location.origin)throw Error('Invalid origin');
            const response=await fetch(flow.url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
                body:new URLSearchParams({user:String(flow.user),token:flow.token,...fields})});
            const result=await response.json();
            if(!response.ok||!result.success||new URL(result.data.redirect).origin!==location.origin)throw Error('Verification failed');
            location.assign(result.data.redirect);
        }catch(_){
            // A request may have consumed the server challenge. Restart rather than reuse it.
            exhausted=true;status.textContent=aypkLoginText.failed;
        }
    };
    const passkey=async()=>{
        if(!button||mode!=='passkey'||submitting||exhausted||controller)return;
        const attempt=new AbortController();
        controller=attempt;button.disabled=true;status.textContent=aypkLoginText.working;
        try{
            if(!window.isSecureContext||!window.PublicKeyCredential||new URL(flow.url).origin!==location.origin)throw Error('Unavailable');
            // Decode a fresh copy; a cancelled browser dialog does not consume the server challenge.
            const publicKey={...flow.options,challenge:decode(flow.options.challenge),
                allowCredentials:flow.options.allowCredentials.map(c=>({...c,id:decode(c.id)}))};
            const credential=await navigator.credentials.get({publicKey,signal:attempt.signal});
            if(controller!==attempt||mode!=='passkey'||attempt.signal.aborted)return;
            if(!credential||!credential.response)throw Error('Cancelled');
            const r=credential.response;
            const payload={id:credential.id,rawId:encode(credential.rawId),type:credential.type,
                response:{clientDataJSON:encode(r.clientDataJSON),authenticatorData:encode(r.authenticatorData),
                    signature:encode(r.signature),userHandle:r.userHandle===null?null:encode(r.userHandle)},
                clientExtensionResults:credential.getClientExtensionResults()};
            await finish({credential:JSON.stringify(payload)});
        }catch(_){
            if(controller===attempt&&mode==='passkey'&&!submitting)status.textContent=aypkLoginText.cancelled;
        }finally{
            if(controller===attempt){controller=null;if(!submitting&&!exhausted)button.disabled=false;}
        }
    };
    show?.addEventListener('click',()=>{
        if(submitting||exhausted)return;
        mode='recovery';
        const previous=controller;controller=null;previous?.abort();
        button.hidden=true;intro.hidden=true;show.hidden=true;show.setAttribute('aria-expanded','true');
        panel.hidden=false;title.textContent=aypkLoginText.recoveryTitle;status.textContent='';code.focus();
    });
    back?.addEventListener('click',()=>{
        if(submitting||exhausted)return;
        mode='passkey';panel.hidden=true;code.value='';button.hidden=false;button.disabled=false;
        intro.hidden=false;show.hidden=false;show.setAttribute('aria-expanded','false');
        title.textContent=aypkLoginText.passkeyTitle;status.textContent='';button.focus();void passkey();
    });
    button?.addEventListener('click',passkey);
    const useCode=()=>{
        if(mode!=='recovery'||submitting||exhausted||!code.value.trim())return;
        const value=code.value.trim();code.value='';void finish({method:'recovery',code:value});
    };
    code?.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();useCode();}});
    recovery?.addEventListener('click',useCode);
    // Start the native modal immediately on the dedicated second-step page.
    if(button)void passkey();
})();
