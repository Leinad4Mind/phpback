<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * One vote row per user and idea. Before this index, concurrent requests could
 * insert duplicates: every extra row is removed and its credits are returned
 * to the user and taken off the idea's tally, keeping the oldest row.
 */
class AddUniqueVotePerUserAndIdea extends Migration
{
    private const KEY = 'votes_one_per_user_idea';

    public function up()
    {
        if ($this->hasKey()) {
            return;
        }

        $this->db->transException(true)->transStart();

        $duplicates = $this->db->table('votes')
            ->select('userid, ideaid, MIN(id) AS keep_id')
            ->groupBy(['userid', 'ideaid'])
            ->having('COUNT(*) >', 1)
            ->get()->getResult();

        foreach ($duplicates as $duplicate) {
            $extra = $this->db->table('votes')
                ->where('userid', $duplicate->userid)
                ->where('ideaid', $duplicate->ideaid)
                ->where('id !=', $duplicate->keep_id)
                ->get()->getResult();

            foreach ($extra as $vote) {
                $number = (int) $vote->number;
                $this->db->table('users')->where('id', $vote->userid)->set('votes', 'votes + ' . $number, false)->update();
                $this->db->table('ideas')->where('id', $vote->ideaid)->set('votes', 'votes - ' . $number, false)->update();
                $this->db->table('votes')->where('id', $vote->id)->delete();
            }
        }

        $this->db->transComplete();
        $this->db->transException(false);

        $this->forge->addUniqueKey(['userid', 'ideaid'], $this->db->DBPrefix . self::KEY);
        $this->forge->processIndexes('votes');
    }

    public function down()
    {
        if ($this->hasKey()) {
            $this->forge->dropKey('votes', self::KEY);
        }
    }

    private function hasKey(): bool
    {
        return array_key_exists($this->db->DBPrefix . self::KEY, $this->db->getIndexData('votes'));
    }
}
