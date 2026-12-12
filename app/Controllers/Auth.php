<?php

namespace App\Controllers;

use App\Models\EmailVerificationModel;
use App\Models\LogModel;
use App\Models\RememberTokenModel;
use App\Models\SettingModel;
use App\Models\UserModel;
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

        [$clientId, $clientSecret] = $this->credentials();
        if ($clientId === '' || $clientSecret === '') {
            return redirect()->to('login');
        }

        if (! service('throttler')->check(md5('google_' . $this->request->getIPAddress()), 8, MINUTE)) {
            return redirect()->to('login/toomany');
        }

        $state    = bin2hex(random_bytes(16));
        $verifier = bin2hex(random_bytes(32));
        session()->set(['oauth2_state' => $state, 'oauth2_verifier' => $verifier]);

        return redirect()->to(self::AUTH_ENDPOINT . '?' . http_build_query([
            'client_id'             => $clientId,
            'redirect_uri'          => base_url('auth/google/callback'),
            'response_type'         => 'code',
            'scope'                 => 'openid email profile',
            'state'                 => $state,
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]));
    }

    public function googleCallback()
    {
        if (is_logged_in()) {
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
        $session->remove(['oauth2_state', 'oauth2_verifier']); // one-time use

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

        $sub      = (string) ($info['sub'] ?? '');
        $email    = mb_strtolower(trim((string) ($info['email'] ?? '')));
        $verified = ($info['email_verified'] ?? false) === true || ($info['email_verified'] ?? '') === 'true';
        if ($sub === '' || $email === '' || ! $verified) {
            return $this->fail('missing sub/email or email not verified');
        }

        $users = model(UserModel::class);
        $user  = $users->findByGoogleId($sub);

        if ($user === null) {
            $existing = $users->findByEmail($email);
            if ($existing !== null && ($existing->google_id ?? null) !== null) {
                // Already linked to a different Google account.
                return $this->fail('email belongs to an account linked to another Google identity');
            }
            if ($existing !== null) {
                $user = $this->linkExistingAccount($existing, $sub);
            } else {
                $user = $this->registerGoogleUser($sub, $email, (string) ($info['name'] ?? ''));
                if ($user === null) {
                    return $this->fail('auto-registration failed');
                }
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

    /**
     * Links Google to the account that has its (Google-verified) address.
     *
     * A confirmed account keeps its password. An unconfirmed one may have been
     * registered by someone else with this address, so its password is
     * removed, its remember-me tokens revoked and, as the password hash
     * changes, every other session signed out; the owner is told by email.
     */
    private function linkExistingAccount(object $user, string $sub): object
    {
        $users  = model(UserModel::class);
        $userId = (int) $user->id;
        $users->linkGoogle($userId, $sub);

        if (! UserModel::isEmailVerified($user)) {
            $hadPassword = UserModel::hasPassword($user);
            $users->markEmailVerified($userId);
            $users->removePassword($userId);
            model(RememberTokenModel::class)->clearForUser($userId);
            $verifications = model(EmailVerificationModel::class);
            if ($verifications->isAvailable()) {
                $verifications->clearForUser($userId);
            }

            if ($hadPassword) {
                $lang  = $this->langArray();
                $title = (string) (model(SettingModel::class)->get('title') ?: 'PHPBack');
                $this->sendMail(
                    sprintf($lang['mail_google_linked_body'], $title, base_url('profile/' . $userId)),
                    sprintf($lang['mail_google_linked_subject'], $title),
                    (string) $user->email
                );
            }
        }

        return $users->findUser($userId);
    }

    /**
     * Mirrors Action::register() defaults. Google verified the address, and
     * the account has no password until its owner sets one from the profile.
     */
    private function registerGoogleUser(string $sub, string $email, string $name): ?object
    {
        $settings = model(SettingModel::class);
        $users    = model(UserModel::class);

        $name  = trim($name) !== '' ? trim($name) : (string) strstr($email, '@', true);
        $votes = (int) ($settings->get('maxvotes') ?: 10);

        $newId = $users->createUser($name, $email, bin2hex(random_bytes(32)), $votes, 0);
        if ($newId === false) {
            return null;
        }
        $users->linkGoogle((int) $newId, $sub);
        $users->removePassword((int) $newId);
        $users->markEmailVerified((int) $newId);

        $lang = $this->langArray();
        model(LogModel::class)->add((($lang['log_user_registered'] ?? '') ?: 'New user') . ": {$name}({$email})", 'general', 0);

        $title   = (string) ($settings->get('title') ?: 'PHPBack');
        $message = "Welcome to our feedback: {$title}\n\nYour account has been created for {$email}.\n\nPlease log in here: " . base_url('login') . "\n";
        $this->sendMail($message, "New account - {$title}", $email);

        return $users->findUser((int) $newId);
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
