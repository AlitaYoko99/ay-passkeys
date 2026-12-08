import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
const require = createRequire(process.env.AYPK_FIXTURE + '/package.json');
const {chromium} = require('playwright-core');
const origin = process.env.AYPK_ORIGIN;
const password = process.env.AYPK_TEST_PASSWORD;
assert.equal(origin, 'https://aypk.test:8443');
assert.ok(password?.length >= 20);
const browser = await chromium.launch({executablePath: '/usr/bin/google-chrome', headless: true,
    args: ['--no-proxy-server', '--ignore-certificate-errors']});
let count = 0;
const pass = name => { count++; console.log('PASS: ' + name); };
try {
    const context = await browser.newContext({ignoreHTTPSErrors: true});
    await context.addInitScript(()=>{
        if(!navigator.credentials)return;
        const original=navigator.credentials.get.bind(navigator.credentials);
        let first=true;
        navigator.credentials.get=options=>{
            if(first&&document.getElementById('aypk-login')&&options?.publicKey){first=false;return Promise.reject(new DOMException('Fixture cancelled automatic prompt','NotAllowedError'));}
            return original(options);
        };
    });
    // Fixture only: don't allow remote page resources or analytics.
    // Regression suite intentionally exercises the backwards-compatible SDK-style
    // registration without automatic setup; fresh single-admin and frontend jobs
    // exercise the new default UI path without modifying requests.
    await context.route('**/*', route => {
        const req=route.request(), url=new URL(req.url());
        if(url.origin!==origin)return route.abort();
        if(url.pathname==='/wp-admin/admin-ajax.php'&&req.method()==='POST'){
            const body=new URLSearchParams(req.postData()||'');
            if(body.get('action')==='aypk_enroll_begin'){
                body.set('setup','0');return route.continue({postData:body.toString()});
            }
        }
        return route.continue();
    });
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    await page.goto(origin + '/wp-login.php');
    await page.locator('#user_login').fill('aypk-admin');
    await page.locator('#user_pass').fill(password);
    await Promise.all([
        page.waitForURL(url => url.pathname.startsWith('/wp-admin/')),
        page.locator('#wp-submit').click()
    ]);
    pass('native WordPress password login unchanged');
    await page.goto(origin + '/wp-admin/profile.php');
    await page.locator('#aypk-enrollment').waitFor();
    assert.equal(await page.evaluate(() => window.isSecureContext), true);
    pass('HTTPS profile enrollment available');
    const cdp = await context.newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    const {authenticatorId} = await cdp.send('WebAuthn.addVirtualAuthenticator', {options: {
        protocol: 'ctap2', transport: 'internal', hasResidentKey: true,
        hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true
    }});
    const nonce = await page.locator('#aypk-enrollment').getAttribute('data-nonce');
    const post = (action, fields, overrideNonce = nonce) => context.request.post(origin + '/wp-admin/admin-ajax.php', {
        form: {action, nonce: overrideNonce, ...fields}, headers: {origin}, maxRedirects: 0
    });
    const wrongNonce = await post('aypk_enroll_begin', {password}, 'invalid');
    assert.equal(wrongNonce.status(), 400);
    assert.equal((await wrongNonce.json()).success, false);
    pass('invalid nonce rejected');
    const wrongPassword = await post('aypk_enroll_begin', {password: 'not-the-password'});
    assert.equal(wrongPassword.status(), 400);
    assert.equal((await wrongPassword.json()).success, false);
    pass('wrong current password rejected');
    const foreign = await context.request.post(origin + '/wp-admin/admin-ajax.php', {
        form: {action:'aypk_enroll_begin', nonce, password}, headers:{origin:'https://foreign.test'}
    });
    assert.equal(foreign.status(), 400);
    pass('foreign HTTP Origin rejected');
    const finish = page.waitForResponse(r => r.url().endsWith('/wp-admin/admin-ajax.php') &&
        new URLSearchParams(r.request().postData() || '').get('action') === 'aypk_enroll_finish');
    await page.locator('#aypk-password').fill(password);
    await page.locator('#aypk-label').fill('Virtual test passkey');
    await page.locator('#aypk-register').click();
    const response = await finish;
    assert.equal(response.status(), 200, 'finish HTTP status');
    assert.equal((await response.json()).success, true);
    await page.waitForFunction(() => document.querySelector('#aypk-result').textContent.includes('Passkey registered'));
    const {credentials} = await cdp.send('WebAuthn.getCredentials', {authenticatorId});
    assert.equal(credentials.length, 1);
    assert.equal(credentials[0].rpId, 'aypk.test');
    pass('actual browser navigator.credentials.create and server registration succeeded');
    const payload = Object.fromEntries(new URLSearchParams(response.request().postData()));
    const replay = await post('aypk_enroll_finish', {token: payload.token, credential: payload.credential, label: payload.label});
    assert.equal(replay.status(), 400);
    assert.equal((await replay.json()).success, false);
    pass('replayed completed registration rejected');
    const guest = await browser.newContext({ignoreHTTPSErrors: true});
    const guestResponse = await guest.request.post(origin + '/wp-admin/admin-ajax.php', {
        form:{action:'aypk_enroll_begin', nonce, password},headers:{origin}
    });
    assert.ok(guestResponse.status() >= 400);
    await guest.close();
    pass('unauthenticated enrollment rejected');
    const row = page.locator('#aypk-list tr[data-aypk-id]');
    await row.waitFor();
    assert.equal(await row.locator('.aypk-row-label').inputValue(), 'Virtual test passkey');
    const hash = await row.getAttribute('data-aypk-id');
    assert.match(hash, /^[a-f0-9]{64}$/);
    await page.reload();
    assert.equal(await row.locator('.aypk-row-label').inputValue(), 'Virtual test passkey');
    pass('own credential listed after reload');
    const denied = await post('aypk_manage', {operation:'rename', hash, label:'Denied', password:'wrong'});
    assert.equal(denied.status(), 400);
    pass('management requires current password');
    await page.locator('#aypk-password').fill(password);
    await row.locator('.aypk-row-label').fill('Renamed test passkey');
    await row.locator('.aypk-rename').click();
    await page.waitForFunction(() => document.querySelector('#aypk-result').textContent === 'Passkey renamed.');
    await page.reload();
    assert.equal(await row.locator('.aypk-row-label').inputValue(), 'Renamed test passkey');
    pass('rename persisted');
    // Second administrator cannot view or change the first user's credential.
    const other = await browser.newContext({ignoreHTTPSErrors:true});
    await other.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const otherPage = await other.newPage();
    await otherPage.goto(origin + '/wp-login.php');
    await otherPage.locator('#user_login').fill('aypk-other');
    await otherPage.locator('#user_pass').fill(password);
    await Promise.all([otherPage.waitForURL(url => url.pathname.startsWith('/wp-admin/')), otherPage.locator('#wp-submit').click()]);
    await otherPage.goto(origin + '/wp-admin/profile.php');
    const otherNonce = await otherPage.locator('#aypk-enrollment').getAttribute('data-nonce');
    assert.equal(await otherPage.locator('#aypk-list tr[data-aypk-id]').count(), 0);
    const otherDelete = await other.request.post(origin + '/wp-admin/admin-ajax.php', {
        form:{action:'aypk_manage', nonce:otherNonce, operation:'remove', hash, password},headers:{origin}
    });
    assert.equal(otherDelete.status(), 400);
    await other.close();
    pass('other administrator cannot list or remove credential');
    // First user's fifth password-confirmed attempt: inspect exclusion list, then consume invalid response.
    const freshNonce = await page.locator('#aypk-enrollment').getAttribute('data-nonce');
    const begin = await post('aypk_enroll_begin', {password}, freshNonce);
    assert.equal(begin.status(), 200);
    const issued = (await begin.json()).data;
    assert.equal(issued.options.excludeCredentials.length, 1);
    assert.equal(issued.options.excludeCredentials[0].id, JSON.parse(payload.credential).rawId);
    const invalid = await post('aypk_enroll_finish', {token:issued.token, credential:'{}', label:''}, freshNonce);
    assert.equal(invalid.status(), 400);
    pass('existing credential included in exclusion list');
    // Reset only the test fixture throttle through the local test CLI, not through any web endpoint.
    const {execFileSync} = await import('node:child_process');
    execFileSync('php', ['tests/e2e/reset-throttle.php', process.env.AYPK_FIXTURE + '/wordpress']);
    await page.locator('#aypk-password').fill(password);
    page.once('dialog', dialog => dialog.accept());
    await row.locator('.aypk-remove').click();
    await page.waitForFunction(() => document.querySelector('#aypk-result').textContent === 'Passkey removed from WordPress.');
    await page.reload();
    assert.equal(await page.locator('#aypk-list tr[data-aypk-id]').count(), 0);
    pass('own credential removed and list remains empty after reload');
    // Device credentials are not deleted by a server-side removal. Re-register with a fresh virtual authenticator.
    await cdp.send('WebAuthn.removeVirtualAuthenticator', {authenticatorId});
    const secondAuthenticator = await cdp.send('WebAuthn.addVirtualAuthenticator', {options: {
        protocol:'ctap2',transport:'internal',hasResidentKey:true,hasUserVerification:true,isUserVerified:true,automaticPresenceSimulation:true
    }});
    const secondFinish = page.waitForResponse(r => r.url().endsWith('/wp-admin/admin-ajax.php') &&
        new URLSearchParams(r.request().postData() || '').get('action') === 'aypk_enroll_finish');
    await page.locator('#aypk-password').fill(password);
    await page.locator('#aypk-label').fill('Virtual test passkey');
    await page.locator('#aypk-register').click();
    assert.equal((await secondFinish).status(), 200);
    await page.waitForFunction(() => document.querySelector('#aypk-result').textContent.includes('Passkey registered'));
    pass('new registration after removal succeeds');
    // Enable the single-account dev gate only after enrollment/management tests.
    const {writeFileSync} = await import('node:fs');
    await page.goto('about:blank');
    writeFileSync(process.env.AYPK_FIXTURE + '/enable-test-login', 'enabled\n', {flag:'wx'});
    await context.clearCookies();
    const noSession = async () => {
        const cookies = await context.cookies();
        assert.ok(!cookies.some(c=>/^wordpress_(logged_in_|sec_)/.test(c.name)), 'No WordPress auth cookies before passkey');
        const admin = await context.request.get(origin+'/wp-admin/',{maxRedirects:0});
        assert.equal(admin.status(),302);
        assert.ok(admin.headers().location.includes('wp-login.php'));
    };
    const startLogin = async () => {
        const loginPage = await page.goto(origin+'/wp-login.php');
        assert.equal(loginPage.headers()['x-aypk-fixture-login'],'enabled','Fixture login opt-in must be active in HTTP worker');
        await page.locator('#user_login').fill('aypk-admin');
        await page.locator('#user_pass').fill(password);
        const submitted = page.waitForResponse(r=>r.url()===origin+'/wp-login.php' && r.request().method()==='POST');
        await page.locator('#wp-submit').click();
        const loginPost = await submitted;
        assert.equal(loginPost.headers()['x-aypk-fixture-login'],'enabled','Opt-in must be active on password POST');
        await noSession();
        assert.equal(loginPost.status(),200,'Protected password POST must not redirect');
        await page.locator('#aypk-login').waitFor();
        const flow = JSON.parse(await page.locator('#aypk-login').getAttribute('data-flow'));
        await noSession();
        return flow;
    };
    let flow = await startLogin();
    const pendingCookie = (await context.cookies()).find(c=>c.name==='__Host-aypk_pending');
    assert.ok(pendingCookie?.httpOnly && pendingCookie.secure && pendingCookie.sameSite==='Strict');
    pass('correct password alone creates only a secure pending cookie, no WordPress session');
    const stranger = await browser.newContext({ignoreHTTPSErrors:true});
    const strangerResult = await stranger.request.post(flow.url,{form:{user:String(flow.user),token:flow.token,credential:'{}'},headers:{origin}});
    assert.equal(strangerResult.status(),400);
    await stranger.close();
    pass('pending flow without bound browser cookie rejected');
    const invalidAssertion = await context.request.post(flow.url,{form:{user:String(flow.user),token:flow.token,credential:'{}'},headers:{origin}});
    assert.equal(invalidAssertion.status(),400);
    await noSession();
    pass('invalid assertion does not create session');
    flow = await startLogin();
    // Tamper a real signed assertion, then verify that a fresh challenge succeeds.
    await page.route('**/wp-login.php?action=aypk_verify',async route=>{
        const fields = new URLSearchParams(route.request().postData());
        const payload = JSON.parse(fields.get('credential'));
        const sig = Buffer.from(payload.response.signature,'base64url');
        sig[sig.length-1] ^= 1;
        payload.response.signature = sig.toString('base64url');
        fields.set('credential',JSON.stringify(payload));
        await route.continue({postData:fields.toString()});
    });
    await page.locator('#aypk-verify').click();
    await page.waitForFunction(()=>document.querySelector('#aypk-login-status').textContent.includes('Verification failed'));
    await noSession();
    await page.unroute('**/wp-login.php?action=aypk_verify');
    pass('tampered cryptographic signature rejected');
    flow = await startLogin();
    const usedPending = (await context.cookies()).find(c=>c.name==='__Host-aypk_pending');
    assert.ok(usedPending);
    const loginResponse = page.waitForResponse(r=>r.url()===flow.url && r.request().method()==='POST');
    await page.locator('#aypk-verify').click();
    const verified = await loginResponse;
    assert.equal(verified.status(),200);
    // The real frontend navigates only after parsing success=true; don't read a CDP response body after navigation.
    const verifiedPayload = Object.fromEntries(new URLSearchParams(verified.request().postData()));
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    assert.ok((await context.cookies()).some(c=>c.name.startsWith('wordpress_logged_in_')));
    pass('valid browser assertion issues WordPress session and opens admin');
    await page.goto('about:blank');
    await context.clearCookies();
    await context.addCookies([usedPending]);
    const replayLogin = await context.request.post(flow.url,{form:verifiedPayload,headers:{origin}});
    assert.equal(replayLogin.status(),400);
    await noSession();
    pass('replayed login assertion rejected even with original pending cookie');
    // End named-account regression mode, then test role activation through the real settings UI.
    const {unlinkSync} = await import('node:fs');
    unlinkSync(process.env.AYPK_FIXTURE + '/enable-test-login');
    const fixture = operation => execFileSync('php',['tests/e2e/policy-fixture.php',process.env.AYPK_FIXTURE+'/wordpress',operation],{encoding:'utf8'});
    const appPassword = fixture('prepare').trim();
    assert.ok(appPassword.length >= 20);
    const api = await browser.newContext({ignoreHTTPSErrors:true});
    const basic = 'Basic '+Buffer.from('aypk-admin:'+appPassword).toString('base64');
    const rest = origin+'/index.php?rest_route=/wp/v2/users/me';
    const beforeApp = await api.request.get(rest,{headers:{Authorization:basic}});
    assert.equal(beforeApp.status(),200);
    pass('application password works before role enforcement');
    await context.clearCookies();
    await page.goto(origin+'/wp-login.php');
    await page.locator('#user_login').fill('aypk-admin');
    await page.locator('#user_pass').fill(password);
    await Promise.all([page.waitForURL(url=>url.pathname.startsWith('/wp-admin/')),page.locator('#wp-submit').click()]);
    const oldSession = (await context.cookies()).filter(c=>/^wordpress_(logged_in_|sec_)/.test(c.name));
    assert.ok(oldSession.some(c=>c.name.startsWith('wordpress_logged_in_')));
    const policyContext = await browser.newContext({ignoreHTTPSErrors:true});
    await policyContext.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():route.abort());
    const settings = await policyContext.newPage();
    await settings.goto(origin+'/wp-login.php',{waitUntil:'load'});
    await settings.locator('#user_login').fill('aypk-other');
    await settings.locator('#user_pass').fill(password);
    await Promise.all([settings.waitForURL(url=>url.pathname.startsWith('/wp-admin/')),settings.locator('#wp-submit').click()]);
    await settings.goto(origin+'/wp-admin/options-general.php?page=ay-passkeys');
    await settings.getByText('Advanced role policy',{exact:true}).click();
    const form = settings.locator('form').filter({has:settings.locator('input[name="action"][value="aypk_policy"]')});
    await form.locator('input[value="administrator"]').check();
    await form.locator('input[name="confirm_password"]').fill(password);
    await Promise.all([settings.waitForURL(url=>url.searchParams.get('aypk_policy')==='rejected'),form.locator('input[type="submit"]').click()]);
    pass('role activation rejected if any member lacks a passkey');
    const previousPolicyNonce=await form.locator('input[name="_wpnonce"]').inputValue();
    await form.locator('input[value="aypk_custom_editor"]').check();
    await form.locator('input[name="confirm_password"]').fill(password);
    await Promise.all([settings.waitForURL(url=>url.searchParams.get('aypk_policy')==='saved'),form.locator('input[type="submit"]').click()]);
    assert.match(await settings.locator('body').textContent(),/Policy saved/);
    assert.equal(await form.count(),0);
    pass('custom role activation saved through central settings');
    const stale = await context.request.get(origin+'/wp-admin/',{maxRedirects:0});
    assert.equal(stale.status(),302);
    assert.ok(stale.headers().location.includes('wp-login.php'));
    pass('pre-policy password session denied');
    assert.equal((await api.request.get(rest,{headers:{Authorization:basic}})).status(),401);
    pass('previously valid application password denied for protected role');
    const xml = '<?xml version="1.0"?><methodCall><methodName>wp.getUsersBlogs</methodName><params><param><value><string>aypk-admin</string></value></param><param><value><string>'+password+'</string></value></param></params></methodCall>';
    const xmlResult = await api.request.post(origin+'/xmlrpc.php',{data:xml,headers:{'Content-Type':'text/xml'}});
    assert.match(await xmlResult.text(),/<fault>/);
    pass('XML-RPC password authentication denied for protected role');
    assert.equal(fixture('cookie-filter').trim(),'blocked');
    pass('ordinary cookie issuance hook denies unmarked session');
    await context.clearCookies();
    await context.addCookies(JSON.parse(fixture('unmarked')));
    const direct = await context.request.get(origin+'/wp-admin/',{maxRedirects:0});
    assert.equal(direct.status(),302);
    assert.ok(direct.headers().location.includes('wp-login.php'));
    pass('valid WordPress cookie without passkey marker denied');
    await context.clearCookies();
    await page.goto(origin+'/wp-login.php');
    await page.locator('#user_login').fill('aypk-admin');
    await page.locator('#user_pass').fill(password);
    await page.locator('#wp-submit').click();
    await page.locator('#aypk-login').waitFor();
    await noSession();
    await page.locator('#aypk-verify').click();
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    assert.ok((await context.cookies()).some(c=>c.name.startsWith('wordpress_logged_in_')));
    assert.equal((await context.request.get(origin+'/wp-admin/profile.php',{maxRedirects:0})).status(),200);
    pass('role-protected user can sign in with passkey and retain marked session');
    assert.equal((await policyContext.request.get(origin+'/wp-admin/profile.php',{maxRedirects:0})).status(),200);
    pass('unselected administrator retains normal session');
    // The unprotected administrator previously activated the policy; cannot alter it thereafter.
    const settingsUrl=origin+'/wp-admin/options-general.php?page=ay-passkeys';
    await settings.goto(settingsUrl);
    await settings.getByText('Advanced role policy',{exact:true}).click();
    assert.equal(await settings.locator('input[name="action"][value="aypk_policy"]').count(),0);
    assert.match(await settings.locator('body').innerText(),/active policy can only be changed/);
    const downgrade=await policyContext.request.post(origin+'/wp-admin/admin-post.php',{form:{action:'aypk_policy',_wpnonce:previousPolicyNonce,confirm_password:password},headers:{origin},maxRedirects:0});
    assert.equal(downgrade.status(),302);
    assert.ok(downgrade.headers().location.includes('aypk_policy=rejected'));
    pass('active policy is read-only for unprotected administrators, including direct POST');
    const marked = (await context.cookies()).filter(c=>/^wordpress_(logged_in_|sec_)/.test(c.name));
    await page.goto('about:blank');
    assert.equal(fixture('role-cycle').trim(),'cycled');
    await context.clearCookies();
    await context.addCookies(marked);
    const revoked = await context.request.get(origin+'/wp-admin/',{maxRedirects:0});
    assert.equal(revoked.status(),302);
    assert.ok(revoked.headers().location.includes('wp-login.php'));
    pass('role removal and reassignment revoke previously verified session');
    await context.clearCookies();
    const beginRoleLogin = async () => {
        await page.goto(origin+'/wp-login.php');
        await page.locator('#user_login').fill('aypk-admin');
        await page.locator('#user_pass').fill(password);
        await page.locator('#wp-submit').click();
        await page.locator('#aypk-login').waitFor();
        await noSession();
    };
    await beginRoleLogin();
    assert.equal(fixture('role-cycle').trim(),'cycled');
    await page.locator('#aypk-verify').click();
    await page.waitForFunction(()=>document.querySelector('#aypk-login-status')?.textContent.includes('Verification failed'));
    await noSession();
    pass('role removal and reassignment invalidate pending assertion');
    await beginRoleLogin();
    await page.locator('#aypk-verify').click();
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    assert.equal((await context.request.get(origin+'/wp-admin/profile.php',{maxRedirects:0})).status(),200);
    pass('fresh passkey login succeeds after role reassignment');
    await page.goto(origin+'/wp-admin/profile.php');
    await page.locator('#aypk-recovery').waitFor();
    execFileSync('php',['tests/e2e/reset-throttle.php',process.env.AYPK_FIXTURE+'/wordpress']);
    const recoveryRoot=page.locator('#aypk-recovery');
    const rotationNonce=await recoveryRoot.getAttribute('data-nonce');
    const missingProof=await post('aypk_recovery_generate',{password},rotationNonce);
    assert.equal(missingProof.status(),400);
    pass('password and marked session alone cannot rotate recovery codes');
    execFileSync('php',['tests/e2e/reset-throttle.php',process.env.AYPK_FIXTURE+'/wordpress']);
    await page.locator('#aypk-recovery-password').fill(password);
    page.once('dialog',dialog=>dialog.accept());
    await page.locator('#aypk-generate-codes').click();
    await page.locator('#aypk-recovery-codes').waitFor();
    const previousCodes=(await page.locator('#aypk-recovery-codes').textContent()).trim().split('\n');
    assert.equal(previousCodes.length,10);
    await page.locator('#aypk-recovery-password').fill(password);
    const rotationRequest=page.waitForRequest(r=>r.url().endsWith('/wp-admin/admin-ajax.php')&&new URLSearchParams(r.postData()||'').get('action')==='aypk_recovery_generate');
    page.once('dialog',dialog=>dialog.accept());
    await page.locator('#aypk-generate-codes').click();
    const rotationPayload=Object.fromEntries(new URLSearchParams((await rotationRequest).postData()));
    await page.waitForFunction(old=>document.querySelector('#aypk-recovery-codes').textContent.length>0 && !document.querySelector('#aypk-recovery-codes').textContent.includes(old),previousCodes[0]);
    const codes=(await page.locator('#aypk-recovery-codes').textContent()).trim().split('\n');
    assert.equal(codes.length,10);
    assert.equal(new Set(codes).size,10);
    for(const code of codes)assert.match(code,/^[a-f0-9]{8}(?:-[a-f0-9]{8}){3}$/);
    await page.reload();
    assert.equal(await page.locator('#aypk-recovery-codes').textContent(),'');
    pass('ten unique recovery codes generated in verified session and not redisplayed');
    assert.equal(execFileSync('php',['tests/e2e/recovery-fixture.php',process.env.AYPK_FIXTURE+'/wordpress','stored'],{input:JSON.stringify(codes),encoding:'utf8'}).trim(),'hashed');
    pass('recovery storage contains only expected HMAC digests');
    execFileSync('php',['tests/e2e/reset-throttle.php',process.env.AYPK_FIXTURE+'/wordpress']);
    const repeatedRotation=await post('aypk_recovery_generate',rotationPayload,rotationNonce);
    assert.equal(repeatedRotation.status(),400);
    assert.equal(execFileSync('php',['tests/e2e/recovery-fixture.php',process.env.AYPK_FIXTURE+'/wordpress','stored'],{input:JSON.stringify(codes),encoding:'utf8'}).trim(),'hashed');
    pass('consumed step-up proof cannot rotate codes again');
    await page.goto('about:blank');
    await context.clearCookies();
    await beginRoleLogin();
    if(await page.locator('#aypk-show-recovery').isVisible())await page.locator('#aypk-show-recovery').click();
    await page.locator('#aypk-recovery-code').fill(previousCodes[0]);
    await page.locator('#aypk-use-recovery').click();
    await page.waitForFunction(()=>document.querySelector('#aypk-login-status')?.textContent.includes('Verification failed'));
    await noSession();
    pass('superseded recovery batch cannot create session');
    // Simulate an account without a remaining server-side credential in this disposable fixture.
    const recoveryFixture = operation=>execFileSync('php',['tests/e2e/recovery-fixture.php',process.env.AYPK_FIXTURE+'/wordpress',operation],{encoding:'utf8'}).trim();
    assert.equal(recoveryFixture('remove-test-credential'),'removed');
    await beginRoleLogin();
    assert.equal(await page.locator('#aypk-verify').count(),0);
    if(await page.locator('#aypk-show-recovery').isVisible())await page.locator('#aypk-show-recovery').click();
    await page.locator('#aypk-recovery-code').fill(codes[0]);
    await page.locator('#aypk-use-recovery').click();
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    assert.equal(recoveryFixture('session'),'short');
    await page.goto(origin+'/wp-admin/profile.php');
    assert.equal(await page.locator('#aypk-recovery').count(),0);
    await page.locator('#aypk-enrollment').waitFor();
    pass('password plus recovery code works without a stored passkey, session expires within 15 minutes');
    const recoveryNonce=await page.locator('#aypk-enrollment').getAttribute('data-nonce');
    const blockedManage=await post('aypk_manage',{operation:'remove',hash:'0'.repeat(64),password},recoveryNonce);
    assert.equal(blockedManage.status(),400);
    pass('recovery session cannot generate more codes or remove protected credentials through plugin UI');
    await cdp.send('WebAuthn.removeVirtualAuthenticator',{authenticatorId:secondAuthenticator.authenticatorId});
    const replacementAuthenticator=await cdp.send('WebAuthn.addVirtualAuthenticator',{options:{
        protocol:'ctap2',transport:'internal',hasResidentKey:true,hasUserVerification:true,isUserVerified:true,automaticPresenceSimulation:true
    }});
    execFileSync('php',['tests/e2e/reset-throttle.php',process.env.AYPK_FIXTURE+'/wordpress']);
    await page.locator('#aypk-password').fill(password);
    await page.locator('#aypk-label').fill('Virtual test passkey');
    await page.locator('#aypk-register').click();
    await page.waitForFunction(()=>document.querySelector('#aypk-result').textContent.includes('Replacement passkey registered'));
    pass('actual replacement credential enrolled during recovery session');
    await page.goto('about:blank');
    await context.clearCookies();
    await beginRoleLogin();
    if(await page.locator('#aypk-show-recovery').isVisible())await page.locator('#aypk-show-recovery').click();
    await page.locator('#aypk-recovery-code').fill(codes[0]);
    await page.locator('#aypk-use-recovery').click();
    await page.waitForFunction(()=>document.querySelector('#aypk-login-status')?.textContent.includes('Verification failed'));
    await noSession();
    pass('used recovery code rejected on fresh password challenge');
    // Finish with a normal passkey login using the replacement authenticator.
    await beginRoleLogin();
    await page.locator('#aypk-verify').click();
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    await page.goto(origin+'/wp-admin/options-general.php?page=ay-passkeys');
    assert.match(await page.locator('body').innerText(),/Backup code sign-in/);
    assert.ok(!(await page.locator('body').innerText()).includes(codes[0]));
    pass('security log records recovery event without plaintext code');
    // Exercise protected administrator policy form, including altered payload after fresh assertion.
    execFileSync('php',['tests/e2e/reset-throttle.php',process.env.AYPK_FIXTURE+'/wordpress']);
    await page.getByText('Advanced role policy',{exact:true}).click();
    const protectedForm=page.locator('#aypk-policy-stepup');
    await protectedForm.waitFor();
    const actionUrl=await protectedForm.getAttribute('action');
    let originalPolicyPost;
    await page.route('**/wp-admin/admin-post.php',async route=>{
        const fields=new URLSearchParams(route.request().postData()||'');
        if(fields.get('action')!=='aypk_policy'){await route.continue();return;}
        originalPolicyPost=fields.toString();
        fields.delete('roles[]');
        await route.continue({postData:fields.toString()});
    });
    await protectedForm.locator('[name=confirm_password]').fill(password);
    await Promise.all([page.waitForURL(url=>url.searchParams.get('aypk_policy')==='rejected'),protectedForm.locator('[type=submit]').click()]);
    await page.unroute('**/wp-admin/admin-post.php');
    assert.ok(originalPolicyPost);
    assert.equal(await protectedForm.locator('input[value="aypk_custom_editor"]').isChecked(),true);
    pass('policy proof cannot authorize a changed role selection');
    const acceptedPolicy=await context.request.post(actionUrl,{data:originalPolicyPost,headers:{origin,'Content-Type':'application/x-www-form-urlencoded'},maxRedirects:0});
    assert.equal(acceptedPolicy.status(),302);
    assert.ok(acceptedPolicy.headers().location.includes('aypk_policy=saved'));
    const staleProofSession=await context.request.get(origin+'/wp-admin/',{maxRedirects:0});
    assert.equal(staleProofSession.status(),302);
    assert.ok(staleProofSession.headers().location.includes('wp-login.php'));
    pass('protected policy edit accepts exact fresh proof and invalidates previous session');
    await page.goto('about:blank');
    await context.clearCookies();
    await beginRoleLogin();
    await page.locator('#aypk-verify').click();
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    await page.goto(origin+'/wp-admin/profile.php');
    const protectedRows=page.locator('#aypk-list tr[data-aypk-id]');
    assert.equal(await protectedRows.count(),1);
    const originalHash=await protectedRows.first().getAttribute('data-aypk-id');
    const manageNonce=await page.locator('#aypk-enrollment').getAttribute('data-nonce');
    const resetBudget=()=>execFileSync('php',['tests/e2e/reset-throttle.php',process.env.AYPK_FIXTURE+'/wordpress']);
    resetBudget();
    assert.equal((await post('aypk_enroll_begin',{password},manageNonce)).status(),400);
    assert.equal((await post('aypk_manage',{operation:'rename',hash:originalHash,label:'Unauthorized',password},manageNonce)).status(),400);
    pass('protected enrollment and rename reject password-only requests');
    resetBudget();
    const lastAttempt=await page.evaluate(async hash=>{
        const cfg=window.aypkStepUpConfig;
        const r=await fetch(cfg.url,{method:'POST',body:new URLSearchParams({action:'aypk_stepup_begin',nonce:cfg.nonce,operation:'credential_remove',hash})});
        return r.status;
    },originalHash);
    assert.equal(lastAttempt,400);
    pass('last passkey cannot even initiate revocation proof');
    resetBudget();
    // Switch virtual authenticators after the existing key has authorized enrollment.
    // Restore its test-only credential in a separate empty virtual authenticator after creation.
    // No private key leaves CI.
    let newAuthenticator;
    let savedVirtual;
    await page.route('**/wp-admin/admin-ajax.php',async route=>{
        const fields=new URLSearchParams(route.request().postData()||'');
        if(fields.get('action')!=='aypk_enroll_begin'){await route.continue();return;}
        const response=await route.fetch();
        if(response.status()===200){
            const existing=await cdp.send('WebAuthn.getCredentials',{authenticatorId:replacementAuthenticator.authenticatorId});
            assert.equal(existing.credentials.length,1);
            savedVirtual=existing.credentials[0];
            await cdp.send('WebAuthn.removeVirtualAuthenticator',{authenticatorId:replacementAuthenticator.authenticatorId});
            newAuthenticator=await cdp.send('WebAuthn.addVirtualAuthenticator',{options:{
                protocol:'ctap2',transport:'internal',hasResidentKey:true,hasUserVerification:true,isUserVerified:true,automaticPresenceSimulation:true
            }});
        }
        await route.fulfill({response});
    });
    await page.locator('#aypk-password').fill(password);
    await page.locator('#aypk-label').fill('Second test passkey');
    await page.locator('#aypk-register').click();
    await page.waitForFunction(()=>document.querySelector('#aypk-result').textContent.includes('Additional passkey registered'));
    await page.unroute('**/wp-admin/admin-ajax.php');
    assert.ok(newAuthenticator&&savedVirtual);
    // Resident credentials for the same RP/user cannot reliably coexist in one virtual device.
    // The second registration has completed; now switch back to the retained first key.
    await cdp.send('WebAuthn.removeVirtualAuthenticator',{authenticatorId:newAuthenticator.authenticatorId});
    newAuthenticator=await cdp.send('WebAuthn.addVirtualAuthenticator',{options:{
        protocol:'ctap2',transport:'internal',hasResidentKey:true,hasUserVerification:true,isUserVerified:true,automaticPresenceSimulation:true
    }});
    await cdp.send('WebAuthn.addCredential',{authenticatorId:newAuthenticator.authenticatorId,credential:savedVirtual});
    assert.equal(await protectedRows.count(),2);
    pass('protected user adds a second key after fresh assertion');
    // Reload to verify persisted labels, not merely dynamically added rows.
    await page.reload();
    const secondRow=page.locator('#aypk-list tr[data-aypk-id]').filter({has:page.locator('input.aypk-row-label[value="Second test passkey"]')});
    await secondRow.waitFor();
    resetBudget();
    await page.locator('#aypk-password').fill(password);
    await secondRow.locator('.aypk-row-label').fill('Renamed second passkey');
    await secondRow.locator('.aypk-rename').click();
    await page.waitForFunction(()=>document.querySelector('#aypk-result').textContent.includes('Passkey renamed'));
    await page.reload();
    const renamed=page.locator('#aypk-list tr[data-aypk-id]').filter({has:page.locator('input.aypk-row-label[value="Renamed second passkey"]')});
    await renamed.waitFor();
    pass('protected rename requires fresh assertion and persists');
    const secondHash=await renamed.getAttribute('data-aypk-id');
    resetBudget();
    const revocationProof=await page.evaluate(async hash=>window.aypkStepUp('credential_remove',[],{hash}),secondHash);
    const signedCredential=JSON.parse(revocationProof.stepup_credential);
    assert.equal(signedCredential.rawId,savedVirtual.credentialId.replace(/=/g,'').replace(/\+/g,'-').replace(/\//g,'_'));
    // Use the proof through the real endpoint; then confirm all previous sessions fail.
    const revokedResponse=await post('aypk_manage',{operation:'remove',hash:secondHash,password,...revocationProof},await page.locator('#aypk-enrollment').getAttribute('data-nonce'));
    assert.equal(revokedResponse.status(),200);
    assert.equal((await revokedResponse.json()).data.removed,true);
    assert.equal((await context.request.get(origin+'/wp-admin/',{maxRedirects:0})).status(),302);
    pass('revocation requires a different passkey and invalidates existing sessions');
    await page.goto('about:blank');
    await context.clearCookies();
    await beginRoleLogin();
    await page.locator('#aypk-verify').click();
    await page.waitForURL(url=>url.pathname.startsWith('/wp-admin/'));
    await page.goto(origin+'/wp-admin/profile.php');
    assert.equal(await protectedRows.count(),1);
    assert.equal(await protectedRows.first().getAttribute('data-aypk-id'),originalHash);
    pass('remaining passkey signs in after revocation');
    await api.close();
    await policyContext.close();
    await cdp.send('WebAuthn.removeVirtualAuthenticator', {authenticatorId:newAuthenticator.authenticatorId});
    await context.close();
    console.log(count + ' browser integration checks passed.');
} finally {
    await browser.close();
}
