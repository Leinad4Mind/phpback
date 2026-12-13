<?php

namespace App\Controllers;

use App\Models\AttachmentModel;
use App\Models\CommentModel;
use App\Models\EmailVerificationModel;
use App\Models\IdeaModel;
use App\Models\IdeaFollowerModel;
use App\Models\LogModel;
use App\Models\PasswordResetModel;
use App\Models\RememberTokenModel;
use App\Models\SettingModel;
use App\Models\TagModel;
use App\Models\UserModel;
use App\Models\VoteModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\Files\UploadedFile;

class Action extends BaseController
{
    /** Allowed attachment extensions and their permitted MIME types. */
    private const ALLOWED_EXT  = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx'];
    private const ALLOWED_MIME = [
        'image/jpeg', 'image/png', 'image/gif', 'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];
    private const MAX_UPLOAD_BYTES = 5 * 1024 * 1024; // 5 MB

    /** Tags kept per idea, and the longest tag accepted. */
    private const MAX_TAGS       = 10;
    private const MAX_TAG_LENGTH = 50;

    public function register()
    {
        if (is_logged_in()) {
            return redirect()->to('/');
        }

        // Throttle registrations per IP.
        if (! service('throttler')->check(md5('register_' . $this->request->getIPAddress()), 5, MINUTE)) {
            return redirect()->to('register')->with('error', 'toomany');
        }

        $settings = model(SettingModel::class);
        $email    = trim((string) $this->request->getPost('email'));
        $pass     = (string) $this->request->getPost('password');
        $pass2    = (string) $this->request->getPost('password2');
        $name     = trim((string) $this->request->getPost('name'));

        if ((string) $settings->get('recaptchapublic') !== '' && ! $this->verifyRecaptcha()) {
            return redirect()->to('register/recaptcha');
        }
        if (mb_strlen($name) < 3) {
            return redirect()->to('register/name');
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return redirect()->to('register/email');
        }
        if (mb_strlen($pass) < 6) {
            return redirect()->to('register/pass');
        }
        if ($pass !== $pass2) {
            return redirect()->to('register/pass2');
        }

        $votes = (int) ($settings->get('maxvotes') ?: 10);
        $newId = model(UserModel::class)->createUser($name, $email, $pass, $votes, 0);
        if ($newId === false) {
            return redirect()->to('register/exists');
        }

        model(LogModel::class)->add(($this->lang('log_user_registered') ?: 'New user') . ": {$name}({$email})", 'general', 0);

        // The address stays unconfirmed until the link in this email is opened.
        $this->sendVerificationEmail(model(UserModel::class)->find($newId));

        return redirect()->to('login/register');
    }

    public function login()
    {
        // Throttle login attempts per IP to slow brute-force.
        if (! service('throttler')->check(md5('login_' . $this->request->getIPAddress()), 8, MINUTE)) {
            return redirect()->to('login/toomany');
        }

        $email = trim((string) $this->request->getPost('email'));
        $pass  = (string) $this->request->getPost('password');

        $user = model(UserModel::class)->attemptLogin($email, $pass);
        if ($user === null) {
            return redirect()->to('login/errorlogin');
        }
        if (($days = UserModel::activeBanDays($user)) !== null) {
            return redirect()->to('login/banned/' . $days);
        }

        phpback_login($user);

        if ($this->request->getPost('rememberme')) {
            $this->issueRememberCookie((int) $user->id);
        }

        // A redirect is a new response: carry over the cookies set above.
        return redirect()->to('/')->withCookies();
    }

    public function logout()
    {
        $this->clearRememberCookie();
        phpback_logout();

        return redirect()->to('/')->withCookies();
    }

    public function vote()
    {
        $ideaId = (int) $this->request->getPost('ideaid');
        $votes  = (int) $this->request->getPost('votes');
        $userId = current_user_id();

        if (! $this->canParticipate()) {
            if ($this->request->isAJAX() || $this->request->getHeaderLine('Accept') === 'application/json') {
                return $this->response->setStatusCode(403)->setJSON(['success' => false, 'error' => $this->lang('error_confirm_to_post'), 'csrfHash' => csrf_hash()]);
            }

            return redirect()->to($this->visibleIdeaUrl($ideaId))->with('emailVerification', 'error_confirm_to_post');
        }

        if (model(VoteModel::class)->castVote($ideaId, $userId, $votes)) {
            model(LogModel::class)->add(
                str_replace(['%s1', '%s2', '%s3'], ["#{$ideaId}", (string) $votes, current_username()], (string) $this->lang('log_idea_voted')),
                'user',
                $userId,
                $ideaId
            );
            $success = true;
        } else {
            $success = false;
        }

        if ($this->request->isAJAX() || $this->request->getHeaderLine('Accept') === 'application/json') {
            $newVote = model(VoteModel::class)->forUserAndIdea($userId, $ideaId);
            $idea = model(IdeaModel::class)->getIdea($ideaId);
            $idea = $idea !== null && $this->canViewIdea($idea) ? $idea : null;
            return $this->response->setJSON([
                'success' => $success, 
                'ideaId' => $ideaId, 
                'votes' => $votes,
                'totalVotes' => $idea ? (int) $idea->votes : 0,
                'userVoteId' => $newVote ? (int) $newVote->id : null,
                'csrfHash' => csrf_hash()
            ]);
        }

        return redirect()->to($this->visibleIdeaUrl($ideaId));
    }

    public function unvote()
    {
        $id     = (int) $this->request->getPost('id');
        $userId = current_user_id();

        $votes   = model(VoteModel::class);
        $vote    = $votes->find($id);
        $success = $votes->removeVote($id, $userId);

        if ($this->request->isAJAX() || $this->request->getHeaderLine('Accept') === 'application/json') {
            $idea = $vote ? model(IdeaModel::class)->getIdea((int) $vote->ideaid) : null;
            return $this->response->setJSON([
                'success' => $success,
                'totalVotes' => $idea ? (int) $idea->votes : 0,
                'csrfHash' => csrf_hash()
            ]);
        }

        return redirect()->to(base_url('profile/' . $userId));
    }

    public function changepassword()
    {
        $userId = current_user_id();
        $old    = (string) $this->request->getPost('old');
        $new    = (string) $this->request->getPost('new');
        $rnew   = (string) $this->request->getPost('rnew');
        $back   = base_url('profile/' . $userId);

        if (mb_strlen($new) < 6) {
            return redirect()->to($back)->with('error', 3);
        }
        if ($new !== $rnew) {
            return redirect()->to($back)->with('error', 1);
        }

        $users = model(UserModel::class);
        $user  = $users->find($userId);
        // An account without a password (signed in with Google) sets its first one.
        if ($user === null || (UserModel::hasPassword($user) && ! password_verify($old, $user->pass))) {
            return redirect()->to($back)->with('error', 2);
        }

        $users->updatePassword($userId, $new);

        // Sign out every other session and device: their auth stamps no longer
        // match, and all remember-me tokens are revoked. This one stays signed in.
        $remembered = $this->request->getCookie('phpback_remember');
        model(RememberTokenModel::class)->clearForUser($userId);
        phpback_login($users->find($userId));
        if (is_string($remembered) && $remembered !== '') {
            $this->issueRememberCookie($userId);
        }

        // Notify the user WITHOUT ever emailing the password itself.
        $title = (string) (model(SettingModel::class)->get('title') ?: 'PHPBack');
        $body  = ($this->lang('message_password_changed') ?: 'Your password has been changed.') . "\n";
        $this->sendMail($body, sprintf($this->lang('mail_password_changed_subject') ?: 'Password changed - %s', $title), $user->email);

        return redirect()->to($back)->with('message', 'passwordchanged')->withCookies();
    }

    /**
     * Emails a link to choose a new password. The answer is the same whether
     * or not an account uses the address, so it reveals nothing.
     */
    public function forgotPassword()
    {
        if (! service('throttler')->check(md5('forgot_' . $this->request->getIPAddress()), 5, HOUR)) {
            return redirect()->to('login/toomany');
        }

        // Same captcha as registration, when one is configured.
        if ((string) model(SettingModel::class)->get('recaptchapublic') !== '' && ! $this->verifyRecaptcha()) {
            return redirect()->to('forgot-password')->with('forgotError', 'error_recaptcha');
        }

        $resets = model(PasswordResetModel::class);
        $email  = trim((string) $this->request->getPost('email'));
        $user   = filter_var($email, FILTER_VALIDATE_EMAIL) ? model(UserModel::class)->findByEmail($email) : null;

        // At most 3 links an hour per account, so nobody can flood a mailbox.
        if ($user !== null && $resets->isAvailable() && service('throttler')->check('forgot_user_' . $user->id, 3, HOUR)) {
            $title = (string) (model(SettingModel::class)->get('title') ?: 'PHPBack');
            $link  = site_url('reset-password/' . $resets->issue((int) $user->id));
            $this->sendMail(
                sprintf($this->lang('mail_reset_body'), $title, $link),
                sprintf($this->lang('mail_reset_subject'), $title),
                (string) $user->email
            );
        }

        return redirect()->to('login/resetsent');
    }

    /**
     * Sets the new password from a valid link. Opening the link proves the
     * address, so it is confirmed too; every session and remember-me token of
     * the account ends, as after any password change.
     */
    public function resetPassword()
    {
        if (! service('throttler')->check(md5('reset_' . $this->request->getIPAddress()), 8, MINUTE)) {
            return redirect()->to('login/toomany');
        }

        $resets = model(PasswordResetModel::class);
        $token  = (string) $this->request->getPost('token');
        $new    = (string) $this->request->getPost('new');
        $back   = redirect()->to('reset-password/' . rawurlencode($token));

        if (! $resets->isAvailable() || $resets->peek($token) === null) {
            return redirect()->to('login/resetinvalid');
        }
        // Check the new password first, so a typo does not use up the link.
        if (mb_strlen($new) < 6) {
            return $back->with('resetError', 'error_password');
        }
        if ($new !== (string) $this->request->getPost('rnew')) {
            return $back->with('resetError', 'error_passwords');
        }

        $userId = $resets->consume($token);
        $users  = model(UserModel::class);
        if ($userId === null || ! $users->recoverPassword($userId, $new, $this->request->getPost('revoke_external') === '1')) {
            return redirect()->to('login/resetinvalid');
        }
        model(RememberTokenModel::class)->clearForUser($userId);
        $verifications = model(EmailVerificationModel::class);
        if ($verifications->isAvailable()) {
            $verifications->clearForUser($userId);
        }
        if (current_user_id() === $userId) {
            phpback_logout();
        }

        return redirect()->to('login/passwordreset');
    }

    /** Confirms the address from the emailed link; works signed in or not. */
    public function verifyEmail(string $token)
    {
        $verifications = model(EmailVerificationModel::class);
        $userId = $verifications->peek($token);
        $user = $userId !== null ? model(UserModel::class)->find($userId) : null;
        if ($user !== null && (($user->phpbb_user_id ?? null) !== null || ($user->google_id ?? null) !== null)
            && current_user_id() !== $userId) {
            return redirect()->to('/')->with('emailVerification', 'error_verify_external_session');
        }
        $userId = $verifications->consume($token);
        if ($userId === null || ! model(UserModel::class)->markEmailVerified($userId)) {
            return redirect()->to('/')->with('emailVerification', 'error_email_verification');
        }
        if (current_user_id() === $userId) {
            session()->set('email_verified', true);
        }

        return redirect()->to('/')->with('emailVerification', 'message_email_verified');
    }

    public function resendVerification()
    {
        $userId = current_user_id();
        $user   = model(UserModel::class)->find($userId);
        $back   = redirect()->back();

        if ($user === null || UserModel::isEmailVerified($user)) {
            return $back;
        }
        if (! service('throttler')->check('verify_' . $userId, 3, HOUR)) {
            return $back->with('emailVerification', 'error_toomany');
        }

        $this->sendVerificationEmail($user);

        return $back->with('emailVerification', 'message_confirmation_sent');
    }

    public function followIdea($id)
    {
        $idea = model(IdeaModel::class)->getIdea((int) $id);
        if ($idea === null || ! $this->canViewIdea($idea)) {
            throw PageNotFoundException::forPageNotFound();
        }

        $following = $this->request->getPost('follow');
        $followers = model(IdeaFollowerModel::class);
        $redirect = redirect()->to($idea->url);
        // Unfollowing stays open; following needs a confirmed address.
        if ($following === '1' && ! $this->canParticipate()) {
            return $redirect->with('emailVerification', 'error_confirm_to_post');
        }
        if (! in_array($following, ['0', '1'], true)
            || ! $followers->isAvailable()
            || ! $followers->setFollowing((int) $idea->id, current_user_id(), $following === '1')) {
            return $redirect->with('ideaFollowError', true);
        }

        return $redirect;
    }

    public function previewIdea()
    {
        $description = $this->request->getPost('description');
        if (! is_string($description) || strlen($description) > 65535) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'csrfHash' => csrf_hash(),
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'description' => purify_html(trim($description)),
            'csrfHash' => csrf_hash(),
        ]);
    }

    public function newidea()
    {
        if (! $this->canParticipate()) {
            return redirect()->to('/')->with('emailVerification', 'error_confirm_to_post');
        }

        $userId = current_user_id();
        $title  = trim((string) $this->request->getPost('title'));
        $desc   = trim((string) $this->request->getPost('description'));
        $catId  = (int) $this->request->getPost('category');

        if ($catId === 0) {
            return redirect()->to('postidea/errorcat')->withInput();
        }
        if (mb_strlen($title) < 9) {
            return redirect()->to('postidea/errortitle')->withInput();
        }
        if (mb_strlen(strip_tags($desc)) < 20) {
            return redirect()->to('postidea/errordesc')->withInput();
        }
        // Same limits as editing: upgraded installations can have a 255-byte TINYTEXT title.
        if (mb_strlen($title) > 100 || strlen($title) > 255) {
            return redirect()->to('postidea/errortitlelong')->withInput();
        }
        if (strlen($desc) > 65535) {
            return redirect()->to('postidea/errordesclong')->withInput();
        }
        // Each idea emails the administrators: at most 5 at once, then one every 12 minutes.
        if (! is_admin(1) && ! service('throttler')->check('newidea_' . $userId, 5, HOUR)) {
            return redirect()->to('postidea/toomany')->withInput();
        }

        // Validate any attachment BEFORE creating the idea, so a bad file never
        // leaves a half-created idea behind.
        $file      = $this->request->getFile('attachment');
        $hasUpload = $file !== null && $file->isValid() && $file->getError() !== UPLOAD_ERR_NO_FILE;
        if ($hasUpload && ($uploadError = $this->validateAttachment($file)) !== null) {
            return redirect()->to('postidea/' . $uploadError)->withInput();
        }

        $ideas  = model(IdeaModel::class);
        $ideaId = $ideas->addIdea($title, $desc, $userId, $catId);
        if ($ideaId === false) {
            return redirect()->to('postidea/errorcat')->withInput();
        }

        model(LogModel::class)->add(($this->lang('log_new_idea') ?: 'New idea') . ": {$title}", 'user', $userId, $ideaId);

        // Tags (comma-separated)
        $tagsRaw = trim((string) $this->request->getPost('tags'));
        if ($tagsRaw !== '') {
            $tagModel = model(TagModel::class);
            $tagIds   = $tagModel->getOrCreate($this->tagNames($tagsRaw));
            $tagModel->attachToIdea($ideaId, $tagIds);
        }

        if ($hasUpload) {
            $this->storeAttachment($ideaId, $file);
        }

        $this->notifyAdminsOfNewIdea($ideas->getIdea($ideaId));

        $redirect = redirect()->to(base_url('profile/' . $userId));
        $revision = $this->request->getPost('draft_revision');
        if (is_string($revision) && preg_match('/\A[0-9a-f]{32}\z/', $revision)) {
            $redirect->with('publishedIdeaDraft', $revision);
        }

        return $redirect;
    }

    public function editIdea($id)
    {
        $ideas = model(IdeaModel::class);
        $idea  = $ideas->getIdea((int) $id);
        if ($idea === null) {
            throw PageNotFoundException::forPageNotFound();
        }
        if (! $this->canEditIdea($idea)) {
            return $this->response->setStatusCode(403)->setBody($this->langArray()['error_idea_edit_forbidden']);
        }

        $back = site_url('editidea/' . $idea->id);
        if ($this->request->getPost('version') !== IdeaModel::textVersion($idea)) {
            return redirect()->to($back)->with('ideaEditError', 'error_idea_edit_conflict');
        }

        $title = $this->request->getPost('title');
        $description = $this->request->getPost('description');
        if (! is_string($title) || ! is_string($description)) {
            return redirect()->to($back)->with('ideaEditError', 'error_request_failed');
        }

        $title = trim($title);
        $description = trim(purify_html($description));
        $titleChanged = $title !== trim($idea->title);
        $descriptionChanged = $description !== trim(purify_html($idea->content));

        if ($titleChanged && mb_strlen($title) < 9) {
            return redirect()->to($back)->withInput()->with('ideaEditError', 'error_title');
        }
        // Upgraded installations can still have a 255-byte TINYTEXT title column.
        if ($titleChanged && (mb_strlen($title) > 100 || strlen($title) > 255)) {
            return redirect()->to($back)->withInput()->with('ideaEditError', 'error_idea_title_too_long');
        }
        if ($descriptionChanged) {
            $text = trim(html_entity_decode(strip_tags($description), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (mb_strlen($text) < 20) {
                return redirect()->to($back)->withInput()->with('ideaEditError', 'error_description');
            }
            if (strlen($description) > 65535) {
                return redirect()->to($back)->withInput()->with('ideaEditError', 'error_idea_description_too_long');
            }
        }

        if ($titleChanged || $descriptionChanged) {
            if (! $ideas->updateText($idea, $titleChanged ? $title : $idea->title, $descriptionChanged ? $description : $idea->content)) {
                return redirect()->to($back)->with('ideaEditError', 'error_idea_edit_conflict');
            }
        }

        // The numeric idea URL stays valid after its title and slug change.
        return redirect()->to(site_url('idea/' . $idea->id))->with('ideaEditSaved', true);
    }

    public function comment()
    {
        $ideaId  = (int) $this->request->getPost('idea_id');
        $content = trim((string) $this->request->getPost('content'));
        $userId  = current_user_id();

        if (trim(strip_tags($content)) === '' || mb_strlen(strip_tags($content)) > 2000) {
            if ($this->request->isAJAX() || $this->request->getHeaderLine('Accept') === 'application/json') {
                return $this->response->setJSON(['success' => false, 'error' => 'Invalid or empty content', 'csrfHash' => csrf_hash()]);
            }
            return redirect()->to($this->visibleIdeaUrl($ideaId));
        }

        $idea = model(IdeaModel::class)->getIdea($ideaId);
        if ($idea === null || ! $this->canViewIdea($idea)) {
            throw PageNotFoundException::forPageNotFound();
        }

        if (! $this->canParticipate()) {
            if ($this->request->isAJAX() || $this->request->getHeaderLine('Accept') === 'application/json') {
                return $this->response->setStatusCode(403)->setJSON(['success' => false, 'error' => $this->lang('error_confirm_to_post'), 'csrfHash' => csrf_hash()]);
            }

            return redirect()->to($idea->url)->with('emailVerification', 'error_confirm_to_post');
        }

        // Each comment emails the participants: at most 5 at once, then one a minute.
        if (! is_admin(1) && ! service('throttler')->check('comment_' . $userId, 5, 5 * MINUTE)) {
            if ($this->request->isAJAX() || $this->request->getHeaderLine('Accept') === 'application/json') {
                return $this->response->setStatusCode(429)->setJSON(['success' => false, 'error' => $this->lang('error_toomany'), 'csrfHash' => csrf_hash()]);
            }

            return redirect()->to($idea->url);
        }

        $id = model(CommentModel::class)->add($ideaId, $content, $userId);
        model(IdeaModel::class)->adjustComments($ideaId, +1);
        model(LogModel::class)->add(
            str_replace('%s', '#' . $ideaId, (string) $this->lang('log_commented')),
            'user',
            $userId,
            $ideaId
        );

        $this->notifyCommentParticipants($idea, $userId);

        if ($this->request->isAJAX() || $this->request->getHeaderLine('Accept') === 'application/json') {
            $user = model(UserModel::class)->find($userId);
            return $this->response->setJSON([
                'success' => true,
                'comment' => [
                    'id' => $id,
                    'user' => $user->name,
                    'userid' => $user->id,
                    'date' => date('Y-m-d H:i:s'),
                    'content' => purify_html($content)
                ],
                'csrfHash' => csrf_hash()
            ]);
        }

        return redirect()->to($idea->url);
    }

    public function flag()
    {
        $commentId = (int) $this->request->getPost('cid');
        $ideaId    = (int) $this->request->getPost('idea_id');

        model(\App\Models\FlagModel::class)->flag($commentId, current_user_id());

        if ($this->request->isAJAX() || $this->request->getHeaderLine('Accept') === 'application/json') {
            return $this->response->setJSON(['success' => true, 'csrfHash' => csrf_hash()]);
        }

        return redirect()->to($this->visibleIdeaUrl($ideaId));
    }

    /* ------------------------------------------------------------------ */

    /**
     * Validates an uploaded attachment against the size, extension and detected
     * MIME allowlists. Returns an error code string, or null when acceptable.
     */
    private function validateAttachment(UploadedFile $file): ?string
    {
        if ($file->getSize() > self::MAX_UPLOAD_BYTES) {
            return 'errorsize';
        }

        $ext  = strtolower((string) $file->getClientExtension());
        $mime = (string) $file->getMimeType(); // detected from file content (finfo)

        if (! in_array($ext, self::ALLOWED_EXT, true) || ! in_array($mime, self::ALLOWED_MIME, true)) {
            return 'errorfile';
        }

        return null;
    }

    /**
     * Moves a validated upload into writable/uploads (outside the web root) and
     * records it. The stored path uses a random name; the original name is kept
     * only for display/download.
     */
    private function storeAttachment(int $ideaId, UploadedFile $file): void
    {
        $dir = WRITEPATH . 'uploads';
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $mime     = (string) $file->getMimeType();
        $origName = basename((string) $file->getClientName());
        $size     = (int) $file->getSize();
        $newName  = $file->getRandomName();
        $file->move($dir, $newName);

        model(AttachmentModel::class)->insert([
            'idea_id'    => $ideaId,
            'file_name'  => $origName,
            'file_path'  => $newName,
            'file_type'  => $mime,
            'file_size'  => $size,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function verifyRecaptcha(): bool
    {
        $settings = model(SettingModel::class);
        $secret = (string) $settings->get('recaptchaprivate');
        $provider = (string) ($settings->get('captcha_provider') ?? 'recaptcha_v2');
        
        // Only called when a site key is set: the captcha is on. Without its
        // secret nothing can be verified, so refuse rather than wave through.
        if ($secret === '') {
            log_message('error', 'Captcha: the site key is set but the secret key is empty; captcha-protected forms are refused until it is set.');
            return false;
        }

        if ($provider === 'turnstile') {
            try {
                $client = \Config\Services::curlrequest();
                $response = $client->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'form_params' => [
                        'secret'   => $secret,
                        'response' => (string) $this->request->getPost('cf-turnstile-response'),
                        'remoteip' => $this->request->getIPAddress(),
                    ],
                    'http_errors' => false,
                ]);
                $body = json_decode($response->getBody(), true);
                return isset($body['success']) && $body['success'] === true;
            } catch (\Exception $e) {
                return false;
            }
        }

        if (! class_exists(\ReCaptcha\ReCaptcha::class)) {
            log_message('error', 'Captcha: the google/recaptcha library is missing; captcha-protected forms are refused.');
            return false;
        }

        $recaptcha = new \ReCaptcha\ReCaptcha($secret);
        
        if ($provider === 'recaptcha_v3') {
            $recaptcha->setScoreThreshold(0.5);
        }

        $response  = $recaptcha->verify(
            (string) $this->request->getPost('g-recaptcha-response'),
            $this->request->getIPAddress()
        );

        return $response->isSuccess();
    }

    private function notifyAdminsOfNewIdea(?object $idea): void
    {
        if ($idea === null) {
            return;
        }

        $emails = array_map(static fn ($admin) => $admin->email, model(UserModel::class)->getAdmins());
        if ($emails === []) {
            return;
        }

        $title   = (string) (model(SettingModel::class)->get('title') ?: 'PHPBack');
        $template = (string) $this->lang('log_new_idea_mail_content');
        $message  = $template !== '' ? sprintf($template, $title, $idea->url) : "A new idea was posted on {$title}: {$idea->url}";

        $this->sendMail($message, ($this->lang('log_new_idea') ?: 'New idea') . " : {$title}", implode(', ', $emails));
    }

    private function notifyCommentParticipants(object $idea, int $actorId): void
    {
        $ideaId = (int) $idea->id;
        $emails = [];
        foreach (model(CommentModel::class)->participants($ideaId) as $user) {
            if ((int) $user->id !== $actorId && UserModel::activeBanDays($user) === null) {
                $emails[$user->email] = true;
            }
        }

        if (is_admin(1)) {
            $followers = model(IdeaFollowerModel::class)->recipientEmails($ideaId, $actorId);
            foreach ($followers as $address) {
                $emails[$address] = true;
            }
        }

        if ($emails === []) {
            return;
        }

        if (is_admin(1)) {
            $message = sprintf($this->lang('mail_idea_team_reply_body'), $idea->title, $idea->url);
            $this->sendMail($message, $this->lang('mail_idea_team_reply_subject'), implode(', ', array_keys($emails)), true);
            return;
        }

        $title   = (string) (model(SettingModel::class)->get('title') ?: 'PHPBack');
        $template = (string) $this->lang('log_new_comment_mail_content');
        $message  = $template !== '' ? sprintf($template, $title, $idea->url) : "A new comment was posted on {$title}: {$idea->url}";

        $this->sendMail($message, sprintf((string) ($this->lang('log_commented') ?: 'New comment on #%s'), $ideaId), implode(', ', array_keys($emails)), true);
    }

    /**
     * Comma-separated tags, trimmed: at most MAX_TAGS of them, and none longer
     * than MAX_TAG_LENGTH characters.
     *
     * @return list<string>
     */
    private function tagNames(string $raw): array
    {
        $names = array_filter(
            array_map('trim', explode(',', $raw)),
            static fn (string $name): bool => $name !== '' && mb_strlen($name) <= self::MAX_TAG_LENGTH
        );

        return array_slice(array_values(array_unique(array_map('mb_strtolower', $names))), 0, self::MAX_TAGS);
    }

    /** The idea's page when the user may see it, otherwise the home page. */
    private function visibleIdeaUrl(int $ideaId): string
    {
        $idea = model(IdeaModel::class)->getIdea($ideaId);

        return $idea !== null && $this->canViewIdea($idea) ? $idea->url : base_url();
    }

    private function lang(string $key): string
    {
        $lang = $this->langArray();

        return $lang[$key] ?? '';
    }
}
