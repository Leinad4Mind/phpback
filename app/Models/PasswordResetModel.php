<?php

namespace App\Models;

/** Links to choose a new password, valid for one hour. */
class PasswordResetModel extends SelectorTokenModel
{
    protected $table = 'password_resets';

    protected int $lifetime = 3600;
}
