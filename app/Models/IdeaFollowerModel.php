<?php

namespace App\Models;

use CodeIgniter\Model;

class IdeaFollowerModel extends Model
{
    protected $table = 'idea_followers';
    protected $allowedFields = ['idea_id', 'user_id'];

    public function isAvailable(): bool
    {
        return $this->db->tableExists($this->table);
    }

    public function isFollowing(int $ideaId, int $userId): bool
    {
        return $this->where('idea_id', $ideaId)->where('user_id', $userId)->countAllResults() > 0;
    }

    public function setFollowing(int $ideaId, int $userId, bool $following): bool
    {
        if ($following) {
            return $this->builder()->onConstraint(['idea_id', 'user_id'])
                ->updateFields(['user_id'])
                ->upsert(['idea_id' => $ideaId, 'user_id' => $userId]) !== false;
        }

        return $this->where('idea_id', $ideaId)->where('user_id', $userId)->delete();
    }

    /** @return list<string> */
    public function recipientEmails(int $ideaId, int $actorId): array
    {
        if (! $this->isAvailable()) {
            return [];
        }

        $followers = $this->builder()
            ->select('users.id, users.email, users.banned')
            ->join('users', 'users.id = idea_followers.user_id')
            ->where('idea_followers.idea_id', $ideaId)
            ->where('idea_followers.user_id !=', $actorId)
            ->get()->getResult();

        $emails = [];
        foreach ($followers as $follower) {
            if (UserModel::activeBanDays($follower) === null) {
                $emails[] = $follower->email;
            }
        }

        return $emails;
    }

    public function deleteForIdea(int $ideaId): void
    {
        if ($this->isAvailable()) {
            $this->where('idea_id', $ideaId)->delete();
        }
    }

    public function deleteForUser(int $userId): void
    {
        if ($this->isAvailable()) {
            $this->where('user_id', $userId)->delete();
        }
    }
}
