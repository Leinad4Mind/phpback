<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateAppearanceAssetsTable extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'kind' => ['type' => 'VARCHAR', 'constraint' => 16],
            'mime' => ['type' => 'VARCHAR', 'constraint' => 32],
            'content' => ['type' => $this->db->DBDriver === 'MySQLi' ? 'MEDIUMTEXT' : 'TEXT'],
        ]);
        $this->forge->addKey('kind', true);
        $this->forge->createTable('appearance_assets', true);
    }

    public function down()
    {
        $this->forge->dropTable('appearance_assets', true);
    }
}
