<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Merges accounts whose addresses differ only in letter case — possible on
 * case-sensitive databases (SQLite, PostgreSQL), where Google sign-in could
 * create a second account for a mailbox that already had one.
 *
 * The oldest account of each group survives, with the lower-case address,
 * and receives everything of the newer ones, which are then deleted:
 *   - ideas, comments, flags, follows and activity move over;
 *   - votes move over; when both voted on the same idea the larger vote is
 *     kept and the smaller one leaves the idea's tally; the balance of
 *     remaining votes is the survivor's;
 *   - the Google link moves over when the survivor has none, the address
 *     counts as confirmed when either was, the higher admin level wins, and
 *     the survivor keeps its password (or takes one if it had none) and ban;
 *   - the newer accounts' sign-in and email tokens are dropped.
 */
class MergeCaseDuplicateAccounts extends Migration
{
    public function up()
    {
        $this->db->resetDataCache();

        $groups = [];
        foreach ($this->db->table('users')->orderBy('id', 'ASC')->get()->getResult() as $user) {
            $groups[mb_strtolower(trim((string) $user->email))][] = $user;
        }

        foreach ($groups as $address => $accounts) {
            if (count($accounts) < 2) {
                continue;
            }

            $survivor = array_shift($accounts);
            $this->db->transException(true)->transStart();
            foreach ($accounts as $duplicate) {
                $survivor = $this->merge($survivor, $duplicate);
            }
            $this->db->table('users')->where('id', $survivor->id)->update(['email' => $address]);
            $this->db->transComplete();
            $this->db->transException(false);

            log_message('notice', 'Merged accounts {merged} into #{id} ({address}), which shared that address in different letter case.', [
                'merged'  => implode(', ', array_map(static fn (object $user): string => '#' . $user->id, $accounts)),
                'id'      => $survivor->id,
                'address' => $address,
            ]);
        }
    }

    public function down()
    {
        // A merge cannot be undone.
    }

    /** Moves everything of $from onto $into, deletes $from, and returns $into as stored. */
    private function merge(object $into, object $from): object
    {
        $to   = (int) $into->id;
        $gone = (int) $from->id;

        $this->db->table('ideas')->where('authorid', $gone)->update(['authorid' => $to]);
        $this->db->table('comments')->where('userid', $gone)->update(['userid' => $to]);
        $this->db->table('logs')->where('toid', $gone)->update(['toid' => $to]);

        $this->moveVotes($to, $gone);
        $this->moveUnique('flags', 'userid', 'toflagid', $to, $gone);
        $this->moveUnique('idea_followers', 'user_id', 'idea_id', $to, $gone);

        foreach (['remember_tokens', 'email_verifications', 'password_resets'] as $table) {
            $this->db->table($table)->where('user_id', $gone)->delete();
        }

        $level    = max((int) $into->isadmin, (int) $from->isadmin);
        $googleId = $into->google_id ?? $from->google_id;
        $verified = array_filter([$into->email_verified_at, $from->email_verified_at]);

        // google_id is unique: free it before the survivor takes it.
        $this->db->table('users')->where('id', $gone)->delete();
        $this->db->table('users')->where('id', $to)->update([
            'google_id'         => $googleId,
            'email_verified_at' => $verified === [] ? null : min($verified),
            'isadmin'           => $level,
            'role_id'           => $level > 0 ? 1 : 2,
            'pass'              => (string) $into->pass !== '' ? $into->pass : $from->pass,
        ]);

        return $this->db->table('users')->where('id', $to)->get()->getRow();
    }

    /** Votes are unique per user and idea: on a clash keep the larger and take the smaller off the tally. */
    private function moveVotes(int $to, int $gone): void
    {
        foreach ($this->db->table('votes')->where('userid', $gone)->get()->getResult() as $vote) {
            $kept = $this->db->table('votes')->where('userid', $to)->where('ideaid', $vote->ideaid)->get()->getRow();
            if ($kept === null) {
                $this->db->table('votes')->where('id', $vote->id)->update(['userid' => $to]);

                continue;
            }

            $smaller = min((int) $kept->number, (int) $vote->number);
            $this->db->table('votes')->where('id', $kept->id)->update(['number' => max((int) $kept->number, (int) $vote->number)]);
            $this->db->table('votes')->where('id', $vote->id)->delete();
            $this->db->table('ideas')->where('id', $vote->ideaid)->set('votes', 'votes - ' . $smaller, false)->update();
        }
    }

    /** Moves rows that are unique per user and $key, dropping the ones the survivor already has. */
    private function moveUnique(string $table, string $userColumn, string $key, int $to, int $gone): void
    {
        $taken = array_column($this->db->table($table)->select($key)->where($userColumn, $to)->get()->getResultArray(), $key);
        if ($taken !== []) {
            $this->db->table($table)->where($userColumn, $gone)->whereIn($key, $taken)->delete();
        }
        $this->db->table($table)->where($userColumn, $gone)->update([$userColumn => $to]);
    }
}
