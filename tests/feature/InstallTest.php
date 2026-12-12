<?php

namespace Tests\Feature;

use App\Controllers\Install;
use App\Models\SettingModel;
use App\Models\UserModel;
use CodeIgniter\Config\DotEnv;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * @internal
 */
final class InstallTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $refresh   = true;
    protected $namespace = 'App';

    /** The project's own installer lock, put back after each test. */
    private ?string $savedLock = null;
    private ?string $savedToken = null;
    private const TOKEN = '400e0fd5400e0fd5400e0fd5400e0fd5400e0fd5400e0fd5400e0fd5400e0fd5';

    protected function setUp(): void
    {
        $this->savedLock = is_file(Install::LOCK_FILE) ? file_get_contents(Install::LOCK_FILE) : null;
        @unlink(Install::LOCK_FILE);
        parent::setUp();
        $this->savedToken = $_ENV['PHPBACK_SETUP_TOKEN'] ?? null;
        $_ENV['PHPBACK_SETUP_TOKEN'] = self::TOKEN;
    }

    protected function tearDown(): void
    {
        if ($this->savedToken === null) {
            unset($_ENV['PHPBACK_SETUP_TOKEN']);
        } else {
            $_ENV['PHPBACK_SETUP_TOKEN'] = $this->savedToken;
        }
        parent::tearDown();
        @unlink(Install::LOCK_FILE);
        if ($this->savedLock !== null) {
            file_put_contents(Install::LOCK_FILE, $this->savedLock);
        }
    }

    public function testInstallerPageLoads(): void
    {
        $this->get('install')->assertOK();
    }

    public function testFreshInstallCreatesAdminAndSettings(): void
    {
        $result = $this->post('install/run', [
            'action'         => 'install',
            'setup_token'    => self::TOKEN,
            'site_title'     => 'My Feedback',
            'admin_name'     => 'Boss',
            'admin_email'    => 'boss@example.com',
            'admin_password' => 'secret123',
        ]);

        $result->assertRedirect();

        $admins = model(UserModel::class)->getAdmins();
        $this->assertNotEmpty($admins);
        $this->assertSame('boss@example.com', $admins[0]->email);
        $this->assertSame(3, (int) $admins[0]->isadmin);
        $this->assertTrue(UserModel::isEmailVerified($admins[0]), 'the installing admin owns the address');
        $this->assertNotNull($admins[0]->email_verified_at);

        // Seeded settings + applied title
        $this->assertSame('My Feedback', model(SettingModel::class)->get('title'));
        $this->assertNotFalse(model(SettingModel::class)->get('maxvotes'));
    }

    public function testInstallingLocksTheInstaller(): void
    {
        $this->assertFileDoesNotExist(Install::LOCK_FILE);
        $this->post('install/run', [
            'action' => 'install', 'setup_token' => self::TOKEN, 'site_title' => 'Site', 'admin_name' => 'Boss',
            'admin_email' => 'boss@example.com', 'admin_password' => 'secret123',
        ]);
        $this->assertFileExists(Install::LOCK_FILE);
    }

    public function testLockedInstallerNeverReconfiguresOrReinstalls(): void
    {
        Install::lock();

        // An installed site whose database is empty (or not the right one).
        $this->get('install')->assertSee('PHPBack is already installed here');
        $this->assertEnvUnchanged(function (): void {
            $this->post('install/run', $this->dbConfig())->assertSessionHas('error');
        });
        $this->post('install/run', [
            'action' => 'install', 'admin_name' => 'Intruder', 'admin_email' => 'intruder@example.com', 'admin_password' => 'secret123',
        ]);
        $this->assertSame([], model(UserModel::class)->getAdmins());
    }

    public function testFreshSetupRequiresTheServerToken(): void
    {
        $_ENV['PHPBACK_SETUP_TOKEN'] = '';
        $page = $this->get('install');
        $page->assertSee('PHPBACK_SETUP_TOKEN');
        $this->assertStringNotContainsString('name="setup_token"', $page->getBody());

        $install = [
            'action' => 'install', 'site_title' => 'Private setup', 'admin_name' => 'Boss',
            'admin_email' => 'boss@example.com', 'admin_password' => 'secret123',
        ];
        $this->post('install/run', $install + ['setup_token' => self::TOKEN])->assertSessionHas('error');
        $_ENV['PHPBACK_SETUP_TOKEN'] = self::TOKEN;
        $this->post('install/run', $install + ['setup_token' => 'wrong'])->assertSessionHas('error');
        $this->assertEnvUnchanged(function (): void {
            $this->post('install/run', $this->dbConfig(['setup_token' => 'wrong']))->assertSessionHas('error');
        });
        $this->assertSame([], model(UserModel::class)->getAdmins());
    }

    public function testLockedInstallerHidesDatabaseErrorsWhileTheDatabaseIsDown(): void
    {
        Install::lock();

        $down = \Config\Database::connect([
            'DSN' => '', 'hostname' => '', 'username' => '', 'password' => '', 'DBDriver' => 'SQLite3',
            'database' => '/nonexistent-dir/phpback-down.db', 'DBPrefix' => '', 'DBDebug' => true,
        ], false);
        $instances = new \ReflectionProperty(\CodeIgniter\Database\Config::class, 'instances');
        $saved     = $instances->getValue();
        $instances->setValue(null, ['tests' => $down] + $saved);

        try {
            $reachable = true;
            try {
                \Config\Database::connect()->initialize();
            } catch (\Throwable) {
                $reachable = false;
            }
            $this->assertFalse($reachable, 'the installer must see an unreachable database');

            $page = $this->withSession([])->get('install');
            $this->assertEnvUnchanged(function (): void {
                $this->withSession([])->post('install/run', $this->dbConfig())->assertSessionHas('error');
            });
        } finally {
            $instances->setValue(null, $saved);
        }

        $page->assertSee('PHPBack is already installed here, but its database is unavailable');
        $page->assertDontSee('Enter your database connection details');
        $this->assertStringNotContainsString('phpback-down.db', $page->getBody());
    }

    public function testInstalledSiteRefusesDatabaseConfigChanges(): void
    {
        model(UserModel::class)->createUser('Boss', 'boss@example.com', 'secret123', 10, 3);

        $this->assertEnvUnchanged(function (): void {
            $this->post('install/run', $this->dbConfig(['db_host' => 'attacker.example']))
                ->assertSessionHas('error');
        });
    }

    public function testDatabaseConfigRejectsLineBreaks(): void
    {
        $this->assertEnvUnchanged(function (): void {
            $this->post('install/run', $this->dbConfig(['db_pass' => "x\nCI_ENVIRONMENT = development"]))
                ->assertSessionHas('error');
        });
    }

    public function testEnvQuoteRoundTripsThroughDotEnv(): void
    {
        $value = "it's C:\\data\\phpback.db\\";
        $quote = new \ReflectionMethod(Install::class, 'envQuote');
        $dir   = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phpback-env-' . bin2hex(random_bytes(4));
        mkdir($dir);

        try {
            file_put_contents($dir . '/.env', 'PHPBACK_TEST_VALUE = ' . $quote->invoke(new Install(), $value) . "\n");
            $parsed = (new DotEnv($dir))->parse();
        } finally {
            @unlink($dir . '/.env');
            @rmdir($dir);
        }

        $this->assertSame($value, $parsed['PHPBACK_TEST_VALUE'] ?? null);
    }

    public function testUpgradeRequiresSystemAdministrator(): void
    {
        $users = model(UserModel::class);
        $users->createUser('Boss', 'boss@example.com', 'secret123', 10, 3);
        $users->createUser('Mod', 'mod@example.com', 'secret123', 10, 2);
        $migrations = $this->db->table('migrations');
        $last       = $migrations->orderBy('id', 'DESC')->get(1)->getRow();
        $this->db->table('migrations')->where('id', $last->id)->delete();
        $applied = fn (): int => $this->db->table('migrations')->where('class', $last->class)->countAllResults();

        $this->post('install/run', ['action' => 'upgrade'])->assertSessionHas('error');
        $this->post('install/run', ['action' => 'upgrade', 'admin_email' => 'mod@example.com', 'admin_password' => 'secret123'])
            ->assertSessionHas('error');
        $this->assertSame(0, $applied());

        $this->post('install/run', ['action' => 'upgrade', 'admin_email' => 'boss@example.com', 'admin_password' => 'secret123'])
            ->assertSessionMissing('error');
        $this->assertSame(1, $applied());
    }

    /** @return array<string, string> */
    private function dbConfig(array $overrides = []): array
    {
        return $overrides + [
            'action'    => 'saveconfig',
            'setup_token' => self::TOKEN,
            'db_driver' => 'MySQLi',
            'db_host'   => 'localhost',
            'db_port'   => '3306',
            'db_name'   => 'phpback',
            'db_user'   => 'phpback',
            'db_pass'   => 'secret',
            'db_prefix' => '',
        ];
    }

    /** Runs a request that must not touch the project's .env, restoring it if it does. */
    private function assertEnvUnchanged(callable $request): void
    {
        $path   = ROOTPATH . '.env';
        $before = is_file($path) ? file_get_contents($path) : null;

        try {
            $request();
        } finally {
            $after = is_file($path) ? file_get_contents($path) : null;
            if ($after !== $before) {
                $before === null ? unlink($path) : file_put_contents($path, $before);
            }
        }

        $this->assertSame($before, $after, 'The installer rewrote .env');
    }
}
