<?php

namespace App\Controllers;

use App\Models\LogModel;
use App\Models\SettingModel;
use App\Models\UserModel;
use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Google OAuth2 "Sign in with Google" (authorization-code flow + PKCE).
 *
 * Both endpoints are GET and therefore outside the global CSRF filter; the
 * one-time `state` value bound to the session provides the CSRF protection
 * for this flow, and PKCE protects the authorization code itself.
 */
class Auth extends BaseController
{
    private const AUTH_ENDPOINT     = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_ENDPOINT    = 'https://oauth2.googleapis.com/token';
    private const USERINFO_ENDPOINT = 'https://openidconnect.googleapis.com/v1/userinfo';

    public function google()
    {
        if (is_logged_in()) {
            return redirect()->to('/');
        }

        return $this->startGoogle(null);
    }

    public function googleLink()
    {
        $user = model(UserModel::class)->find((int) current_user_id());
        if ($user === null || ($user->google_id ?? null) !== null) {
            return $this->googleLinkResult((int) current_user_id(), false);
        }

        $reauthenticated = (int) $user->isadmin > 0 && $this->confirmedLocalPassword($user);
        if ((int) $user->isadmin > 0 && ! $reauthenticated) {
            return $this->googleLinkResult((int) $user->id, false, 'error_confirm_local_password');
        }

        return $this->startGoogle($user, $reauthenticated);
    }

    private function startGoogle(?object $owner, bool $reauthenticated = false): ResponseInterface
    {
        [$clientId, $clientSecret] = $this->credentials();
        if ($clientId === '' || $clientSecret === '') {
            return redirect()->to('login');
        }

        if (! service('throttler')->check(md5('google_' . $this->request->getIPAddress()), 8, MINUTE)) {
            return redirect()->to('login/toomany');
        }

        $state    = bin2hex(random_bytes(16));
        $verifier = bin2hex(random_bytes(32));
        session()->set([
            'oauth2_state' => $state,
            'oauth2_verifier' => $verifier,
            'oauth2_owner' => $owner === null ? null : (int) $owner->id,
            'oauth2_owner_stamp' => $owner === null ? null : phpback_auth_stamp($owner),
            'oauth2_reauthenticated' => $reauthenticated,
        ]);

        $parameters = [
            'client_id'             => $clientId,
            'redirect_uri'          => base_url('auth/google/callback'),
            'response_type'         => 'code',
            'scope'                 => 'openid email profile',
            'state'                 => $state,
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
        if ($owner !== null) {
            $parameters['prompt'] = 'select_account';
        }

        return redirect()->to(self::AUTH_ENDPOINT . '?' . http_build_query($parameters));
    }

    public function googleCallback()
    {
        $ownerId = session()->get('oauth2_owner');
        if ($ownerId === null && is_logged_in()) {
            return redirect()->to('/');
        }

        if (! service('throttler')->check(md5('google_' . $this->request->getIPAddress()), 8, MINUTE)) {
            return redirect()->to('login/toomany');
        }

        // Requires Config\Cookie::$samesite = 'Lax': 'Strict' would drop the
        // session cookie on Google's cross-site redirect and void the state.
        $session  = session();
        $expected = (string) $session->get('oauth2_state');
        $verifier = (string) $session->get('oauth2_verifier');
        $ownerStamp = $session->get('oauth2_owner_stamp');
        $reauthenticated = $session->get('oauth2_reauthenticated');
        $session->remove(['oauth2_state', 'oauth2_verifier', 'oauth2_owner', 'oauth2_owner_stamp', 'oauth2_reauthenticated']);

        $users = model(UserModel::class);
        $owner = null;
        if ($ownerId !== null) {
            if ($ownerId !== current_user_id() || ! is_logged_in()) {
                return $this->fail('account association lost its local session');
            }
            $owner = $users->find($ownerId);
            if ($owner === null || $ownerStamp !== phpback_auth_stamp($owner)
                || ! phpback_session_current($owner) || UserModel::activeBanDays($owner) !== null
                || ((int) $owner->isadmin > 0 && $reauthenticated !== true)) {
                return $this->googleLinkResult($ownerId, false);
            }
        }

        if ($this->request->getGet('error') !== null) {
            return $this->fail('provider returned error: ' . (string) $this->request->getGet('error'));
        }

        $state = (string) $this->request->getGet('state');
        $code  = (string) $this->request->getGet('code');
        if ($expected === '' || $state === '' || ! hash_equals($expected, $state) || $code === '') {
            return $this->fail('missing or mismatched state/code');
        }

        [$clientId, $clientSecret] = $this->credentials();
        if ($clientId === '' || $clientSecret === '') {
            return $this->fail('credentials not configured');
        }

        $token = $this->exchangeCode($code, $verifier, $clientId, $clientSecret);
        if ($token === null) {
            return $this->fail('token exchange failed');
        }

        $info = $this->fetchUserinfo($token);
        if ($info === null) {
            return $this->fail('userinfo fetch failed');
        }

        $sub      = $info['sub'] ?? '';
        $email    = UserModel::normalizeEmail(is_string($info['email'] ?? null) ? $info['email'] : '');
        $verified = ($info['email_verified'] ?? false) === true || ($info['email_verified'] ?? '') === 'true';
        if (! is_string($sub) || $sub === '' || strlen($sub) > 255) {
            return $this->fail('missing Google identity');
        }
        if ($owner !== null) {
            try {
                $linked = $users->findByGoogleId($sub) === null && $users->connectGoogle($owner, $sub);
            } catch (DatabaseException) {
                $linked = false;
            }
            if ($linked) {
                model(LogModel::class)->add('Google sign-in linked for account #' . $ownerId, 'general', 0);
            }

            return $this->googleLinkResult($ownerId, $linked);
        }

        $user  = $users->findByGoogleId($sub);

        if ($user === null) {
            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255 || ! $verified) {
                return $this->fail('missing or unverified Google email');
            }
            if ($users->findByEmail($email) !== null) {
                return redirect()->to(site_url('login/googlelink'));
            }
            $trustedEmail = str_ends_with($email, '@gmail.com') || (is_string($info['hd'] ?? null) && $info['hd'] !== '');
            $user = $this->registerGoogleUser($sub, $email, is_string($info['name'] ?? null) ? $info['name'] : '', $trustedEmail);
            if ($user === null) {
                return $this->fail('auto-registration failed');
            }
        }

        if ($response = $this->rejectIfBanned($user)) {
            return $response;
        }

        phpback_login($user);

        return redirect()->to('/');
    }

