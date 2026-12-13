<?php
/**
 * One field of the General settings form.
 *
 * @var object $setting
 * @var array<string, string> $lang
 * @var array<string, string> $availableLanguages
 */
?>
<div class="grid gap-2">
    <label for="setting-<?= (int) $setting->id ?>" class="text-sm font-medium leading-none peer-disabled:cursor-not-allowed peer-disabled:opacity-70"><?= esc($lang['setting_' . $setting->name] ?? $setting->name) ?></label>
    <?php if ($setting->name === 'language' && ! empty($availableLanguages)): ?>
    <select id="setting-<?= (int) $setting->id ?>" name="setting-<?= (int) $setting->id ?>" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2">
        <?php foreach ($availableLanguages as $slug => $nativeName): ?>
            <option value="<?= esc($slug, 'attr') ?>" <?= $setting->value === $slug ? 'selected' : '' ?>><?= esc($nativeName) ?></option>
        <?php endforeach; ?>
    </select>
    <?php elseif ($setting->name === 'captcha_provider'): ?>
    <select id="setting-<?= (int) $setting->id ?>" name="setting-<?= (int) $setting->id ?>" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2">
        <option value="recaptcha_v2" <?= $setting->value === 'recaptcha_v2' ? 'selected' : '' ?>><?= esc($lang['label_captcha_provider_recaptcha_v2'] ?? 'reCAPTCHA v2') ?></option>
        <option value="recaptcha_invisible" <?= $setting->value === 'recaptcha_invisible' ? 'selected' : '' ?>><?= esc($lang['label_captcha_provider_recaptcha_invisible'] ?? 'reCAPTCHA v2 (Invisible)') ?></option>
        <option value="recaptcha_v3" <?= $setting->value === 'recaptcha_v3' ? 'selected' : '' ?>><?= esc($lang['label_captcha_provider_recaptcha_v3'] ?? 'reCAPTCHA v3') ?></option>
        <option value="turnstile" <?= $setting->value === 'turnstile' ? 'selected' : '' ?>><?= esc($lang['label_captcha_provider_turnstile'] ?? 'Cloudflare Turnstile') ?></option>
    </select>
    <?php elseif (in_array($setting->name, ['smtp-pass', 'recaptchapublic', 'recaptchaprivate', 'google_client_secret'], true)): ?>
    <?= view('components/password_input', [
        'inputId' => 'setting-' . (int) $setting->id,
        'inputName' => 'setting-' . (int) $setting->id,
        'value' => (string) $setting->value,
        // Keeps the browser from filling in the administrator's own password.
        'autocomplete' => 'new-password',
        'required' => false,
        'lang' => $lang,
    ], ['saveData' => false]) ?>
    <?php else: ?>
    <input type="text" id="setting-<?= (int) $setting->id ?>" name="setting-<?= (int) $setting->id ?>" autocomplete="off" value="<?= esc($setting->value, 'attr') ?>" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2">
    <?php endif; ?>
    <?php if ($setting->name === 'google_client_id'): ?>
    <p class="text-[0.8rem] text-muted-foreground"><?= esc(sprintf($lang['text_google_redirect_hint'] ?? 'Authorized redirect URI for Google Cloud Console: %s', base_url('auth/google/callback'))) ?></p>
    <?php endif; ?>
<?php if ($setting->name === 'recaptchapublic'): ?>
    <p class="text-[0.8rem] text-muted-foreground"><?= esc($lang['text_captcha_site_key_hint'] ?? 'Public: sent to the browser to show the challenge on the forms.') ?></p>
    <?php elseif ($setting->name === 'recaptchaprivate'): ?>
    <p class="text-[0.8rem] text-muted-foreground"><?= esc($lang['text_captcha_secret_key_hint'] ?? 'Private: stays on the server, which uses it to check each answer with the provider.') ?></p>
    <?php endif; ?>
</div>
