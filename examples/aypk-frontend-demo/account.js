(() => {
    'use strict';
    const api=window.AYPasskeys;
    if(!api)return;
    const $=id=>document.getElementById(id);
    const describe=e=>({
        aypk_login_failed:'Incorrect sign-in details or sign-in unavailable.',
        aypk_passkey_cancelled:'Passkey confirmation cancelled. Try again or use a backup code.',
        aypk_passkey_unavailable:'No usable passkey is available.',
        aypk_registration_cancelled:'Registration cancelled.',
        aypk_session_required:'Your session has expired. Sign in again.',
        rest_cookie_invalid_nonce:'Your session has expired. Reload this page.'
    })[e.code]||e.message||'Unable to complete the request.';
    const form=$('custom-login');
    if(form){
        let flow=null,controller=null,busy=false,submitting=false,mode='passkey',generation=0,attempt=null;
        const status=$('login-status'),step=$('second-step'),link=$('backup-link'),backup=$('backup-form'),retry=$('retry-passkey');
        const fail=e=>{
            status.textContent=describe(e);
            if(e.flow&&mode==='passkey'){retry.hidden=!flow?.options?.allowCredentials?.length;}
            else if(mode==='passkey'){flow=null;link.hidden=true;retry.hidden=true;}
        };
        const prompt=async()=>{
            if(!flow||busy||submitting)return;
            const mine=++generation;
            controller=new AbortController();busy=true;retry.hidden=true;status.textContent='Waiting for your device…';
            try{
                attempt=api.confirmPasskey(flow,{signal:controller.signal});
                const result=await attempt;
                if(mine===generation&&result.status==='authenticated'){submitting=true;location.reload();}
            }catch(e){if(mine===generation)fail(e);}
            finally{if(mine===generation){busy=false;controller=null;}}
        };
        form.querySelector('button').disabled=false;
        form.addEventListener('submit',async e=>{
            e.preventDefault();if(busy||submitting)return;
            busy=true;status.textContent='Signing in…';
            const username=$('username').value,password=$('password').value;
            $('password').value='';
            try{
                const result=await api.beginLogin({username,password});
                if(result.status==='authenticated'){submitting=true;location.reload();return;}
                if(result.status!=='passkey_required')throw Error('Unexpected sign-in response');
                flow=result.flow;form.hidden=true;step.hidden=false;link.hidden=!flow.hasRecovery;
                busy=false;
                if(flow.options.allowCredentials.length)void prompt();
                else if(flow.hasRecovery)link.click();
                else status.textContent='No passkey or backup code available.';
            }catch(e){status.textContent=describe(e);}
            finally{if(!controller)busy=false;}
        });
        retry.addEventListener('click',()=>void prompt());
        link.addEventListener('click',async()=>{
            if(!flow||submitting)return;
            // Cancel the local browser request before showing the alternative. A response
            // that is already being submitted must not be followed by a second finish.
            if(busy && (!controller || controller.signal.aborted))return;
            mode='recovery';generation++;controller?.abort();link.disabled=true;
            try { const result=await attempt; if(result?.status==='authenticated'){location.reload();return;} }
            catch(e){if(!e.flow){flow=null;status.textContent=describe(e);return;}}
            finally{controller=null;busy=false;link.disabled=false;}
            link.hidden=true;retry.hidden=true;backup.hidden=false;status.textContent='';$('backup-code').focus();
        });
        backup.addEventListener('submit',async e=>{
            e.preventDefault();if(busy||!flow||submitting)return;
            submitting=true;backup.querySelector('button').disabled=true;
            const value=$('backup-code').value;$('backup-code').value='';
            try{const result=await api.confirmBackupCode(flow,value);if(result.status==='authenticated')location.reload();}
            catch(e){status.textContent=describe(e);flow=null;}
        });
        $('restart-login').addEventListener('click',()=>location.reload());
        return;
    }
    if(!$('signed-in'))return;
    let state=null,operation=null,pendingToken='',busy=false,refreshGeneration=0;
    const dialog=$('operation-dialog'),message=$('account-message'),codes=$('display-codes');
    const clearCodes=()=>{codes.textContent='';pendingToken='';$('codes-panel').hidden=true;$('activate-protection').disabled=true;if(state){$('keys-panel').hidden=!!pendingToken;$('setup-panel').hidden=!!pendingToken||state.protected||state.passkeyCount===0;}};
    const displayCodes=(values,token='')=>{
        clearCodes();codes.textContent=values.join('\n');pendingToken=token;$('activate-protection').disabled=busy||!token;$('activation-controls').hidden=!token;$('codes-panel').hidden=false;
        if(token){$('keys-panel').hidden=true;$('setup-panel').hidden=true;}
        $('codes-panel').scrollIntoView({block:'nearest'});
    };
    const reauth=()=>{clearCodes();location.reload();};
    const refresh=async()=>{
        const generation=++refreshGeneration;
        const current=await api.account();
        if(generation!==refreshGeneration)return;
        state=current;
        const recovery=state.method==='recovery';
        $('account-result').textContent=state.protected?'Passkey protection is active.':'Passkey protection is not active.';
        $('account-result').dataset.protected=String(state.protected);
        $('recovery-note').hidden=!recovery;
        $('keys-panel').hidden=!!pendingToken;$('setup-panel').hidden=!!pendingToken||state.protected||state.passkeyCount===0;
        $('rotation-panel').hidden=!state.protected||recovery;
        $('disable-panel').hidden=!state.canDeactivate;
        $('backup-count').textContent=state.backupCodesRemaining+' unused backup codes';
        const list=$('key-list');list.replaceChildren();list.hidden=recovery;$('no-keys').hidden=recovery||state.passkeyCount!==0;
        $('add-key').textContent=recovery?'Add replacement passkey':'Add passkey';
        if(!recovery){
            const {passkeys}=await api.listPasskeys();
            if(generation!==refreshGeneration)return;
            list.replaceChildren();
            for(const key of passkeys){
                const li=document.createElement('li');li.dataset.hash=key.hash;
                const title=document.createElement('strong');title.textContent=key.label;
                const date=document.createElement('small');date.textContent=new Date(key.createdAt*1000).toLocaleDateString();
                const actions=document.createElement('div');actions.className='actions';
                for(const [kind,label] of [['rename','Rename'],['remove','Remove']]){
                    const button=document.createElement('button');button.type='button';button.className='secondary';button.dataset.action=kind;button.textContent=label;
                    button.disabled=kind==='remove'&&state.protected&&passkeys.length<=1;
                    button.addEventListener('click',()=>open(kind,key));actions.append(button);
                }
                li.append(title,date,actions);list.append(li);
            }
        }
    };
    const open=(kind,key=null)=>{
        if(busy||dialog.open||!state)return;
        operation={kind,key};$('operation-message').textContent='';
        $('operation-title').textContent=({add:'Add passkey',rename:'Rename passkey',remove:'Remove passkey',prepare:'Activate existing passkey',rotate:'Replace backup codes',disable:'Deactivate Passkey'})[kind];
        $('operation-description').textContent=kind==='remove'?'If protected, confirm with a different passkey. Existing sessions will end.':kind==='disable'?'Future sign-ins will require only your password. Confirm to deactivate protection.':kind==='rotate'?'All existing backup codes will become invalid.':'Confirm your current password to continue.';
        const label=kind==='add'||kind==='rename';
        $('operation-label-row').hidden=!label;$('operation-label').required=label;$('operation-label').value=key?.label||'';
        $('operation-password').value='';dialog.showModal();(label?$('operation-label'):$('operation-password')).focus();
    };
    $('operation-cancel').addEventListener('click',()=>{if(!busy)dialog.close();});
    dialog.addEventListener('cancel',e=>{if(busy)e.preventDefault();});
    dialog.addEventListener('close',()=>{$('operation-password').value='';operation=null;});
    $('operation-form').addEventListener('submit',async e=>{
        e.preventDefault();if(busy||!operation)return;
        busy=true;$('operation-submit').disabled=true;$('operation-cancel').disabled=true;
        const {kind,key}=operation,password=$('operation-password').value,label=$('operation-label').value;
        $('operation-password').value='';$('operation-message').textContent='Confirm on your device if requested…';
        try{
            let result;
            if(kind==='add')result=await api.registerPasskey({password,label,setup:true});
            else if(kind==='rename')result=await api.renamePasskey({password,label,hash:key.hash});
            else if(kind==='remove')result=await api.removePasskey({password,hash:key.hash});
            else if(kind==='prepare')result=await api.prepareProtection({password});
            else if(kind==='rotate')result=await api.rotateBackupCodes({password});
            else if(kind==='disable')result=await api.deactivateProtection({password});
            dialog.close();
            if(result.reauthenticate){reauth();return;}
            if(result.setup)displayCodes(result.setup.codes,result.setup.token);
            else if(result.codes)displayCodes(result.codes,result.token||'');
            else {clearCodes();message.textContent=result.setupError|| (kind==='add'?'Passkey registered.':kind==='rename'?'Passkey renamed.':'Passkey removed.');}
            try{await refresh();}catch(e){message.textContent=describe(e);}
        }catch(e){$('operation-message').textContent=describe(e);}
        finally{busy=false;$('activate-protection').disabled=!pendingToken;$('operation-submit').disabled=false;$('operation-cancel').disabled=false;}
    });
    $('add-key').addEventListener('click',()=>open('add'));
    $('prepare-protection').addEventListener('click',()=>open('prepare'));
    $('disable-protection').addEventListener('click',()=>open('disable'));
    $('rotate-codes').addEventListener('click',()=>open('rotate'));
    $('close-codes').addEventListener('click',()=>{if(!busy)clearCodes();});
    $('activate-protection').addEventListener('click',async()=>{
        if(busy||!pendingToken)return;
        busy=true;$('activate-protection').disabled=true;
        try{await api.activateProtection({token:pendingToken});reauth();}
        catch(e){clearCodes();message.textContent=describe(e);}
        finally{busy=false;}
    });
    $('copy-codes').addEventListener('click',async()=>{try{await navigator.clipboard.writeText(codes.textContent);message.textContent='Backup codes copied.';}catch(_){message.textContent='Copy unavailable. Download or select the codes instead.';}});
    $('download-codes').addEventListener('click',()=>{
        const url=URL.createObjectURL(new Blob([codes.textContent+'\n'],{type:'text/plain'})),a=document.createElement('a');
        a.href=url;a.download='ay-passkeys-backup-codes.txt';document.body.append(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);
    });
    $('account-status').addEventListener('click',()=>{if(!busy)refresh().catch(e=>message.textContent=describe(e));});
    // Do not restore plaintext codes from a back-forward cache.
    window.addEventListener('pagehide',clearCodes);
    window.addEventListener('pageshow',e=>{if(e.persisted)location.reload();});
    refresh().catch(e=>message.textContent=describe(e));
})();
