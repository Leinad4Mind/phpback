<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddPhpbbIdentityToUsers extends Migration
{
    public function up()
    {
        if (! $this->db->fieldExists('phpbb_user_id', 'users')) {
            $this->forge->addColumn('users', [
                'phpbb_user_id' => ['type' => 'BIGINT', 'unsigned' => true, 'null' => true],
            ]);
            $this->db->resetDataCache();
        }

        $key = $this->db->DBPrefix . 'users_phpbb_user_id';
        if (! array_key_exists($key, $this->db->getIndexData('users'))) {
            $this->forge->addUniqueKey('phpbb_user_id', $key);
            $this->forge->processIndexes('users');
        }
    }

    public function down()
    {
        $this->forge->dropKey('users', 'users_phpbb_user_id');
        $this->forge->dropColumn('users', 'phpbb_user_id');
    }
}
