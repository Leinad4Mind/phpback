<div class="space-y-2">
    <label for="<?= esc($inputId, 'attr') ?>" class="text-sm font-medium"><?= esc($lang['label_confirm_local_password']) ?></label>
    <?= view('components/password_input', [
        'inputId' => $inputId,
        'inputName' => 'current_password',
        'autocomplete' => 'current-password',
        'lang' => $lang,
    ], ['saveData' => false]) ?>
</div>
