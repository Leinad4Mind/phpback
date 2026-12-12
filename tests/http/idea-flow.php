<?php

declare(strict_types=1);

// Run against a fresh Compose project. Each client keeps its own session and CSRF cookie.
final class LabClient
{
    private CurlHandle $client;
    private string $token = '';
    public string $redirectPath = '';

    public function __construct(private int $port)
    {
        $this->client = curl_init();
        curl_setopt_array($this->client, [
            CURLOPT_COOKIEFILE     => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
        ]);
    }

    public function get(string $path): string
    {
        curl_setopt($this->client, CURLOPT_HTTPGET, true);
        $html = $this->request($path, 200);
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
        $this->token = '';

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
        'site_title' => 'PHPBack HTTP lab',
        'admin_name' => 'Lab Admin',
        'admin_email' => 'admin@example.invalid',
        'admin_password' => $password,
    ]);
    check(str_contains($admin->get('/install'), 'Installation Complete!'), 'Installer did not complete.');

    $admin->get('/admin');
    $admin->post('/adminaction/login', ['email' => 'admin@example.invalid', 'password' => $password]);
    $admin->get('/admin/system');
    $admin->post('/adminaction/addcategory', ['name' => 'Lab category', 'description' => 'For the HTTP smoke test']);

    $user->get('/register');
    $user->post('/action/register', ['email' => $email, 'name' => 'Lab Member', 'password' => $password, 'password2' => $password]);
    check($user->redirectPath === '/login/register', 'Registration did not complete.');
    $user->get('/login');
    $user->post('/action/login', ['email' => $email, 'password' => $password]);
    $category = find('/<option value="([1-9][0-9]*)"[^>]*>\s*Lab category\s*</', $user->get('/postidea'), 'Lab category missing from the idea form.');
    $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLBeAAAAABJRU5ErkJggg==', true);
    $user->post('/action/newidea', [
        'title' => $title,
        'description' => 'Please add keyboard shortcuts for common actions.',
        'category' => $category,
        'tags' => 'usability, keyboard',
        'attachment' => new CURLStringFile($image, 'shortcut.png', 'image/png'),
    ]);
    check(str_starts_with($user->redirectPath, '/profile/'), 'Idea submission did not redirect to the profile.');
    $ideaLink = '~href="[^"]*/idea/([0-9]+)[^"]*"[^>]*>\s*' . preg_quote($title, '~') . '\s*</a>~';
    $ideaId = (int) find($ideaLink, $user->get($user->redirectPath), 'Created idea missing from the profile.');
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
    $user->get($ideaPath);
    $unvote = json_decode($user->post('/action/unvote', ['id' => $vote['userVoteId']], true), true, flags: JSON_THROW_ON_ERROR);
    check($unvote['success'] && $unvote['totalVotes'] === 0, 'Withdrawing the vote did not restore the total.');

    echo "HTTP checks passed. Idea: {$ideaPath}; attachment: {$attachmentPath}" . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
