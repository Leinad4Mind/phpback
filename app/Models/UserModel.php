<?php

namespace App\Models;

use CodeIgniter\Model;

class UserModel extends Model
{
    public const FOUNDER_ID = 1;

    protected $table         = 'users';
    protected $primaryKey    = 'id';
    protected $returnType    = 'object';
    protected $useTimestamps = false;
    protected $allowedFields = ['name', 'email', 'pass', 'votes', 'isadmin', 'banned', 'role_id', 'google_id', 'email_verified_at'];

    public function findUser(int $id): ?object
    {
        return $this->find($id);
    }

    /**
     * Addresses are stored and looked up in lower case, so the same mailbox
     * cannot hold two accounts on case-sensitive databases (SQLite, PostgreSQL).
     */
    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * The account with this address. Addresses left in mixed case (before the
     * upgrade, or in a group of case duplicates) are matched case-insensitively,
     * the oldest such account first.
     */
    public function findByEmail(string $email): ?object
    {
        $email = self::normalizeEmail($email);

        return $this->where('email', $email)->first()
            ?? $this->where('LOWER(email) = ' . $this->db->escape($email), null, false)->orderBy('id', 'ASC')->first();
    }

    /**
     * Groups of accounts whose addresses differ only in letter case, left
     * from before addresses were normalised; an administrator resolves them.
     *
     * @return array<string, list<object>> lower-case address => accounts
     */
    public function caseDuplicateEmails(): array
    {
        $table     = $this->db->prefixTable($this->table);
        $addresses = array_column(
            $this->db->query("SELECT LOWER(email) AS address FROM {$table} GROUP BY LOWER(email) HAVING COUNT(*) > 1")->getResultArray(),
            'address'
        );
        if ($addresses === []) {
            return [];
        }

        $groups = [];
        $rows   = $this->db->query("SELECT id, name, email FROM {$table} WHERE LOWER(email) IN ? ORDER BY id", [$addresses])->getResult();
        foreach ($rows as $user) {
            $groups[strtolower((string) $user->email)][] = $user;
        }

        return $groups;
    }

    public function findByGoogleId(string $googleId): ?object
    {
        return $this->where('google_id', $googleId)->first();
    }

    public function linkGoogle(int $userId, string $googleId): bool
    {
        return $this->update($userId, ['google_id' => $googleId]);
    }

    /**
     * Verifies credentials in constant time and returns the user on success.
     * Transparently upgrades legacy bcrypt hashes to the current algorithm.
     */
    public function attemptLogin(string $email, string $password): ?object
    {
        $user = $this->findByEmail($email);

        if ($user === null || ! password_verify($password, $user->pass)) {
            return null;
        }

        if (password_needs_rehash($user->pass, PASSWORD_DEFAULT)) {
            $this->update($user->id, ['pass' => password_hash($password, PASSWORD_DEFAULT)]);
        }

        return $user;
    }

    /**
     * Creates a user. Returns the new id, or false if the email already exists.
     *
     * @return int|false
     */
    public function createUser(string $name, string $email, string $password, int $votes, int $isadmin = 0, ?int $roleId = null)
    {
        if ($votes < 1 || $this->findByEmail($email) !== null) {
            return false;
        }

        $this->insert([
            'name'    => $name,
            'email'   => self::normalizeEmail($email),
            'pass'    => password_hash($password, PASSWORD_DEFAULT),
            'votes'   => $votes,
            'isadmin' => $isadmin,
            'banned'  => 0,
            'role_id' => $roleId ?? ($isadmin > 0 ? 1 : 2),
        ]);

        return $this->getInsertID();
    }

    public function updatePassword(int $id, string $newPassword): bool
    {
        return $this->update($id, ['pass' => password_hash($newPassword, PASSWORD_DEFAULT)]);
    }

    /**
     * Leaves the account without a password: it signs in with Google until
     * one is set from the profile. An empty hash never verifies.
     */
    public function removePassword(int $id): bool
    {
        return $this->update($id, ['pass' => '']);
    }

    public static function hasPassword(object $user): bool
    {
        return (string) $user->pass !== '';
    }

