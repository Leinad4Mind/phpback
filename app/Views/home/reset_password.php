<?= $this->extend('templates/layout') ?>
<?= $this->section('content') ?>

<div class="max-w-md mx-auto">
    <div class="bg-card text-card-foreground rounded-lg border shadow-sm p-6 mb-8">
        <div class="mb-6 text-center">
            <h2 class="text-2xl font-bold tracking-tight"><?= esc($lang['label_reset_password']) ?></h2>
        </div>

        <?php if (is_string($resetError) && isset($lang[$resetError])): ?>
            <p role="alert" class="bg-destructive/10 text-destructive border border-destructive/20 p-3 rounded-md mb-6 text-sm font-medium">
                <?= esc($lang[$resetError]) ?>
            </p>
        <?php endif; ?>

        <form name="reset-password-form" action="<?= esc(site_url('action/reset-password'), 'attr') ?>" method="POST" class="space-y-4">
            <?= csrf_field() ?>
            <input type="hidden" name="token" value="<?= esc($token, 'attr') ?>">
            <div class="space-y-2">
                <label for="ResetPassword" class="text-sm font-medium leading-none"><?= esc($lang['form_password_new']) ?></label>
                <?= view('components/password_input', [
                    'inputId' => 'ResetPassword',
                    'inputName' => 'new',
                    'autocomplete' => 'new-password',
                    'minlength' => 6,
                    'lang' => $lang,
                ], ['saveData' => false]) ?>
            </div>
            <div class="space-y-2">
                <label for="ResetPasswordRepeat" class="text-sm font-medium leading-none"><?= esc($lang['form_password_repeat']) ?></label>
                <?= view('components/password_input', [
                    'inputId' => 'ResetPasswordRepeat',
                    'inputName' => 'rnew',
                    'autocomplete' => 'new-password',
                    'minlength' => 6,
                    'lang' => $lang,
                ], ['saveData' => false]) ?>
            </div>
            <label class="flex items-start gap-2 text-sm">
                <input type="checkbox" name="revoke_external" value="1" checked class="mt-1">
                <?= esc($lang['label_revoke_external_recovery']) ?>
            </label>
            <button type="submit" class="inline-flex w-full items-center justify-center rounded-md text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 bg-primary text-primary-foreground hover:bg-primary/90 h-10 px-4 py-2 cursor-pointer">
                <?= esc($lang['label_save_password']) ?>
            </button>
        </form>
    </div>
</div>

<?= $this->endSection() ?>
