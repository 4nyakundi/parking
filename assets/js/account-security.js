(() => {
    let busy = false;
    const message = document.getElementById('securityMessage');
    function show(text) { message.hidden = false; message.textContent = text; }
    async function request(path, body) {
        const response = await fetch('../api/auth/' + path, {method: 'POST', cache: 'no-store', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('meta[name=csrf-token]').content}, body: JSON.stringify({...body, context: window.parkingSecurityContext})});
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'The change could not be completed.');
        return result;
    }
    document.getElementById('passwordChange').addEventListener('submit', async event => {
        event.preventDefault(); if (busy) return;
        const password = document.getElementById('newPassword').value;
        if (password !== document.getElementById('confirmPassword').value) { show('The new passwords do not match.'); return; }
        busy = true;
        try { const result = await request('change-password.php', {old_password: document.getElementById('currentPassword').value, new_password: password}); show(result.message); location.href = 'login.php?notice=password_changed'; }
        catch (error) { show(error.message); }
        finally { busy = false; }
    });
    async function updateGoogle(unlink) {
        if (busy) return; busy = true;
        try {
            const password = document.getElementById('googlePassword').value;
            if (!password) throw new Error('Enter your current system password first.');
            const body = {password, action: unlink ? 'unlink' : 'link'};
            if (!unlink) {
                if (!window.parkingGoogleToken) throw new Error('Google sign-in is still loading. Please retry.');
                body.id_token = await window.parkingGoogleToken();
            }
            const result = await request('google-link.php', body); show(result.message); location.href = 'login.php';
        } catch (error) { show(error.message); }
        finally { busy = false; }
    }
    document.getElementById('linkGoogle')?.addEventListener('click', () => updateGoogle(false));
    document.getElementById('unlinkGoogle')?.addEventListener('click', () => updateGoogle(true));
})();
