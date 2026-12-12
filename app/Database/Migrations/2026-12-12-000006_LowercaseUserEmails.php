<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Stores every account address in lower case, as the application now does.
 *
 * On case-sensitive databases (SQLite, PostgreSQL) two accounts may already
 * share an address in different letter case. Lowering them would break the
 * unique index and merging accounts is not something to do silently, so
 * such groups are left as they are, logged, and listed to administrators on
 * the users page.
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
            if (count($users) > 1) {
                log_message('warning', 'Accounts {ids} share the address {address} in different letter case; resolve them from the admin users page.', [
                    'ids'     => implode(', ', array_map(static fn (object $user): string => '#' . $user->id, $users)),
                    'address' => $address,
                ]);

                continue;
            }

            if ($users[0]->email !== $address) {
                $this->db->table('users')->where('id', $users[0]->id)->update(['email' => $address]);
            }
        }
    }

    public function down()
    {
        // Lower-case addresses stay valid; the original letter case is not kept.
    }
}
