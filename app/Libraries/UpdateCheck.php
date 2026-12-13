<?php

namespace App\Libraries;

use Config\UpdateCheck as UpdateCheckConfig;

/**
 * Looks up the latest published release on GitHub. The answer is cached so
 * the request runs at most a few times a day, and a failure never breaks the
 * page that asked.
 */
class UpdateCheck
{
    private const CACHE_KEY = 'phpback_latest_release';
    private const FRESH = 21600;
    private const RETRY = 3600;

    public function __construct(private ?UpdateCheckConfig $config = null)
    {
        $this->config ??= config(UpdateCheckConfig::class);
    }

    /** The latest release when it is newer than $current, otherwise null. */
    public function newerThan(string $current): ?string
    {
        $latest = $this->latest();

        return $latest !== null && version_compare($latest, $current, '>') ? $latest : null;
    }

    public function releaseUrl(string $version): string
    {
        return 'https://github.com/' . $this->config->repository . '/releases/tag/v' . $version;
    }

    private function latest(): ?string
    {
        if (! $this->config->enabled) {
            return null;
        }
        $cached = cache(self::CACHE_KEY);
        if (is_string($cached)) {
            return $cached === '' ? null : $cached;
        }

        $latest = $this->fetch();
        // Remember failures too, so an unreachable GitHub does not slow every visit.
        cache()->save(self::CACHE_KEY, $latest ?? '', $latest === null ? self::RETRY : self::FRESH);

        return $latest;
    }

    private function fetch(): ?string
    {
        try {
            $response = service('curlrequest')->get('https://api.github.com/repos/' . $this->config->repository . '/releases/latest', [
                'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'PHPBack update check'],
                'timeout' => 3,
                'connect_timeout' => 2,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
            $body = $response->getStatusCode() === 200 ? json_decode($response->getBody(), true) : null;
        } catch (\Exception) {
            return null;
        }
        $tag = is_array($body) ? ($body['tag_name'] ?? null) : null;

        return is_string($tag) && preg_match('/\Av?(\d+\.\d+\.\d+)\z/', $tag, $matches) ? $matches[1] : null;
    }
}
