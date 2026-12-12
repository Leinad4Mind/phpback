<?php

namespace App\Models;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Model;
use Throwable;

class VoteModel extends Model
{
    /** Ideas accept votes once approved and until they are completed or declined. */
    public const VOTABLE_STATUSES = ['considered', 'planned', 'started'];

    protected $table         = 'votes';
    protected $primaryKey    = 'id';
    protected $returnType    = 'object';
    protected $useTimestamps = false;
    protected $allowedFields = ['ideaid', 'userid', 'number'];

    public function forUserAndIdea(int $userId, int $ideaId): ?object
    {
        return $this->where('userid', $userId)->where('ideaid', $ideaId)->first();
    }

    /**
     * @return list<object>
     */
    public function forIdea(int $ideaId): array
    {
        return $this->where('ideaid', $ideaId)->findAll();
    }

    /**
     * @return list<object>
     */
    public function forUser(int $userId): array
    {
        return $this->where('userid', $userId)->findAll();
    }

    public function deleteForIdea(int $ideaId): void
    {
        $this->where('ideaid', $ideaId)->delete();
    }

    /**
     * Casts (or updates) a user's vote on an idea, moving vote credits between
     * the user's balance and the idea's tally. Returns true on success.
     *
     * Every step is a conditional single-statement update inside one
     * transaction, so concurrent requests can neither overspend the balance
     * nor count a vote twice. Rows are always locked idea -> user -> vote,
     * the same order as removeVote() and IdeaModel::changeStatus().
     */
    public function castVote(int $ideaId, int $userId, int $votes): bool
    {
        if ($ideaId < 1 || $userId < 1 || $votes < 1 || $votes > 3) {
            return false;
        }

        $existing = $this->forUserAndIdea($userId, $ideaId);
        $delta    = $votes - (int) ($existing->number ?? 0);

        return $this->inTransaction(function () use ($ideaId, $userId, $votes, $existing, $delta): bool {
            if (! model(IdeaModel::class)->adjustVotes($ideaId, $delta, self::VOTABLE_STATUSES)
                || ! model(UserModel::class)->addVotes($userId, -$delta)) {
                return false;
            }

            if ($existing === null) {
                // The unique (userid, ideaid) index rejects a concurrent duplicate.
                return $this->insert(['ideaid' => $ideaId, 'userid' => $userId, 'number' => $votes]) !== false;
            }

            return $delta === 0 || ($this->builder()
                ->where('id', (int) $existing->id)
                ->where('number', (int) $existing->number)
                ->update(['number' => $votes])
                && $this->db->affectedRows() === 1);
        });
    }

    /**
     * Withdraws one of the user's votes and returns its credits. Returns false
     * when the vote is not theirs or was already changed or withdrawn.
     */
    public function removeVote(int $voteId, int $userId): bool
    {
        $vote = $this->find($voteId);
        if ($vote === null || (int) $vote->userid !== $userId) {
            return false;
        }

        $number = (int) $vote->number;

        return $this->inTransaction(fn (): bool => model(IdeaModel::class)->adjustVotes((int) $vote->ideaid, -$number)
            && model(UserModel::class)->addVotes($userId, $number)
            && $this->builder()
                ->where('id', $voteId)
                ->where('userid', $userId)
                ->where('number', $number)
                ->delete()
            && $this->db->affectedRows() === 1);
    }

    /**
     * Runs $work in a transaction, committing only when it returns true.
     * A database error (a duplicate vote, a deadlock) rolls back and returns false.
     */
    private function inTransaction(callable $work): bool
    {
        $this->db->transBegin();

        try {
            if ($work() && $this->db->transStatus()) {
                return $this->db->transCommit();
            }
        } catch (Throwable $e) {
            $this->db->transRollback();
            if ($e instanceof DatabaseException) {
                return false;
            }

            throw $e;
        }

        $this->db->transRollback();

        return false;
    }
}
