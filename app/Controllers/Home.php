<?php

namespace App\Controllers;

use App\Models\AttachmentModel;
use App\Models\CategoryModel;
use App\Models\CommentModel;
use App\Models\IdeaModel;
use App\Models\IdeaFollowerModel;
use App\Models\LogModel;
use App\Models\PasswordResetModel;
use App\Models\PhpbbBoardModel;
use App\Models\RememberTokenModel;
use App\Models\SettingModel;
use App\Models\TagModel;
use App\Models\UserModel;
use App\Models\VoteModel;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\ResponseInterface;
use Config\PhpbbSso;

class Home extends BaseController
{
    public function index()
    {
        if ($response = $this->checkBan()) {
            return $response;
        }
        if ($response = $this->autoLoginByCookie()) {
            return $response;
        }

        $settings = model(SettingModel::class);
        $ideas    = model(IdeaModel::class);

        $data                       = $this->defaultData();
        
        $welcomeTitle = (string) $settings->get('welcometext-title');
        $data['welcomeTitle'] = ($welcomeTitle === 'Welcome to our feedback') 
            ? ($data['lang']['text_welcome_title'] ?? $welcomeTitle) 
            : $welcomeTitle;

        $welcomeDescription = (string) $settings->get('welcometext-description');
        $data['welcomeDescription'] = ($welcomeDescription === 'Share your ideas and vote for the ones you like the most.') 
            ? ($data['lang']['text_welcome_description'] ?? $welcomeDescription) 
            : $welcomeDescription;

        $filters = [
            'category'   => $this->request->getGet('category'),
            'status'     => $this->request->getGet('status'),
            'tag'        => $this->request->getGet('tag'),
            'sort'       => $this->request->getGet('sort'),
            'limit'      => 10,
            'page'       => $this->request->getGet('page') ?? 1,
            'includeNew' => is_admin(1),
        ];

        $hasFilter              = ! empty($filters['status']) || ! empty($filters['tag']) || ! empty($filters['category']);
        $data['filters']        = $filters;
        $data['hasFilter']      = $hasFilter;
        $data['ideas_filtered'] = $hasFilter ? $ideas->getFiltered($filters) : [];

        $showSection = [
            'completed'  => $settings->get('homepage_show_completed') !== '0',
            'started'    => $settings->get('homepage_show_started') !== '0',
            'planned'    => $settings->get('homepage_show_planned') !== '0',
            'considered' => $settings->get('homepage_show_considered') !== '0',
            'recent'     => $settings->get('homepage_show_recent') !== '0',
        ];
        $data['showSection'] = $showSection;
        $recentStatuses = ['considered', 'planned', 'started', 'completed'];
        if (is_admin(1)) {
            $recentStatuses[] = 'new';
        }

        $data['ideas']       = [
            'completed'  => $showSection['completed']  ? $ideas->getIdeas('id', true, 0, 10, ['completed']) : [],
            'started'    => $showSection['started']    ? $ideas->getIdeas('id', true, 0, 10, ['started']) : [],
            'planned'    => $showSection['planned']    ? $ideas->getIdeas('id', true, 0, 10, ['planned']) : [],
            'considered' => $showSection['considered'] ? $ideas->getIdeas('id', true, 0, 10, ['considered']) : [],
            'recent'     => $showSection['recent']     ? $ideas->getIdeas('id', true, 0, 10, $recentStatuses) : [],
        ];

        return $this->render('home/index', $data);
    }

    public function category($id, $name = '', $status = '', $order = 'votes', $type = 'desc', $page = '1')
    {
        if ($response = $this->checkBan()) {
            return $response;
        }
        $id = (int) $id;
        if (! model(CategoryModel::class)->exists($id)) {
            return redirect()->to('/');
        }

        $ideas   = model(IdeaModel::class);
        $perPage = (int) (model(SettingModel::class)->get('max_results') ?: 20);
        $page    = (int) $page;

        $data                = $this->defaultData();
        $data['category']    = $data['categories'][$id];
        $data['ideas']       = $ideas->getByCategory($id, $order, $type, $page, $status ?: null, $perPage, is_admin(1));
        $total               = $ideas->countApproved($id, is_admin(1));
        $data['max_results'] = $perPage;
        $data['page']        = $page;
        $data['pages']       = (int) ceil($total / max(1, $perPage));
        $data['type']        = $type;
        $data['order']       = $order;
        $data['idea_status'] = $status;

        return $this->render('home/category_ideas', $data);
    }

    public function search()
    {
        if ($response = $this->checkBan()) {
            return $response;
        }
        $data          = $this->defaultData();
        $query         = (string) $this->request->getPost('query');
        $data['query'] = $query;
        $data['ideas'] = model(IdeaModel::class)->search($query, is_admin(1));

        return $this->render('home/search_results', $data);
    }

