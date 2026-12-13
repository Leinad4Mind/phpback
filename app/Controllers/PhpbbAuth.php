<?php

namespace App\Controllers;

use App\Models\LogModel;
use App\Models\PhpbbBoardModel;
use App\Models\RememberTokenModel;
use App\Models\SettingModel;
use App\Models\UserModel;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\HTTP\ResponseInterface;
use Config\PhpbbSso;

class PhpbbAuth extends BaseController
{
    private const FLOW = 'phpbb_auth_flow';
    private const LINK = 'phpbb_auth_link';
    private const LIFETIME = 600;

    public function login(): ResponseInterface
    {
        return is_logged_in() ? redirect()->to('/') : $this->start(null);
    }

    public function link(): ResponseInterface
    {
        return $this->start(current_user_id());
    }

    private function start(?int $ownerId): ResponseInterface
    {
        $settings = config(PhpbbSso::class);
        $users = model(UserModel::class);
        if (! $settings->isConfigured() || ! $users->hasPhpbbIdentityColumn() || ! model(PhpbbBoardModel::class)->isAvailable()
            || ! service('throttler')->check('phpbb_start_' . $this->request->getIPAddress(), 12, MINUTE)) {
            return $this->failure($ownerId);
        }
        $owner = $ownerId !== null ? $users->find($ownerId) : null;
        if ($ownerId !== null && ($owner === null || ($owner->phpbb_user_id ?? null) !== null)) {
            return $this->failure($ownerId, 'error_phpbb_already_linked');
        }

        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        session()->remove(self::LINK);
        session()->set(self::FLOW, [
            'state' => $state,
            'verifier' => $verifier,
            'owner' => $ownerId,
            'owner_stamp' => $owner === null ? null : phpback_auth_stamp($owner),
            'expires' => time() + self::LIFETIME,
        ]);

        return redirect()->to($settings->endpoint('authorize') . '?' . http_build_query([
            'redirect_uri' => $settings->callbackUrl(),
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986))->setHeader('Cache-Control', 'no-store');
    }

    public function callback(): ResponseInterface
    {
        $flow = session()->get(self::FLOW);
        session()->remove(self::FLOW);
        $ownerId = $flow['owner'] ?? null;
        $state = $this->request->getGet('state');
        $code = $this->request->getGet('code');
        $settings = config(PhpbbSso::class);
        $users = model(UserModel::class);
        $boards = model(PhpbbBoardModel::class);
        if (! is_array($flow) || $flow['expires'] <= time()
            || ! is_string($state) || ! hash_equals($flow['state'], $state)
            || ! is_string($code) || ! preg_match('/\A[a-f0-9]{64}\z/', $code)
            || current_user_id() !== $ownerId
            || ! $settings->isConfigured() || ! $users->hasPhpbbIdentityColumn() || ! $boards->isAvailable()) {
            return $this->failure(current_user_id());
        }

        $identity = $this->exchange($settings, $code, $flow['verifier']);
        if ($identity === null) {
            return $this->failure($ownerId);
        }
        if (! $boards->accepts($identity['board_id'], $settings->expectedBoardId)) {
            log_message('warning', 'PHPBack refused a forum identity because the installation could not be verified.');

            return $this->failure($ownerId, 'error_phpbb_board');
        }

        $phpbbUserId = $identity['user_id'];
        $user = $users->findByPhpbbUserId($phpbbUserId);
        if ($ownerId !== null) {
            $owner = $users->find($ownerId);
            if ($owner === null || ($flow['owner_stamp'] ?? null) !== phpback_auth_stamp($owner)
                || ! phpback_session_current($owner) || UserModel::activeBanDays($owner) !== null) {
                return $this->failure($ownerId);
            }
            if ($user !== null) {
                return $this->failure($ownerId, 'error_phpbb_already_linked');
            }
            session()->set(self::LINK, [
                'phpbbUserId' => $phpbbUserId,
                'board_id' => $identity['board_id'],
                'name' => $identity['name'],
                'owner' => $ownerId,
                'owner_stamp' => $flow['owner_stamp'],
                'expires' => time() + self::LIFETIME,
            ]);

            return $this->profileRedirect($ownerId);
        }

        if ($user === null) {
            $email = $identity['email'];
            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) {
                return $this->failure();
            }
            if ($users->findByEmail($email) !== null) {
                return $this->failure(null, 'error_phpbb_existing_account');
            }
            try {
                $votes = max(1, (int) (model(SettingModel::class)->get('maxvotes') ?: 10));
                $user = $users->createPhpbbMember($phpbbUserId, $identity['name'], $email, $votes);
            } catch (DatabaseException) {
                // A concurrent first login may have created the same identity.
                $user = null;
            }
            if ($user !== null && ! $identity['email_verified']) {
                try {
                    $this->sendVerificationEmail($user);
                } catch (\Exception) {
                    log_message('warning', 'PHPBack could not send confirmation mail to a new forum member.');
                }
            } elseif ($user === null) {
                $user = $users->findByPhpbbUserId($phpbbUserId);
            }
        }
        if ($user === null) {
            return $this->failure();
        }
        // The forum confirmed this address, so the member does not confirm it again here.
        if ($identity['email_verified'] && ! UserModel::isEmailVerified($user)
            && UserModel::normalizeEmail((string) $user->email) === $identity['email']) {
            $users->markEmailVerified((int) $user->id);
            $user = $users->find((int) $user->id);
        }
        if (($days = UserModel::activeBanDays($user)) !== null) {
            return redirect()->to(site_url('login/banned/' . $days));
        }

        phpback_login($user);

        return redirect()->to(site_url('/'))->setHeader('Cache-Control', 'no-store')->setHeader('Referrer-Policy', 'no-referrer');
    }

