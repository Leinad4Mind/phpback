<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * One row per setting.
 *
 * The settings table had no unique key, so a setting inserted by two runs of
 * the seeder at the same time, or carried over from an older installation,
 * could exist twice and show up twice in the administration. The duplicate
 * rows are removed, keeping the one the application reads (the lowest id),
 * and a unique index stops them from coming back.
 */
class DeduplicateSettings extends Migration
{
    private const KEY = 'settings_name_unique';

    public function up()
    {
        $this->db->resetDataCache();

        if ($this->hasKey()) {
            return;
        }

        // Installations from 1.3.x use TINYTEXT, which MySQL cannot index as
        // unique; VARCHAR(255) holds the same 255 bytes.
        if ($this->db->DBDriver === 'MySQLi') {
            $this->forge->modifyColumn('settings', [
                'name' => ['name' => 'name', 'type' => 'VARCHAR', 'constraint' => 255, 'null' => false],
            ]);
        }

        $duplicates = $this->db->table('settings')
            ->select('name, MIN(id) AS keep_id, COUNT(*) AS copies')
            ->groupBy('name')
            ->having('COUNT(*) >', 1)
            ->get()->getResult();

        foreach ($duplicates as $duplicate) {
            $this->db->table('settings')
                ->where('name', $duplicate->name)
                ->where('id !=', $duplicate->keep_id)
                ->delete();
            log_message('notice', 'Removed {count} duplicate rows of the setting {name}.', [
                'count' => (int) $duplicate->copies - 1,
                'name'  => $duplicate->name,
            ]);
        }

        $this->forge->addUniqueKey('name', $this->db->DBPrefix . self::KEY);
        $this->forge->processIndexes('settings');
    }

    public function down()
    {
        if ($this->hasKey()) {
            $this->forge->dropKey('settings', self::KEY);
        }
    }

    private function hasKey(): bool
    {
        return array_key_exists($this->db->DBPrefix . self::KEY, $this->db->getIndexData('settings'));
    }
}
