(() => {
    'use strict';
    const root = document.getElementById('aypk-enrollment');
    if (!root) return;
    const button = document.getElementById('aypk-register');
    const password = document.getElementById('aypk-password');
    const label = document.getElementById('aypk-label');
    const status = document.getElementById('aypk-result');
    const cfg = window.aypkEnrollment;
    const decode = value => Uint8Array.from(atob(value.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - value.length % 4) % 4)), c => c.charCodeAt(0));
    const encode = buffer => btoa(Array.from(new Uint8Array(buffer), b => String.fromCharCode(b)).join('')).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    const post = async (action, data) => {
        const response = await fetch(cfg.url, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
            body: new URLSearchParams({action, nonce: root.dataset.nonce, ...data})
        });
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error('Registration failed');
        return result.data;
    };
    for (const field of [password, label]) field.addEventListener('keydown', e => {
        if (e.key === 'Enter') e.preventDefault();
    });
    if (!window.isSecureContext || !window.PublicKeyCredential || !navigator.credentials) {
        button.disabled = true;
        status.textContent = cfg.unsupported;
        return;
    }
    button.addEventListener('click', async () => {
        if (button.disabled) return;
        button.disabled = true;
        status.textContent = cfg.working;
        try {
            const pending = post('aypk_enroll_begin', {password: password.value});
            password.value = '';
            const issued = await pending;
            const publicKey = issued.options;
            publicKey.challenge = decode(publicKey.challenge);
            publicKey.user.id = decode(publicKey.user.id);
            publicKey.excludeCredentials = publicKey.excludeCredentials.map(c => ({...c, id: decode(c.id)}));
            const credential = await navigator.credentials.create({publicKey});
            if (!credential || !credential.response) throw new Error('Cancelled');
            const response = credential.response;
            const payload = {
                id: credential.id, rawId: encode(credential.rawId), type: credential.type,
                response: {
                    clientDataJSON: encode(response.clientDataJSON),
                    attestationObject: encode(response.attestationObject),
                    transports: typeof response.getTransports === 'function' ? response.getTransports() : []
                },
                clientExtensionResults: credential.getClientExtensionResults()
            };
            await post('aypk_enroll_finish', {token: issued.token, credential: JSON.stringify(payload), label: label.value});
            status.textContent = cfg.success;
            label.value = '';
        } catch (_) {
            status.textContent = cfg.failed;
        } finally {
            password.value = '';
            button.disabled = false;
        }
    });
})();
