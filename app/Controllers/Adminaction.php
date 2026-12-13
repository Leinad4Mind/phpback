<?php

namespace App\Controllers;

use App\Models\AttachmentModel;
use App\Models\CategoryModel;
use App\Models\CommentModel;
use App\Models\FlagModel;
use App\Models\IdeaModel;
use App\Models\IdeaFollowerModel;
use App\Models\LogModel;
use App\Models\SettingModel;
use App\Models\UserModel;

class Adminaction extends BaseController
{
    private const CATEGORIES_TAB_URL = 'admin/system?tab=categories';
    private const ADMIN_TAB_URL = 'admin/system?tab=admin';

    /**
     * Admin login (public POST). Rejects non-admins; the privileged routes
     * are additionally gated by the admin filter.
     */
    public function login()
    {
        if (! service('throttler')->check(md5('adminlogin_' . $this->request->getIPAddress()), 8, MINUTE)) {
            return redirect()->to('admin')->with('error', 'toomany');
        }

        $email = trim((string) $this->request->getPost('email'));
        $pass  = (string) $this->request->getPost('password');

        $user = model(UserModel::class)->attemptLogin($email, $pass);
        if ($user === null) {
            return redirect()->to('admin/index/error');
        }
        if ((int) $user->isadmin < 1) {
            return redirect()->to('admin/index/noadmin');
        }
        if (($days = UserModel::activeBanDays($user)) !== null) {
            return redirect()->to('login/banned/' . $days);
        }

        phpback_login($user);

        return redirect()->to('admin/dashboard');
    }

    public function banuser()
    {
        $id   = (int) $this->request->getPost('id');
        $days = filter_var($this->request->getPost('days'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'max_range' => 9999],
        ]);
        if ($days === false) {
            return redirect()->to('admin/users')->with('banError', true);
        }

        $bannedValue = $days === 0 ? -1 : (int) date('Ymd', strtotime("+{$days} days"));
        if (! model(UserModel::class)->setBan($id, $bannedValue, is_admin(3))) {
            return redirect()->to('admin/users')->with('banError', true);
        }

        $this->log(str_replace(['%s1', '%s2'], ["#{$id}", (string) $bannedValue], (string) $this->lang('log_user_banned')));
        $this->log(str_replace('%s', "#{$id}", (string) $this->lang('log_user_was_banned')), 'user', $id);

