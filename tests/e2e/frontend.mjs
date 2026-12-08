import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {execFileSync} from 'node:child_process';
const require=createRequire(process.env.AYPK_FIXTURE+'/package.json');
const {chromium}=require('playwright-core');
const origin=process.env.AYPK_ORIGIN,password=process.env.AYPK_TEST_PASSWORD;
const wp=process.env.AYPK_FIXTURE+'/wordpress';
const fixture=operation=>execFileSync('php',['tests/e2e/frontend-fixture.php',wp,operation],{encoding:'utf8'}).trim();
assert.equal(fixture('setup'),'ready');
const browser=await chromium.launch({executablePath:'/usr/bin/google-chrome',headless:true,args:['--no-proxy-server','--ignore-certificate-errors']});
try {
 const context=await browser.newContext({ignoreHTTPSErrors:true});
 await context.route('**/*',r=>new URL(r.request().url()).origin===origin?r.continue():r.abort());
 // Hold the automatic prompt only in the test harness, then invoke the real virtual device.
 await context.addInitScript(()=>{
   const original=navigator.credentials?.get.bind(navigator.credentials);
   if(!original)return;
   navigator.credentials.get=async options=>{
     if(options?.publicKey&&document.getElementById('custom-login')){
       window.frontendAuto=true;
       await new Promise((resolve,reject)=>{
         window.releaseFrontend=resolve;
         options.signal?.addEventListener('abort',()=>reject(new DOMException('Aborted','AbortError')),{once:true});
       });
       if(options.signal?.aborted)throw new DOMException('Aborted','AbortError');
     }
     return original(options);
   };
 });
 const page=await context.newPage();
 page.setDefaultTimeout(20000);
 const visit=async()=>{await page.goto(origin+'/');await page.waitForFunction(()=>!!window.AYPasskeys);};
 const submit=async()=>{await page.locator('#username').fill('aypk-member');await page.locator('#password').fill(password);await page.locator('#custom-login button').click();};
 await visit();
 const cfg=await page.evaluate(()=>window.aypkFrontendConfig);
 const post=(endpoint,data,headers={})=>context.request.post(cfg[endpoint],{data,headers:{origin,'X-AYPK-Client':'1',...headers}});
 assert.equal((await post('begin',{username:'aypk-member',password},{origin:'https://wrong.example'})).status(),403);
 assert.equal((await post('begin',{username:'aypk-member',password},{'X-AYPK-Client':'0'})).status(),403);
 assert.equal((await post('begin',{username:'aypk-member',password:'wrong'})).status(),401);
 assert.ok(!(await context.cookies()).some(c=>c.name.startsWith('wordpress_logged_in_')));
 console.log('PASS: foreign origin, missing client marker and wrong password rejected');
 await submit();
 await page.locator('#signed-in').waitFor();
 assert.match(await page.locator('#signed-in').innerText(),/aypk-member/);
 assert.equal(new URL(page.url()).pathname,'/');
 console.log('PASS: normal subscriber signs in through own theme');
 await page.locator('#account-status').click();
 await page.waitForFunction(()=>document.getElementById('account-result').textContent.includes('passkeyCount'));
 let account=JSON.parse(await page.locator('#account-result').textContent());
 assert.equal(account.protected,false);assert.equal(account.passkeyCount,0);
 console.log('PASS: cookie and REST nonce account status');
 // Provision a real browser credential via existing profile, not through the future frontend enrollment API.
 await page.goto(origin+'/wp-admin/profile.php');
 await page.waitForFunction(()=>window.aypkEnrollment);
 const cdp=await context.newCDPSession(page);
 await cdp.send('WebAuthn.enable');
 await cdp.send('WebAuthn.addVirtualAuthenticator',{options:{protocol:'ctap2',transport:'internal',hasResidentKey:true,hasUserVerification:true,isUserVerified:true,automaticPresenceSimulation:true}});
 await page.locator('#aypk-password').fill(password);
 await page.locator('#aypk-label').fill('Frontend fixture');
 await page.locator('#aypk-register').click();
 await page.waitForFunction(()=>document.getElementById('aypk-result').textContent.includes('Passkey registered'));
 const codes=JSON.parse(fixture('protect'));
 await page.goto('about:blank');await context.clearCookies();await visit();
 await submit();
 await page.waitForFunction(()=>window.frontendAuto===true);
 assert.equal(await page.locator('#custom-login').isVisible(),false);
 assert.equal(await page.locator('#backup-form').isVisible(),false);
 assert.ok(!(await context.cookies()).some(c=>c.name.startsWith('wordpress_logged_in_')));
 assert.equal((await post('account',{})).status(),401);
 console.log('PASS: correct protected password starts automatic passkey, no session or account status');
 const verified=page.waitForResponse(r=>r.url()===cfg.finish&&r.request().method()==='POST');
 await page.evaluate(()=>window.releaseFrontend());
 const response=await verified;
 assert.equal(response.status(),200);
 const payload=response.request().postDataJSON();
 await page.locator('#signed-in').waitFor();
 assert.equal(new URL(page.url()).pathname,'/');
 assert.ok((await context.cookies()).some(c=>c.name.startsWith('wordpress_logged_in_')));
 console.log('PASS: real browser assertion creates normal WordPress session without WP login screen');
 await page.locator('#account-status').click();
 await page.waitForFunction(()=>document.getElementById('account-result').textContent.includes('passkeyCount'));
 account=JSON.parse(await page.locator('#account-result').textContent());
 assert.equal(account.protected,true);assert.equal(account.passkeyCount,1);assert.equal(account.backupCodesRemaining,10);assert.equal(account.method,'passkey');
 await page.goto('about:blank');await context.clearCookies();await visit();
 assert.equal((await post('finish',payload)).status(),400);
 console.log('PASS: assertion replay without pending browser cookie rejected');
 await submit();
 await page.waitForFunction(()=>window.frontendAuto===true);
 await page.locator('#backup-link').click();
 await page.locator('#backup-code').fill(codes[0]);
 await page.locator('#backup-form button').click();
 await page.locator('#signed-in').waitFor();
 await page.locator('#account-status').click();
 await page.waitForFunction(()=>document.getElementById('account-result').textContent.includes('passkeyCount'));
 account=JSON.parse(await page.locator('#account-result').textContent());
 assert.equal(account.method,'recovery');assert.equal(account.backupCodesRemaining,9);
 console.log('PASS: backup alternative signs in without WordPress login page and consumes one code');
} finally {await browser.close();}
