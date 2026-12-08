<?php
// Example theme template for the frontend login SDK. No WordPress admin GUI.
defined('ABSPATH') || exit;
nocache_headers();
?><!doctype html>
<html <?php language_attributes(); ?>><head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><title>My account</title><?php wp_head(); ?></head>
<body><main>
<h1>My account</h1>
<?php if (is_user_logged_in()): ?>
<p id="signed-in">Signed in as <?php echo esc_html(wp_get_current_user()->user_login); ?></p>
<button type="button" id="account-status">Account status</button>
<pre id="account-result"></pre>
<a href="<?php echo esc_url(wp_logout_url(home_url('/'))); ?>">Sign out</a>
<?php else: ?>
<form id="custom-login"><label>Username <input id="username" autocomplete="username" required></label>
<label>Password <input id="password" type="password" autocomplete="current-password" required></label>
<button type="submit">Sign in</button></form>
<div id="second-step" hidden><p>Confirm your passkey on your device.</p>
<button type="button" id="backup-link" hidden>Use a backup code instead</button>
<form id="backup-form" hidden><label>Backup code <input id="backup-code" autocomplete="off" required></label><button>Sign in</button></form></div>
<p id="login-status" role="status"></p>
<?php endif; ?>
</main><?php wp_footer(); ?>
<script>
(() => {
 const form=document.getElementById('custom-login');
 if(!form){
   document.getElementById('account-status').addEventListener('click',async()=>{
     try{document.getElementById('account-result').textContent=JSON.stringify(await AYPasskeys.account());}
     catch(e){document.getElementById('account-result').textContent=e.code||'error';}
   });
   return;
 }
 let flow=null,controller=null;
 const status=document.getElementById('login-status'),step=document.getElementById('second-step'),link=document.getElementById('backup-link'),backup=document.getElementById('backup-form');
 form.addEventListener('submit',async e=>{
   e.preventDefault();if(controller)return;
   controller=new AbortController();
   const password=document.getElementById('password');
   try{
     const pending=AYPasskeys.login({username:document.getElementById('username').value,password:password.value,signal:controller.signal,onChallenge:f=>{
       flow=f;form.hidden=true;step.hidden=false;link.hidden=!f.hasRecovery;
     }});
     password.value='';
     const result=await pending;
     if(result.status==='authenticated')location.reload();
     else if(flow?.hasRecovery){link.click();}
   }catch(e){status.textContent=e.code||'error';if(!flow){form.hidden=false;controller=null;}}
 });
 link.addEventListener('click',()=>{
   controller?.abort();link.hidden=true;backup.hidden=false;document.getElementById('backup-code').focus();
 });
 backup.addEventListener('submit',async e=>{
   e.preventDefault();
   const input=document.getElementById('backup-code'),value=input.value;input.value='';
   try{const result=await AYPasskeys.confirmBackupCode(flow,value);if(result.status==='authenticated')location.reload();}
   catch(e){status.textContent=e.code||'error';}
 });
})();
</script></body></html>
