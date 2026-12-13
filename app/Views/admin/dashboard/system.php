<?= $this->extend('templates/admin_layout') ?>
<?= $this->section('content') ?>

<div class="mb-6">
    <h2 class="text-2xl font-bold tracking-tight flex items-center gap-2">
        <?= esc($lang['label_system_settings'] ?? 'System Settings') ?>
        <span class="inline-flex items-center rounded-full bg-primary/10 px-2.5 py-0.5 text-xs font-semibold text-primary">v<?= esc($version) ?></span>
        <?php if (! empty($newerVersion)): ?>
            <a href="<?= esc($releaseUrl, 'attr') ?>" target="_blank" rel="noopener noreferrer" class="inline-flex items-center rounded-full bg-destructive/10 px-2.5 py-0.5 text-xs font-semibold text-destructive hover:underline"><?= esc(($lang['label_update_available'] ?? 'Update available') . ': v' . $newerVersion) ?></a>
        <?php endif; ?>
    </h2>
    <p class="text-muted-foreground mt-1 text-sm"><?= esc($lang['text_system_desc'] ?? 'Configure global application settings and manage categories.') ?></p>
</div>

<div data-vue-component="TabNav" data-props="<?= esc(json_encode([
    'tabs' => [
        ['id' => 'general', 'label' => $lang['label_general_settings'] ?? 'General Settings'],
        ['id' => 'admin', 'label' => $lang['label_admin_management'] ?? 'Admin Management'],
        ['id' => 'categories', 'label' => $lang['label_categories'] ?? 'Categories'],
        ['id' => 'appearance', 'label' => $lang['label_appearance']],
    ],
    'initialTab' => $systemTab,
]), 'attr') ?>"></div>

