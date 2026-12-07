(() => {
    'use strict';
    const root=document.getElementById('aypk-recovery');
    if (!root) return;
    const password=document.getElementById('aypk-recovery-password');
    const button=document.getElementById('aypk-generate-codes');
    const output=document.getElementById('aypk-recovery-codes');
    const status=document.getElementById('aypk-recovery-status');
    const wrapper=document.getElementById('aypk-recovery-output');
    const count=document.getElementById('aypk-recovery-count');
    window.aypkBackupTools.bind(output,document.getElementById('aypk-recovery-copy'),document.getElementById('aypk-recovery-download'),status);
    password.addEventListener('keydown',e=>{if(e.key==='Enter')e.preventDefault();});
    button.addEventListener('click',async()=>{
        if(button.disabled || !window.confirm(aypkRecovery.confirm)) return;
        button.disabled=true; output.textContent=''; output.hidden=true;wrapper.hidden=true;
        try {
            const proof=await window.aypkStepUp('recovery_rotate');
            const pending=fetch(aypkRecovery.url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',
                body:new URLSearchParams({action:'aypk_recovery_generate',nonce:root.dataset.nonce,password:password.value,...proof})});
            password.value='';
            const response=await pending;
            const result=await response.json();
            if(!response.ok || !result.success || !Array.isArray(result.data.codes)) throw new Error('Failed');
            output.textContent=result.data.codes.join('\n'); output.hidden=false;wrapper.hidden=false;count.dataset.count=String(result.data.codes.length);count.textContent=aypkRecovery.count.replace('%d',String(result.data.codes.length)); status.textContent=aypkRecovery.success;
        } catch (_) {status.textContent=aypkRecovery.failed;}
        finally {password.value='';button.disabled=false;}
    });
})();
