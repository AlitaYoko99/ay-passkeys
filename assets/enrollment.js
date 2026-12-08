(() => {
    'use strict';
    const root = document.getElementById('aypk-enrollment');
    if (!root) return;
    const button = document.getElementById('aypk-register');
    const password = document.getElementById('aypk-password');
    const label = document.getElementById('aypk-label');
    const status = document.getElementById('aypk-result');
    const cfg = window.aypkEnrollment;
    const list = document.getElementById('aypk-list');
    const empty = document.getElementById('aypk-empty');
    const template = document.getElementById('aypk-row-template');
    const updateEmpty = () => {
        const count=list.querySelectorAll('tr[data-aypk-id]').length;
        empty.hidden=!!list.querySelector('tr');
        const last=document.getElementById('aypk-last-key');
        if(last)last.hidden=count!==1;
        list.querySelectorAll('.aypk-remove').forEach(control=>{
            control.disabled=root.dataset.stepup==='1'&&count<=1;
        });
        document.dispatchEvent(new CustomEvent('aypk:credentials-changed',{detail:{count}}));
    };
    const appendRow = data => {
        const row = template.content.firstElementChild.cloneNode(true);
        row.dataset.aypkId = data.hash;
        row.querySelector('.aypk-row-label').value = data.label;
        row.querySelector('.aypk-row-date').textContent = data.created;
        list.prepend(row);
        updateEmpty();
    };
    updateEmpty();
    let busy = false;
    const lock = value => {
        busy = value;
        root.querySelectorAll('button').forEach(control => { control.disabled = value || (control === button && !supported); });
        if(!value)updateEmpty();
    };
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
    const supported = !!(window.isSecureContext && window.PublicKeyCredential && navigator.credentials);
    if (!supported) {
        button.disabled = true;
        status.textContent = cfg.unsupported;
        // Management remains available on browsers without WebAuthn.
    }
    button.addEventListener('click', async () => {
        if (busy || button.disabled) return;
        lock(true);
        status.textContent = cfg.working;
        try {
            const proof = root.dataset.stepup==='1' ? await window.aypkStepUp('credential_add') : {};
            const pending = post('aypk_enroll_begin', {password: password.value,setup:'1',...proof});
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
            const registered = await post('aypk_enroll_finish', {token: issued.token, credential: JSON.stringify(payload), label: label.value});
            appendRow(registered);
            status.textContent = registered.setupError||cfg.success;
            label.value = '';
            if(registered.setup)document.dispatchEvent(new CustomEvent('aypk:setup-ready',{detail:registered.setup}));
        } catch (_) {
            status.textContent = cfg.failed;
        } finally {
            password.value = '';
            lock(false);
        }
    });
    list.addEventListener('click', async event => {
        const control = event.target.closest('button');
        const row = control?.closest('tr[data-aypk-id]');
        if (!row || busy) return;
        const operation = control.classList.contains('aypk-rename') ? 'rename' :
            control.classList.contains('aypk-remove') ? 'remove' : '';
        if (!operation || (operation === 'remove' && !window.confirm(cfg.confirmRemove))) return;
        lock(true);
        try {
            const field = row.querySelector('.aypk-row-label');
            const hash=row.dataset.aypkId;
            const name=field.value;
            const proof=root.dataset.stepup==='1'?await window.aypkStepUp('credential_'+operation,[],{hash,label:name}):{};
            const pending = post('aypk_manage', {operation, hash,
                label: name, password: password.value,...proof});
            password.value = '';
            const data = await pending;
            if (operation === 'remove') {
                row.remove();
                updateEmpty();
                status.textContent = cfg.removed;
                if(data.redirect && new URL(data.redirect).origin===location.origin) location.assign(data.redirect);
            } else {
                field.value = data.label;
                status.textContent = cfg.renamed;
            }
        } catch (_) {
            status.textContent = cfg.manageFailed;
        } finally {
            password.value = '';
            lock(false);
        }
    });
})();
