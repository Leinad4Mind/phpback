<?php

namespace App\Filters;

use App\Models\UserModel;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Requires an admin session with at least the given privilege level.
 *
 * Usage in Routes: ['filter' => 'admin:1'] (view), 'admin:2' (users),
 * 'admin:3' (system). Levels mirror the legacy 1.3.x `isadmin` column so
 * that an upgraded database keeps working without re-assigning privileges.
 */
class AdminFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $required = 1;
        if (is_array($arguments) && isset($arguments[0]) && ctype_digit((string) $arguments[0])) {
            $required = (int) $arguments[0];
        }

        $userId = current_user_id();
        if (! is_logged_in() || $userId === null) {
            return redirect()->to('admin')->with('error', 'noadmin');
        }

        $user = model(UserModel::class)->findUser($userId);
        if ($user === null || ! phpback_session_current($user)) {
            phpback_logout();
            return redirect()->to('admin')->with('error', 'noadmin');
        }
        if (($days = UserModel::activeBanDays($user)) !== null) {
            phpback_logout();
            return redirect()->to('login/banned/' . $days);
        }

        phpback_sync_role($user);
        if (! is_admin($required)) {
            return redirect()->to('admin')->with('error', 'noadmin');
        }
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
