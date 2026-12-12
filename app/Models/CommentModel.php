<?php

namespace App\Models;

use CodeIgniter\Model;

class CommentModel extends Model
{
    protected $table         = 'comments';
    protected $primaryKey    = 'id';
    protected $returnType    = 'object';
    protected $useTimestamps = false;
    protected $allowedFields = ['content', 'ideaid', 'userid', 'date'];

    /**
     * @return list<object>
     */
    public function forIdea(int $ideaId): array
    {
        return $this->where('ideaid', $ideaId)->findAll();
    }

    public function add(int $ideaId, string $content, int $userId): int
    {
        $this->insert([
            'content' => $content,
            'ideaid'  => $ideaId,
            'userid'  => $userId,
            'date'    => date('d/m/y H:i'),
        ]);

        return $this->getInsertID();
    }

    /**
     * @return list<object>
     */
    public function forUser(int $userId, int $limit): array
    {
        return $this->where('userid', $userId)->orderBy('id', 'DESC')->findAll($limit);
    }

    public function countForIdea(int $ideaId): int
    {
        return $this->where('ideaid', $ideaId)->countAllResults();
    }

    /**
     * An idea's comments with their author's name as `user`, in one query.
     *
     * @return list<object>
     */
    public function forIdeaWithAuthors(int $ideaId): array
    {
        return $this->select('comments.*, users.name AS user')
            ->join('users', 'users.id = comments.userid', 'left')
            ->where('comments.ideaid', $ideaId)
            ->orderBy('comments.id', 'ASC')
            ->findAll();
    }

    /**
     * Everyone who commented on an idea (id, email, banned), once each.
     *
     * @return list<object>
     */
    public function participants(int $ideaId): array
    {
        return $this->db->table('users')
            ->distinct()
            ->select('users.id, users.email, users.banned')
            ->join('comments', 'comments.userid = users.id')
            ->where('comments.ideaid', $ideaId)
            ->get()->getResult();
    }
}
