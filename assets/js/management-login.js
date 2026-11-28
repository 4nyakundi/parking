(() => {
    const form = document.getElementById('managementLoginForm');
    if (!form) return;
    const context = form.dataset.context;
    const otp = document.getElementById('otpForm'), message = document.getElementById('authMessage');
    const google = document.getElementById('googleLogin'), resend = document.getElementById('resendCode');
    const googleWrap = document.getElementById('googleAuthSection');
    let csrf = '', busy = false, resendAt = 0;
    function notice(text, error = false) { message.hidden = false; message.textContent = text; message.setAttribute('role', error ? 'alert' : 'status'); }
    async function request(path, body, protectedRequest = false) {
        const headers = {'Content-Type': 'application/json'};
        if (protectedRequest) headers['X-CSRF-Token'] = csrf;
        const response = await fetch('../api/auth/' + path, {method: 'POST', headers, body: JSON.stringify(body), cache: 'no-store'});
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'Sign-in could not be completed.');
        return result;
    }
    function pending(result) {
        csrf = result.csrf_token; form.hidden = true; otp.hidden = false; google.hidden = true;
        if (googleWrap) googleWrap.hidden = true;
        form.querySelector('[name=password]').value = '';
        resendAt = Date.now() + result.resend_after * 1000;
        const recText = (result.recipients && Array.isArray(result.recipients) && result.recipients.length)
            ? result.recipients.join(' and ')
            : 'admin@mombasamall.co.ke and info@mombasamall.co.ke';
        notice('A code was sent to ' + recText + '. It expires in five minutes.');
        document.getElementById('verificationCode').focus();
    }
    async function login(method) {
        if (busy) return;
        const username = form.querySelector('[name=username]').value.trim();
        if (method !== 'google' && !username) { notice('Enter your existing system username first.', true); return; }
        busy = true;
        try {
            const body = {context, type: method};
            if (username) body.username = username;
            if (method === 'google') {
                if (!window.parkingGoogleToken) throw new Error('Google sign-in is still loading. Please retry.');
                body.id_token = await window.parkingGoogleToken();
            } else body.password = form.querySelector('[name=password]').value;
            const result = await request('login.php', body);
            if (result.mfa_required) pending(result);
            else throw new Error('Email verification is required before access is granted.');
        } catch (error) { notice(error.message, true); }
        finally { busy = false; }
    }
    form.addEventListener('submit', event => { event.preventDefault(); login('password'); });
    google.addEventListener('click', () => login('google'));
    otp.addEventListener('submit', async event => {
        event.preventDefault(); if (busy) return; busy = true;
        try {
            const result = await request('verify-otp.php', {code: document.getElementById('verificationCode').value.trim()}, true);
            location.href = result.next === 'security.php' ? 'security.php' : 'index.php';
        } catch (error) { notice(error.message, true); }
        finally { busy = false; }
    });
    resend.addEventListener('click', async () => {
        if (busy) return;
        if (Date.now() < resendAt) { notice('Wait ' + Math.ceil((resendAt - Date.now()) / 1000) + ' seconds before requesting another code.'); return; }
        busy = true;
        try { pending(await request('verify-otp.php', {action: 'resend'}, true)); }
        catch (error) { notice(error.message, true); }
        finally { busy = false; }
    });
    document.getElementById('restartLogin').addEventListener('click', async () => {
        if (busy) return;
        try { await request('verify-otp.php', {action: 'cancel'}, true); } catch (_) { /* A reload also discards the pending UI. */ }
        location.reload();
    });
})();
