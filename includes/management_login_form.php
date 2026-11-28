<?php // $portalContext is set by the local/cloud sign-in page. ?>
<div id="authMessage" class="err-banner" hidden aria-live="polite"></div>

<form id="managementLoginForm" data-context="<?= htmlspecialchars($portalContext, ENT_QUOTES) ?>">
    <div class="form-group">
        <label for="operatorUsername">System Username</label>
        <div class="input-wrap">
            <input class="input-control" id="operatorUsername" name="username" autocomplete="username" placeholder="e.g. admin or supervisor" required autofocus>
        </div>
    </div>
    <div class="form-group">
        <label for="operatorPassword">Password</label>
        <div class="input-wrap">
            <input class="input-control" id="operatorPassword" name="password" type="password" autocomplete="current-password" placeholder="Enter system password" required>
        </div>
    </div>
    <button class="btn-submit" type="submit">Continue to Verification &rarr;</button>
</form>

<div id="googleAuthSection" class="google-auth-section">
    <div class="auth-divider">
        <span>OR CONTINUE WITH</span>
    </div>

    <button class="btn-google" id="googleLogin" type="button">
        <svg class="google-icon" viewBox="0 0 18 18" width="18" height="18" aria-hidden="true">
            <path fill="#4285F4" d="M17.64 9.2c0-.637-.057-1.251-.164-1.84H9v3.481h4.844c-.209 1.125-.843 2.078-1.796 2.717v2.258h2.908c1.702-1.567 2.684-3.874 2.684-6.616z"/>
            <path fill="#34A853" d="M9 18c2.43 0 4.467-.806 5.956-2.184l-2.908-2.258c-.806.54-1.837.86-3.048.86-2.344 0-4.328-1.584-5.036-3.711H.957v2.332C2.438 15.983 5.482 18 9 18z"/>
            <path fill="#FBBC05" d="M3.964 10.707c-.18-.54-.282-1.117-.282-1.707s.102-1.167.282-1.707V4.961H.957C.347 6.175 0 7.55 0 9s.347 2.825.957 4.039l3.007-2.332z"/>
            <path fill="#EA4335" d="M9 3.58c1.321 0 2.508.454 3.44 1.345l2.582-2.58C13.463.891 11.426 0 9 0 5.482 0 2.438 2.017.957 4.961L3.964 7.293C4.672 5.166 6.656 3.58 9 3.58z"/>
        </svg>
        <span class="btn-google-text">Sign in with Google</span>
    </button>

    <div class="google-auth-note">
        <svg viewBox="0 0 24 24" width="13" height="13" stroke="currentColor" fill="none" stroke-width="2.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
        <span>Sign in with your admin-authorized Google account. Email 2FA code is required.</span>
    </div>
</div>

<form id="otpForm" class="otp-verification-form" hidden>
    <div class="otp-header">
        <div class="otp-icon">
            <svg viewBox="0 0 24 24" width="22" height="22" stroke="currentColor" fill="none" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
        </div>
        <div class="otp-title">Email Verification Code</div>
        <p class="otp-desc">Enter the 6-digit verification code sent to your registered security email.</p>
    </div>

    <div class="form-group">
        <label for="verificationCode">Six-Digit Security Code</label>
        <input class="input-control otp-code-input" id="verificationCode" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" placeholder="000000" required>
    </div>
    <button class="btn-submit" type="submit">Verify and Sign In &rarr;</button>
    <div class="otp-actions">
        <button class="btn-secondary" id="resendCode" type="button">Send New Code</button>
        <button class="btn-link" id="restartLogin" type="button">&larr; Back to Sign In</button>
    </div>
</form>

<script src="../assets/js/management-login.js?v=<?= filemtime(__DIR__.'/../assets/js/management-login.js') ?>" defer></script>
<script type="module" src="../assets/js/google-login.js?v=<?= filemtime(__DIR__.'/../assets/js/google-login.js') ?>"></script>
