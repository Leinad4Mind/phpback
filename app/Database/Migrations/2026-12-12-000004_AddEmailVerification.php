<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Email confirmation: `users.email_verified_at` plus single-use confirmation
 * tokens (selector + SHA-256 of the validator, like remember-me tokens).
 *
 * Existing accounts start unconfirmed, except those already signed in with
 * Google, whose provider verified the address when they were linked.
 */
class AddEmailVerification extends Migration
{
    public function up()
    {
        // Column lists are cached per connection; earlier migrations in this run changed them.
        $this->db->resetDataCache();

        if (! $this->db->fieldExists('email_verified_at', 'users')) {
            $this->forge->addColumn('users', [
                'email_verified_at' => ['type' => 'DATETIME', 'null' => true],
            ]);
            // google_id comes from an earlier migration, so it is always there.
            $this->db->table('users')->where('google_id IS NOT NULL')
                ->update(['email_verified_at' => date('Y-m-d H:i:s')]);
        }

        if (! $this->db->tableExists('email_verifications')) {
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
            $this->forge->createTable('email_verifications');
        }
    }

    public function down()
    {
        $this->forge->dropTable('email_verifications', true);
        if ($this->db->fieldExists('email_verified_at', 'users')) {
            $this->forge->dropColumn('users', 'email_verified_at');
        }
    }
}
