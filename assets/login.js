(() => {
    'use strict';
    const root = document.getElementById('aypk-login');
    if (!root) return;
    const button = document.getElementById('aypk-verify');
    const status = document.getElementById('aypk-login-status');
    const decode = value => Uint8Array.from(atob(value.replace(/-/g,'+').replace(/_/g,'/')+'='.repeat((4-value.length%4)%4)),c=>c.charCodeAt(0));
    const encode = buffer => btoa(Array.from(new Uint8Array(buffer),b=>String.fromCharCode(b)).join('')).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
    button?.addEventListener('click', async () => {
        button.disabled = true;
        const alternative=document.getElementById('aypk-use-recovery');
        if(alternative)alternative.disabled=true;
        status.textContent = aypkLoginText.working;
        try {
            const flow = JSON.parse(root.dataset.flow);
            if (!window.isSecureContext || !window.PublicKeyCredential || new URL(flow.url).origin !== location.origin) throw new Error('Unavailable');
            const publicKey = flow.options;
            publicKey.challenge = decode(publicKey.challenge);
            publicKey.allowCredentials = publicKey.allowCredentials.map(c=>({...c,id:decode(c.id)}));
            const credential = await navigator.credentials.get({publicKey});
            if (!credential || !credential.response) throw new Error('Cancelled');
            const r = credential.response;
            const payload = {id:credential.id,rawId:encode(credential.rawId),type:credential.type,
                response:{clientDataJSON:encode(r.clientDataJSON),authenticatorData:encode(r.authenticatorData),
                    signature:encode(r.signature),userHandle:r.userHandle===null?null:encode(r.userHandle)},
                clientExtensionResults:credential.getClientExtensionResults()};
            const response = await fetch(flow.url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
                body:new URLSearchParams({user:String(flow.user),token:flow.token,credential:JSON.stringify(payload)})});
            const result = await response.json();
            if (!response.ok || !result.success || new URL(result.data.redirect).origin !== location.origin) throw new Error('Verification failed');
            location.assign(result.data.redirect);
        } catch (_) {
            status.textContent = aypkLoginText.failed;
        }
    });
    const recovery=document.getElementById('aypk-use-recovery');
    const code=document.getElementById('aypk-recovery-code');
    code?.addEventListener('keydown',e=>{if(e.key==='Enter')e.preventDefault();});
    recovery?.addEventListener('click',async()=>{
        recovery.disabled=true;
        if(button)button.disabled=true;
        try {
            const flow=JSON.parse(root.dataset.flow);
            if(new URL(flow.url).origin!==location.origin)throw new Error('Invalid origin');
            const pending=fetch(flow.url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
                body:new URLSearchParams({user:String(flow.user),token:flow.token,method:'recovery',code:code.value.trim()})});
            code.value='';
            const response=await pending;
            const result=await response.json();
            if(!response.ok || !result.success || new URL(result.data.redirect).origin!==location.origin)throw new Error('Failed');
            location.assign(result.data.redirect);
        }catch(_){status.textContent=aypkLoginText.failed;}
        finally{code.value='';}
    });
})();
