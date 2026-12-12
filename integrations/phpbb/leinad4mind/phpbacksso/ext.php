<?php

namespace leinad4mind\phpbacksso;

class ext extends \phpbb\extension\base
{
    public function is_enableable()
    {
        return PHP_VERSION_ID >= 80200
            && phpbb_version_compare($this->container->get('config')['version'], '3.3.19', '>=')
            && phpbb_version_compare($this->container->get('config')['version'], '4.0.0-dev', '<');
    }
}
