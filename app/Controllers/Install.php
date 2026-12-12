<?php

namespace App\Controllers;

use App\Models\SettingModel;
use App\Models\UserModel;
use Config\Database;
use Throwable;

/**
 * Web installer / upgrader.
 *
 * Detects the current state and acts accordingly:
 *   - noconfig : the database is not reachable -> collect credentials (.env)
 *   - install  : reachable but empty          -> run migrations, seed, create admin
 *   - upgrade  : an existing (e.g. 1.3.1) DB  -> run pending migrations only
 *   - done     : installed and up to date     -> links to the site / admin
 *
 * The core-table migrations are idempotent (tableExists/fieldExists guards),
 * so upgrading a legacy 1.3.1 database only adds what is missing and never
 * touches existing data.
 */
class Install extends BaseController
{
    /**
     * Written once the site has an administrator. While it exists the
     * installer never offers to configure or install from scratch, even when
     * the database is down or empty; deleting it allows a reinstall.
     */
    public const LOCK_FILE = WRITEPATH . 'installed.lock';
    private const BOOTSTRAP_LOCK = WRITEPATH . 'installer-bootstrap.lock';

    public static function isLocked(): bool
    {
        return is_file(self::LOCK_FILE);
    }

    public static function lock(): void
    {
        if (! self::isLocked()) {
            @file_put_contents(self::LOCK_FILE, date('c') . "\n", LOCK_EX);
        }
    }

    public function index()
    {
        $state = $this->detectState();
        if ($this->needsSetupToken($state) && $this->setupToken() === '') {
            $state['state'] = 'setup-required';
        }
        $state['signedInAdmin'] = $state['state'] === 'upgrade' && $this->signedInSystemAdmin() !== null;

        return view('install/index', $state + ['message' => session('message'), 'error' => session('error')]);
    }

    public function run()
    {
        $action = (string) $this->request->getPost('action');
        $state  = $this->detectState();

        if (! $this->needsSetupToken($state)) {
            return $this->applyRequest($action, $state);
        }

        $token = $this->setupToken();
        $submitted = $this->request->getPost('setup_token');
        if ($token === '' || ! is_string($submitted) || ! hash_equals($token, $submitted)) {
            return redirect()->to('install')->with('error', 'A valid setup token is required.');
        }

        $lock = @fopen(self::BOOTSTRAP_LOCK, 'c');
        if ($lock === false) {
            return redirect()->to('install')->with('error', 'Could not lock the installer. Check the writable directory.');
        }
        try {
            if (! flock($lock, LOCK_EX)) {
                return redirect()->to('install')->with('error', 'Could not lock the installer.');
            }
            // A setup request that waited for another must not reuse its old state.
            $state = $this->detectState();
            if (! $this->needsSetupToken($state)) {
                return redirect()->to('install');
            }

            return $this->applyRequest($action, $state);
        } finally {
            fclose($lock);
        }
    }

    private function needsSetupToken(array $state): bool
    {
        return in_array($state['state'], ['noconfig', 'install'], true);
    }

