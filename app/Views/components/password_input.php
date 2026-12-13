<div class="relative">
    <?php if (! empty($showLock)): ?>
        <svg class="absolute start-3 top-3 h-4 w-4 text-muted-foreground" aria-hidden="true" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path></svg>
    <?php endif; ?>
    <input type="password" id="<?= esc($inputId, 'attr') ?>" name="<?= esc($inputName, 'attr') ?>"
        class="password-input flex h-10 w-full rounded-md border border-input bg-background <?= empty($showLock) ? 'ps-3' : 'ps-10' ?> pe-11 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
        <?php if (isset($value) && $value !== ''): ?>value="<?= esc($value, 'attr') ?>"<?php endif; ?>
        <?php if (isset($placeholder)): ?>placeholder="<?= esc($placeholder, 'attr') ?>"<?php endif; ?>
        <?php if (isset($autocomplete)): ?>autocomplete="<?= esc($autocomplete, 'attr') ?>"<?php endif; ?>
        <?php if (isset($minlength)): ?>minlength="<?= esc((string) $minlength, 'attr') ?>"<?php endif; ?>
        <?= ($required ?? true) ? 'required' : '' ?>>
    <div class="absolute inset-y-0 end-1 flex items-center" data-vue-component="PasswordToggle"
        data-props="<?= esc(json_encode([
            'inputId' => $inputId,
            'showLabel' => $lang['label_show_password'] ?? 'Show password',
            'hideLabel' => $lang['label_hide_password'] ?? 'Hide password',
        ]), 'attr') ?>"></div>
</div>
