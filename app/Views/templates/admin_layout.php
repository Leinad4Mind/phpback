<?php
$adminLabel = $lang['label_admin_panel'] ?? 'Admin Panel';
$adminLinks = [
    'dashboard' => ['admin/dashboard', $lang['label_dashboard'] ?? 'Dashboard'],
    'ideas'     => ['admin/ideas', $lang['label_ideas_comments'] ?? 'Ideas and Comments'],
];
if (is_admin(2)) {
    $adminLinks['users'] = ['admin/users', $lang['label_users_management'] ?? 'Users Management'];
}
if (is_admin(3)) {
    $adminLinks['system'] = ['admin/system', $lang['label_system_settings'] ?? 'System Settings'];
}
$navData = ['adminLinks' => $adminLinks, 'active' => $active];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <title>Admin Panel - <?= esc($title) ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="x-ua-compatible" content="ie=edge">
    <link rel="icon" type="image/x-icon" href="<?= base_url('favicon.ico') ?>" sizes="16x16">
    <script>
        // Apply the theme before any CSS/JS loads to avoid a flash of the wrong theme.
        (function () {
            try {
                var theme = localStorage.getItem('theme');
                if (theme === 'dark' || (theme !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
                    document.documentElement.classList.add('dark');
                }
            } catch (e) { }
        })();
    </script>
    <?= vite_tags() ?>
    <?php if ($active !== 'system' && ! empty($customCssUrl)): ?>
        <link rel="stylesheet" href="<?= esc($customCssUrl, 'attr') ?>">
    <?php endif; ?>
</head>

<body class="bg-muted min-h-screen flex flex-col font-sans antialiased dark:bg-background">

    <!-- Admin Navigation -->
    <header class="bg-slate-900 text-slate-50 sticky top-0 z-30">
        <div class="container relative mx-auto px-4">
            <div class="flex h-16 items-center justify-between gap-2">
                <!-- Logo & Nav -->
                <div class="flex min-w-0 items-center gap-8">
                    <a href="<?= base_url('admin/dashboard') ?>" class="flex min-w-0 items-center gap-3 hover:opacity-90">
                        <img src="<?= esc($customLogoUrl ?? base_url('img/phpback.svg'), 'attr') ?>"
                            alt="<?= esc(isset($customLogoUrl) ? $title : 'PHPBack', 'attr') ?>"
                            class="h-auto max-h-8 w-full max-w-36 object-contain sm:h-8 sm:w-auto sm:max-w-48 sm:shrink-0">
                        <span class="hidden truncate font-bold tracking-tight sm:inline"><?= esc($adminLabel) ?></span>
                    </a>

                    <nav aria-label="<?= esc($adminLabel, 'attr') ?>" class="hidden shrink-0 items-center gap-1 xl:flex">
                        <?= view('templates/admin_nav_links', $navData, ['saveData' => false]) ?>
                    </nav>
                </div>

                <!-- Right side -->
                <div class="flex shrink-0 items-center gap-1 sm:gap-4">
                    <div data-vue-component="ThemeToggle" data-props="<?= esc(json_encode([
                        'buttonClass' => 'text-slate-300 hover:text-white hover:bg-slate-800',
                    ]), 'attr') ?>"></div>

                    <div data-vue-component="UserDropdownIsland" data-props="<?= esc(json_encode([
                        'username' => current_username(),
                        'profileUrl' => base_url('profile/' . current_user_id() . '/' . url_title((string) current_username(), '-', true)),
                        'isAdmin' => true,
                        'adminUrl' => base_url(),
                        'logoutUrl' => base_url('action/logout'),
                        'csrfTokenName' => csrf_token(),
                        'csrfHash' => csrf_hash(),
                        'buttonClass' => 'max-w-24 text-slate-300 hover:bg-slate-800 hover:text-white sm:max-w-56 [&>span]:truncate [&>svg]:shrink-0',
                        'labels' => [
                            'logged_as' => $lang['label_signed_in_as'] ?? 'Signed in as',
                            'view_profile' => $lang['label_view_profile'] ?? 'View Profile',
                            'admin_panel' => $lang['label_view_site'] ?? 'View Site',
                            'logout' => $lang['label_log_out'] ?? 'Log out',
                        ]
                    ]), 'attr') ?>"></div>

                    <details class="group xl:hidden">
                        <summary class="flex size-10 cursor-pointer list-none items-center justify-center rounded-md text-slate-300 hover:bg-slate-800 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white [&::-webkit-details-marker]:hidden">
                            <span class="sr-only"><?= esc($adminLabel) ?></span>
                            <svg class="size-5 group-open:hidden" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24">
                                <path d="M4 6h16M4 12h16M4 18h16"/>
                            </svg>
                            <svg class="hidden size-5 group-open:block" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24">
                                <path d="m6 6 12 12M18 6 6 18"/>
                            </svg>
                        </summary>
                        <nav aria-label="<?= esc($adminLabel, 'attr') ?>" class="absolute inset-x-0 top-full flex flex-col gap-1 border-t border-slate-800 bg-slate-900 p-2 shadow-lg">
                            <?= view('templates/admin_nav_links', $navData, ['saveData' => false]) ?>
                        </nav>
                    </details>
                </div>
            </div>
        </div>
    </header>

    <!-- Main Content -->
    <main class="container mx-auto px-4 py-8 flex-1">
        <div class="bg-card text-card-foreground rounded-xl shadow-sm border p-6 min-h-[500px]">
            <?= $this->renderSection('content') ?>
        </div>
    </main>

    <!-- Footer -->
    <footer class="mt-auto py-6 text-center text-sm text-muted-foreground">
        &copy; 2014-<?= date('Y') ?> - Powered by <a href="https://github.com/Leinad4Mind/phpback" target="_blank" rel="noopener"
            class="font-medium hover:underline">PHPBack</a>
    </footer>

</body>

</html>