    /** True once the address is confirmed; before the upgrade adds the column, every account counts as confirmed. */
    public static function isEmailVerified(object $user): bool
    {
        return ! property_exists($user, 'email_verified_at') || $user->email_verified_at !== null;
    }

    public function markEmailVerified(int $id): bool
    {
        // Until the upgrade adds the column every account counts as confirmed.
        // (The row tells; fieldExists() can answer from a stale cache right after a migration.)
        $user = $this->find($id);
        if ($user === null || ! property_exists($user, 'email_verified_at')) {
            return $user !== null;
        }

        return $this->update($id, ['email_verified_at' => date('Y-m-d H:i:s')]);
    }

    /**
     * @return list<object>
     */
    public function getAdmins(): array
    {
        return $this->where('isadmin >', 0)->orderBy('id', 'ASC')->findAll();
    }

    /**
     * @return list<object>
     */
    public function listActive(string $order = 'id', int $limit = 30): array
    {
        $order = in_array($order, ['id', 'votes'], true) ? $order : 'id';

        return $this->where('banned', 0)->orderBy($order, 'DESC')->findAll($limit);
    }

    /**
     * @return list<object>
     */
    public function listBanned(int $limit = 100): array
    {
        return $this->where('banned !=', 0)->orderBy('id', 'DESC')->findAll($limit);
    }

    public function setBan(int $id, int $bannedValue, bool $canManageAdmins = true): bool
    {
        if ($id < self::FOUNDER_ID || ($id === self::FOUNDER_ID && $bannedValue !== 0)) {
            return false;
        }
        if (! $canManageAdmins) {
            $this->where('isadmin', 0);
        }
        if (! $this->update($id, ['banned' => $bannedValue])) {
            return false;
        }

        if ($this->db->affectedRows() > 0) {
            return true;
        }
        $user = $this->findUser($id);
        return $user !== null && ($canManageAdmins || (int) $user->isadmin === 0)
            && (int) $user->banned === $bannedValue;
    }

    public static function activeBanDays(object $user): ?int
    {
        if ((int) $user->id === self::FOUNDER_ID) {
            return null;
        }
        $ban = (int) $user->banned;
        if ($ban === -1) {
            return -1;
        }
        if ($ban <= (int) date('Ymd')) {
            return null;
        }

        $end = \DateTimeImmutable::createFromFormat('!Ymd', (string) $ban);
        return $end === false ? 0 : (int) (new \DateTimeImmutable('today'))->diff($end)->days;
    }

    public function setAdminLevel(int $id, int $level): bool
    {
        if (! in_array($level, [0, 1, 2, 3], true) || ($id === self::FOUNDER_ID && $level !== 3)) {
            return false;
        }

        return $this->update($id, [
            'isadmin' => $level,
            'role_id' => $level > 0 ? 1 : 2,
        ]);
    }

    /** Removes the account and its login tokens. Published contributions stay in place. */
    public function deleteAccount(int $id): bool
    {
        if ($id <= self::FOUNDER_ID || ! $this->db->transStart()) {
            return false;
        }

        $removed = $this->delete($id) && $this->db->affectedRows() === 1;
        if ($removed) {
            model(RememberTokenModel::class, false, $this->db)->clearForUser($id);
            model(IdeaFollowerModel::class, false, $this->db)->deleteForUser($id);
            foreach ([EmailVerificationModel::class, PasswordResetModel::class] as $tokenModel) {
                $tokens = model($tokenModel, false, $this->db);
                if ($tokens->isAvailable()) {
                    $tokens->clearForUser($id);
                }
            }
        }

        return $this->db->transComplete() && $removed;
    }

    /**
     * Moves vote credits in one statement, so concurrent requests cannot lose
     * an update. A debit fails, changing nothing, when the balance is too low.
     */
    public function addVotes(int $id, int $delta): bool
    {
        if ($delta === 0) {
            return $this->find($id) !== null;
        }

        $builder = $this->builder()->where('id', $id)->set('votes', 'votes ' . ($delta > 0 ? '+ ' : '- ') . abs($delta), false);
        if ($delta < 0) {
            $builder->where('votes >=', -$delta);
        }

        return $builder->update() && $this->db->affectedRows() === 1;
    }
}
