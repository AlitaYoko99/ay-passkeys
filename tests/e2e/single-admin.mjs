import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {execFileSync} from 'node:child_process';
const require=createRequire(process.env.AYPK_FIXTURE+'/package.json');
const {chromium}=require('playwright-core');
const origin=process.env.AYPK_ORIGIN,password=process.env.AYPK_TEST_PASSWORD;
const browser=await chromium.launch({executablePath:'/usr/bin/google-chrome',headless:true,args:['--no-proxy-server','--ignore-certificate-errors']});
try{
    const context=await browser.newContext({ignoreHTTPSErrors:true});
    await context.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():route.abort());
    await context.addInitScript(()=>{
        if(!navigator.credentials)return;
        const original=navigator.credentials.get.bind(navigator.credentials);
        navigator.credentials.get=async options=>{
            if(document.getElementById('aypk-login')&&options?.publicKey){
                window.__aypkAutoRequested=true;
                await new Promise((resolve,reject)=>{
                    window.__aypkRelease=resolve;
                    options.signal?.addEventListener('abort',()=>reject(new DOMException('Aborted','AbortError')),{once:true});
                });
                if(options.signal?.aborted)throw new DOMException('Aborted','AbortError');
            }
            return original(options);
        };
    });
    // Capture genuine browser views from the fresh disposable fixture only.
    const capture=process.env.AYPK_RELEASE_SCREENSHOTS==='1' && process.env.AYPK_UPGRADE_BASELINE==='0';
    const {mkdirSync}=await import('node:fs');
    const output=process.env.GITHUB_WORKSPACE+'/release-screenshots';
    if(capture)mkdirSync(output,{recursive:true});
    const page=await context.newPage();
    const screenshot=async(number,locator=null,mask=[])=>{
        if(!capture)return;
        if(locator)await locator.scrollIntoViewIfNeeded();
        await page.screenshot({path:output+'/screenshot-'+number+'.png',animations:'disabled',caret:'hide',mask,maskColor:'#d1d5db'});
    };
    if(capture)await page.setViewportSize({width:1440,height:1000});
    page.setDefaultTimeout(20000);
    page.on('pageerror',e=>console.log('Browser exception: '+e.name));
    page.on('response',r=>{if(r.url().endsWith('/wp-admin/admin-ajax.php'))console.log('AJAX HTTP '+r.status()+' '+new URLSearchParams(r.request().postData()||'').get('action'));});
    const login=async()=>{
        await page.goto(origin+'/wp-login.php');
        await page.locator('#user_login').fill('aypk-admin');
        await page.locator('#user_pass').fill(password);
        await page.locator('#wp-submit').click();
    };
    await login();
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    await page.goto(origin+'/wp-admin/options-general.php?page=ay-passkeys');
    if(capture){
        const policy=page.locator('details').filter({has:page.getByText('Advanced role policy',{exact:true})});
        await policy.locator('summary').click();
        await screenshot(5,policy);
        await policy.locator('summary').click();
    }
    await page.getByRole('link',{name:'Manage my passkeys'}).click();
    await page.waitForLoadState('load');
    await page.locator('#aypk-enrollment').waitFor();
    await page.waitForFunction(()=>window.aypkEnrollment && window.aypkStepUp);
    const cdp=await context.newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    await cdp.send('WebAuthn.addVirtualAuthenticator',{options:{protocol:'ctap2',transport:'internal',hasResidentKey:true,hasUserVerification:true,isUserVerified:true,automaticPresenceSimulation:true}});
    assert.equal(await page.locator('#aypk-personal-actions').isVisible(),false);
    const legacy=process.env.AYPK_UPGRADE_BASELINE==='1';
    if(legacy)assert.equal(await page.locator('#aypk-personal-prerequisite').isVisible(),true);
    await screenshot(1,page.locator('#aypk-enrollment'));
    await page.locator('#aypk-password').fill(password);
    await page.locator('#aypk-label').fill('My passkey');
    await page.locator('#aypk-register').click();
    await page.waitForFunction(()=>{const s=document.querySelector('#aypk-result').textContent;return s.includes('Passkey registered')||s.includes('Registration failed');});
    assert.match(await page.locator('#aypk-result').textContent(),/Passkey registered/);
    assert.equal(await page.locator('#aypk-personal-actions').isVisible(),true);
    console.log('PASS: setup advances from registration to backup codes without reload');
    console.log('PASS: single administrator can register directly from settings link');
    const root=page.locator('#aypk-personal');
    const nonce=await root.getAttribute('data-nonce');
    const post=(action,fields)=>context.request.post(origin+'/wp-admin/admin-ajax.php',{form:{action,nonce,...fields},headers:{origin}});
    assert.equal((await post('aypk_personal_activate',{token:'invalid'})).status(),400);
    assert.equal((await post('aypk_personal_prepare',{password})).status(),400);
    console.log('PASS: personal activation and code generation require valid proof');
    if(legacy){
        await page.locator('#aypk-personal-password').fill(password);
        await page.locator('#aypk-personal-prepare').click();
    }else{
        assert.equal(await page.locator('#aypk-personal-confirm').isVisible(),true);
        assert.equal(await page.locator('#aypk-personal-resume').isVisible(),false);
        assert.equal(await page.locator('#aypk-enrollment').isVisible(),false);
        console.log('PASS: first registration automatically returns backup codes without second password or assertion');
    }
    await page.locator('#aypk-personal-confirm').waitFor();
    const codes=(await page.locator('#aypk-personal-codes').textContent()).trim().split('\n');
    assert.equal(codes.length,10);assert.equal(new Set(codes).size,10);
    // Never include readable backup codes in an artifact, even for a disposable fixture.
    await screenshot(2,page.locator('#aypk-personal'),[page.locator('#aypk-personal-codes')]);
    const download=page.waitForEvent('download');
    await page.locator('#aypk-personal-download').click();
    const savedFile=await download;
    assert.equal(savedFile.suggestedFilename(),'ay-passkeys-backup-codes.txt');
    const {readFileSync:readBackup}=await import('node:fs');
    assert.equal(readBackup(await savedFile.path(),'utf8'),codes.join('\n')+'\n');
    await savedFile.delete();
    console.log('PASS: backup download contains exactly the displayed codes');
    assert.equal(await page.locator('#aypk-personal-activate').isDisabled(),legacy);
    assert.equal((await context.request.get(origin+'/wp-admin/',{maxRedirects:0})).status(),200);
    console.log('PASS: recovery codes are shown before protection is enabled');
    if(legacy)await page.locator('#aypk-personal-saved').check();
    await page.locator('#aypk-personal-activate').click();
    await page.waitForURL(url=>url.pathname.endsWith('/wp-login.php'));
    await login();
    await page.locator('#aypk-login').waitFor();
    assert.ok(!(await context.cookies()).some(c=>c.name.startsWith('wordpress_logged_in_')));
    assert.equal((await context.request.get(origin+'/wp-admin/',{maxRedirects:0})).status(),302);
    console.log('PASS: only administrator now requires second factor');
    await page.waitForFunction(()=>window.__aypkAutoRequested===true);
    assert.equal(await page.locator('#loginform').count(),0);
    assert.equal(await page.locator('#login_error').count(),0);
    assert.equal(await page.locator('#aypk-recovery-code').isVisible(),false);
    await screenshot(3,page.locator('#aypk-login'));
    await page.evaluate(()=>window.__aypkRelease());
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    assert.equal((await context.request.get(origin+'/wp-admin/profile.php',{maxRedirects:0})).status(),200);
    console.log('PASS: automatic passkey request, no repeated password form or red error, hidden backup code, successful login without extra click');
    if(capture){
        await page.goto(origin+'/wp-admin/profile.php');
        await page.locator('#aypk-list tr[data-aypk-id]').waitFor();
        await screenshot(4,page.locator('#aypk-enrollment'));
    }
    const lifecycle=(operation,...args)=>execFileSync('php',['tests/e2e/upgrade-lifecycle.php',process.env.AYPK_FIXTURE+'/wordpress',operation,...args],{encoding:'utf8'}).trim();
    if(process.env.AYPK_UPGRADE_BASELINE==='1'){
        const before=lifecycle('snapshot');
        assert.match(before,/^[0-9a-f]{64}$/);
        console.log(lifecycle('upgrade',process.env.GITHUB_WORKSPACE+'/dist/ay-passkeys-1.0.0-rc.1-development.zip'));
        assert.equal(lifecycle('snapshot'),before);
        assert.equal((await context.request.get(origin+'/wp-admin/profile.php',{maxRedirects:0})).status(),200);
        console.log('PASS: upgrade preserves credential, recovery batch, protection, policy, handle and verified session');
        await page.goto('about:blank');
        await context.clearCookies();
        await login();
        await page.waitForFunction(()=>window.__aypkAutoRequested===true);
        await page.evaluate(()=>window.__aypkRelease());
        await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
        console.log('PASS: original passkey signs in after ZIP update');
    }
    await page.goto('about:blank');
    await context.clearCookies();
    await login();
    await page.waitForFunction(()=>window.__aypkAutoRequested===true);
    await page.locator('#aypk-show-recovery').click();
    assert.equal(await page.locator('#aypk-verify').isVisible(),false);
    await page.locator('#aypk-recovery-code').fill(codes[0]);
    await page.locator('#aypk-use-recovery').click();
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    console.log('PASS: sole administrator can sign in with backup code');
    execFileSync('php',['tests/e2e/single-admin-state.php',process.env.AYPK_FIXTURE+'/wordpress'],{stdio:'inherit'});
    // Local server operator break-glass: temporarily rename plugin folder, not a web endpoint.
    const {renameSync,readFileSync}=await import('node:fs');
    const wp=process.env.AYPK_FIXTURE+'/wordpress';
    const config=readFileSync(wp+'/wp-config.php','utf8');
    assert.ok(!config.includes('AY_PASSKEYS_DEV_'));
    assert.ok(!config.includes('WP_ENVIRONMENT_TYPE'));
    const folder=wp+'/wp-content/plugins/ay-passkeys';
    await page.goto('about:blank');
    await context.clearCookies();
    renameSync(folder,folder+'-disabled');
    try {
        await login();
        await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
        assert.equal((await context.request.get(origin+'/wp-admin/',{maxRedirects:0})).status(),200);
        console.log('PASS: server-side folder rename restores ordinary WordPress login');
    } finally {
        renameSync(folder+'-disabled',folder);
    }
    assert.equal((await context.request.get(origin+'/wp-admin/',{maxRedirects:0})).status(),302);
    await context.clearCookies();
    await login();
    await page.locator('#aypk-login').waitFor();
    await page.waitForFunction(()=>window.__aypkAutoRequested===true);
    await page.evaluate(()=>window.__aypkRelease());
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    console.log('PASS: restoring plugin folder restores protection and denies password-only session');
    const beforeDeactivation=lifecycle('snapshot');
    console.log(lifecycle('deactivate'));
    await page.goto('about:blank');
    await context.clearCookies();
    await login();
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    console.log(lifecycle('activate'));
    assert.equal(lifecycle('snapshot'),beforeDeactivation);
    assert.equal((await context.request.get(origin+'/wp-admin/',{maxRedirects:0})).status(),302);
    await context.clearCookies();
    await login();
    await page.waitForFunction(()=>window.__aypkAutoRequested===true);
    await page.evaluate(()=>window.__aypkRelease());
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    console.log('PASS: deactivate/reactivate preserves state and rejects password-only session');
    assert.equal(readFileSync(wp+'/wp-config.php','utf8'),config);
    console.log('PASS: entire workflow without modifying wp-config.php');
    // Check the secondary visual shortcut last, so a UI failure cannot hide lifecycle results.
    const plugins=await page.goto(origin+'/wp-admin/plugins.php');
    assert.equal(plugins.status(),200);
    assert.equal(new URL(page.url()).pathname,'/wp-admin/plugins.php');
    const row=page.locator('tr[data-plugin="ay-passkeys/ay-passkeys.php"]');
    await row.waitFor();
    await row.hover();
    const link=row.getByRole('link',{name:'Settings',exact:true});
    console.log('Plugin row action labels: '+(await row.locator('.row-actions a').allTextContents()).join(', '));
    assert.equal(await link.count(),1,'Expected exactly one Settings shortcut');
    await link.click();
    await page.waitForURL(url=>url.searchParams.get('page')==='ay-passkeys');
    await page.getByRole('link',{name:'Manage my passkeys'}).waitFor();
    console.log('PASS: plugin list Settings link opens AY Passkeys');
    await page.goto(origin+'/wp-admin/profile.php');
    const disable=page.locator('#aypk-disable');
    await disable.waitFor();
    const denied=await context.request.post(origin+'/wp-admin/admin-ajax.php',{form:{action:'aypk_personal_disable',nonce:await disable.getAttribute('data-nonce'),password},headers:{origin}});
    assert.equal(denied.status(),400);
    await page.locator('#aypk-disable-password').fill(password);
    await page.locator('#aypk-disable-button').click();
    await page.waitForURL(url=>url.pathname.endsWith('/wp-login.php'));
    await login();
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    await page.goto(origin+'/wp-admin/profile.php');
    assert.equal(await page.locator('#aypk-list tr[data-aypk-id]').count(),1);
    assert.equal(await page.locator('#aypk-disable').count(),0);
    await page.locator('#aypk-personal-resume').waitFor();
    console.log('PASS: personal disable requires fresh proof, password-only login restored, passkey retained');
    // Reset only the fixture's compressed confirmation budget, never production limits.
    assert.equal(lifecycle('reset-budget'),'reset');
    const retained=await page.locator('#aypk-list tr[data-aypk-id]').getAttribute('data-aypk-id');
    await page.locator('#aypk-personal-password').fill(password);
    await page.locator('#aypk-personal-prepare').click();
    await page.locator('#aypk-personal-confirm').waitFor();
    const renewed=(await page.locator('#aypk-personal-codes').textContent()).trim().split('\n');
    assert.equal(renewed.length,10);
    assert.ok(renewed.every(code=>!codes.includes(code)));
    await page.locator('#aypk-personal-activate').click();
    await page.waitForURL(url=>url.pathname.endsWith('/wp-login.php'));
    await login();
    await page.waitForFunction(()=>window.__aypkAutoRequested===true);
    await page.evaluate(()=>window.__aypkRelease());
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    await page.goto(origin+'/wp-admin/profile.php');
    assert.equal(await page.locator('#aypk-list tr[data-aypk-id]').count(),1);
    assert.equal(await page.locator('#aypk-list tr[data-aypk-id]').getAttribute('data-aypk-id'),retained);
    await page.locator('#aypk-disable').waitFor();
    console.log('PASS: same native passkey works after personal reactivation without enrollment');
    await page.goto('about:blank');await context.clearCookies();await login();
    await page.waitForFunction(()=>window.__aypkAutoRequested===true);
    await page.locator('#aypk-show-recovery').click();
    await page.locator('#aypk-recovery-code').fill(codes[1]);
    await page.locator('#aypk-use-recovery').click();
    await page.waitForFunction(()=>document.getElementById('aypk-login-status')?.textContent===aypkLoginText.failed);
    assert.equal((await context.request.get(origin+'/wp-admin/',{maxRedirects:0})).status(),302);
    await login();await page.waitForFunction(()=>window.__aypkAutoRequested===true);
    await page.locator('#aypk-show-recovery').click();
    await page.locator('#aypk-recovery-code').fill(renewed[0]);
    await page.locator('#aypk-use-recovery').click();
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    console.log('PASS: old backup code rejected, new code works after reactivation');
}finally{await browser.close();}
