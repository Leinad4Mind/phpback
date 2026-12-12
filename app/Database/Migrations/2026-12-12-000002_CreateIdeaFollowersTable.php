<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateIdeaFollowersTable extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'      => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'idea_id' => ['type' => 'INT', 'unsigned' => true],
            'user_id' => ['type' => 'INT', 'unsigned' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['idea_id', 'user_id']);
        $this->forge->addKey('user_id');
        $this->forge->createTable('idea_followers', true);
    }

    public function down()
    {
        $this->forge->dropTable('idea_followers', true);
    }
}
