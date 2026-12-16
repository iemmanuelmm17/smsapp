<?php
$errorCode = is_string($errorStatus ?? null) || is_int($errorStatus ?? null) ? (string) $errorStatus : '500';
$errorReference = isset($referenceId) && is_string($referenceId) ? $referenceId : '';
$errorSummary = isset($errorMessage) && is_string($errorMessage) && $errorMessage !== '' ? $errorMessage : 'Something went wrong. Please try again later.';
?>
<section class="auth-card auth-card-narrow error-card" aria-labelledby="error-heading">
    <div class="error-visual" aria-hidden="true">
        <span class="error-visual-ring error-visual-ring-outer"></span>
        <span class="error-visual-ring error-visual-ring-inner"></span>
        <span class="error-visual-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 21 20H3L12 3Z"/><path d="M12 9v5M12 17h.01"/></svg></span>
        <span class="error-visual-orbit error-visual-orbit-one"></span>
        <span class="error-visual-orbit error-visual-orbit-two"></span>
    </div>
    <div class="error-code-row"><span class="eyebrow">Request not completed</span><span class="error-code-pill">HTTP <?= e($errorCode) ?></span></div>
    <h1 id="error-heading">We couldn’t complete that request.</h1>
    <p class="error-message"><?= e($errorSummary) ?></p>

    <dl class="error-reference">
        <div><dt>Request reference</dt><dd><code><?= e($errorReference) ?></code></dd></div>
    </dl>
    <p class="error-reference-help">If you contact the site administrator, include this reference ID. Never share your password or provider credentials.</p>

    <a class="button button-primary error-return-link" href="<?= e(app_url('/')) ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m10 6-6 6 6 6M4 12h10a6 6 0 0 1 6 6"/></svg><span>Return to workspace</span></a>
    <p class="error-footer-note">Your request reference helps locate the server-side log entry without displaying private details here.</p>
</section>
