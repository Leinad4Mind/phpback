<?php

namespace App\Models;

use CodeIgniter\Model;

class PhpbbBoardModel extends Model
{
    protected $table = 'phpbb_sso_board';
    protected $useAutoIncrement = false;
    protected $allowedFields = ['board_id'];

    public function isAvailable(): bool
    {
        return $this->db->tableExists($this->table);
    }

    public function accepts(string $boardId, string $expectedBoardId): bool
    {
        if ($expectedBoardId !== '' && ! hash_equals($expectedBoardId, $boardId)) {
            return false;
        }
        $binding = $this->find(1);
        if ($binding !== null) {
            return hash_equals($binding['board_id'], $boardId);
        }

        // A deployment with earlier links must identify its original forum
        // explicitly before accepting any numeric user IDs from it.
        if ($expectedBoardId === '' && model(UserModel::class)->where('phpbb_user_id IS NOT NULL')->first() !== null) {
            return false;
        }

        $this->builder()->ignore(true)->insert(['id' => 1, 'board_id' => $boardId]);

        return $this->matches($boardId);
    }

    public function matches(string $boardId): bool
    {
        $binding = $this->find(1);

        return $binding !== null && hash_equals($binding['board_id'], $boardId);
    }
}
