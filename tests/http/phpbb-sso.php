<?php

declare(strict_types=1);

// Run only with the disposable phpBB Compose overlay.

final class SsoBrowser
{
    private CurlHandle $client;
    public string $location = '';

    public function __construct(int $appPort, int $forumPort)
    {
        $this->client = curl_init();
        curl_setopt_array($this->client, [
            CURLOPT_COOKIEFILE => '',
            CURLOPT_CONNECT_TO => ["127.0.0.1:{$appPort}:web:8080", "127.0.0.1:{$forumPort}:forum:80"],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
        ]);
    }

    public function request(string $url, int $expected, ?array $form = null, ?string $credentials = null, ?string $referer = null): string
    {
        curl_setopt($this->client, CURLOPT_URL, $url);
        curl_setopt($this->client, CURLOPT_USERPWD, $credentials);
        curl_setopt($this->client, CURLOPT_REFERER, $referer);
        if ($form === null) {
            curl_setopt($this->client, CURLOPT_HTTPGET, true);
        } else {
            curl_setopt($this->client, CURLOPT_POSTFIELDS, http_build_query($form));
        }

        $body = curl_exec($this->client);
        $status = curl_getinfo($this->client, CURLINFO_RESPONSE_CODE);
        check(is_string($body), curl_error($this->client));
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($status !== $expected) {
            $reason = $status === 200 ? trim(locate($body, '//form[@id="login"]//div[@class="error"]')) : '';
            throw new RuntimeException("{$path}: expected HTTP {$expected}, received {$status} {$reason}");
        }
        $this->location = (string) curl_getinfo($this->client, CURLINFO_REDIRECT_URL);

        return $body;
    }
}

function check(bool $valid, string $message): void
{
    if (! $valid) {
        throw new RuntimeException($message);
    }
}

function locate(string $markup, string $expression): string
{
    $document = new DOMDocument();
    $document->loadHTML($markup, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);

    return (new DOMXPath($document))->evaluate('string(' . $expression . ')');
}

function csrf(string $markup): array
{
    $token = locate($markup, '//input[@name="csrf_test_name"]/@value');
    check($token !== '', 'Missing PHPBack CSRF token.');

    return ['csrf_test_name' => $token];
}

function forumLogin(SsoBrowser $browser, string $forum, string $loginUrl, string $password): void
{
    $form = $browser->request($loginUrl, 200);
    $action = locate($form, '//form[@id="login"]/@action');
    check($action !== '', 'Forum login form missing.');
    $fields = ['username' => 'ForumAdmin', 'password' => $password, 'login' => 'Login'];
    foreach (['redirect', 'creation_time', 'form_token', 'sid'] as $name) {
        // phpBB may render the same hidden field twice. PHP uses the last value.
        $fields[$name] = locate($form, '(//form[@id="login"]//input[@name="' . $name . '"])[last()]/@value');
    }
    $action = str_starts_with($action, 'http') ? $action : $forum . '/' . ltrim($action, './');
    // phpBB's native form key requires the submission to arrive after its creation second.
    sleep(1);
    $browser->request($action, 302, $fields, null, $loginUrl);
}

function forumOAuthLogin(SsoBrowser $browser, string $forum, string $loginUrl, string $returnPath): void
{
    $form = $browser->request($loginUrl, 200);
    $link = locate($form, '//a[contains(@href, "/oauth/login/google")]/@href');
    check($link !== '', 'Forum OAuth login link missing.');
    $browser->request(str_starts_with($link, 'http') ? $link : $forum . '/' . ltrim($link, './'), 302);
    check(str_starts_with($browser->location, 'http://mock-oauth:8080/authorize?'), 'The forum did not use the local OAuth provider.');
    $browser->request($browser->location, 302);

    for ($i = 0; $i < 5 && parse_url($browser->location, PHP_URL_PATH) !== $returnPath; $i++) {
        check(str_starts_with($browser->location, $forum . '/'), 'Unexpected OAuth callback destination.');
        $browser->request($browser->location, 302);
    }

    check(parse_url($browser->location, PHP_URL_PATH) === $returnPath, 'The OAuth login returned to the wrong page.');
}

function confirmForumSignIn(SsoBrowser $browser, string $formUrl, string $choice = 'confirm'): void
{
    $form = $browser->request($formUrl, 200);
    check(str_contains($form, 'id="phpback-confirm"'), 'The forum confirmation form was not shown.');
    $fields = [$choice => '1'];
    foreach (['creation_time', 'form_token'] as $name) {
        $fields[$name] = locate($form, '//form[@id="phpback-confirm"]//input[@name="' . $name . '"]/@value');
        check($fields[$name] !== '', 'Missing forum confirmation token.');
    }
    sleep(1);
    $browser->request($formUrl, 302, $fields);
}