    public function confirmLink(): ResponseInterface
    {
        $ownerId = current_user_id();
        $pending = self::pendingLink($ownerId);
        $users = model(UserModel::class);
        $owner = $ownerId !== null ? $users->find($ownerId) : null;
        $boards = model(PhpbbBoardModel::class);
        if ($pending === null || $owner === null || ($pending['owner_stamp'] ?? null) !== phpback_auth_stamp($owner)
            || ! config(PhpbbSso::class)->isConfigured() || ! $users->hasPhpbbIdentityColumn()
            || ! $boards->isAvailable() || ! $boards->matches($pending['board_id'] ?? '')) {
            session()->remove(self::LINK);
            return $this->failure($ownerId);
        }
        if ($this->request->getPost('cancel') === '1') {
            session()->remove(self::LINK);
            return $this->profileRedirect($ownerId);
        }
        if ((int) $owner->isadmin > 0 && ! $this->confirmedLocalPassword($owner)) {
            return $this->failure($ownerId, 'error_confirm_local_password');
        }
        session()->remove(self::LINK);
        try {
            $linked = $users->linkPhpbbMember($owner, $pending['phpbbUserId']);
        } catch (DatabaseException) {
            $linked = false;
        }
        if (! $linked) {
            return $this->failure($ownerId, 'error_phpbb_already_linked');
        }
        model(LogModel::class)->add('Forum sign-in linked for account #' . $ownerId, 'general', 0);

        return $this->profileRedirect($ownerId)->with('phpbbSsoMessage', 'message_phpbb_linked');
    }

    public function unlink(): ResponseInterface
    {
        $id = (int) current_user_id();
        $users = model(UserModel::class);
        $user = $users->find($id);
        if (($user->phpbb_user_id ?? null) === null || ! property_exists($user, 'auth_version')) {
            return $this->failure($id);
        }
        if (! $this->confirmedLocalPassword($user)) {
            return $this->failure($id, 'error_confirm_local_password');
        }
        if (! $users->unlinkPhpbbMember($user)) {
            return $this->failure($id);
        }

        model(RememberTokenModel::class)->clearForUser($id);
        model(LogModel::class)->add('Forum sign-in unlinked for account #' . $id, 'general', 0);
        session()->remove([self::FLOW, self::LINK]);
        $updated = $users->find($id);
        if ($updated === null) {
            phpback_logout();

            return redirect()->to(site_url('login'));
        }
        phpback_login($updated);

        return $this->profileRedirect($id)->with('phpbbSsoMessage', 'message_phpbb_unlinked');
    }

    /** @return array{phpbbUserId: int, board_id: string, name: string, owner: int, owner_stamp: string, expires: int}|null */
    public static function pendingLink(?int $ownerId): ?array
    {
        $pending = session()->get(self::LINK);

        return $ownerId !== null && is_array($pending)
            && $pending['owner'] === $ownerId && $pending['expires'] > time() ? $pending : null;
    }

    /** @return array{user_id: int, board_id: string, name: string, email: string, email_verified: bool}|null */
    private function exchange(PhpbbSso $settings, string $code, string $verifier): ?array
    {
        try {
            $response = service('curlrequest')->post($settings->tokenUrl(), [
                'auth' => ['phpback', $settings->clientSecret],
                'form_params' => ['code' => $code, 'code_verifier' => $verifier, 'redirect_uri' => $settings->callbackUrl()],
                'timeout' => 5,
                'connect_timeout' => 3,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
            $body = $response->getStatusCode() === 200 ? json_decode($response->getBody(), true) : null;
        } catch (\Exception) {
            return null;
        }

        if (! is_array($body) || ! is_int($body['user_id'] ?? null) || $body['user_id'] <= 0
            || ! is_string($body['board_id'] ?? null) || ! preg_match('/\A[a-f0-9]{32}\z/', $body['board_id'])
            || ! is_string($body['name'] ?? null) || ! is_string($body['email'] ?? null)) {
            return null;
        }
        $name = trim($body['name']);

        return [
            'user_id' => $body['user_id'],
            'board_id' => $body['board_id'],
            'name' => $name === '' ? 'phpBB ' . $body['user_id'] : mb_strcut($name, 0, 100),
            'email' => UserModel::normalizeEmail($body['email']),
            // Older extensions do not send it; their members confirm by email as before.
            'email_verified' => ($body['email_verified'] ?? false) === true,
        ];
    }

    private function profileRedirect(int $ownerId): \CodeIgniter\HTTP\RedirectResponse
    {
        return redirect()->to(site_url('profile/' . $ownerId))
            ->setHeader('Cache-Control', 'no-store')->setHeader('Referrer-Policy', 'no-referrer');
    }

    private function failure(?int $ownerId = null, string $message = 'error_phpbb_login'): ResponseInterface
    {
        $redirect = $ownerId === null ? redirect()->to(site_url('login')) : $this->profileRedirect($ownerId);

        return $redirect->with('phpbbSsoMessage', $message)
            ->setHeader('Cache-Control', 'no-store')->setHeader('Referrer-Policy', 'no-referrer');
    }
}