<!-- General Settings Tab -->
<div id="general-panel" class="system-panel <?= $systemTab === 'general' ? 'block' : 'hidden' ?>">
    <?php if (! empty($captchaIncomplete)): ?>
        <p role="alert" class="mb-6 rounded-md border border-destructive/20 bg-destructive/10 p-4 text-sm text-destructive">
            The captcha site key is set but its secret key is empty, so registration and password recovery are refused for everyone. Set the secret key, or clear the site key to turn the captcha off.
        </p>
    <?php endif; ?>
    <?php if (empty($isFounder)): ?>
        <p role="note" class="mb-6 rounded-md border bg-muted p-4 text-sm text-muted-foreground">
            The SMTP, Google sign-in and reCAPTCHA credentials are only shown to, and changed by, the founder account (#1).
        </p>
    <?php endif; ?>
    <form role="form" method="post" action="<?= base_url('adminaction/editsettings') ?>" class="space-y-6">
        <?= csrf_field() ?>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 items-start">
            <div class="bg-card text-card-foreground border shadow-sm rounded-lg p-6">
                <?php
                    // Settings grouped by topic; anything not listed here still shows under "Other".
                    $settingGroups = [
                        ['label' => $lang['label_settings_site'] ?? 'Site', 'hint' => null,
                         'names' => ['title', 'language', 'welcometext-title', 'welcometext-description', 'max_results', 'maxvotes']],
                        ['label' => 'CAPTCHA', 'hint' => $lang['text_captcha_keys_hint'] ?? 'Copy both keys from the dashboard of the selected provider for this domain. Leave the site key empty to turn the captcha off.',
                         'names' => ['captcha_provider', 'recaptchapublic', 'recaptchaprivate']],
                        ['label' => $lang['label_settings_google'] ?? 'Sign in with Google', 'hint' => null,
                         'names' => ['google_client_id', 'google_client_secret']],
                    ];
                    $settingsByName = [];
                    foreach ($settings as $setting) {
                        $settingsByName[$setting->name] = $setting;
                    }
                    // Email has its own box, with the test button.
                    $emailNames = ['mainmail', 'smtp-host', 'smtp-port', 'smtp-user', 'smtp-pass'];
                    $listed = array_merge($emailNames, ...array_column($settingGroups, 'names'));
                    $otherNames = array_values(array_filter(
                        array_keys($settingsByName),
                        static fn (string $name): bool => ! in_array($name, $listed, true) && ! str_starts_with($name, 'homepage_show_')
                    ));
                    if ($otherNames !== []) {
                        $settingGroups[] = ['label' => $lang['label_settings_other'] ?? 'Other', 'hint' => null, 'names' => $otherNames];
                    }
                ?>
                <div class="space-y-8">
                    <?php foreach ($settingGroups as $group): ?>
                        <?php $groupSettings = array_values(array_filter(array_map(static fn (string $name) => $settingsByName[$name] ?? null, $group['names']))); ?>
                        <?php if ($groupSettings === []) continue; ?>
                        <fieldset class="space-y-4">
                            <legend class="text-sm font-semibold uppercase tracking-wider text-muted-foreground"><?= esc($group['label']) ?></legend>
                            <?php if ($group['hint'] !== null): ?>
                                <p class="text-sm text-muted-foreground"><?= esc($group['hint']) ?></p>
                            <?php endif; ?>
                            <?php foreach ($groupSettings as $setting): ?>
                                <?= view('admin/dashboard/setting_field', ['setting' => $setting, 'lang' => $lang, 'availableLanguages' => $availableLanguages ?? []], ['saveData' => false]) ?>
                            <?php endforeach; ?>
                        </fieldset>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php
                $homepageSections = [
                    'homepage_show_completed'  => $lang['last_completed_ideas'],
                    'homepage_show_started'    => $lang['last_started_ideas'],
                    'homepage_show_planned'    => $lang['last_planned_ideas'],
                    'homepage_show_considered' => $lang['last_considered_ideas'],
                    'homepage_show_recent'     => $lang['last_added_ideas'],
                ];
            ?>
            <div class="space-y-6">
            <div class="bg-card text-card-foreground border shadow-sm rounded-lg p-6">
                <label class="text-sm font-medium leading-none"><?= esc($lang['label_homepage_sections'] ?? 'Homepage Sections') ?></label>
                <div class="space-y-3 pt-3">
                    <?php foreach ($homepageSections as $settingName => $sectionLabel): ?>
                        <?php $section = $settingsByName[$settingName] ?? null; ?>
                        <?php if ($section !== null): ?>
                            <input type="hidden" name="setting-<?= (int) $section->id ?>" value="0">
                            <div data-vue-component="CheckboxIsland" data-props="<?= esc(json_encode([
                                'id'      => 'setting-' . $settingName,
                                'name'    => 'setting-' . $section->id,
                                'label'   => $sectionLabel,
                                'value'   => '1',
                                'checked' => $section->value !== '0',
                            ]), 'attr') ?>"></div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php $emailSettings = array_values(array_filter(array_map(static fn (string $name) => $settingsByName[$name] ?? null, $emailNames))); ?>
            <?php if ($emailSettings !== []): ?>
            <div class="bg-card text-card-foreground border shadow-sm rounded-lg p-6">
                <fieldset class="space-y-4">
                    <legend class="text-sm font-semibold uppercase tracking-wider text-muted-foreground"><?= esc($lang['label_settings_email'] ?? 'Email (SMTP)') ?></legend>
                    <p class="text-sm text-muted-foreground"><?= esc($lang['text_smtp_hint'] ?? 'Emails are sent from the main address through this SMTP server. Port 587 uses STARTTLS and port 465 uses SSL.') ?></p>
                    <?php foreach ($emailSettings as $setting): ?>
                        <?= view('admin/dashboard/setting_field', ['setting' => $setting, 'lang' => $lang, 'availableLanguages' => []], ['saveData' => false]) ?>
                    <?php endforeach; ?>
                    <?php if (! empty($isFounder)): ?>
                        <?php $emailTest = session('emailTest'); ?>
                        <?php if (is_array($emailTest)): ?>
                            <p role="status" class="rounded-md border p-3 text-sm break-words <?= $emailTest['ok'] ? 'border-primary/20 bg-primary/5 text-foreground' : 'border-destructive/20 bg-destructive/10 text-destructive' ?>"><?= esc($emailTest['message']) ?></p>
                        <?php endif; ?>
                        <div class="space-y-2">
                            <button type="submit" name="send_test_email" value="1" class="inline-flex items-center justify-center rounded-md text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 border border-input bg-background hover:bg-accent hover:text-accent-foreground h-10 px-4 py-2">
                                <?= esc($lang['label_send_test_email'] ?? 'Save and send a test email') ?>
                            </button>
                            <p class="text-[0.8rem] text-muted-foreground"><?= esc(sprintf($lang['text_test_email_recipient'] ?? 'The test goes to %s.', (string) session('email'))) ?></p>
                        </div>
                    <?php endif; ?>
                </fieldset>
            </div>
            <?php endif; ?>
            </div>
        </div>

        <button name="submit-changes" type="submit" class="inline-flex items-center justify-center rounded-md text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 bg-primary text-primary-foreground hover:bg-primary/90 h-10 px-4 py-2">
            <?= esc($lang['label_save_changes'] ?? 'Save Changes') ?>
        </button>
    </form>
</div>

