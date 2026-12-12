<?php

namespace App\Models;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Model;

class UserModel extends Model
{
    public const FOUNDER_ID = 1;

    protected $table         = 'users';
    protected $primaryKey    = 'id';
    protected $returnType    = 'object';
    protected $useTimestamps = false;
    protected $allowedFields = ['name', 'email', 'pass', 'votes', 'isadmin', 'banned', 'role_id', 'google_id', 'email_verified_at', 'phpbb_user_id'];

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
     * The account with this address. An address still in mixed case (before
     * the upgrade lowers it) is matched case-insensitively, oldest first.
     */
    public function findByEmail(string $email): ?object
    {
        $email = self::normalizeEmail($email);

        return $this->where('email', $email)->first()
            ?? $this->where('LOWER(email) = ' . $this->db->escape($email), null, false)->orderBy('id', 'ASC')->first();
    }

    public function findByGoogleId(string $googleId): ?object
    {
        return $this->where('google_id', $googleId)->first();
    }

    public function linkGoogle(int $userId, string $googleId): bool
    {
        return $this->update($userId, ['google_id' => $googleId]);
    }

    public function connectGoogle(object $user, string $googleId): bool
    {
        $updated = $this->currentCredentialRow($user)
            ->where('google_id', null)->update(['google_id' => $googleId]);

        return $updated && $this->db->affectedRows() === 1;
    }

    public function createGoogleMember(string $googleId, string $name, string $email, int $votes, bool $emailVerified): ?object
    {
        $credentials = ['google_id' => $googleId];
        if ($emailVerified && $this->db->fieldExists('email_verified_at', $this->table)) {
            $credentials['email_verified_at'] = date('Y-m-d H:i:s');
        }

        return $this->createExternalMember($credentials, $name, $email, $votes);
    }

    public function hasPhpbbIdentityColumn(): bool
    {
        return $this->db->fieldExists('phpbb_user_id', $this->table);
    }

    public function findByPhpbbUserId(int $phpbbUserId): ?object
    {
        return $this->where('phpbb_user_id', $phpbbUserId)->first();
    }

    public function createPhpbbMember(int $phpbbUserId, string $name, string $email, int $votes): ?object
    {
        return $this->createExternalMember(['phpbb_user_id' => $phpbbUserId], $name, $email, $votes);
    }

    private function createExternalMember(array $credentials, string $name, string $email, int $votes): ?object
    {
        $id = $this->insert($credentials + [
            'name'          => $name,
            'email'         => self::normalizeEmail($email),
            'pass'          => '',
            'votes'         => $votes,
            'isadmin'       => 0,
            'banned'        => 0,
            'role_id'       => 2,
        ]);

        return $id === false ? null : $this->find((int) $id);
    }

    public function linkPhpbbMember(object $user, int $phpbbUserId): bool
    {
        $updated = $this->currentCredentialRow($user)->where('phpbb_user_id', null)
            ->update(['phpbb_user_id' => $phpbbUserId]);

        return $updated && $this->db->affectedRows() === 1;
    }

    public function unlinkPhpbbMember(object $user): bool
    {
        $updated = $this->currentCredentialRow($user)->where('phpbb_user_id', $user->phpbb_user_id)
            ->update(['phpbb_user_id' => null, 'auth_version' => bin2hex(random_bytes(16))]);

        return $updated && $this->db->affectedRows() === 1;
    }

    private function currentCredentialRow(object $user): BaseBuilder
    {
        $builder = $this->builder()->where('id', (int) $user->id)->where('pass', $user->pass)
            ->where('isadmin', (int) $user->isadmin);
        if (property_exists($user, 'auth_version')) {
            $builder->where('auth_version', $user->auth_version);
        }

        return $builder;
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
     * An email-based recovery establishes the owner of an unconfirmed account.
     * Discard credentials attached before that proof of email ownership.
     */
    public function recoverPassword(int $id, string $newPassword, bool $revokeExternal = false): bool
    {
        $user = $this->find($id);
        if ($user === null) {
            return false;
        }

        $changes = ['pass' => password_hash($newPassword, PASSWORD_DEFAULT)];
        if (property_exists($user, 'email_verified_at')) {
            $changes['email_verified_at'] = $user->email_verified_at ?? date('Y-m-d H:i:s');
        }
        if ($revokeExternal || ! self::isEmailVerified($user)) {
            foreach (['phpbb_user_id', 'google_id'] as $identity) {
                if (property_exists($user, $identity)) {
                    $changes[$identity] = null;
                }
            }
        }
        if (property_exists($user, 'auth_version')) {
            $changes['auth_version'] = bin2hex(random_bytes(16));
        }

        return $this->builder()->where('id', $id)->update($changes);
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
