<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

class PhpbbSso extends BaseConfig
{
    public string $forumUrl = '';
    public string $exchangeUrl = '';
    public string $clientSecret = '';
    public string $expectedBoardId = '';
    public bool $allowHttp = false;

    public function callbackUrl(): string
    {
        return site_url('auth/phpbb/callback');
    }

    public function endpoint(string $action): string
    {
        return rtrim($this->forumUrl, '/') . '/app.php/phpback/' . $action;
    }

    public function tokenUrl(): string
    {
        return $this->exchangeUrl ?: $this->endpoint('exchange');
    }

    public function isConfigured(): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/', $this->clientSecret) === 1
            && ($this->expectedBoardId === '' || preg_match('/\A[a-f0-9]{32}\z/', $this->expectedBoardId) === 1)
            && $this->validUrl($this->forumUrl)
            && $this->validUrl($this->tokenUrl())
            && $this->validUrl($this->callbackUrl());
    }

    private function validUrl(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ! empty($parts['host'])
            && in_array($parts['scheme'] ?? '', $this->allowHttp ? ['https', 'http'] : ['https'], true)
            && array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts)) === [];
    }
}
