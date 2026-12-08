(() => {
    'use strict';
    const root=document.getElementById('aypk-disable');
    if(!root)return;
    const button=document.getElementById('aypk-disable-button'),password=document.getElementById('aypk-disable-password'),status=document.getElementById('aypk-disable-status');
    let busy=false;
    password.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();button.click();}});
    button.addEventListener('click',async()=>{
        if(busy)return;
        if(!password.value){password.focus();return;}
        busy=true;button.disabled=true;status.textContent=aypkDisable.working;
        const value=password.value;password.value='';
        try{
            const proof=await window.aypkStepUp('personal_disable');
            const response=await fetch(aypkDisable.url,{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',body:new URLSearchParams({action:'aypk_personal_disable',nonce:root.dataset.nonce,password:value,...proof})});
            const result=await response.json();
            if(!response.ok||!result.success)throw Error(result.data?.message||aypkDisable.failed);
            if(new URL(result.data.redirect).origin!==location.origin)throw Error(aypkDisable.failed);
            location.assign(result.data.redirect);
        }catch(e){status.textContent=e.message||aypkDisable.failed;busy=false;button.disabled=false;}
    });
})();