<!-- Admin Management Tab -->
<div id="admin-panel" class="system-panel <?= $systemTab === 'admin' ? 'block' : 'hidden' ?>">
    <?php if (session('adminLevelError')): ?>
        <p role="alert" class="mb-6 rounded-md border border-destructive/20 bg-destructive/10 p-4 text-sm text-destructive">
            <?= esc($lang['error_admin_level_change']) ?>
        </p>
    <?php endif; ?>
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
        
        <div class="lg:col-span-2">
            <div class="bg-card text-card-foreground border shadow-sm rounded-lg overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm text-left whitespace-nowrap">
                        <thead class="text-xs text-muted-foreground uppercase bg-muted/50 border-b whitespace-nowrap">
                            <tr>
                                <th scope="col" class="px-6 py-4 font-semibold w-24">ID</th>
                                <th scope="col" class="px-6 py-4 font-semibold"><?= esc($lang['label_name'] ?? 'Name') ?></th>
                                <th scope="col" class="px-6 py-4 font-semibold"><?= esc($lang['label_email'] ?? 'Email') ?></th>
                                <th scope="col" class="px-6 py-4 font-semibold w-32"><?= esc($lang['label_level'] ?? 'Level') ?></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border/50">
                            <?php foreach ($adminusers as $user): ?>
                            <tr class="bg-background hover:bg-muted/50 transition-colors">
                                <td class="px-6 py-4">
                                    <a href="<?= phpback_named_url('profile/' . $user->id, (string) $user->name) ?>" target="_blank" class="text-blue-600 dark:text-blue-400 hover:underline">#<?= (int) $user->id ?></a>
                                </td>
                                <td class="px-6 py-4 font-medium text-foreground"><?= esc($user->name) ?></td>
                                <td class="px-6 py-4 text-muted-foreground"><?= esc($user->email) ?></td>
                                <td class="px-6 py-4">
                                    <span class="inline-flex items-center rounded-full bg-primary/10 px-2.5 py-0.5 text-xs font-semibold text-primary">
                                        <?= esc($lang['label_level'] ?? 'Level') ?> <?= esc($user->isadmin) ?>
                                    </span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div>
            <div class="bg-card text-card-foreground border shadow-sm rounded-lg p-6 sticky top-24">
                <h3 class="text-lg font-semibold tracking-tight mb-4"><?= esc($lang['label_edit_admin_privileges'] ?? 'Edit Admin Privileges') ?></h3>
                <form role="form" method="post" action="<?= base_url('adminaction/editadmin') ?>" class="space-y-4">
                    <?= csrf_field() ?>
                    <div class="space-y-2">
                        <label class="text-sm font-medium leading-none"><?= esc($lang['label_user_id'] ?? 'User ID') ?></label>
                        <input type="number" name="id" min="2" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2" required>
                    </div>
                    <div class="space-y-2">
                        <label class="text-sm font-medium leading-none"><?= esc($lang['label_admin_level'] ?? 'Admin Level') ?></label>
                        <select name="level" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2">
                            <option value="0"><?= esc($lang['label_admin_level_0'] ?? '0 - No Administration Rights') ?></option>
                            <option value="1"><?= esc($lang['label_admin_level_1'] ?? '1 - Ideas and Comments') ?></option>
                            <option value="2"><?= esc($lang['label_admin_level_2'] ?? '2 - Level 1 + User Management') ?></option>
                            <option value="3"><?= esc($lang['label_admin_level_3'] ?? '3 - Full Administration Rights') ?></option>
                        </select>
                    </div>
                    <button name="submit-create-admin" type="submit" class="inline-flex w-full items-center justify-center rounded-md text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 bg-primary text-primary-foreground hover:bg-primary/90 h-10 px-4 py-2 mt-2">
                        <?= esc($lang['label_apply_changes'] ?? 'Apply Changes') ?>
                    </button>
                </form>
            </div>
        </div>
        
    </div>
</div>