        return redirect()->to('admin/users');
    }

    public function unban()
    {
        $id = (int) $this->request->getPost('id');
        if (! model(UserModel::class)->setBan($id, 0, is_admin(3))) {
            return redirect()->to('admin/users')->with('banError', true);
        }
        $this->log(str_replace('%s', "#{$id}", (string) $this->lang('log_user_unbanned')));

        return redirect()->to('admin/users');
    }

    public function deleteuser()
    {
        $id = (int) $this->request->getPost('id');
        if (! model(UserModel::class)->deleteAccount($id)) {
            return redirect()->to('admin/users')->with('deleteUserError', true);
        }

        $this->log(str_replace('%s', "#{$id}", $this->lang('log_user_deleted')), 'system');
        if ($id === current_user_id()) {
            $this->clearRememberCookie();
            phpback_logout();
            return redirect()->to('/')->withCookies();
        }

        return redirect()->to('admin/users')->with('deleteUserSuccess', true);
    }

    public function deletecomment()
    {
        $id = (int) $this->request->getPost('id');

        $comments = model(CommentModel::class);
        $comment  = $comments->find($id);

        if ($comment !== null) {
            model(IdeaModel::class)->adjustComments((int) $comment->ideaid, -1);
            $comments->delete($id);
            model(FlagModel::class)->deleteForComment($id);
            $this->log(str_replace('%s', "#{$id}", (string) $this->lang('log_comment_deleted')));
        }

        if ($this->request->isAJAX() || $this->request->getHeaderLine('Accept') === 'application/json') {
            return $this->response->setJSON(['success' => true, 'csrfHash' => csrf_hash()]);
        }

        return redirect()->back();
    }

    public function deleteidea()
    {
        $id = (int) $this->request->getPost('id');

        // Remove attachment files from disk before the DB rows cascade away.
        foreach (model(AttachmentModel::class)->forIdea($id) as $attachment) {
            $path = WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . $attachment->file_path;
            if (is_file($path)) {
                @unlink($path);
            }
        }

        model(IdeaModel::class)->deleteIdea($id);
        $this->log(str_replace('%s', "#{$id}", (string) $this->lang('log_idea_deleted')));

        return redirect()->to('/');
    }

    public function approveidea()
    {
        $id = (int) $this->request->getPost('id');
        if (model(IdeaModel::class)->approve($id)) {
            $this->log(str_replace('%s', "#{$id}", (string) $this->lang('log_idea_approved')), 'user', null, $id);
            $this->notifyIdeaStatus($id, 'considered');
        }

        return redirect()->to('idea/' . $id);
    }

    public function ideastatus()
    {
        $id     = (int) $this->request->getPost('id');
        $status = (string) $this->request->getPost('status');

        if (! in_array($status, IdeaModel::STATUSES, true)) {
            if ($this->request->isAJAX() || $this->request->getHeaderLine('Accept') === 'application/json') {
                return $this->response->setJSON(['success' => false, 'error' => 'Invalid status']);
            }
            return redirect()->to('idea/' . $id);
        }

        $ideas = model(IdeaModel::class);
        if ($ideas->changeStatus($id, $status)) {
            $this->log(str_replace(['%s1', '%s2'], ["#{$id}", $status], (string) $this->lang('log_idea_status')), 'user', null, $id);
            $this->notifyIdeaStatus($id, $status);
        }

        if ($this->request->isAJAX() || $this->request->getHeaderLine('Accept') === 'application/json') {
            $currentStatus = $ideas->find($id)?->status;
            return $this->response->setJSON(['success' => $currentStatus === $status, 'csrfHash' => csrf_hash(), 'newStatus' => $currentStatus]);
        }

        return redirect()->back();
    }

    public function editsettings()
    {
        $settings  = model(SettingModel::class);
        $isFounder = is_founder();
        foreach ($settings->all() as $setting) {
            // Other administrators cannot change service credentials, even with a crafted request.
            if (! $isFounder && in_array($setting->name, SettingModel::FOUNDER_ONLY, true)) {
                continue;
            }
            $value = $this->request->getPost('setting-' . $setting->id);
            if ($value !== null) {
                $settings->updateValue((int) $setting->id, (string) $value);
            }
        }
        $this->log((string) $this->lang('log_settings'), 'system');

        $redirect = redirect()->to('admin/system');
        // "Save and send a test email": try the settings that were just saved.
        if ($isFounder && $this->request->getPost('send_test_email') !== null) {
            $redirect->with('emailTest', $this->sendTestEmail());
        }

        return $redirect;
    }

    public function editadmin()
    {
        $id    = (int) $this->request->getPost('id');
        $level = filter_var($this->request->getPost('level'), FILTER_VALIDATE_INT);

        $users = model(UserModel::class);
        if ($level === false || $users->findUser($id) === null || ! $users->setAdminLevel($id, $level)) {
            return redirect()->to(self::ADMIN_TAB_URL)->with('adminLevelError', true);
        }

        $this->log((string) $this->lang('log_user_admin'), 'user', $id);
        if (current_user_id() === $id && $level < 3) {
            return redirect()->to($level === 0 ? 'profile/' . $id : 'admin/dashboard');
        }

        return redirect()->to(self::ADMIN_TAB_URL);
    }

    public function addcategory()
    {
        $name        = trim((string) $this->request->getPost('name'));
        $description = (string) $this->request->getPost('description');
        if ($name === '') {
            return redirect()->to(self::CATEGORIES_TAB_URL);
        }

        $categories = model(CategoryModel::class);
        $existingId = $categories->idByName($name);
        if ($existingId > 0) {
            $categories->update($existingId, ['description' => $description]);
            $this->log("'{$name}'" . $this->lang('log_category_description'));
        } else {
            $categories->addCategory($name, $description);
            $this->log("'{$name}'" . $this->lang('log_category_created'));
        }

        return redirect()->to(self::CATEGORIES_TAB_URL);
    }

    public function updatecategories()
    {
        $categories = model(CategoryModel::class);
        foreach ($categories->getAllKeyed() as $cat) {
            $newName = trim((string) $this->request->getPost('category-' . $cat->id));
            $newDesc = trim((string) $this->request->getPost('description-' . $cat->id));
            
            $updates = [];
            if ($newName !== '' && $newName !== $cat->name) {
                $updates['name'] = $newName;
            }
            if ($newDesc !== ($cat->description ?? '')) {
                $updates['description'] = $newDesc;
            }

            if (!empty($updates)) {
                $categories->update($cat->id, $updates);
                if (isset($updates['name'])) {
                    $this->log(str_replace(['%s1', '%s2'], [$cat->name, $newName], (string) $this->lang('log_category_changed')));
                }
            }
        }

        return redirect()->to(self::CATEGORIES_TAB_URL);
    }

    public function deletecategory()
    {
        $id = (int) $this->request->getPost('catid');

        $ideas = model(IdeaModel::class);
        $inCategory = $ideas->allByCategory($id);
        if ($inCategory !== [] && ! $this->request->getPost('ideas')) {
            // Deleting only the category would leave its ideas without one.
            return redirect()->to(self::CATEGORIES_TAB_URL)->with('categoryNotEmpty', count($inCategory));
        }
        foreach ($inCategory as $idea) {
            $ideas->deleteIdea((int) $idea->id);
        }

        model(CategoryModel::class)->delete($id);
        $this->log(str_replace('%s', "#{$id}", (string) $this->lang('log_category_deleted')));

        return redirect()->to(self::CATEGORIES_TAB_URL);
    }

    /* ------------------------------------------------------------------ */

    private function log(string $content, string $type = 'user', ?int $toid = null, ?int $ideaId = null): void
    {
        model(LogModel::class)->add($content, $type, $toid ?? (current_user_id() ?? 0), $ideaId);
    }

    private function notifyIdeaStatus(int $ideaId, string $status): void
    {
        $recipients = model(IdeaFollowerModel::class)->recipientEmails($ideaId, current_user_id());
        $idea = model(IdeaModel::class)->getIdea($ideaId);
        if ($idea === null || $recipients === []) {
            return;
        }

        $message = sprintf($this->lang('mail_idea_status_body'), $idea->title, $this->lang('idea_' . $status), $idea->url);
        $this->sendMail($message, $this->lang('mail_idea_status_subject'), implode(', ', $recipients), true);
    }

    /**
     * Sends a test message to the founder with the saved email settings.
     *
     * @return array{ok: bool, message: string}
     */
    private function sendTestEmail(): array
    {
        $settings = model(SettingModel::class);
        $to       = (string) (model(UserModel::class)->find(current_user_id())->email ?? '');
        $title    = (string) ($settings->get('title') ?: 'PHPBack');

        $email = service('email');
        $email->clear();
        $config   = $settings->emailConfig();
        $email->initialize($config);
        $email->setFrom((string) ($settings->get('mainmail') ?: 'noreply@example.com'), $settings->senderName());
        $email->setTo($to);
        $email->setSubject(sprintf($this->lang('mail_test_subject') ?: 'Test email from %s', $title));
        $email->setMessage(sprintf($this->lang('mail_test_body') ?: "This is a test email from %1\$s.\n", $title, current_username() ?? ''));

        // A refused connection or a failed TLS handshake arrives as a PHP warning. Left to the framework
        // it becomes an exception the mailer swallows, and the reply below would only say that SMTP failed.
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });
        try {
            $sent = $email->send(false);
        } finally {
            restore_error_handler();
        }
        if ($sent) {
            return ['ok' => true, 'message' => sprintf($this->lang('message_test_email_sent') ?: 'Test email sent to %s.', $to)];
        }

        // The debugger holds the SMTP commands and the server's replies, never the password.
        $details = (string) $email->printDebugger([]) . ' ' . implode(' ', array_unique($warnings));
        $details = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($details))));
        log_message('error', 'Test email failed: {details}', ['details' => $details]);

        // The reply that failed comes last, so keep the end of a long conversation.
        if (mb_strlen($details) > 600) {
            $details = '… ' . mb_substr($details, -600);
        }
        $message = ($this->lang('error_test_email') ?: 'The test email could not be sent.') . ' ' . $details;
        // The mailer logs in only when both are set; without them it sends anonymously and most servers refuse.
        if ($config['SMTPUser'] === '' || $config['SMTPPass'] === '') {
            $message .= ' ' . ($this->lang('error_test_email_no_login') ?: 'PHPBack did not log in to the mail server because the SMTP user or password is empty. Fill in both and test again.');
        }

        return ['ok' => false, 'message' => trim($message)];
    }

    private function lang(string $key): string
    {
        $lang = $this->langArray();

        return $lang[$key] ?? '';
    }
}
