<?php

namespace Tests\Unit;

use App\Database\Migrations\DeduplicateSettings;
use App\Database\Seeds\SettingsSeeder;
use App\Models\SettingModel;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

/**
 * @internal
 */
final class SettingsUniquenessTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $refresh   = true;
    protected $namespace = 'App';

    public function testDuplicateSettingsAreMergedKeepingTheValueInUse(): void
    {
        $migration = new DeduplicateSettings();
        $migration->down();

        $settings = $this->db->table('settings');
        $settings->insert(['name' => 'title', 'value' => 'Kept title']);
        $settings->insert(['name' => 'maxvotes', 'value' => '20']);
        $settings->insert(['name' => 'title', 'value' => 'Copy of the title']);
        $settings->insert(['name' => 'maxvotes', 'value' => '99']);
        $settings->insert(['name' => 'maxvotes', 'value' => '50']);
        $settings->insert(['name' => 'language', 'value' => 'english']);
        $this->assertSame('Kept title', model(SettingModel::class)->get('title'), 'the app reads the oldest row');

        $migration->up();

        $rows = $this->db->table('settings')->select('name, value')
            ->whereIn('name', ['language', 'maxvotes', 'title'])->orderBy('name')->get()->getResultArray();
        $this->assertSame([
            ['name' => 'language', 'value' => 'english'],
            ['name' => 'maxvotes', 'value' => '20'],
            ['name' => 'title', 'value' => 'Kept title'],
        ], $rows);

        $this->expectException(DatabaseException::class);
        $this->db->table('settings')->insert(['name' => 'title', 'value' => 'Another copy']);
    }

    public function testSeedingTwiceKeepsOneRowPerSetting(): void
    {
        $seeder = Database::seeder();
        $seeder->setSilent(true)->call(SettingsSeeder::class);
        $seeder->call(SettingsSeeder::class);

        $copies = $this->db->table('settings')->select('name')->groupBy('name')->having('COUNT(*) >', 1)->get()->getResultArray();
        $this->assertSame([], $copies);
        $this->assertGreaterThan(10, $this->db->table('settings')->countAllResults());
    }
}
