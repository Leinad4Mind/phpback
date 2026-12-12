<?php

declare(strict_types=1);

// Run against a fresh Compose project. Each client keeps its own session and CSRF cookie.
final class LabClient
{
    private CurlHandle $client;
    private string $token = '';
    public string $redirectPath = '';
    public string $redirectQuery = '';
    public string $contentType = '';
    public array $headers = [];

    public function __construct(private int $port)
    {
        $this->client = curl_init();
        curl_setopt_array($this->client, [
            CURLOPT_COOKIEFILE     => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HEADERFUNCTION => function (CurlHandle $client, string $line): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $this->headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $this->headers[strtolower($name)] = trim($value);
                }

                return strlen($line);
            },
        ]);
    }

    public function get(string $path, int $expectedStatus = 200): string
    {
        curl_setopt($this->client, CURLOPT_HTTPGET, true);
        $html = $this->request($path, $expectedStatus);
        preg_match('/name="csrf_test_name"\s+value="([^"]+)"/', $html, $matches);
        $this->token = $matches[1] ?? '';

        return $html;
    }

    /** @param array<string, string|int|CURLStringFile> $fields */
    public function post(string $path, array $fields, bool $json = false): string
    {
        check($this->token !== '', "Missing CSRF token before {$path}");
        curl_setopt($this->client, CURLOPT_POSTFIELDS, ['csrf_test_name' => $this->token] + $fields);
        curl_setopt($this->client, CURLOPT_HTTPHEADER, $json ? ['Accept: application/json'] : []);
        $body = $this->request($path, $json ? 200 : 303);
        curl_setopt($this->client, CURLOPT_HTTPHEADER, []);
        $this->token = $json ? (json_decode($body, true)['csrfHash'] ?? '') : '';

        return $body;
    }

    private function request(string $path, int $expectedStatus): string
    {
        curl_setopt($this->client, CURLOPT_URL, "http://web:{$this->port}" . $path);
        $body = curl_exec($this->client);
        $status = curl_getinfo($this->client, CURLINFO_RESPONSE_CODE);
        check(is_string($body), "{$path}: " . curl_error($this->client));
        check($status === $expectedStatus, "{$path}: expected HTTP {$expectedStatus}, received {$status}");
        $location = curl_getinfo($this->client, CURLINFO_REDIRECT_URL);
        $this->redirectPath = (string) parse_url((string) $location, PHP_URL_PATH);
        $this->redirectQuery = (string) parse_url((string) $location, PHP_URL_QUERY);
        $this->contentType = (string) curl_getinfo($this->client, CURLINFO_CONTENT_TYPE);

        return $body;
    }
}

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function find(string $pattern, string $html, string $message): string
{
    check(preg_match($pattern, html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches) === 1, $message);

    return $matches[1];
}

function confirmLabMember(LabClient $client, string $email): void
{
    $prefix = getenv('PHPBACK_HTTP_DB_PREFIX') ?: '';
    check(preg_match('/\A[a-zA-Z0-9_]*\z/', $prefix) === 1, 'Invalid lab table prefix.');
    $db = new mysqli(
        getenv('MARIADB_HOST') ?: 'db',
        getenv('MARIADB_USER') ?: 'root',
        getenv('MARIADB_PASS') ?: '',
        'phpback',
        (int) (getenv('MARIADB_PORT') ?: 3306)
    );
    $verification = $db->execute_query(
        "SELECT v.selector FROM `{$prefix}email_verifications` v JOIN `{$prefix}users` u ON u.id = v.user_id WHERE u.email = ?",
        [$email]
    )->fetch_assoc();
    check($verification !== null, 'Registration did not issue an email confirmation token.');

    // Use a known validator for this disposable account so the HTTP test needs no mail server.
    $validator = bin2hex(random_bytes(32));
    $db->execute_query(
        "UPDATE `{$prefix}email_verifications` SET hashed_validator = ? WHERE selector = ?",
        [hash('sha256', $validator), $verification['selector']]
    );
    $client->get('/verify-email/' . $verification['selector'] . '-' . $validator, 302);
    check(str_contains($client->get('/'), 'your email address is confirmed'), 'Email confirmation did not complete.');
}

