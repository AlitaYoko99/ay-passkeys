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

    let active=secondAuthenticator.authenticatorId;
    for(let i=0;i<120;i++){
        execFileSync('php',['tests/e2e/reset-throttle.php',process.env.AYPK_FIXTURE+'/wordpress']);
        await page.locator('#aypk-password').fill(password);
        page.once('dialog',d=>d.accept());
        await row.locator('.aypk-remove').click();
        await page.waitForFunction(()=>document.querySelector('#aypk-result').textContent==='Passkey removed from WordPress.');
        await page.reload();
        assert.equal(await row.count(),0);
        await cdp.send('WebAuthn.removeVirtualAuthenticator',{authenticatorId:active});
        active=(await cdp.send('WebAuthn.addVirtualAuthenticator',{options:{protocol:'ctap2',transport:'internal',hasResidentKey:true,hasUserVerification:true,isUserVerified:true,automaticPresenceSimulation:true}})).authenticatorId;
        const done=page.waitForResponse(r=>r.url().endsWith('/wp-admin/admin-ajax.php') && new URLSearchParams(r.request().postData()||'').get('action')==='aypk_enroll_finish');
        await page.locator('#aypk-password').fill(password);
        await page.locator('#aypk-label').fill('Virtual test passkey');
        await page.locator('#aypk-register').click();
        assert.equal((await done).status(),200,'re-registration cycle '+(i+1));
        await page.waitForFunction(()=>document.querySelector('#aypk-result').textContent.includes('Passkey registered'));
        assert.equal(await row.count(),1);
        console.log('PASS: repeated removal/re-registration '+(i+1)+'/120');
    }
}finally{await browser.close();}