<!-- Categories Tab -->
<div id="categories-panel" class="system-panel <?= $systemTab === 'categories' ? 'block' : 'hidden' ?>">
    <?php if (session('categoryNotEmpty')): ?>
        <p role="alert" class="mb-6 rounded-md border border-destructive/20 bg-destructive/10 p-4 text-sm text-destructive">
            <?= esc(sprintf('This category still has %d idea(s). To delete it, also tick "Also delete all ideas in this category".', (int) session('categoryNotEmpty'))) ?>
        </p>
    <?php endif; ?>
    <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
        
        <div class="space-y-8">
            <div class="bg-card text-card-foreground border shadow-sm rounded-lg p-6">
                <h3 class="text-lg font-semibold tracking-tight mb-4"><?= esc($lang['label_add_update_category'] ?? 'Add or Update Category') ?></h3>
                <form role="form" method="post" action="<?= base_url('adminaction/addcategory') ?>" class="space-y-4">
                    <?= csrf_field() ?>
                    <div class="space-y-2">
                        <label class="text-sm font-medium leading-none"><?= esc($lang['label_category_name'] ?? 'Category Name') ?></label>
                        <input type="text" name="name" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2" required>
                        <p class="text-[0.8rem] text-muted-foreground"><?= esc($lang['text_tip_category'] ?? 'Tip: Enter an existing category name to update its description.') ?></p>
                    </div>
                    <div class="space-y-2">
                        <label class="text-sm font-medium leading-none"><?= esc($lang['label_description'] ?? 'Description') ?></label>
                        <textarea name="description" rows="3" class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"></textarea>
                    </div>
                    <button name="add-category" type="submit" class="inline-flex items-center justify-center rounded-md text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 bg-primary text-primary-foreground hover:bg-primary/90 h-10 px-4 py-2">
                        <?= esc($lang['label_save_category'] ?? 'Save Category') ?>
                    </button>
                </form>
            </div>

            <div class="bg-destructive/5 border border-destructive/20 rounded-lg p-6">
                <h3 class="text-lg font-semibold tracking-tight mb-4 text-destructive flex items-center gap-2">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                    <?= esc($lang['label_delete_category'] ?? 'Delete Category') ?>
                </h3>
                <form id="delete-category-form" role="form" method="post" action="<?= base_url('adminaction/deletecategory') ?>" class="space-y-4">
                    <?= csrf_field() ?>
                    <div class="space-y-3">
                        <select name="catid" class="flex h-10 w-full rounded-md border border-destructive/50 bg-background px-3 py-2 text-sm ring-offset-background focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2">
                            <?php foreach ($categories as $cat): ?>
                            <option value="<?= (int) $cat->id ?>"><?= esc($cat->name) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div data-vue-component="CheckboxIsland" data-props="<?= esc(json_encode([
                            'id' => 'delete-ideas',
                            'name' => 'ideas',
                            'label' => $lang['label_also_delete_ideas'] ?? 'Also delete all ideas in this category',
                            'value' => '1',
                            'checked' => false
                        ]), 'attr') ?>"></div>
                    </div>
                </form>
                <div class="mt-4">
                    <div data-vue-component="ConfirmActionIsland" data-props="<?= esc(json_encode([
                        'triggerText' => $lang['label_delete_category'] ?? 'Delete Category',
                        'triggerClass' => 'inline-flex items-center justify-center rounded-md text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 bg-destructive text-destructive-foreground hover:bg-destructive/90 h-10 px-4 py-2',
                        'title' => $lang['label_delete_category'] ?? 'Delete Category',
                        'description' => $lang['text_confirm_delete_category'] ?? 'Are you sure you want to delete this category?',
                        'confirmText' => $lang['label_delete_category'] ?? 'Delete Category',
                        'existingFormId' => 'delete-category-form'
                    ]), 'attr') ?>"></div>
                </div>
            </div>
        </div>

        <div>
            <div class="bg-card text-card-foreground border shadow-sm rounded-lg p-6">
                <h3 class="text-lg font-semibold tracking-tight mb-4"><?= esc($lang['label_edit_categories'] ?? 'Edit Categories') ?></h3>
                <form role="form" name="update-form" method="post" action="<?= base_url('adminaction/updatecategories') ?>" class="space-y-4">
                    <?= csrf_field() ?>
                    <div class="space-y-4 max-h-[500px] overflow-y-auto pr-2">
                        <?php foreach ($categories as $cat): ?>
                        <div class="relative bg-muted/20 p-3 rounded-md border space-y-2">
                            <input type="text" name="category-<?= (int) $cat->id ?>" value="<?= esc($cat->name, 'attr') ?>" class="flex h-10 w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2">
                            <textarea name="description-<?= (int) $cat->id ?>" rows="2" class="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm ring-offset-background placeholder:text-muted-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2" placeholder="<?= esc($lang['label_description'] ?? 'Description') ?>"><?= esc($cat->description ?? '') ?></textarea>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <button name="update-names" type="submit" class="inline-flex w-full items-center justify-center rounded-md text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 border border-input bg-background hover:bg-accent hover:text-accent-foreground h-10 px-4 py-2">
                        <?= esc($lang['label_update_all_categories'] ?? 'Update All') ?>
                    </button>
                </form>
            </div>
        </div>

    </div>
</div>

<?= $this->include('admin/dashboard/appearance') ?>

<?= $this->endSection() ?>
