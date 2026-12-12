<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class EnforceOneEmailTokenPerAccount extends Migration
{
    private const TABLES = ['email_verifications', 'password_resets'];

    public function up()
    {
        foreach (self::TABLES as $table) {
            $key = $this->db->DBPrefix . $table . '_one_per_user';
            if (isset($this->db->getIndexData($table)[$key])) {
                continue;
            }

            $duplicates = $this->db->table($table)->select('user_id, MAX(id) AS latest_id')
                ->groupBy('user_id')->having('COUNT(*) >', 1)->get()->getResult();
            foreach ($duplicates as $duplicate) {
                $this->db->table($table)->where('user_id', $duplicate->user_id)
                    ->where('id !=', $duplicate->latest_id)->delete();
            }

            $this->forge->addUniqueKey('user_id', $key);
            $this->forge->processIndexes($table);
        }
    }

    public function down()
    {
        foreach (self::TABLES as $table) {
            $this->forge->dropKey($table, $table . '_one_per_user');
        }
    }
}
