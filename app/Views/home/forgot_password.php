<?= $this->extend('templates/layout') ?>
<?= $this->section('content') ?>

<div class="max-w-md mx-auto">
    <div class="bg-card text-card-foreground rounded-lg border shadow-sm p-6 mb-8">
        <div class="mb-6 text-center">
            <h2 class="text-2xl font-bold tracking-tight"><?= esc($lang['label_forgot_password']) ?></h2>
            <p class="text-sm text-muted-foreground mt-2"><?= esc($lang['text_forgot_password']) ?></p>
        </div>

        <?php if (is_string($forgotError) && isset($lang[$forgotError])): ?>
            <p role="alert" class="bg-destructive/10 text-destructive border border-destructive/20 p-3 rounded-md mb-6 text-sm font-medium">
                <?= esc($lang[$forgotError]) ?>
            </p>
        <?php endif; ?>

        <form name="forgot-password-form" action="<?= esc(site_url('action/forgot-password'), 'attr') ?>" method="POST" class="space-y-4">
            <?= csrf_field() ?>
            <div class="space-y-2">
                <label for="ForgotEmail" class="text-sm font-medium leading-none"><?= esc($lang['form_email']) ?></label>
                <input type="email" id="ForgotEmail" name="email" autocomplete="email" required
                       class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                       placeholder="<?= esc($lang['form_email'], 'attr') ?>">
            </div>
            <?php if ($recaptchapublic !== ''): ?>
                <?= view('components/captcha', ['siteKey' => $recaptchapublic, 'provider' => $captcha_provider], ['saveData' => false]) ?>
            <?php endif; ?>
            <button type="submit" class="inline-flex w-full items-center justify-center rounded-md text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 bg-primary text-primary-foreground hover:bg-primary/90 h-10 px-4 py-2 cursor-pointer">
                <?= esc($lang['label_send_reset_link']) ?>
            </button>
        </form>

        <div class="mt-6 text-center text-sm">
            <a href="<?= esc(site_url('login'), 'attr') ?>" class="font-medium text-primary hover:underline"><?= esc($lang['label_log_in']) ?></a>
        </div>
    </div>
</div>

<?= $this->endSection() ?>
