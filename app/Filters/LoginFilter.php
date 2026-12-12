<?php

namespace App\Filters;

use App\Models\UserModel;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Requires an authenticated user session for the route it guards.
 *
 * Session contract (set on login in App\Controllers\Action::login):
 *   isLoggedIn (bool), userid (int), username, email, isadmin (int level),
 *   role (string), role_id (int).
 */
class LoginFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $userId = current_user_id();
        if (! is_logged_in() || $userId === null) {
            return redirect()->to('login');
        }

        $user = model(UserModel::class)->findUser($userId);
        if ($user === null || ! phpback_session_current($user)) {
            phpback_logout();
            return redirect()->to('login');
        }
        if (UserModel::activeBanDays($user) !== null) {
            phpback_logout();
            return service('response')->setStatusCode(403);
        }

        phpback_sync_role($user);
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
