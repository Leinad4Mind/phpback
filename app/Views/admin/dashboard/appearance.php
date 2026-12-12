<div id="appearance-panel" class="<?= $systemTab === 'appearance' ? 'block' : 'hidden' ?>">
    <?php if (! $appearanceAvailable): ?>
        <p class="mb-4 text-sm text-muted-foreground"><?= esc($lang['error_appearance_upgrade']) ?></p>
        <a href="<?= site_url('install') ?>" class="font-medium underline"><?= esc($lang['label_open_installer']) ?></a>
    <?php else: ?>
        <?php if ($error = session('appearanceError')): ?>
            <p role="alert" class="mb-6 rounded-md border border-destructive/20 bg-destructive/10 p-4 text-sm text-destructive">
                <?= esc($lang[$error]) ?>
            </p>
        <?php elseif ($status = session('appearanceStatus')): ?>
            <p role="status" class="mb-6 rounded-md border bg-muted p-4 text-sm text-foreground">
                <?= esc($lang[$status]) ?>
            </p>
        <?php endif; ?>

        <?php
        $assets = [
            'logo' => [
                'label' => $lang['label_appearance_logo'],
                'hint' => $lang['text_appearance_logo'],
                'accept' => '.svg,.png,.jpg,.jpeg,.webp,.gif',
                'active' => $customLogoUrl,
                'reset' => $lang['label_appearance_reset_logo'],
            ],
            'theme' => [
                'label' => $lang['label_appearance_css'],
                'hint' => $lang['text_appearance_css'],
                'accept' => '.css',
                'active' => $customCssUrl,
                'reset' => $lang['label_appearance_reset_css'],
            ],
        ];
        ?>
        <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-2">
            <?php foreach ($assets as $kind => $asset): ?>
                <section class="min-w-0 space-y-4 rounded-lg border bg-card p-6 text-card-foreground shadow-sm">
                    <h3 class="text-lg font-semibold"><?= esc($asset['label']) ?></h3>
                    <?php if ($kind === 'logo'): ?>
                        <div class="flex items-center rounded-md border bg-muted p-4">
                            <img src="<?= esc($customLogoUrl ?? base_url('img/phpback.svg'), 'attr') ?>"
                                alt="<?= esc($lang['label_appearance_logo'], 'attr') ?>" class="h-12 max-w-full object-contain">
                        </div>
                    <?php elseif ($asset['active'] !== null): ?>
                        <a href="<?= esc($customCssUrl, 'attr') ?>" download="phpback-theme.css" class="inline-block text-sm font-medium underline">
                            <?= esc($lang['label_appearance_download_css']) ?>
                        </a>
                    <?php endif; ?>

                    <form method="post" enctype="multipart/form-data" action="<?= site_url('adminaction/appearance/' . $kind) ?>" class="space-y-4">
                        <?= csrf_field() ?>
                        <div class="grid gap-2">
                            <label for="appearance-<?= $kind ?>" class="text-sm font-medium"><?= esc($lang['label_appearance_file']) ?></label>
                            <input id="appearance-<?= $kind ?>" name="asset" type="file" accept="<?= esc($asset['accept'], 'attr') ?>"
                                aria-describedby="appearance-<?= $kind ?>-hint" required
                                class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm file:mr-3 file:border-0 file:bg-transparent file:font-medium">
                            <p id="appearance-<?= $kind ?>-hint" class="text-sm text-muted-foreground"><?= esc($asset['hint']) ?></p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button type="submit" class="inline-flex h-10 items-center rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground hover:bg-primary/90">
                                <?= esc($lang['label_appearance_upload']) ?>
                            </button>
                            <?php if ($asset['active'] !== null): ?>
                                <button type="submit" name="operation" value="remove" formnovalidate
                                    class="inline-flex h-10 items-center rounded-md border border-input bg-background px-4 text-sm font-medium hover:bg-accent hover:text-accent-foreground">
                                    <?= esc($asset['reset']) ?>
                                </button>
                            <?php endif; ?>
                        </div>
                    </form>

                    <?php if ($kind === 'theme'): ?>
                        <details class="text-sm text-muted-foreground">
                            <summary class="cursor-pointer"><?= esc($lang['label_appearance_css_example']) ?></summary>
                            <pre class="mt-2 overflow-x-auto rounded-md bg-muted p-3"><code>:root {
  --primary: 173 80% 29%;
  --primary-foreground: 0 0% 100%;
}

.dark {
  --primary: 172 66% 57%;
  --primary-foreground: 222 47% 11%;
}</code></pre>
                        </details>
                    <?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
