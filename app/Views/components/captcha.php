<?php
/**
 * The configured captcha widget, for use inside a form.
 *
 * @var string $siteKey  public key (recaptchapublic setting)
 * @var string $provider turnstile | recaptcha_v3 | recaptcha_invisible | recaptcha_v2 (default)
 *
 * The scripts act on the form that contains them, not the page's first form.
 */
?>
<div class="pt-2 flex justify-center">
    <?php if ($provider === 'turnstile'): ?>
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
        <div class="cf-turnstile" data-sitekey="<?= esc($siteKey, 'attr') ?>"></div>
    <?php elseif ($provider === 'recaptcha_v3'): ?>
        <script src="https://www.google.com/recaptcha/api.js?render=<?= esc($siteKey, 'attr') ?>"></script>
        <script>
            (function (form) {
                form.addEventListener('submit', function (e) {
                    e.preventDefault();
                    grecaptcha.ready(function () {
                        grecaptcha.execute(<?= json_encode($siteKey) ?>, {action: 'submit'}).then(function (token) {
                            var input = document.createElement('input');
                            input.type = 'hidden';
                            input.name = 'g-recaptcha-response';
                            input.value = token;
                            form.appendChild(input);
                            form.submit();
                        });
                    });
                });
            })(document.currentScript.closest('form'));
        </script>
    <?php elseif ($provider === 'recaptcha_invisible'): ?>
        <script src="https://www.google.com/recaptcha/api.js" async defer></script>
        <div class="g-recaptcha" data-sitekey="<?= esc($siteKey, 'attr') ?>" data-size="invisible" data-callback="onSubmitRecaptchaInvisible"></div>
        <script>
            (function (form) {
                form.addEventListener('submit', function (e) {
                    var response = form.querySelector('[name="g-recaptcha-response"]');
                    if (!response || !response.value) {
                        e.preventDefault();
                        grecaptcha.execute();
                    }
                });
                window.onSubmitRecaptchaInvisible = function () {
                    form.submit();
                };
            })(document.currentScript.closest('form'));
        </script>
    <?php else: ?>
        <!-- reCAPTCHA v2 (default) -->
        <script src="https://www.google.com/recaptcha/api.js" async defer></script>
        <div class="g-recaptcha" data-sitekey="<?= esc($siteKey, 'attr') ?>"></div>
    <?php endif; ?>
</div>