    public function idea($id)
    {
        if ($response = $this->checkBan()) {
            return $response;
        }

        $ideas = model(IdeaModel::class);
        $idea  = $ideas->getIdea((int) $id);
        if ($idea === null || ! $this->canViewIdea($idea)) {
            return redirect()->to('/');
        }

        $users      = model(UserModel::class);
        $author     = $users->find((int) $idea->authorid);
        $idea->user = $author->name ?? '';

        $comments = model(CommentModel::class)->forIdeaWithAuthors((int) $id);
        foreach ($comments as $comment) {
            $comment->user ??= '';
        }

        $data                = $this->defaultData();
        $data['idea']        = $idea;
        $data['comments']    = $comments;
        $data['tags']        = model(TagModel::class)->forIdea((int) $id);
        $data['attachments'] = model(AttachmentModel::class)->forIdea((int) $id);
        $data['userVote']    = is_logged_in() ? model(VoteModel::class)->forUserAndIdea(current_user_id(), (int) $id) : null;
        $data['canEditIdea'] = $this->canEditIdea($idea);
        $data['canParticipate'] = $this->canParticipate();
        $followers = model(IdeaFollowerModel::class);
        $data['isFollowingIdea'] = is_logged_in() && $followers->isAvailable()
            ? $followers->isFollowing((int) $idea->id, current_user_id())
            : null;
        // Unconfirmed members may still unfollow, but get no button to follow.
        if ($data['isFollowingIdea'] === false && ! $data['canParticipate']) {
            $data['isFollowingIdea'] = null;
        }

        return $this->render('home/view_idea', $data);
    }

    public function editIdea($id)
    {
        $idea = model(IdeaModel::class)->getIdea((int) $id);
        if ($idea === null) {
            throw PageNotFoundException::forPageNotFound();
        }
        if (! $this->canEditIdea($idea)) {
            return $this->response->setStatusCode(403)->setBody($this->langArray()['error_idea_edit_forbidden']);
        }

        $data = $this->defaultData();
        $data['idea'] = $idea;
        $oldTitle = old('title', null, false);
        $oldDescription = old('description', null, false);
        $data['editTitle'] = is_string($oldTitle) ? $oldTitle : $idea->title;
        $data['editDescription'] = purify_html(is_string($oldDescription) ? $oldDescription : $idea->content);
        $data['ideaVersion'] = IdeaModel::textVersion($idea);

        return $this->render('home/edit_idea', $data);
    }

    public function profile($id, $error = 0)
    {
        if ($response = $this->checkBan()) {
            return $response;
        }

        $users = model(UserModel::class);
        $user  = $users->find((int) $id);
        if ($user === null) {
            return redirect()->to('/');
        }

        $comments = [];
        $recent       = model(CommentModel::class)->forUser((int) $id, 20);
        $commentIdeas = model(IdeaModel::class)->getIdeasById(array_column($recent, 'ideaid'));
        foreach ($recent as $comment) {
            $idea = $commentIdeas[(int) $comment->ideaid] ?? null;
            if ($idea !== null && ! $this->canViewIdea($idea)) {
                continue;
            }
            $comments[] = [
                'idea' => $idea,
                'id'   => $comment->id,
                'date' => $comment->date,
            ];
        }

        $data             = $this->defaultData();
        $data['user']     = $user;
        $data['logs']     = array_values(array_filter(
            model(LogModel::class)->forTarget('user', (int) $id),
            // Activity about an idea awaiting approval stays as private as the idea.
            fn (object $log): bool => $log->idea_status === null || $this->canViewIdea((object) [
                'status'   => $log->idea_status,
                'authorid' => $log->idea_authorid,
            ])
        ));
        $data['comments'] = $comments;
        $data['ideas']    = array_values(array_filter(
            model(IdeaModel::class)->forUser((int) $id),
            fn (object $idea): bool => $this->canViewIdea($idea)
        ));
        $data['error']    = $error;

        if (is_logged_in() && (int) $user->id === current_user_id()) {
            $data['votes'] = $this->userVotes((int) $user->id);
            $data['googleEnabled'] = $this->googleEnabled();
            $data['phpbbEnabled'] = $this->phpbbEnabled();
            $data['phpbbPending'] = $data['phpbbEnabled'] ? PhpbbAuth::pendingLink((int) $user->id) : null;
        }

        return $this->render('home/user', $data);
    }

    public function login($error = '', $ban = 0)
    {
        if (! is_logged_in()) {
            if ($response = $this->autoLoginByCookie()) {
                return $response;
            }
        }
        if (is_logged_in()) {
            return redirect()->to('/');
        }

        $data                  = $this->defaultData();
        $data['error']         = $error;
        $data['ban']           = (int) $ban;
        $data['googleEnabled'] = $this->googleEnabled();
        $data['phpbbEnabled'] = $this->phpbbEnabled();

        return $this->render('home/login', $data);
    }

