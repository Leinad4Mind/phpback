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
        $previousHost   = getenv('DB_HOST');
        $previousDriver = getenv('DB_DRIVER');

        try {
            putenv('DB_HOST=mariadb.internal');
            putenv('DB_DRIVER=mysqli');

            $config = new Database();

            $this->assertSame('mariadb.internal', $config->default['hostname']);
            $this->assertSame('MySQLi', $config->default['DBDriver']);
        } finally {
            $previousHost === false ? putenv('DB_HOST') : putenv('DB_HOST=' . $previousHost);
            $previousDriver === false ? putenv('DB_DRIVER') : putenv('DB_DRIVER=' . $previousDriver);
        }
    }
}
