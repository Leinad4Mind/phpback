<?php

use App\Models\UserModel;

/**
 * PHPBack view/session helpers.
 *
 * Consolidates the three inconsistent legacy role mechanisms
 * (auth_helper::is_admin, common::isAdmin/hasRole, RoleFilter) into one
 * session-based source of truth. Authorization for routes is enforced by
 * App\Filters\AdminFilter / LoginFilter; these helpers are for the views.
 */

if (! function_exists('is_logged_in')) {
    function is_logged_in(): bool
    {
        return (bool) session()->get('isLoggedIn');
    }
}

if (! function_exists('current_user_id')) {
    function current_user_id(): ?int
    {
        $id = session()->get('userid');

        return $id === null ? null : (int) $id;
    }
}

if (! function_exists('current_username')) {
    function current_username(): ?string
    {
        return session()->get('username');
    }
}

if (! function_exists('is_founder')) {
    /** The founder account (#1), always a full administrator. */
    function is_founder(): bool
    {
        return is_logged_in() && current_user_id() === UserModel::FOUNDER_ID && (int) session()->get('isadmin') >= 3;
    }
}

if (! function_exists('is_admin')) {
    /**
     * True when the current session has at least the given admin level.
     * Levels mirror the legacy 1.3.x `isadmin` privilege levels.
     */
    function is_admin(int $level = 1): bool
    {
        return is_logged_in() && (int) session()->get('isadmin') >= $level;
    }
}

if (! function_exists('phpback_login')) {
    /**
     * Establishes an authenticated session. Regenerates the session id first
     * to prevent session fixation.
     */
    function phpback_login(object $user): void
    {
        $session = session();
        $session->regenerate(true);
        $session->set([
            'isLoggedIn' => true,
            'userid'     => (int) $user->id,
            'username'   => $user->name,
            'email'      => $user->email,
            'auth_stamp' => phpback_auth_stamp($user),
        ]);
        phpback_sync_role($user);
    }
}

if (! function_exists('phpback_auth_stamp')) {
    /**
     * The password hash and session version invalidate earlier sessions
     * when credentials are changed or a sign-in method is revoked.
     */
    function phpback_auth_stamp(object $user): string
    {
        $version = $user->auth_version ?? null;

        return hash('sha256', 'phpback-session|' . $user->pass . ($version === null ? '' : '|' . $version));
    }
}

if (! function_exists('phpback_session_current')) {
    /**
     * False when the account's password changed after this session signed in.
     * Sessions opened before stamps existed adopt the current one.
     */
    function phpback_session_current(object $user): bool
    {
        $stamp = session()->get('auth_stamp');
        if (! is_string($stamp)) {
            if (($user->auth_version ?? null) !== null) {
                return false;
            }
            session()->set('auth_stamp', phpback_auth_stamp($user));

            return true;
        }

        return hash_equals($stamp, phpback_auth_stamp($user));
    }
}

if (! function_exists('phpback_sync_role')) {
    function phpback_sync_role(object $user): void
    {
        $level = (int) $user->isadmin;
        session()->set([
            'isadmin'        => $level,
            'role_id'        => (int) ($user->role_id ?? 0),
            'role'           => $level > 0 ? 'Admin' : 'User',
            'email_verified' => UserModel::isEmailVerified($user),
        ]);
    }
}

if (! function_exists('can_ban_user')) {
    function can_ban_user(int $id, int $level): bool
    {
        return $id > UserModel::FOUNDER_ID && is_admin($level > 0 ? 3 : 2);
    }
}

if (! function_exists('phpback_logout')) {
    function phpback_logout(): void
    {
        session()->destroy();
    }
}

if (! function_exists('phpback_slug')) {
    function phpback_slug(string $name): string
    {
        static $transliterator;
        $transliterator ??= Transliterator::create('Any-Latin; Latin-ASCII');

        $latin = $transliterator?->transliterate($name);
        $slug = url_title(is_string($latin) ? $latin : $name, '-', true);

        return trim(preg_replace('/[^a-z0-9_-]/', '', $slug), '-');
    }
}

if (! function_exists('phpback_named_url')) {
    function phpback_named_url(string $path, string $name): string
    {
        $slug = phpback_slug($name);

        return base_url($slug === '' ? $path : $path . '/' . $slug);
    }
}

if (! function_exists('link_idea_logs')) {
    /**
     * Safely escapes log content and links the idea if idea_id is present.
     */
    function link_idea_logs(object $log): string
    {
        $escaped = esc($log->content);
        if (!empty($log->idea_id)) {
            $url = base_url('idea/' . $log->idea_id);
            $linkText = !empty($log->idea_title) ? '#' . (int)$log->idea_id . ' - ' . esc($log->idea_title) : '#' . (int)$log->idea_id;
            $link = '<a href="' . esc($url) . '" class="text-primary hover:underline" title="' . esc($log->idea_title ?? '') . '">' . $linkText . '</a>';
            // Replace only the first instance of #idea_id in case there are multiple, but there's typically one.
            $escaped = preg_replace('/#' . preg_quote((string)$log->idea_id, '/') . '/', $link, $escaped, 1);
        }

        if (!empty($log->toid) && !empty($log->user_name)) {
            $userName = esc($log->user_name);
            $userUrl = base_url('profile/' . $log->toid);
            $userLink = '<a href="' . esc($userUrl) . '" class="text-primary hover:underline">' . $userName . '</a>';
            
            // Try to replace the user name at the end of the string first
            $replaced = preg_replace('/' . preg_quote($userName, '/') . '$/', $userLink, $escaped, 1);
            if ($replaced === $escaped) {
                // If it wasn't at the end, replace the first occurrence
                $escaped = preg_replace('/\b' . preg_quote($userName, '/') . '\b/', $userLink, $escaped, 1);
            } else {
                $escaped = $replaced;
            }
        }

        return $escaped;
    }
}
