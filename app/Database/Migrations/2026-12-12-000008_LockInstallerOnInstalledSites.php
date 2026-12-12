<?php

namespace App\Database\Migrations;

use App\Controllers\Install;
use CodeIgniter\Database\Migration;

/**
 * Sites installed before the installer lock existed get it on upgrade, so
 * the installer stays closed even if the database later becomes
 * unreachable, without waiting for someone to open /install.
 */
class LockInstallerOnInstalledSites extends Migration
{
    public function up()
    {
        if ($this->db->table('users')->where('isadmin >', 0)->countAllResults() > 0) {
            Install::lock();
        }
    }

    public function down()
    {
        // The lock is removed by hand, to allow a reinstall.
    }
}
