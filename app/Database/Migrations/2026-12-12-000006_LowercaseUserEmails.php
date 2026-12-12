<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Stores every account address in lower case, as the application now does.
 *
 * On case-sensitive databases (SQLite, PostgreSQL) two accounts may already
 * share an address in different letter case. Lowering them would break the
 * unique index, so such groups are skipped here and merged by
 * MergeCaseDuplicateAccounts.
 */
class LowercaseUserEmails extends Migration
{
    public function up()
    {
        $groups = [];
        foreach ($this->db->table('users')->select('id, email')->orderBy('id', 'ASC')->get()->getResult() as $user) {
            $groups[mb_strtolower(trim((string) $user->email))][] = $user;
        }

        foreach ($groups as $address => $users) {
            if (count($users) === 1 && $users[0]->email !== $address) {
                $this->db->table('users')->where('id', $users[0]->id)->update(['email' => $address]);
            }
        }
    }

    public function down()
    {
        // Lower-case addresses stay valid; the original letter case is not kept.
    }
}
