<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Single-use links to choose a new password (same token scheme as email confirmation). */
class CreatePasswordResetsTable extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('password_resets')) {
            return;
        }

        $this->forge->addField([
            'id'               => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'user_id'          => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
            'selector'         => ['type' => 'VARCHAR', 'constraint' => 32],
            'hashed_validator' => ['type' => 'VARCHAR', 'constraint' => 64],
            'expires'          => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('selector');
        $this->forge->addKey('user_id');
        $this->forge->createTable('password_resets');
    }

    public function down()
    {
        $this->forge->dropTable('password_resets', true);
    }
}
