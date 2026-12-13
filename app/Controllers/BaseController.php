<?php

namespace App\Controllers;

use App\Models\AppearanceAssetModel;
use App\Models\CategoryModel;
use App\Models\EmailVerificationModel;
use App\Models\RememberTokenModel;
use App\Models\SettingModel;
use App\Models\UserModel;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * BaseController provides a convenient place for loading components
 * and performing functions that are needed by all your controllers.
 *
 * Extend this class in any new controllers:
 * ```
 *     class Home extends BaseController
 * ```
 *
 * For security, be sure to declare any new methods as protected or private.
 */
abstract class BaseController extends Controller
{
    /**
     * Be sure to declare properties for any property fetch you initialized.
     * The creation of dynamic property is deprecated in PHP 8.2.
     */

    // protected $session;

    /**
     * An array of helpers to be loaded automatically upon
     * class instantiation. These helpers will be available
     * to all other controllers that extend BaseController.
     *
     * @var list<string>
     */
    protected $helpers = ['url', 'form', 'text', 'html', 'common', 'vite', 'purifier'];

    /**
     * @return void
     */
    public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger)
    {
        // Load here all helpers you want to be available in your controllers that extend BaseController.
        // Caution: Do not put the this below the parent::initController() call below.
        // $this->helpers = ['form', 'url'];

        // Caution: Do not edit this line.
        parent::initController($request, $response, $logger);

        // Preload any models, libraries, etc, here.
        // $this->session = service('session');
    }

    /**
     * Translation array for the configured language, merged over English so
     * keys missing from a language pack fall back to the English string.
     *
     * @return array<string, string>
     */
    protected function langArray(): array
    {
        // One entry per language: a long-running worker (CodeIgniter worker
        // mode) follows a language change instead of keeping the first one.
        static $cache = [];

        $language = preg_replace('/[^a-z\-]/', '', strtolower((string) model(SettingModel::class)->get('language') ?: 'english'));
        if (isset($cache[$language])) {
            return $cache[$language];
        }

        $base    = APPPATH . 'Language' . DIRECTORY_SEPARATOR . 'phpback' . DIRECTORY_SEPARATOR;
        $english = is_file($base . 'english.php') ? require $base . 'english.php' : [];
        $file    = $base . $language . '.php';

        return $cache[$language] = is_file($file) && $language !== 'english'
            ? array_merge($english, require $file)
            : $english;
    }

    /**
     * Language packs available in app/Language/phpback, as slug => native name.
     *
     * @return array<string, string>
     */
    protected function availableLanguages(): array
    {
        $languages = [];
        foreach (glob(APPPATH . 'Language/phpback/*.php') ?: [] as $file) {
            $pack = require $file;
            $slug = basename($file, '.php');
            $languages[$slug] = (string) ($pack['lang_name'] ?? ucfirst($slug));
        }
        ksort($languages);

        return $languages;
    }

    /**
     * Data shared by every public page (site title, categories, translations).
     *
     * @return array<string, mixed>
     */
    protected function defaultData(): array
    {
        $lang = $this->langArray();

        return [
            'title'      => (string) model(SettingModel::class)->get('title'),
            'categories' => model(CategoryModel::class)->getAllKeyed(),
            'lang'       => $lang,
            'langCode'   => (string) ($lang['lang_code'] ?? 'en'),
            'langDir'    => (string) ($lang['lang_dir'] ?? 'ltr'),
        ] + $this->appearanceData();
    }

    /** @return array{customLogoUrl: ?string, customCssUrl: ?string} */
    protected function appearanceData(): array
    {
        $active = model(AppearanceAssetModel::class)->activeKinds();

        return [
            'customLogoUrl' => in_array('logo', $active, true) ? site_url('appearance/logo') : null,
            'customCssUrl' => in_array('theme', $active, true) ? site_url('appearance/theme') : null,
        ];
    }

    /**
     * Renders a public page wrapped in the shared header/menu/footer template.
     *
     * @param array<string, mixed> $data
     */
    protected function render(string $view, array $data): string
    {
        return view($view, $data);
    }

    /**
     * Ideas awaiting approval ('new') are visible only to moderators and to
     * their author; every other status is public.
     */
    protected function canViewIdea(object $idea): bool
    {
        return $idea->status !== 'new'
            || is_admin(1)
            || (is_logged_in() && current_user_id() === (int) $idea->authorid);
    }

    /**
     * Taking part (ideas, comments, edits, votes, following) needs a confirmed
     * email address, so nobody acts under an address they do not own.
     * Withdrawing a vote or unfollowing stays open. Administrators are
     * appointed by other administrators and are exempt.
     */
    protected function canParticipate(): bool
    {
        $userId = current_user_id();
        if (! is_logged_in() || $userId === null) {
            return false;
        }
        if (is_admin(1)) {
            return true;
        }

        $user = model(UserModel::class)->findUser($userId);

        return $user !== null && UserModel::isEmailVerified($user);
    }

    protected function canEditIdea(object $idea): bool
    {
        $userId = current_user_id();
        if (! is_logged_in() || $userId === null) {
            return false;
        }

        $user = model(UserModel::class)->findUser($userId);
        if ($user === null) {
            return false;
        }

        $ban = (int) $user->banned;

        return $ban !== -1 && $ban <= (int) date('Ymd')
            && ((int) $user->isadmin >= 1 || ($userId === (int) $idea->authorid && UserModel::isEmailVerified($user)));
    }

    protected function confirmedLocalPassword(object $user): bool
    {
        $password = $this->request->getPost('current_password');

        return is_string($password) && $password !== ''
            && service('throttler')->check('external_credential_' . $user->id, 6, 5 * MINUTE)
            && password_verify($password, $user->pass);
    }

    /**
     * Issues (or rotates) the "remember me" cookie for a user.
     */
    protected function issueRememberCookie(int $userId, ?string $oldCookie = null): void
    {
        $tokens = model(RememberTokenModel::class);
        if ($oldCookie !== null && $oldCookie !== '') {
            $tokens->clearCookie($oldCookie);
        }

        $value = $tokens->issue($userId, 30);
        $this->response->setCookie([
            'name'     => 'phpback_remember',
            'value'    => $value,
            'expire'   => 86400 * 30,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    protected function clearRememberCookie(): void
    {
        $cookie = $this->request->getCookie('phpback_remember');
        if (is_string($cookie) && $cookie !== '') {
            model(RememberTokenModel::class)->clearCookie($cookie);
        }
        $this->response->deleteCookie('phpback_remember', '', '/');
    }

    /** Emails the account a fresh confirmation link, replacing any earlier one. */
    protected function sendVerificationEmail(object $user): bool
    {
        $verifications = model(EmailVerificationModel::class);
        if (! $verifications->isAvailable()) {
            return false;
        }

        $lang  = $this->langArray();
        $title = (string) (model(SettingModel::class)->get('title') ?: 'PHPBack');
        $link  = site_url('verify-email/' . $verifications->issue((int) $user->id));

        return $this->sendMail(
            sprintf($lang['mail_verify_body'], $title, $link),
            sprintf($lang['mail_verify_subject'], $title),
            (string) $user->email
        );
    }

    protected function sendMail(string $message, string $subject, string $recipients, bool $blindCopy = false): bool
    {
        if ($recipients === '') {
            return false;
        }

        $settings = model(SettingModel::class);
        $from     = (string) ($settings->get('mainmail') ?: 'noreply@example.com');

        $email = service('email');
        $email->clear();
        $email->initialize($settings->emailConfig());
        $email->setFrom($from, $settings->senderName());
        if ($blindCopy) {
            $email->setBCC($recipients);
        } else {
            $email->setTo($recipients);
        }
        $email->setSubject($subject);
        $email->setMessage($message);

        return $email->send(false);
    }
}
