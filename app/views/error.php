<section class="auth-card auth-card-narrow error-card">
    <div class="eyebrow">Request reference <?= e($referenceId ?? '') ?></div>
    <h1><?= e($errorStatus ?? 500) ?> · Request not completed</h1>
    <p><?= e($errorMessage ?? 'Something went wrong. Please try again later.') ?></p>
    <a class="button button-secondary" href="<?= e(app_url('/')) ?>">Return to workspace</a>
</section>
