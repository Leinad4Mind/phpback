<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * The System Settings page asks GitHub for the latest PHPBack release and
 * flags a newer one. Set `updatecheck.enabled = false` in .env to stop it,
 * for example on a server without outbound internet access.
 */
class UpdateCheck extends BaseConfig
{
    public bool $enabled = true;
    public string $repository = 'Leinad4Mind/phpback';
}
