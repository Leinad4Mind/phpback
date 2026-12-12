<?php

namespace App\Models;

/** Email confirmation links, valid for 48 hours. */
class EmailVerificationModel extends SelectorTokenModel
{
    protected $table = 'email_verifications';

    protected int $lifetime = 48 * 3600;
}