try {
    $port = (int) (getenv('PHPBACK_HTTP_PORT') ?: 8080);
    $admin = new LabClient($port);
    $user = new LabClient($port);
    $email = 'member@example.invalid';
    $password = 'lab-test-password';
    $title = 'Add keyboard shortcuts';

    check(str_contains($admin->get('/install'), 'Ready for a fresh installation'), 'Use a fresh lab project for this test.');
    $admin->post('/install/run', [
        'action' => 'install',
        'setup_token' => (string) getenv('PHPBACK_SETUP_TOKEN'),
        'site_title' => 'PHPBack HTTP lab',
        'admin_name' => 'Lab Admin',
        'admin_email' => 'admin@example.invalid',
        'admin_password' => $password,
    ]);
    check(str_contains($admin->get('/install'), 'Installation Complete!'), 'Installer did not complete.');

    $admin->get('/admin');
    $admin->post('/adminaction/login', ['email' => 'admin@example.invalid', 'password' => $password]);
    $appearancePath = '/admin/system?tab=appearance';
    $logoPath = '/appearance/logo';
    $themePath = '/appearance/theme';
    $logo = '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><circle cx="16" cy="16" r="16"/></svg>';

    check(str_contains(html_entity_decode($admin->get('/admin/dashboard')), '/img/phpback.svg'), 'The panel is missing its default logo.');
    $appearance = $admin->get($appearancePath);
    check(str_contains($appearance, 'id="appearance-panel" class="block"'), 'The Appearance tab is not selected.');
    $examplePath = find('~href="[^"]*(/themes/phpback-theme-example\.css)" download="phpback-theme-example\.css"~', $appearance, 'The template download is missing.');
    $css = $user->get($examplePath);
    check(str_starts_with($user->contentType, 'text/css') && str_contains($css, ':root') && str_contains($css, '.dark'), 'The template is not served as a stylesheet with both palettes.');
    $admin->post('/adminaction/appearance/logo', ['asset' => new CURLStringFile($logo, 'logo.svg', 'image/svg+xml')]);
    check($admin->redirectPath === '/admin/system' && $admin->redirectQuery === 'tab=appearance', 'The logo upload did not return to Appearance.');
    $admin->get($appearancePath);
    $admin->post('/adminaction/appearance/theme', ['asset' => new CURLStringFile($css, basename($examplePath), 'text/css')]);
    check(str_contains($admin->get($appearancePath), 'Download active CSS'), 'The active theme is missing from Appearance.');
    check($user->get($logoPath) === $logo && $user->contentType === 'image/svg+xml', 'The logo is not served as the uploaded image.');
    check(str_contains($user->headers['content-security-policy'] ?? '', 'sandbox'), 'Direct access to an uploaded SVG is not sandboxed.');
    check($user->get($themePath) === $css && str_starts_with($user->contentType, 'text/css'), 'The theme is not served as CSS.');

    $home = $user->get('/');
    $dashboard = $admin->get('/admin/dashboard');
    foreach ([$home, $dashboard] as $page) {
        $page = html_entity_decode($page);
        check(str_contains($page, $logoPath) && str_contains($page, $themePath), 'The custom appearance is missing.');
    }
    $adminLogin = html_entity_decode($user->get('/admin'));
    check(str_contains($adminLogin, $logoPath) && ! str_contains($adminLogin, $themePath), 'Admin sign-in should keep its default styles.');
    $appearance = html_entity_decode($admin->get($appearancePath));
    check(! preg_match('~<link rel="stylesheet" href="[^"]*/appearance/theme"~', $appearance), 'System settings should keep their default styles.');

    $admin->post('/adminaction/appearance/logo', ['asset' => new CURLStringFile('This is not a PNG', 'logo.png', 'image/png')]);
    check(str_contains($admin->get($appearancePath), 'Choose a valid SVG'), 'An invalid logo was not rejected.');
    check($user->get($logoPath) === $logo, 'A rejected upload replaced the active logo.');

    $css = ':root { --primary: 265 60% 45%; }';
    $admin->post('/adminaction/appearance/theme', ['asset' => new CURLStringFile($css, 'replacement.css', 'text/css')]);
    check($user->get($themePath) === $css, 'The replacement stylesheet was not applied.');

    $admin->get('/admin/system');
    $admin->post('/adminaction/addcategory', ['name' => 'Lab category', 'description' => 'For the HTTP smoke test']);

    $user->get('/register');
    $user->post('/action/register', ['email' => $email, 'name' => 'Lab Member', 'password' => $password, 'password2' => $password]);
    check($user->redirectPath === '/login/register', 'Registration did not complete.');
    confirmLabMember($user, $email);
    $user->get('/login');
    $user->post('/action/login', ['email' => $email, 'password' => $password]);
    $user->get('/');
    $user->post('/adminaction/appearance/theme', ['operation' => 'remove']);
    check($user->redirectPath === '/admin' && $user->get($themePath) === $css, 'A member could remove the theme.');

    $admin->get($appearancePath);
    $admin->post('/adminaction/appearance/logo', ['operation' => 'remove']);
    $user->get($logoPath, 404);
    $admin->get($appearancePath);
    $admin->post('/adminaction/appearance/theme', ['operation' => 'remove']);
    $user->get($themePath, 404);
    $dashboard = html_entity_decode($admin->get('/admin/dashboard'));
    check(str_contains($dashboard, '/img/phpback.svg') && ! str_contains($dashboard, $themePath), 'Default appearance was not restored.');

    $category = find('/<option value="([1-9][0-9]*)"[^>]*>\s*Lab category\s*</', $user->get('/postidea'), 'Lab category missing from the idea form.');
    $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLBeAAAAABJRU5ErkJggg==', true);
    $revision = bin2hex(random_bytes(16));
    $description = '<p>Please add <a href="https://example.invalid/shortcuts">keyboard shortcuts</a> for common actions.</p>';
    $preview = json_decode($user->post('/action/preview-idea', ['description' => $description], true), true, flags: JSON_THROW_ON_ERROR);
    check($preview['success'] && str_contains($preview['description'], 'href="https://example.invalid/shortcuts"'), 'The preview did not preserve the link.');
    $user->post('/action/newidea', [
        'title' => $title,
        'description' => $description,
        'category' => $category,
        'tags' => 'usability, keyboard',
        'attachment' => new CURLStringFile($image, 'shortcut.png', 'image/png'),
        'draft_revision' => $revision,
    ]);
    check(str_starts_with($user->redirectPath, '/profile/'), 'Idea submission did not redirect to the profile.');
    $memberProfile = $user->redirectPath;
    $ideaLink = '~href="[^"]*/idea/([0-9]+)[^"]*"[^>]*>\s*' . preg_quote($title, '~') . '\s*</a>~';
    $profilePage = $user->get($memberProfile);
    check(str_contains($profilePage, 'data-draft-revision="' . $revision . '"'), 'Publishing did not acknowledge the submitted draft revision.');
    $ideaId = (int) find($ideaLink, $profilePage, 'Created idea missing from the profile.');
    $ideaPath = '/idea/' . $ideaId;
    $editForm = $user->get('/editidea/' . $ideaId);
    $version = find('/name="version" value="([^"]+)"/', $editForm, 'Idea edit form is missing its version.');
    $updatedTitle = 'Add configurable keyboard shortcuts';
    $updatedDescription = 'Please let members configure their own keyboard shortcuts.';
    $user->post('/action/editidea/' . $ideaId, [
        'version' => $version,
        'title' => $updatedTitle,
        'description' => $updatedDescription,
    ]);
    check($user->redirectPath === $ideaPath, 'The edit did not return to the idea.');

    $admin->get($ideaPath);
    $admin->post('/adminaction/approveidea', ['id' => $ideaId]);
    $admin->get($ideaPath);
    $status = json_decode($admin->post('/adminaction/ideastatus', ['id' => $ideaId, 'status' => 'planned'], true), true, flags: JSON_THROW_ON_ERROR);
    check($status['success'] && $status['newStatus'] === 'planned', 'The idea status did not change.');

    $idea = $user->get($ideaPath);
    check(str_contains($idea, $updatedTitle) && str_contains($idea, $updatedDescription), 'The edited text is missing.');
    check(str_contains($idea, 'usability'), 'The idea tag is missing.');
    $attachmentPath = find('~href="[^"]*(/download/attachment/[0-9]+)"~', $idea, 'Attachment link not found.');
    check($user->get($attachmentPath) === $image, 'Attachment download did not match the upload.');
    $user->get($ideaPath);
    $comment = json_decode($user->post('/action/comment', ['idea_id' => $ideaId, 'content' => 'This would be useful.'], true), true, flags: JSON_THROW_ON_ERROR);
    check($comment['success'] && str_contains(html_entity_decode($user->get($ideaPath)), 'This would be useful.'), 'The comment was not saved.');

    $vote = json_decode($user->post('/action/vote', ['ideaid' => $ideaId, 'votes' => 3], true), true, flags: JSON_THROW_ON_ERROR);
    check($vote['success'] && $vote['totalVotes'] === 3 && $vote['userVoteId'] !== null, 'The vote did not increase the total.');
    $user->post('/action/follow-idea/' . $ideaId, ['follow' => '1']);
    $followingPage = $user->get($ideaPath);
    check(str_contains($followingPage, 'Unfollow idea') && str_contains($followingPage, 'Your votes, 3'), 'The user did not follow the idea with their vote intact.');
    $unvote = json_decode($user->post('/action/unvote', ['id' => $vote['userVoteId']], true), true, flags: JSON_THROW_ON_ERROR);
    check($unvote['success'] && $unvote['totalVotes'] === 0, 'Withdrawing the vote did not restore the total.');
    $user->post('/action/follow-idea/' . $ideaId, ['follow' => '0']);
    $unfollowedPage = $user->get($ideaPath);
    check(str_contains($unfollowedPage, 'Follow idea') && ! str_contains($unfollowedPage, 'Unfollow idea'), 'The user could not unfollow the idea.');

    $memberId = (int) find('~^/profile/([0-9]+)~', $memberProfile, 'The member profile is missing.');
    check(str_contains(html_entity_decode($admin->get('/profile/' . $memberId)), '"triggerText":"Delete account"'), 'The account deletion action is missing.');
    $admin->post('/adminaction/deleteuser', ['id' => $memberId]);
    check($admin->redirectPath === '/admin/users', 'Account deletion did not return to user management.');
    check(str_contains($admin->get('/admin/users'), 'The account was deleted.'), 'The deleted account was not acknowledged.');
    check(str_contains($user->get($ideaPath), 'Deleted account'), 'The idea did not retain its content under a deleted author.');

    echo "HTTP checks passed. Idea: {$ideaPath}; attachment: {$attachmentPath}" . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
