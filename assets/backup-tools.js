(() => {
    'use strict';
    window.aypkBackupTools={
        bind(output,copy,download,status){
            if(!output||!copy||!download||!status)return;
            const codes=()=>output.textContent.trim();
            copy.addEventListener('click',async()=>{
                if(!codes())return;
                try{
                    await navigator.clipboard.writeText(codes());
                    status.textContent=aypkBackupText.copied;
                }catch(_){status.textContent=aypkBackupText.copyFailed;}
            });
            download.addEventListener('click',()=>{
                if(!codes())return;
                const blob=new Blob([codes()+'\n'],{type:'text/plain;charset=utf-8'});
                const url=URL.createObjectURL(blob);
                const link=document.createElement('a');
                link.href=url;link.download='ay-passkeys-backup-codes.txt';
                document.body.append(link);link.click();link.remove();
                setTimeout(()=>URL.revokeObjectURL(url),1000);
                status.textContent=aypkBackupText.downloaded;
            });
        }
    };
})();
