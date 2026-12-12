<?php

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
final class DatabaseConfigTest extends CIUnitTestCase
{
    public static function databaseBooleans(): array
    {
        return [
            'uppercase' => ['TRUE', 'FALSE'],
            'numeric'   => ['1', '0'],
        ];
    }

    #[DataProvider('databaseBooleans')]
    public function testDatabaseFlagsFromContainerEnvironmentAreBooleans(string $enabled, string $disabled): void
    {
        $settings = [
            'database_default_pConnect' => $enabled,
            'database_default_DBDebug'  => $disabled,
            'database_default_strictOn' => $disabled,
        ];
        $previous = [];

        try {
            foreach ($settings as $key => $value) {
                $previous[$key] = getenv($key);
                putenv("{$key}={$value}");
            }

            $config = new Database();
            $this->assertTrue($config->default['pConnect']);
            $this->assertFalse($config->default['DBDebug']);
            $this->assertFalse($config->default['strictOn']);
        } finally {
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : "{$key}={$value}");
            }
        }
    }

    public function testDatabaseConnectionUsesContainerEnvironment(): void
    {
        $previousHost   = getenv('database_default_hostname');
        $previousPrefix = getenv('database_default_DBPrefix');

        try {
            putenv('database_default_hostname=mariadb.internal');
            putenv('database_default_DBPrefix=voice_');

            $config = new Database();

            $this->assertSame('mariadb.internal', $config->default['hostname']);
            $this->assertSame('voice_', $config->default['DBPrefix']);
        } finally {
            $previousHost === false ? putenv('database_default_hostname') : putenv('database_default_hostname=' . $previousHost);
            $previousPrefix === false ? putenv('database_default_DBPrefix') : putenv('database_default_DBPrefix=' . $previousPrefix);
        }
    }
}
