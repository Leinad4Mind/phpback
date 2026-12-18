<?php

declare(strict_types=1);

// Local test provider, available only on the optional lab's Docker network.
const CLIENT_ID = 'phpback-lab-client';
const CLIENT_SECRET = 'phpback-lab-secret';
const IDENTITY = 'phpback-local-oauth-account';

function respond(array $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
}

function validCallback(string $callback): bool
{
    $parts = parse_url($callback);

    return is_array($parts)
        && ($parts['scheme'] ?? '') === 'http'
        && ($parts['host'] ?? '') === '127.0.0.1'
        && ($parts['port'] ?? 0) === (int) getenv('PHPBB_LAB_PORT')
        && in_array($parts['path'] ?? '', [
            '/app.php/user/oauth/authenticate/google',
            '/app.php/oauth/authenticate/google',
        ], true)
        && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment']);
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$codeFile = sys_get_temp_dir() . '/phpback-lab-oauth-code';
$tokenFile = sys_get_temp_dir() . '/phpback-lab-oauth-token';

if ($path === '/authorize' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $callback = (string) ($_GET['redirect_uri'] ?? '');
    $state = (string) ($_GET['state'] ?? '');
    if (($_GET['client_id'] ?? '') !== CLIENT_ID || !validCallback($callback) || $state === '') {
        respond(['error' => 'invalid_request'], 400);
    }

    $code = bin2hex(random_bytes(32));
    file_put_contents($codeFile, hash('sha256', $code), LOCK_EX);
    header('Location: ' . $callback . (str_contains($callback, '?') ? '&' : '?') . http_build_query([
        'code' => $code, 'state' => $state,
    ]));
    exit;
}

if ($path === '/token' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = (string) ($_POST['code'] ?? '');
    if (($_POST['client_id'] ?? '') !== CLIENT_ID || ($_POST['client_secret'] ?? '') !== CLIENT_SECRET
        || ($_POST['grant_type'] ?? '') !== 'authorization_code' || !validCallback((string) ($_POST['redirect_uri'] ?? ''))
        || !is_file($codeFile) || !hash_equals((string) file_get_contents($codeFile), hash('sha256', $code))) {
        respond(['error' => 'invalid_grant'], 400);
    }

    unlink($codeFile);
    $token = bin2hex(random_bytes(32));
    file_put_contents($tokenFile, $token, LOCK_EX);
    respond(['access_token' => $token, 'expires_in' => 3600, 'token_type' => 'Bearer']);
}

if ($path === '/userinfo' && $_SERVER['REQUEST_METHOD'] === 'GET' && is_file($tokenFile)) {
    $token = (string) file_get_contents($tokenFile);
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (hash_equals('Bearer ' . $token, $authorization) || hash_equals('OAuth ' . $token, $authorization)) {
        respond(['id' => IDENTITY, 'email' => 'oauth-lab@example.invalid']);
    }
}

respond(['error' => 'invalid_request'], 400);
