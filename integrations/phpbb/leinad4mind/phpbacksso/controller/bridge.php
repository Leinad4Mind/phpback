<?php

namespace leinad4mind\phpbacksso\controller;

use phpbb\config\config;
use phpbb\controller\helper;
use phpbb\db\driver\driver_interface;
use phpbb\request\request_interface;
use phpbb\template\template;
use phpbb\user;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

class bridge implements EventSubscriberInterface
{
    private const COOKIE = 'phpback_sso';
    private const HEADERS = ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'];
    private const CODE_LIFETIME = 120;
    private const LOGIN_LIFETIME = 600;

    private string $codes;

    public function __construct(
        private config $config,
        private helper $helper,
        private driver_interface $db,
        private request_interface $request,
        private user $user,
        private template $template,
        string $tablePrefix,
        private string $phpExt,
    ) {
        $this->codes = $tablePrefix . 'phpback_codes';
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'core.login_box_before' => 'forget_pending_for_forum_login',
            'core.oauth_login_redirect' => 'continue_phpback_login',
        ];
    }

    public function forget_pending_for_forum_login($event): void
    {
        if (!empty($event['admin']) || $this->pending_login() === null) {
            return;
        }

        $resume = $this->helper->route('leinad4mind_phpbacksso_resume', [], false);
        if (parse_url($event['redirect'], PHP_URL_PATH) !== parse_url($resume, PHP_URL_PATH)) {
            $this->user->set_cookie(self::COOKIE, '', time() - 3600);
        }
    }

    public function continue_phpback_login($event): void
    {
        if (empty($event['admin']) && $this->pending_login() !== null) {
            $event['redirect'] = $this->helper->route('leinad4mind_phpbacksso_resume', [], false);
        }
    }

    public function authorize(): Response
    {
        $state = $this->get('state');
        $challenge = $this->get('code_challenge');
        $settings = $this->settings();
        if ($settings === null || $this->get('redirect_uri') !== $settings['callback']
            || $this->get('code_challenge_method') !== 'S256'
            || ! preg_match('/\A[a-f0-9]{64}\z/', $state)
            || ! preg_match('/\A[A-Za-z0-9_-]{43}\z/', $challenge)) {
            return $this->error('invalid_request', 400);
        }
        $expires = time() + self::LOGIN_LIFETIME;
        $payload = $state . '.' . $challenge . '.' . $expires;
        $this->user->set_cookie(self::COOKIE, $payload . '.' . $this->sign($payload, $settings), $expires);
        $resume = $this->helper->route('leinad4mind_phpbacksso_resume', [], false);
        if (! $this->user->data['is_registered'] && ! $this->user->data['is_bot']) {
            $login = append_sid(generate_board_url() . '/ucp.' . $this->phpExt, ['mode' => 'login', 'redirect' => $resume], false);

            return new RedirectResponse($login, 302, self::HEADERS);
        }

        return new RedirectResponse($resume, 302, self::HEADERS);
    }

    public function resume(): Response
    {
        $pending = $this->pending_login();
        $settings = $this->settings();
        if ($pending === null || $settings === null) {
            return $this->error('invalid_request', 400);
        }

        $id = (int) $this->user->data['user_id'];
        if (! $this->user->data['is_registered'] || $this->member($id, $this->user->ip) === null) {
            return $this->deny($settings['callback'], $pending[1]);
        }

        $form_key = 'phpbacksso_' . hash('sha256', $pending[0]);
        if ($this->request->is_set_post('form_token')) {
            if (!check_form_key($form_key)) {
                return $this->error('invalid_request', 400);
            }

            if (!$this->request->is_set_post('confirm')) {
                return $this->deny($settings['callback'], $pending[1]);
            }

            $this->user->set_cookie(self::COOKIE, '', time() - 3600);
            return $this->issue($settings['callback'], $pending[1], $pending[2], $id);
        }

        $this->user->add_lang_ext('leinad4mind/phpbacksso', 'phpbacksso');
        add_form_key($form_key);
        $this->template->assign_vars([
            'U_PHPBACK_CONFIRM' => $this->helper->route('leinad4mind_phpbacksso_resume'),
            'PHPBACK_MEMBER' => html_entity_decode($this->user->data['username'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'PHPBACK_HOST' => parse_url($settings['callback'], PHP_URL_HOST),
        ]);
        $response = $this->helper->render('@leinad4mind_phpbacksso/confirm.html', $this->user->lang('PHPBACK_SSO_TITLE'));
        $response->headers->add(self::HEADERS);

        return $response;
    }

    private function deny(string $callback, string $state): RedirectResponse
    {
        $this->user->set_cookie(self::COOKIE, '', time() - 3600);
        return new RedirectResponse($callback . '?' . http_build_query([
            'error' => 'access_denied', 'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986), 302, self::HEADERS);
    }

    private function issue(string $callback, string $state, string $challenge, int $id): RedirectResponse
    {
        $code = bin2hex(random_bytes(32));
        $this->db->sql_query('DELETE FROM ' . $this->codes . ' WHERE expires <= ' . time());
        $this->db->sql_query('INSERT INTO ' . $this->codes . ' ' . $this->db->sql_build_array('INSERT', [
            'code_hash' => hash('sha256', $code),
            'user_id' => $id,
            'challenge' => $challenge,
            'expires' => time() + self::CODE_LIFETIME,
        ]));

        return new RedirectResponse($callback . '?' . http_build_query([
            'code' => $code, 'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986), 302, self::HEADERS);
    }

    public function exchange(): JsonResponse
    {
        $settings = $this->settings();
        if ($settings === null || ! $this->authenticated_client($settings['secret'])) {
            return $this->error('invalid_client', 401);
        }

        $code = $this->post('code');
        $verifier = $this->post('code_verifier');
        if ($this->post('redirect_uri') !== $settings['callback']
            || ! preg_match('/\A[a-f0-9]{64}\z/', $code)
            || ! preg_match('/\A[a-f0-9]{64}\z/', $verifier)) {
            return $this->error('invalid_grant', 400);
        }

        $hash = hash('sha256', $code);
        $where = " WHERE code_hash = '" . $this->db->sql_escape($hash) . "' AND expires > ";
        $result = $this->db->sql_query('SELECT user_id, challenge FROM ' . $this->codes . $where . time());
        $record = $this->db->sql_fetchrow($result);
        $this->db->sql_freeresult($result);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if (! $record || ! hash_equals($record['challenge'], $challenge)) {
            return $this->error('invalid_grant', 400);
        }

        // The affected row count ensures only one exchange can redeem the code.
        $this->db->sql_query('DELETE FROM ' . $this->codes . $where . time());
        if ($this->db->sql_affectedrows() !== 1) {
            return $this->error('invalid_grant', 400);
        }
        $member = $this->member((int) $record['user_id'], false);
        if ($member === null) {
            return $this->error('access_denied', 403);
        }

        return new JsonResponse([
            'user_id' => (int) $member['user_id'],
            'board_id' => $settings['board_id'],
            'name' => html_entity_decode($member['username'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'email' => html_entity_decode($member['user_email'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'email_verified' => hash_equals($member['phpback_verified_email'] ?? '', hash('sha256', $member['user_email'])),
        ], 200, self::HEADERS);
    }

    private function member(int $id, string|false $ip): ?array
    {
        if ($id === ANONYMOUS) {
            return null;
        }
        $fields = 'user_id, username, user_email, user_type';
        if (!empty($this->config['phpback_email_proof'])) {
            $fields .= ', phpback_verified_email';
        }
        $result = $this->db->sql_query('SELECT ' . $fields . ' FROM ' . USERS_TABLE . ' WHERE user_id = ' . $id);
        $member = $this->db->sql_fetchrow($result);
        $this->db->sql_freeresult($result);
        if (! $member || ! in_array((int) $member['user_type'], [USER_NORMAL, USER_FOUNDER], true)
            || $this->user->check_ban($id, $ip, $member['user_email'], true)) {
            return null;
        }

        return $member;
    }

    private function authenticated_client(string $secret): bool
    {
        $username = $this->request->server('PHP_AUTH_USER');
        $password = $this->request->server('PHP_AUTH_PW');
        if ($username === '') {
            $authorization = $this->request->server('HTTP_AUTHORIZATION') ?: $this->request->server('REDIRECT_HTTP_AUTHORIZATION');
            if (preg_match('/\ABasic ([A-Za-z0-9+\/=]+)\z/i', $authorization, $matches)) {
                [$username, $password] = array_pad(explode(':', base64_decode($matches[1], true) ?: '', 2), 2, '');
            }
        }

        return $username === 'phpback' && hash_equals($secret, $password);
    }

    /** @return array{callback: string, secret: string, board_id: string}|null */
    private function settings(): ?array
    {
        $callback = html_entity_decode($this->request->server('PHPBACK_SSO_CALLBACK_URL'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $secret = $this->request->server('PHPBACK_SSO_CLIENT_SECRET');
        $board_id = (string) ($this->config['phpback_board_id'] ?? '');
        $parts = parse_url($callback);
        $schemes = $this->request->server('PHPBACK_SSO_ALLOW_HTTP') === '1' ? ['https', 'http'] : ['https'];
        if (! is_array($parts) || empty($parts['host']) || ! in_array($parts['scheme'] ?? '', $schemes, true)
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)) !== []
            || ! preg_match('/\A[a-f0-9]{32}\z/', $board_id)
            || ! preg_match('/\A[a-f0-9]{64}\z/', $secret)) {
            return null;
        }

        return compact('callback', 'secret', 'board_id');
    }

    private function pending_login(): ?array
    {
        $settings = $this->settings();
        $cookie = $this->request->variable($this->config['cookie_name'] . '_' . self::COOKIE, '', false, request_interface::COOKIE);
        if ($settings === null || ! preg_match('/\A([a-f0-9]{64})\.([A-Za-z0-9_-]{43})\.([0-9]{1,12})\.([a-f0-9]{64})\z/', $cookie, $parts)
            || (int) $parts[3] <= time()) {
            return null;
        }

        $payload = $parts[1] . '.' . $parts[2] . '.' . $parts[3];

        return hash_equals($this->sign($payload, $settings), $parts[4]) ? $parts : null;
    }

    private function sign(string $payload, array $settings): string
    {
        return hash_hmac('sha256', 'phpback-login|' . $settings['board_id'] . '|' . $settings['callback'] . '|' . $payload, $settings['secret']);
    }

    private function get(string $name): string
    {
        return html_entity_decode($this->request->untrimmed_variable($name, '', true, request_interface::GET), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function post(string $name): string
    {
        return html_entity_decode($this->request->untrimmed_variable($name, '', true, request_interface::POST), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function error(string $code, int $status): JsonResponse
    {
        return new JsonResponse(['error' => $code], $status, self::HEADERS);
    }
}
