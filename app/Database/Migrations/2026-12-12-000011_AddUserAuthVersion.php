<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class AddUserAuthVersion extends Migration
{
    public function up()
    {
        if (! $this->db->fieldExists('auth_version', 'users')) {
            $this->forge->addColumn('users', ['auth_version' => ['type' => 'CHAR', 'constraint' => 32, 'null' => true]]);
            $this->db->resetDataCache();
        }
    }

    public function down()
    {
        $this->forge->dropColumn('users', 'auth_version');
    }
}
