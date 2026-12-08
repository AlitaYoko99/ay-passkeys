(() => {
    'use strict';
    const root=document.getElementById('aypk-personal');
    if(!root)return;
    const get=id=>document.getElementById('aypk-personal-'+id);
    const password=get('password'),prepare=get('prepare'),confirm=get('confirm'),activate=get('activate'),status=get('status');
    const actions=get('actions'),prerequisite=get('prerequisite'),resume=get('resume'),enrollment=document.getElementById('aypk-enrollment');
    let token='',busy=false;
    const clear=()=>{token='';get('codes').textContent='';confirm.hidden=true;activate.disabled=true;resume.hidden=false;enrollment.hidden=false;};
    const update=()=>{
        const ready=!!document.querySelector('#aypk-list tr[data-aypk-id]');
        root.hidden=!ready;prerequisite.hidden=ready;actions.hidden=!ready;
        if(!ready)clear();
    };
    document.addEventListener('aypk:credentials-changed',update);
    update();
    window.aypkBackupTools.bind(get('codes'),get('copy'),get('download'),status);
    const display=data=>{
        token=data.token;get('codes').textContent=data.codes.join('\n');confirm.hidden=false;resume.hidden=true;activate.disabled=false;status.textContent='';
        enrollment.hidden=true;root.hidden=false;root.scrollIntoView({block:'nearest'});activate.focus({preventScroll:true});
    };
    document.addEventListener('aypk:setup-ready',e=>display(e.detail));
    window.addEventListener('pagehide',()=>{get('codes').textContent='';token='';});
    window.addEventListener('pageshow',e=>{if(e.persisted)location.reload();});
    const post=async(action,data)=>{
        const res=await fetch(aypkOnboarding.url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',body:new URLSearchParams({action,nonce:root.dataset.nonce,...data})});
        const result=await res.json();
        if(!res.ok||!result.success){const error=new Error(result.data?.message||aypkOnboarding.failed);error.code=result.data?.code||'aypk_setup_response';throw error;}
        return result.data;
    };
    const showError=error=>{
        const label=error?.name==='NotAllowedError'?'Passkey confirmation was cancelled or not available on this device.':error?.name==='SecurityError'?'The browser rejected the passkey request for this origin.':error?.message||aypkOnboarding.failed;
        status.textContent=label+(typeof error?.code==='string'?' ['+error.code+']':'');
    };
    password.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();if(!busy)prepare.click();}});
    prepare.addEventListener('click',async()=>{
        if(busy)return;if(!password.value){password.focus();return;}
        busy=true;prepare.disabled=true;clear();status.textContent=aypkOnboarding.working;
        try{
            const proof=await window.aypkStepUp('personal_setup');
            display(await post('aypk_personal_prepare',{password:password.value,...proof}));
        }catch(error){showError(error);}
        finally{password.value='';prepare.disabled=false;busy=false;}
    });
    activate.addEventListener('click',async()=>{
        if(busy||!token)return;
        busy=true;activate.disabled=true;status.textContent=aypkOnboarding.saving;
        try{
            const result=await post('aypk_personal_activate',{token});
            if(new URL(result.redirect).origin!==location.origin)throw Error('Invalid redirect');
            location.assign(result.redirect);
        }catch(error){clear();showError(error);busy=false;}
    });
})();
