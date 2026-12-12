<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Single-use tokens sent by email (selector + validator pattern).
 *
 * The link carries `selector-validator`; only a SHA-256 hash of the
 * validator is stored and it is compared with hash_equals(). Issuing a new
 * token replaces the previous one, and only the request that deletes it
 * can use it.
 * Subclasses name the table and how long a token lives.
 */
abstract class SelectorTokenModel extends Model
{
    /** Seconds a token stays valid. */
    protected int $lifetime = 3600;

    protected $primaryKey    = 'id';
    protected $returnType    = 'object';
    protected $useTimestamps = false;
    protected $allowedFields = ['user_id', 'selector', 'hashed_validator', 'expires'];

    public function isAvailable(): bool
    {
        return $this->db->tableExists($this->table);
    }

    /** Issues a token for the account and returns the value for the link. */
    public function issue(int $userId): string
    {
        $selector  = bin2hex(random_bytes(16));
        $validator = bin2hex(random_bytes(32));

        $stored = $this->builder()->onConstraint('user_id')->upsert([
            'user_id'          => $userId,
            'selector'         => $selector,
            'hashed_validator' => hash('sha256', $validator),
            'expires'          => date('Y-m-d H:i:s', time() + $this->lifetime),
        ]);
        if ($stored === false) {
            throw new \RuntimeException('Could not store the email token.');
        }

        return $selector . '-' . $validator;
    }

    /** The account a valid, unexpired token belongs to, leaving the token in place. */
    public function peek(string $token): ?int
    {
        $row = $this->matching($token);

        return $row !== null && strtotime($row->expires) >= time() ? (int) $row->user_id : null;
    }

    /** Returns the account a valid token belongs to, consuming it; null otherwise. */
    public function consume(string $token): ?int
    {
        $row = $this->matching($token);
        if ($row === null) {
            return null;
        }

        $deleted = $this->builder()->where('selector', $row->selector)
            ->where('hashed_validator', $row->hashed_validator)
            ->where('expires >=', date('Y-m-d H:i:s'))->delete();

        return $deleted && $this->db->affectedRows() === 1 ? (int) $row->user_id : null;
    }

    public function clearForUser(int $userId): void
    {
        $this->where('user_id', $userId)->delete();
    }

    private function matching(string $token): ?object
    {
        if (preg_match('/\A([0-9a-f]{32})-([0-9a-f]{64})\z/', $token, $parts) !== 1) {
            return null;
        }

        $row = $this->where('selector', $parts[1])->first();

        return $row !== null && hash_equals($row->hashed_validator, hash('sha256', $parts[2])) ? $row : null;
    }
}