    public function postidea($error = 'none')
    {
        if ($response = $this->checkBan()) {
            return $response;
        }
        if (is_logged_in() && ! $this->canParticipate()) {
            return redirect()->to('/')->with('emailVerification', 'error_confirm_to_post');
        }
        if (! is_logged_in()) {
            return redirect()->to('login');
        }

        $posted = [];
        foreach (['title', 'category', 'description', 'tags', 'draft_revision'] as $field) {
            $value = old($field, null, false);
            if (is_string($value)) {
                $posted[$field] = $value;
            }
        }

        $data            = $this->defaultData();
        $data['error']   = $error;
        $data['POST']    = $posted;
        $data['tagsAll'] = model(TagModel::class)->allTags();

        return $this->render('home/post_idea', $data);
    }

    public function register($error = '')
    {
        if (is_logged_in()) {
            return redirect()->to('/');
        }

        $data                    = $this->defaultData();
        $data['recaptchapublic']  = (string) model(SettingModel::class)->get('recaptchapublic');
        $data['captcha_provider'] = (string) (model(SettingModel::class)->get('captcha_provider') ?? 'recaptcha_v2');
        $data['error']           = $error;
        $data['googleEnabled']   = $this->googleEnabled();

        return $this->render('home/register', $data);
    }

    public function forgotPassword()
    {
        if (is_logged_in()) {
            return redirect()->to('/');
        }

        $settings                 = model(SettingModel::class);
        $data                     = $this->defaultData();
        $data['recaptchapublic']  = (string) $settings->get('recaptchapublic');
        $data['captcha_provider'] = (string) ($settings->get('captcha_provider') ?: 'recaptcha_v2');
        $data['forgotError']      = session('forgotError');

        return $this->render('home/forgot_password', $data);
    }

    public function resetPassword(string $token)
    {
        $resets = model(PasswordResetModel::class);
        if (! $resets->isAvailable() || $resets->peek($token) === null) {
            return redirect()->to('login/resetinvalid');
        }

        $data          = $this->defaultData();
        $data['token'] = $token;
        $data['resetError'] = session('resetError');

        return $this->render('home/reset_password', $data);
    }

    /**
     * "Sign in with Google" is offered once both credentials are configured.
     */
    private function phpbbEnabled(): bool
    {
        return config(PhpbbSso::class)->isConfigured()
            && model(UserModel::class)->hasPhpbbIdentityColumn()
            && model(PhpbbBoardModel::class)->isAvailable();
    }

    private function googleEnabled(): bool
    {
        $settings = model(SettingModel::class);

        return trim((string) $settings->get('google_client_id')) !== ''
            && trim((string) $settings->get('google_client_secret')) !== '';
    }

    /**
     * Restores the votes-with-idea list for the profile page.
     *
     * @return list<array{idea: ?object, number: int, id: int}>
     */
    private function userVotes(int $userId): array
    {
        $list  = [];
        $votes = model(VoteModel::class)->forUser($userId);
        $ideas = model(IdeaModel::class)->getIdeasById(array_column($votes, 'ideaid'));
        foreach ($votes as $vote) {
            $list[] = [
                'idea'   => $ideas[(int) $vote->ideaid] ?? null,
                'number' => (int) $vote->number,
                'id'     => (int) $vote->id,
            ];
        }

        return $list;
    }

    /**
     * Logs the user in automatically from a valid remember-me cookie.
     */
    private function autoLoginByCookie(): ?ResponseInterface
    {
        if (is_logged_in()) {
            return null;
        }

        $cookie = $this->request->getCookie('phpback_remember');
        if (! is_string($cookie) || $cookie === '') {
            return null;
        }

        $userId = model(RememberTokenModel::class)->verifyCookie($cookie);
        if ($userId === null) {
            $this->clearRememberCookie();

            return null;
        }

        $user = model(UserModel::class)->find($userId);
        if ($user === null) {
            $this->clearRememberCookie();

            return null;
        }

        if (($days = UserModel::activeBanDays($user)) !== null) {
            $this->clearRememberCookie();
            return redirect()->to('login/banned/' . $days)->withCookies();
        }

        phpback_login($user);
        $this->issueRememberCookie($userId, $cookie);

        return redirect()->to('/')->withCookies();
    }

    /**
     * Enforces active bans: expired bans are cleared, active ones log the user
     * out and redirect to the ban notice.
     */
    private function checkBan(): ?ResponseInterface
    {
        if (! is_logged_in()) {
            return null;
        }

        $users = model(UserModel::class);
        $user  = $users->findUser(current_user_id() ?? 0);
        if ($user === null) {
            phpback_logout();
            $this->clearRememberCookie();
            return null;
        }
        if (! phpback_session_current($user)) {
            // The password changed since this session signed in.
            phpback_logout();
            $this->clearRememberCookie();
            return redirect()->to('login')->withCookies();
        }

        $days = UserModel::activeBanDays($user);
        if ($days === null) {
            if ((int) $user->banned !== 0) {
                $users->setBan((int) $user->id, 0);
            }
            phpback_sync_role($user);
            return null;
        }

        phpback_logout();
        $this->clearRememberCookie();

        return redirect()->to('login/banned/' . $days)->withCookies();
    }
}