    /**
     * @return array{0: string, 1: string} [client id, client secret]
     */
    private function credentials(): array
    {
        $settings = model(SettingModel::class);

        return [
            trim((string) $settings->get('google_client_id')),
            trim((string) $settings->get('google_client_secret')),
        ];
    }

    private function exchangeCode(string $code, string $verifier, string $clientId, string $clientSecret): ?string
    {
        try {
            $client   = \Config\Services::curlrequest();
            $response = $client->post(self::TOKEN_ENDPOINT, [
                'form_params' => [
                    'code'          => $code,
                    'client_id'     => $clientId,
                    'client_secret' => $clientSecret,
                    'redirect_uri'  => base_url('auth/google/callback'),
                    'grant_type'    => 'authorization_code',
                    'code_verifier' => $verifier,
                ],
                'http_errors' => false,
            ]);
            $body = json_decode($response->getBody(), true);

            $token = is_array($body) ? ($body['access_token'] ?? null) : null;

            return is_string($token) && $token !== '' ? $token : null;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchUserinfo(string $accessToken): ?array
    {
        try {
            $client   = \Config\Services::curlrequest();
            $response = $client->get(self::USERINFO_ENDPOINT, [
                'headers'     => ['Authorization' => 'Bearer ' . $accessToken],
                'http_errors' => false,
            ]);
            $body = json_decode($response->getBody(), true);

            return is_array($body) ? $body : null;
        } catch (\Exception $e) {
            return null;
        }
    }

    private function googleLinkResult(int $id, bool $linked, string $error = 'error_google_link'): ResponseInterface
    {
        return redirect()->to(site_url('profile/' . $id))
            ->with('googleLinkMessage', $linked ? 'message_google_linked' : $error)
            ->setHeader('Cache-Control', 'no-store')->setHeader('Referrer-Policy', 'no-referrer');
    }

    private function registerGoogleUser(string $sub, string $email, string $name, bool $emailVerified): ?object
    {
        $settings = model(SettingModel::class);
        $users    = model(UserModel::class);

        $name  = trim($name) !== '' ? trim($name) : (string) strstr($email, '@', true);
        $votes = (int) ($settings->get('maxvotes') ?: 10);

        try {
            $user = $users->createGoogleMember($sub, mb_substr($name, 0, 100), $email, max(1, $votes), $emailVerified);
        } catch (DatabaseException) {
            return $users->findByGoogleId($sub);
        }
        if ($user === null) {
            return null;
        }

        $lang = $this->langArray();
        model(LogModel::class)->add((($lang['log_user_registered'] ?? '') ?: 'New user') . ": {$name}({$email})", 'general', 0);

        $title = (string) ($settings->get('title') ?: 'PHPBack');
        if ($emailVerified) {
            $this->sendMail(
                sprintf($lang['mail_welcome_body'] ?? "Welcome to %1\$s!\n\nYour account has been created for %2\$s.\n\nSign in here: %3\$s\n", $title, $email, site_url('login')),
                sprintf($lang['mail_welcome_subject'] ?? 'New account - %s', $title),
                $email
            );
        } else {
            $this->sendVerificationEmail($user);
        }

        return $user;
    }

    /**
     * Same semantics as Home::checkBan(), but runs before the session exists:
     * expired bans are cleared, active ones redirect to the ban notice.
     */
    private function rejectIfBanned(object $user): ?ResponseInterface
    {
        $ban = (int) $user->banned;
        $days = UserModel::activeBanDays($user);
        if ($days === null) {
            if ($ban !== 0) {
                model(UserModel::class)->setBan((int) $user->id, 0);
            }
            return null;
        }

        return redirect()->to('login/banned/' . $days);
    }

    private function fail(string $detail): ResponseInterface
    {
        log_message('error', 'Google OAuth: ' . $detail);

        return redirect()->to('login/googlefail');
    }
}
