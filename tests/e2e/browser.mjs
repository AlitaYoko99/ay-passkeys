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
    // Fixture only: don't allow remote page resources or analytics.
    await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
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
    await page.waitForFunction(() => document.querySelector('#aypk-result').textContent.includes('Test passkey registered'));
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
    await cdp.send('WebAuthn.removeVirtualAuthenticator', {authenticatorId});
    await context.close();
    console.log(count + ' browser integration checks passed.');
} finally {
    await browser.close();
}
