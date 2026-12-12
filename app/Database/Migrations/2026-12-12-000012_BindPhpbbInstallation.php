<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class BindPhpbbInstallation extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true],
            'board_id' => ['type' => 'CHAR', 'constraint' => 32],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->createTable('phpbb_sso_board', true);
    }

    public function down()
    {
        $this->forge->dropTable('phpbb_sso_board', true);
    }
}