function grant(SsoBrowser $browser, string $forum, string $redirect): array
{
    $verifier = bin2hex(random_bytes(32));
    $browser->request($forum . '/app.php/phpback/authorize?' . http_build_query([
        'redirect_uri' => $redirect, 'state' => bin2hex(random_bytes(32)),
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ]), 302);
    confirmForumSignIn($browser, $browser->location);
    parse_str((string) parse_url($browser->location, PHP_URL_QUERY), $grant);
    check(! empty($grant['code']), 'The logged-in forum member did not receive a code.');

    return ['code' => $grant['code'], 'code_verifier' => $verifier, 'redirect_uri' => $redirect];
}

try {
    $appPort = (int) getenv('PHPBACK_LAB_PORT');
    $forumPort = (int) getenv('PHPBB_LAB_PORT');
    $secret = (string) getenv('PHPBACK_SSO_TEST_SECRET');
    check($appPort > 0 && $forumPort > 0 && $appPort !== $forumPort && $secret !== '', 'Run with the phpBB lab overlay.');
    $app = 'http://127.0.0.1:' . $appPort;
    $forum = 'http://127.0.0.1:' . $forumPort;
    $browser = new SsoBrowser($appPort, $forumPort);
    $admin = new SsoBrowser($appPort, $forumPort);
    $backchannel = new SsoBrowser($appPort, $forumPort);
    $password = 'phpbb-lab-test-password';
    $adminEmail = 'phpback-admin@example.invalid';
    $forumEmail = 'forum&admin@example.invalid';
    $forumDb = new PDO('sqlite:/var/phpbb-lab/forum.sqlite3');
    $forumDb->exec("UPDATE phpbb_config SET config_value = '1', is_dynamic = 1 WHERE config_name IN ('require_activation', 'email_enable')");
    $forumDb->prepare('UPDATE phpbb_users SET user_email = ? WHERE username_clean = ?')
        ->execute([htmlspecialchars($forumEmail, ENT_QUOTES, 'UTF-8'), 'forumadmin']);

    $install = $admin->request($app . '/install', 200);
    check(str_contains($install, 'Ready for a fresh installation'), 'Use a fresh PHPBack lab project.');
    $admin->request($app . '/install/run', 303, csrf($install) + [
        'action' => 'install', 'setup_token' => (string) getenv('PHPBACK_SETUP_TOKEN'),
        'site_title' => 'SSO smoke test', 'admin_name' => 'PHPBack Admin',
        'admin_email' => $adminEmail, 'admin_password' => $password,
    ]);
    $admin->request($app . '/adminaction/login', 303, csrf($admin->request($app . '/admin', 200)) + [
        'email' => $adminEmail, 'password' => $password,
    ]);
    $admin->request($app . '/adminaction/addcategory', 303, csrf($admin->request($app . '/admin/system', 200)) + [
        'name' => 'Forum feedback', 'description' => 'Category for the SSO lab.',
    ]);

    check(str_contains($browser->request($app . '/login', 200), 'Sign in with your forum account'), 'Forum sign-in button missing.');
    $browser->request($app . '/auth/phpbb', 302);
    $browser->request($browser->location, 302);
    forumLogin($browser, $forum, $browser->location, $password);
    $resumePath = parse_url($browser->location, PHP_URL_PATH);
    check($resumePath === '/app.php/phpback/resume', "Forum login did not resume PHPBack sign-in. Redirect path: {$resumePath}");
    confirmForumSignIn($browser, $browser->location);
    $browser->request($browser->location, 302);

    $home = html_entity_decode($browser->request($app . '/', 200), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    check(str_contains($home, 'ForumAdmin') && str_contains($home, '/action/resend-verification'), 'PHPBack did not sign in the new forum member.');

    $prefix = getenv('PHPBACK_HTTP_DB_PREFIX') ?: '';
    check(preg_match('/\A[a-zA-Z0-9_]*\z/', $prefix) === 1, 'Invalid lab table prefix.');
    $db = new mysqli(
        (string) getenv('MARIADB_HOST'), (string) getenv('MARIADB_USER'), (string) getenv('MARIADB_PASS'),
        'phpback', (int) getenv('MARIADB_PORT')
    );
    $member = $db->execute_query("SELECT id, isadmin, phpbb_user_id FROM `{$prefix}users` WHERE email = ?", [$forumEmail])->fetch_assoc();
    check($member !== null && (int) $member['isadmin'] === 0 && (int) $member['phpbb_user_id'] > 0, 'SSO did not create an ordinary member.');

    $verification = $db->execute_query("SELECT selector FROM `{$prefix}email_verifications` WHERE user_id = ?", [$member['id']])->fetch_assoc();
    check($verification !== null, 'SSO did not issue an email confirmation.');
    // Keep the real confirmation route in the smoke test without needing an SMTP service.
    $validator = bin2hex(random_bytes(32));
    $db->execute_query("UPDATE `{$prefix}email_verifications` SET hashed_validator = ? WHERE selector = ?", [
        hash('sha256', $validator), $verification['selector'],
    ]);
    $browser->request($app . '/verify-email/' . $verification['selector'] . '-' . $validator, 302);

    $ideaForm = $browser->request($app . '/postidea', 200);
    $category = locate($ideaForm, '//select[@name="category"]/option[normalize-space(.)="Forum feedback"]/@value');
    check($category !== '', 'Publication category missing.');
    $title = 'Idea from a forum member';
    $browser->request($app . '/action/newidea', 303, csrf($ideaForm) + [
        'title' => $title, 'description' => 'A proposal submitted after signing in through phpBB.',
        'category' => $category,
    ]);
    $profile = $app . '/profile/' . $member['id'];
    check($browser->location === $profile && str_contains($browser->request($profile, 200), $title), 'SSO member could not publish an idea.');

    $browser->request($app . '/action/logout', 303, csrf($browser->request($profile, 200)));
    $browser->request($app . '/auth/phpbb', 302);
    $browser->request($browser->location, 302);
    confirmForumSignIn($browser, $browser->location);
    check(str_starts_with($browser->location, $app . '/auth/phpbb/callback?'), 'Existing forum session was not reused.');
    $browser->request($browser->location, 302);
    check(str_contains($browser->request($profile, 200), $title), 'Second sign-in did not restore the original account.');

    $redirect = $app . '/auth/phpbb/callback';
    $exchange = $forum . '/app.php/phpback/exchange';
    $client = 'phpback:' . $secret;
    $browser->request($forum . '/app.php/phpback/authorize?' . http_build_query([
        'redirect_uri' => $redirect, 'state' => bin2hex(random_bytes(32)),
        'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256',
    ]), 302);
    $confirmUrl = $browser->location;
    $rejectedForm = $browser->request($confirmUrl, 200, ['form_token' => 'invalid', 'creation_time' => (string) time(), 'confirm' => '1']);
    check(str_contains($rejectedForm, 'id="phpback-confirm"') && str_contains($rejectedForm, 'role="alert"'),
        'The forum did not show a new confirmation form after rejecting its token.');
    confirmForumSignIn($browser, $confirmUrl, 'cancel');
    parse_str((string) parse_url($browser->location, PHP_URL_QUERY), $cancel);
    check(($cancel['error'] ?? '') === 'access_denied' && !isset($cancel['code']), 'Cancellation issued an authorization code.');
    $payload = grant($browser, $forum, $redirect);
    $backchannel->request($exchange, 401, $payload);
    $backchannel->request($exchange, 400, ['code_verifier' => str_repeat('0', 64)] + $payload, $client);
    $identity = json_decode($backchannel->request($exchange, 200, $payload, $client), true, flags: JSON_THROW_ON_ERROR);
    check($identity['user_id'] === (int) $member['phpbb_user_id'], 'The exchange returned the wrong forum member.');
    check($identity['email'] === $forumEmail, 'The forum returned an escaped email address.');
    check($identity['email_verified'] === false, 'The board setting alone confirmed the account email.');
    check(preg_match('/\A[a-f0-9]{32}\z/', $identity['board_id']) === 1, 'The forum did not return its installation ID.');
    $backchannel->request($exchange, 400, $payload, $client);

    $expired = grant($browser, $forum, $redirect);
    $forumDb->prepare('UPDATE phpbb_phpback_codes SET expires = 1 WHERE code_hash = ?')
        ->execute([hash('sha256', $expired['code'])]);
    $backchannel->request($exchange, 400, $expired, $client);

    $ordinaryLogin = new SsoBrowser($appPort, $forumPort);
    $ordinaryLogin->request($app . '/auth/phpbb', 302);
    $ordinaryLogin->request($ordinaryLogin->location, 302);
    forumLogin($ordinaryLogin, $forum, $forum . '/ucp.php?mode=login', $password);
    check(parse_url($ordinaryLogin->location, PHP_URL_PATH) !== '/app.php/phpback/resume', 'An ordinary forum login got redirected to PHPBack.');
    $ordinaryLogin->request($forum . '/app.php/phpback/resume', 400);

    $forumId = $identity['user_id'];
    $activationKey = bin2hex(random_bytes(16));
    $encodedEmail = htmlspecialchars($forumEmail, ENT_QUOTES, 'UTF-8');
    $forumDb->prepare('UPDATE phpbb_users SET user_type = 1, user_inactive_reason = 1, user_actkey = ?, user_actkey_expiration = ?, phpback_email_challenge = ? WHERE user_id = ?')
        ->execute([$activationKey, time() + 300, hash('sha256', $activationKey . "\0" . $encodedEmail), $forumId]);
    $activation = new SsoBrowser($appPort, $forumPort);
    $activation->request($forum . '/ucp.php?' . http_build_query(['mode' => 'activate', 'u' => $forumId, 'k' => $activationKey]), 200);
    $verified = json_decode($backchannel->request($exchange, 200, grant($browser, $forum, $redirect), $client), true, flags: JSON_THROW_ON_ERROR);
    check($verified['email_verified'] === true, 'An email confirmed with its own activation key was not recognised.');
    $forumDb->prepare('UPDATE phpbb_users SET user_email = ? WHERE user_id = ?')->execute(['changed@example.invalid', $forumId]);
    try {
        $changed = json_decode($backchannel->request($exchange, 200, grant($browser, $forum, $redirect), $client), true, flags: JSON_THROW_ON_ERROR);
        check($changed['email_verified'] === false, 'The old confirmation carried over to a changed email.');
    } finally {
        $forumDb->prepare('UPDATE phpbb_users SET user_email = ? WHERE user_id = ?')->execute([$encodedEmail, $forumId]);
    }

    $banned = grant($browser, $forum, $redirect);
    $forumDb->prepare('INSERT INTO phpbb_banlist (ban_userid, ban_start) VALUES (?, ?)')->execute([$forumId, time()]);
    $banId = $forumDb->lastInsertId();
    try {
        $backchannel->request($exchange, 403, $banned, $client);
    } finally {
        $forumDb->prepare('DELETE FROM phpbb_banlist WHERE ban_id = ?')->execute([$banId]);
    }

    $inactive = grant($browser, $forum, $redirect);
    $forumDb->prepare('UPDATE phpbb_users SET user_type = 1 WHERE user_id = ?')->execute([$forumId]);
    try {
        $backchannel->request($exchange, 403, $inactive, $client);
    } finally {
        $forumDb->prepare('UPDATE phpbb_users SET user_type = 3 WHERE user_id = ?')->execute([$forumId]);
    }

    if (getenv('PHPBACK_SSO_LOCAL_OAUTH') === '1') {
        $forumDb->prepare('INSERT INTO phpbb_oauth_accounts (user_id, provider, oauth_provider_id) VALUES (?, ?, ?)')
            ->execute([$forumId, 'google', 'phpback-local-oauth-account']);

        $oauthBrowser = new SsoBrowser($appPort, $forumPort);
        $oauthBrowser->request($app . '/auth/phpbb', 302);
        $oauthBrowser->request($oauthBrowser->location, 302);
        forumOAuthLogin($oauthBrowser, $forum, $oauthBrowser->location, '/app.php/phpback/resume');
        confirmForumSignIn($oauthBrowser, $oauthBrowser->location);
        $oauthBrowser->request($oauthBrowser->location, 302);

        $ideaForm = $oauthBrowser->request($app . '/postidea', 200);
        check(locate($ideaForm, '//form[@name="post-idea-form"]/@data-idea-draft') === $profile,
            'OAuth sign-in did not restore the linked PHPBack account.');

        $ordinaryOAuth = new SsoBrowser($appPort, $forumPort);
        $ordinaryOAuth->request($app . '/auth/phpbb', 302);
        $ordinaryOAuth->request($ordinaryOAuth->location, 302);
        forumOAuthLogin($ordinaryOAuth, $forum, $forum . '/ucp.php?mode=login', '/index.php');
        $ordinaryOAuth->request($forum . '/app.php/phpback/resume', 400);
        echo "Native OAuth sign-in passed using the local provider.\n";
    }

    echo "phpBB SSO passed. The forum member published an idea and signed back in to the same account.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
