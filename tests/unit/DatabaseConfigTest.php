<?php

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Config\Database;

/**
 * @internal
 */
final class DatabaseConfigTest extends CIUnitTestCase
{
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
