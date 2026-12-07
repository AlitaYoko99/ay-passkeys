(() => {
    'use strict';
    const root=document.getElementById('aypk-personal');
    if(!root)return;
    const get=id=>document.getElementById('aypk-personal-'+id);
    const password=get('password'),prepare=get('prepare'),confirm=get('confirm'),saved=get('saved'),activate=get('activate'),status=get('status');
    let token='';
    const actions=get('actions'), prerequisite=get('prerequisite');
    const update=()=>{
        const ready=!!document.querySelector('#aypk-list tr[data-aypk-id]');
        prerequisite.hidden=ready;actions.hidden=!ready;
        if(!ready){token='';confirm.hidden=true;get('codes').textContent='';saved.checked=false;activate.disabled=true;}
    };
    document.addEventListener('aypk:credentials-changed',update);
    update();
    window.aypkBackupTools.bind(get('codes'),get('copy'),get('download'),status);
    const post=async(action,data)=>{
        const res=await fetch(aypkOnboarding.url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',body:new URLSearchParams({action,nonce:root.dataset.nonce,...data})});
        const result=await res.json();
        if(!res.ok||!result.success)throw Error('Failed');
        return result.data;
    };
    password.addEventListener('keydown',e=>{if(e.key==='Enter')e.preventDefault();});
    saved.addEventListener('change',()=>{activate.disabled=!saved.checked||!token;});
    prepare.addEventListener('click',async()=>{
        prepare.disabled=true;confirm.hidden=true;get('codes').textContent='';token='';saved.checked=false;activate.disabled=true;status.textContent='';
        try{
            const proof=await window.aypkStepUp('personal_setup');
            const data=await post('aypk_personal_prepare',{password:password.value,...proof});
            token=data.token;get('codes').textContent=data.codes.join('\n');confirm.hidden=false;
        }catch(_){status.textContent=aypkOnboarding.failed;}
        finally{password.value='';prepare.disabled=false;}
    });
    activate.addEventListener('click',async()=>{
        if(!saved.checked||!token)return;
        activate.disabled=true;prepare.disabled=true;
        try{
            const result=await post('aypk_personal_activate',{token});
            if(new URL(result.redirect).origin!==location.origin)throw Error('Invalid redirect');
            location.assign(result.redirect);
        }catch(_){status.textContent=aypkOnboarding.failed;token='';prepare.disabled=false;}
    });
})();