    private function setupToken(): string
    {
        $token = env('PHPBACK_SETUP_TOKEN', '');

        return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) === 1 ? $token : '';
    }

    private function applyRequest(string $action, array $state)
    {
        if ($action === 'saveconfig') {
            // Once an administrator exists, only the server owner may change the
            // database connection (by editing .env directly).
            if (! in_array($state['state'], ['noconfig', 'install'], true)) {
                return redirect()->to('install')->with('error', 'The database configuration can no longer be changed from the installer.');
            }
            if (! $this->writeEnvDatabase()) {
                return redirect()->to('install')->with('error', 'Invalid database configuration: values cannot contain line breaks or control characters.');
            }

            return redirect()->to('install')->with('message', 'DB configuration saved. Verifying connection…');
        }

        if ($state['state'] === 'locked') {
            return redirect()->to('install');
        }
        if ($state['state'] === 'noconfig') {
            return redirect()->to('install')->with('error', 'Cannot connect to the database. Check your configuration.');
        }
        if ($state['state'] === 'done') {
            return redirect()->to('install')->with('message', 'Already installed and up to date.');
        }
        // An existing installation is upgraded only by one of its level-3 administrators.
        if ($state['state'] === 'upgrade' && ! $this->upgradeAuthorized()) {
            return redirect()->to('install')->with('error', 'Sign in with the email and password of a system administrator to apply the upgrade.');
        }

        // Apply all pending migrations (creates core tables on a fresh DB,
        // adds only the missing pieces when upgrading from 1.3.1).
        try {
            service('migrations')->latest();
        } catch (Throwable $e) {
            log_message('error', 'Installer: migration failed: {message}', ['message' => $e->getMessage()]);

            return redirect()->to('install')->with('error', 'The database upgrade failed. The details are in the error log (writable/logs).');
        }

        // Idempotent seed of default settings + roles/permissions.
        $seeder = Database::seeder();
        $seeder->call('SettingsSeeder');
        $seeder->call('RolesPermissionsSeeder');

        // Fresh install: create the first administrator.
        if ($action === 'install' && $state['state'] === 'install') {
            $users = model(UserModel::class);
            if ($users->getAdmins() === []) {
                $name  = trim((string) $this->request->getPost('admin_name'));
                $email = trim((string) $this->request->getPost('admin_email'));
                $pass  = (string) $this->request->getPost('admin_password');

                if ($name === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($pass) < 6) {
                    return redirect()->to('install')->with('error', 'Provide a valid admin name, email and a password of at least 6 characters.');
                }

                $votes = (int) (model(SettingModel::class)->get('maxvotes') ?: 10);
                // The person installing the site owns the administrator address.
                $adminId = $users->createUser($name, $email, $pass, $votes, 3, 1);
                if ($adminId !== false) {
                    $users->markEmailVerified((int) $adminId);
                }
            }

            $title = trim((string) $this->request->getPost('site_title'));
            if ($title !== '') {
                $settings = model(SettingModel::class);
                $row      = $settings->where('name', 'title')->first();
                if ($row !== null) {
                    $settings->updateValue((int) $row->id, $title);
                }
            }
        }

        if (model(UserModel::class)->getAdmins() !== []) {
            self::lock();
        }

        return redirect()->to('install')->with('message', 'Success! PHPBack is installed and up to date.');
    }

    /**
     * @return array<string, mixed>
     */
    private function detectState(): array
    {
        try {
            $db = Database::connect();
            $db->initialize();
            $db->query('SELECT 1');
        } catch (Throwable $e) {
            if (self::isLocked()) {
                log_message('error', 'Installer: the database is unreachable: {message}', ['message' => $e->getMessage()]);

                return ['state' => 'locked', 'pending' => 0];
            }

            return ['state' => 'noconfig', 'pending' => 0];
        }

        $hasUsers = $db->tableExists('users');
        $pending  = $this->pendingMigrations($db);
        $hasAdmin = $hasUsers && model(UserModel::class)->getAdmins() !== [];

        if ($hasAdmin) {
            self::lock();
        } elseif (self::isLocked()) {
            // Installed before, yet no administrator here: the wrong or an emptied database.
            return ['state' => 'locked', 'pending' => 0];
        }

        // No tables yet, or tables exist but no administrator (e.g. someone ran
        // `spark migrate` by hand): treat as a fresh install so the admin can be
        // created and any remaining migrations applied.
        if (! $hasUsers || ! $hasAdmin) {
            return ['state' => 'install', 'pending' => $pending, 'hasAdmin' => $hasAdmin];
        }

        if ($pending > 0) {
            return ['state' => 'upgrade', 'pending' => $pending, 'hasAdmin' => $hasAdmin];
        }

        return ['state' => 'done', 'pending' => 0, 'hasAdmin' => $hasAdmin];
    }

    private function pendingMigrations($db): int
    {
        try {
            $all  = count(service('migrations')->findMigrations());
            $done = $db->tableExists('migrations') ? $db->table('migrations')->countAllResults() : 0;

            return max(0, $all - $done);
        } catch (Throwable $e) {
            return 1;
        }
    }

    /**
     * A level-3 administrator, either already signed in or identified by the
     * credentials sent with the upgrade form.
     */
    private function upgradeAuthorized(): bool
    {
        if ($this->signedInSystemAdmin() !== null) {
            return true;
        }
        if (! service('throttler')->check(md5('installupgrade_' . $this->request->getIPAddress()), 8, MINUTE)) {
            return false;
        }

        $user = model(UserModel::class)->attemptLogin(
            trim((string) $this->request->getPost('admin_email')),
            (string) $this->request->getPost('admin_password')
        );

        return $user !== null && (int) $user->isadmin >= 3 && UserModel::activeBanDays($user) === null;
    }

    /** The signed-in user, when the database still lists them as an active level-3 administrator. */
    private function signedInSystemAdmin(): ?object
    {
        $userId = current_user_id();
        $user   = $userId !== null ? model(UserModel::class)->findUser($userId) : null;

        return $user !== null && phpback_session_current($user) && (int) $user->isadmin >= 3
            && UserModel::activeBanDays($user) === null ? $user : null;
    }

    /**
     * Writes the database.default.* keys into the project .env file.
     * Returns false, writing nothing, when a value could break out of its line.
     */
    private function writeEnvDatabase(): bool
    {
        $values = [
            'database.default.DBDriver' => (string) $this->request->getPost('db_driver') ?: 'MySQLi',
            'database.default.hostname' => (string) $this->request->getPost('db_host') ?: 'localhost',
            'database.default.port'     => (string) ($this->request->getPost('db_port') ?: '3306'),
            'database.default.database' => (string) $this->request->getPost('db_name'),
            'database.default.username' => (string) $this->request->getPost('db_user'),
            'database.default.password' => (string) $this->request->getPost('db_pass'),
            // Table prefix — existing PHPBack installs use `voice_`.
            'database.default.DBPrefix' => (string) $this->request->getPost('db_prefix'),
        ];

        foreach ($values as $value) {
            if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                return false;
            }
        }
        if (! in_array($values['database.default.DBDriver'], ['MySQLi', 'Postgre', 'SQLite3'], true)
            || ! ctype_digit($values['database.default.port'])
            || preg_match('/^\w*$/', $values['database.default.DBPrefix']) !== 1) {
            return false;
        }

        $envPath = ROOTPATH . '.env';
        $lines   = is_file($envPath) ? file($envPath, FILE_IGNORE_NEW_LINES) : [];

        foreach ($values as $key => $value) {
            $line  = $key . ' = ' . $this->envQuote($value);
            $found = false;
            foreach ($lines as $i => $existing) {
                if (preg_match('/^\s*#?\s*' . preg_quote($key, '/') . '\s*=/', $existing)) {
                    $lines[$i] = $line;
                    $found     = true;
                    break;
                }
            }
            if (! $found) {
                $lines[] = $line;
            }
        }

        return file_put_contents($envPath, implode("\n", $lines) . "\n", LOCK_EX) !== false;
    }

    /** Single-quotes a value the way CodeIgniter's DotEnv reads it back. */
    private function envQuote(string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }
}
