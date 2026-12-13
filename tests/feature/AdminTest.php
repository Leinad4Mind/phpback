<?php

namespace Tests\Feature;

use App\Models\CategoryModel;
use App\Models\CommentModel;
use App\Models\FlagModel;
use App\Models\IdeaModel;
use App\Models\LogModel;
use App\Models\RememberTokenModel;
use App\Models\SettingModel;
use App\Models\UserModel;
use App\Models\VoteModel;
use CodeIgniter\Config\Services;
use CodeIgniter\Email\Email;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\App;
use Config\UpdateCheck;
use DOMDocument;
use DOMXPath;
use Tests\Support\CapturesMail;
use Tests\Support\QueuedMockCURLRequest;

/**
 * @internal
 */
final class AdminTest extends CIUnitTestCase
{
    use CapturesMail;
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $refresh   = true;
    protected $namespace = 'App';

    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        cache()->clean();
        model(SettingModel::class)->insert(['name' => 'title', 'value' => 'PHPBack']);
        $this->adminId = (int) model(UserModel::class)->createUser('Admin', 'admin@example.com', 'secret123', 10, 3);
    }

    /**
     * @return array<string, mixed>
     */
    private function adminSession(): array
    {
        return ['isLoggedIn' => true, 'userid' => $this->adminId, 'username' => 'Admin', 'email' => 'admin@example.com', 'isadmin' => 3, 'role_id' => 1];
    }

    public function testSystemPageLinksToANewerRelease(): void
    {
        $this->withSession($this->adminSession())->get('admin/system')->assertDontSee('Update available');

        cache()->clean();
        config(UpdateCheck::class)->enabled = true;
        $mock = new QueuedMockCURLRequest(config(App::class), new URI(), new Response(config(App::class)));
        $mock->setOutputs(['{"tag_name":"v99.0.0"}']);
        Services::injectMock('curlrequest', $mock);
        try {
            $page = $this->withSession($this->adminSession())->get('admin/system');
        } finally {
            config(UpdateCheck::class)->enabled = false;
        }
        $page->assertSee('Update available: v99.0.0');
        $page->assertSee('https://github.com/Leinad4Mind/phpback/releases/tag/v99.0.0');
    }

    public function testAdminAreaRequiresLogin(): void
    {
        $this->get('admin/dashboard')->assertRedirect();
    }

    public function testNonAdminCannotAccessAdminArea(): void
    {
        $result = $this->withSession(['isLoggedIn' => true, 'userid' => 99, 'isadmin' => 0])->get('admin/system');
        $result->assertRedirect(); // AdminFilter redirects level-0 users away
    }

    public function testAdminCanReachDashboardPages(): void
    {
        foreach (['admin/dashboard', 'admin/ideas', 'admin/users', 'admin/system'] as $route) {
            $result = $this->withSession($this->adminSession())->get($route);
            $result->assertOK();
        }
    }

    public function testMobileNavigationMatchesDesktopPermissions(): void
    {
        $pathsByLevel = [
            1 => ['admin/dashboard', 'admin/ideas'],
            2 => ['admin/dashboard', 'admin/ideas', 'admin/users'],
            3 => ['admin/dashboard', 'admin/ideas', 'admin/users', 'admin/system'],
        ];

        foreach ($pathsByLevel as $level => $paths) {
            $session = $this->adminSession();
            if ($level !== 3) {
                $session['userid'] = (int) model(UserModel::class)->createUser('Moderator', "moderator{$level}@example.com", 'secret123', 10, $level);
            }
            $response = $this->withSession($session)->get('admin/dashboard');
            $response->assertOK();

            $document = new DOMDocument();
            $document->loadHTML($response->response()->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $this->assertSame(1, $xpath->query('//header//details[not(@open)]/summary')->length);

            $expected = array_map(static fn (string $path): string => base_url($path), $paths);
            foreach (['//header//nav[not(ancestor::details)]', '//header//details/nav'] as $navigation) {
                $links = [];
                foreach ($xpath->query($navigation . '/a') as $link) {
                    $links[] = $link->getAttribute('href');
                }

                $this->assertSame($expected, $links);
                $this->assertSame($expected[0], $xpath->evaluate('string(' . $navigation . '/a[@aria-current="page"]/@href)'));
            }
        }
    }

    public function testAdminLoginRejectsNonAdmin(): void
    {
        model(UserModel::class)->createUser('Plain', 'plain@example.com', 'secret123', 10, 0);
        $result = $this->post('adminaction/login', ['email' => 'plain@example.com', 'password' => 'secret123']);
        $result->assertRedirectTo(site_url('admin/index/noadmin'));
    }

    public function testCategoryActionsReturnToTheCategoriesTab(): void
    {
        $categoriesPage = 'admin/system?tab=categories';
        $expectedRedirect = site_url('admin/system') . '?tab=categories';
        $session = $this->adminSession();
        $categories = model(CategoryModel::class);

        $this->withSession($session)->post('adminaction/addcategory', [
            'name'        => 'Roadmap',
            'description' => 'New category details',
        ])->assertRedirectTo($expectedRedirect);
        $id = $categories->idByName('Roadmap');
        $this->assertGreaterThan(0, $id);

        $this->withSession($session)->post('adminaction/updatecategories', [
            'category-' . $id    => 'Roadmap',
            'description-' . $id => 'Updated category details',
        ])->assertRedirectTo($expectedRedirect);

        $page = $this->withSession($session)->get($categoriesPage);
        $page->assertOK();
        $page->assertSee('Updated category details');
        $document = new DOMDocument();
        $document->loadHTML($page->response()->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->assertSame('system-panel block', $document->getElementById('categories-panel')?->getAttribute('class'));
        $this->assertSame('system-panel hidden', $document->getElementById('general-panel')?->getAttribute('class'));

        $this->withSession($session)->post('adminaction/deletecategory', ['catid' => $id])
            ->assertRedirectTo($expectedRedirect);
        $this->assertNull($categories->find($id));

        $defaultPage = $this->withSession($session)->get('admin/system');
        $defaultPage->assertOK();
        $document->loadHTML($defaultPage->response()->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $this->assertSame('system-panel block', $document->getElementById('general-panel')?->getAttribute('class'));
    }

    public function testApproveIdeaChangesStatus(): void
    {
        $catId  = model(CategoryModel::class)->addCategory('C', 'd');
        $ideaId = model(IdeaModel::class)->addIdea('Idea to approve here', 'a long enough description', $this->adminId, $catId);

        $this->withSession($this->adminSession())->post('adminaction/approveidea', ['id' => $ideaId]);

        $this->assertSame('considered', model(IdeaModel::class)->find($ideaId)->status);
    }

    public function testChangeStatusAndDeleteComment(): void
    {
        $catId  = model(CategoryModel::class)->addCategory('C', 'd');
        $ideaId = model(IdeaModel::class)->addIdea('Idea for status change', 'a long enough description', $this->adminId, $catId);
        model(IdeaModel::class)->update($ideaId, ['status' => 'considered']);
        $cid = model(CommentModel::class)->add($ideaId, 'a comment', $this->adminId);

        $this->withSession($this->adminSession())->post('adminaction/ideastatus', ['id' => $ideaId, 'status' => 'planned']);
        $this->assertSame('planned', model(IdeaModel::class)->find($ideaId)->status);

        $this->withSession($this->adminSession())->post('adminaction/deletecomment', ['id' => $cid]);
        $this->assertNull(model(CommentModel::class)->find($cid));
    }

    public function testBanAndUnban(): void
    {
        $victim = (int) model(UserModel::class)->createUser('Victim', 'victim@example.com', 'secret123', 10, 0);

        $this->withSession($this->adminSession())->post('adminaction/banuser', ['id' => $victim, 'days' => 0]);
        $this->assertSame(-1, (int) model(UserModel::class)->find($victim)->banned);

        $this->withSession($this->adminSession())->post('adminaction/unban', ['id' => $victim]);
        $this->assertSame(0, (int) model(UserModel::class)->find($victim)->banned);
    }

    public function testFounderIsProtectedAndOtherAdministratorsCanBeSuspended(): void
    {
        $users = model(UserModel::class);
        $founder = $this->adminId;
        $manager = (int) $users->createUser('Manager', 'manager@example.com', 'secret123', 10, 2);
        $admin = (int) $users->createUser('Other Admin', 'other-admin@example.com', 'secret123', 10, 3);
        $session = ['userid' => $admin] + $this->adminSession();
        $logsBefore = model(LogModel::class)->countAllResults();

        $this->assertSame(UserModel::FOUNDER_ID, $founder);
        $this->withSession($session)->get('profile/' . $founder)->assertDontSee('Ban user');
        $this->withSession($session)->get('admin/users/' . $founder)->assertRedirectTo(site_url('admin/users'));
        $this->withSession($session)->post('adminaction/banuser', ['id' => $founder, 'days' => 0]);
        $this->withSession($session)->post('adminaction/editadmin', ['id' => $founder, 'level' => 0]);
        $this->assertSame(0, (int) $users->find($founder)->banned);
        $this->assertSame(3, (int) $users->find($founder)->isadmin);
        $this->assertSame($logsBefore, model(LogModel::class)->countAllResults());

        $managerSession = ['userid' => $manager] + $this->adminSession();
        $this->withSession($managerSession)->post('adminaction/banuser', ['id' => $admin, 'days' => 0]);
        $this->assertSame(0, (int) $users->find($admin)->banned);
        $this->withSession($this->adminSession())->get('profile/' . $admin)->assertSeeLink('Ban user');

        $category = model(CategoryModel::class)->addCategory('General', 'Description');
        $idea = model(IdeaModel::class)->addIdea('An idea with flagged comments', 'A description long enough for an idea.', $admin, $category);
        foreach ([$founder, $admin] as $author) {
            $comment = model(CommentModel::class)->add($idea, 'Flagged comment', $author);
            model(FlagModel::class)->flag($comment, $this->adminId);
        }

        $document = new DOMDocument();
        foreach (['admin/users', 'admin/ideas'] as $path) {
            $page = $this->withSession($this->adminSession())->get($path);
            $page->assertOK();
            $document->loadHTML($page->response()->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $this->assertSame(1, $xpath->query('//a[@href="' . base_url('admin/users/' . $admin) . '"]')->length);
            $this->assertSame(0, $xpath->query('//a[@href="' . base_url('admin/users/' . $founder) . '"]')->length);
        }

        $this->withSession($this->adminSession())->post('adminaction/banuser', ['id' => $admin, 'days' => 0]);
        $this->assertSame(-1, (int) $users->find($admin)->banned);
        $this->withSession($session)->get('admin/dashboard')->assertRedirectTo(site_url('login/banned/-1'));
        $this->post('adminaction/login', ['email' => 'other-admin@example.com', 'password' => 'secret123'])
            ->assertRedirectTo(site_url('login/banned/-1'));

        $this->withSession($this->adminSession())->post('adminaction/unban', ['id' => $admin]);
        $this->withSession($this->adminSession())->post('adminaction/editadmin', ['id' => $admin, 'level' => 0]);
        $this->assertSame(0, (int) $users->find($admin)->isadmin);
        $this->withSession($session)->get('admin/dashboard')->assertRedirectTo(site_url('admin'));
    }

    public function testBanShortcutAppearsOnOtherUsersProfilesWithUserManagementPermissions(): void
    {
        $author = (int) model(UserModel::class)->createUser('Author', 'author@example.com', 'secret123', 10);
        $category = model(CategoryModel::class)->addCategory('General', 'Description');
        $idea = model(IdeaModel::class)->addIdea('An idea by the author', 'A description long enough for an idea.', $author, $category);
        $users = model(UserModel::class);
        $manager = (int) $users->createUser('Manager', 'manager@example.com', 'secret123', 10, 2);
        $moderator = (int) $users->createUser('Moderator', 'moderator@example.com', 'secret123', 10, 1);
        $session = ['userid' => $manager] + $this->adminSession();
        $profile = 'profile/' . $author;

        $this->withSession($session)->get('idea/' . $idea)->assertDontSee('Ban user');
        $this->withSession($session)->get($profile)->assertSeeLink('Ban user');
        $this->withSession($session)->get('profile/' . $this->adminId)->assertDontSee('Ban user');

        $session['userid'] = $moderator;
        $this->withSession($session)->get($profile)->assertDontSee('Ban user');
    }

    public function testOnlyFullAdministratorsCanDeleteAccountsExceptTheFounder(): void
    {
        $users = model(UserModel::class);
        $manager = (int) $users->createUser('Manager', 'manager@example.com', 'secret123', 10, 2);
        $admin = (int) $users->createUser('Other Admin', 'other-admin@example.com', 'secret123', 10, 3);
        $managerSession = ['userid' => $manager] + $this->adminSession();
        $otherAdminSession = ['userid' => $admin] + $this->adminSession();

        $profile = $this->withSession($this->adminSession())->get('profile/' . $admin);
        $this->assertStringContainsString('"triggerText":"Delete account"', html_entity_decode($profile->response()->getBody()));
        $founderProfile = $this->withSession($otherAdminSession)->get('profile/' . $this->adminId);
        $this->assertStringNotContainsString('"triggerText":"Delete account"', html_entity_decode($founderProfile->response()->getBody()));
        $limitedProfile = $this->withSession($managerSession)->get('profile/' . $admin);
        $this->assertStringNotContainsString('"triggerText":"Delete account"', html_entity_decode($limitedProfile->response()->getBody()));
        $this->withSession($managerSession)->post('adminaction/deleteuser', ['id' => $admin])
            ->assertRedirectTo(site_url('admin'));
        $this->assertNotNull($users->findUser($admin));

        $this->withSession($otherAdminSession)->post('adminaction/deleteuser', ['id' => $this->adminId])
            ->assertRedirectTo(site_url('admin/users'));
        $this->assertNotNull($users->findUser($this->adminId));

        $category = model(CategoryModel::class)->addCategory('General', 'Description');
        $ideas = model(IdeaModel::class);
        $idea = $ideas->addIdea('Preserve this idea', 'A description long enough for an idea.', $admin, $category);
        $ideas->approve($idea);
        $comment = model(CommentModel::class)->add($idea, 'Preserve this comment', $admin);
        $votes = model(VoteModel::class);
        $this->assertTrue($votes->castVote($idea, $admin, 3));
        $tokens = model(RememberTokenModel::class);
        $cookie = $tokens->issue($admin);

        $this->withSession($this->adminSession())->post('adminaction/deleteuser', ['id' => $admin])
            ->assertRedirectTo(site_url('admin/users'));
        $this->assertNull($users->findUser($admin));
        $this->assertNull($tokens->verifyCookie($cookie));
        $this->assertNotNull(model(CommentModel::class)->find($comment));
        $this->assertSame(3, (int) $votes->forUserAndIdea($admin, $idea)->number);
        $this->assertSame(3, (int) $ideas->find($idea)->votes);
        $this->withSession($otherAdminSession)->get('admin/dashboard')->assertRedirectTo(site_url('admin'));
        $this->withSession($otherAdminSession)->post('action/comment', ['idea_id' => $idea, 'content' => 'Removed account'])
            ->assertRedirectTo(site_url('login'));
        $this->withSession([])->get('idea/' . $idea)->assertSee('Deleted account');
    }

    /**
     * Regression: CheckboxIsland's hidden sync input only exists in the DOM
     * when checked, so an unchecked box sends no `setting-{id}` field at all.
     * The view compensates with a static hidden fallback (value 0) rendered
     * before the island; this proves editsettings() persists whatever value
     * actually arrives (0 or 1) and that Home::index() honors it.
     */
    public function testHomepageSectionToggleTogglesVisibility(): void
    {
        $settings = model(SettingModel::class);
        $settings->insert(['name' => 'homepage_show_started', 'value' => '1']);
        $settingId = (int) $settings->getInsertID();
        // The "Recently Added" section independently aggregates every public
        // status, so it must be off too or it leaks the idea back onto the
        // page regardless of the "started" toggle under test.
        $settings->insert(['name' => 'homepage_show_recent', 'value' => '0']);

        $catId  = model(CategoryModel::class)->addCategory('C', 'd');
        $ideaId = model(IdeaModel::class)->addIdea('Idea shown when started section is on', 'a long enough description', $this->adminId, $catId);
        model(IdeaModel::class)->update($ideaId, ['status' => 'started']);

        // Unchecked: only the static hidden fallback (value 0) reaches the server.
        $this->withSession($this->adminSession())
            ->post('adminaction/editsettings', ['setting-' . $settingId => '0']);
        $this->assertSame('0', $settings->where('name', 'homepage_show_started')->first()->value);

        $hidden = $this->get('/');
        $hidden->assertOK();
        $hidden->assertDontSee('Idea shown when started section is on');

        // Checked: the island's own hidden input (value 1) reaches the server.
        $this->withSession($this->adminSession())
            ->post('adminaction/editsettings', ['setting-' . $settingId => '1']);
        $this->assertSame('1', $settings->where('name', 'homepage_show_started')->first()->value);

        $shown = $this->get('/');
        $shown->assertOK();
        $shown->assertSee('Idea shown when started section is on');
    }

    public function testCategoryWithIdeasIsOnlyDeletedTogetherWithThem(): void
    {
        $categories = model(CategoryModel::class);
        $ideas      = model(IdeaModel::class);
        $catId  = $categories->addCategory('Busy', 'd');
        $ideaId = $ideas->addIdea('Idea in a busy category', 'a long enough description', $this->adminId, $catId);
        $session = $this->adminSession();

        $refused = $this->withSession($session)->post('adminaction/deletecategory', ['catid' => $catId]);
        $refused->assertSessionHas('categoryNotEmpty', 1);
        $this->assertNotNull($categories->find($catId));
        $this->assertNotNull($ideas->find($ideaId));
        $this->withSession()->get('admin/system?tab=categories')->assertSee('This category still has 1 idea(s).');

        $this->withSession($session)->post('adminaction/deletecategory', ['catid' => $catId, 'ideas' => '1']);
        $this->assertNull($categories->find($catId));
        $this->assertNull($ideas->find($ideaId));
    }

    public function testIdeaWhoseCategoryWasDeletedStillOpens(): void
    {
        $ideaId = model(IdeaModel::class)->addIdea('Idea left without category', 'a long enough description', $this->adminId, 999);
        model(IdeaModel::class)->update($ideaId, ['status' => 'considered']);

        $page = $this->withSession([])->get('idea/' . $ideaId);
        $page->assertOK();
        $page->assertSee('Idea left without category');
    }

    public function testSecretSettingsAreMaskedWithAToggle(): void
    {
        $settings = model(SettingModel::class);
        $values   = [
            'smtp-pass' => 'smtp-secret', 'recaptchapublic' => 'site-key',
            'recaptchaprivate' => 'captcha-secret', 'google_client_secret' => 'google-secret',
        ];
        foreach ($values + ['smtp-user' => 'mailer'] as $name => $value) {
            $row = $settings->where('name', $name)->first();
            $row === null ? $settings->insert(['name' => $name, 'value' => $value]) : $settings->updateValue((int) $row->id, $value);
        }

        $page = $this->withSession($this->adminSession())->get('admin/system');
        $page->assertOK();
        $document = new DOMDocument();
        $document->loadHTML($page->response()->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);

        foreach ($values as $name => $value) {
            $id    = 'setting-' . $settings->where('name', $name)->first()->id;
            $input = $document->getElementById($id);
            $this->assertNotNull($input, $name);
            $this->assertSame('password', $input->getAttribute('type'), $name);
            $this->assertSame($value, $input->getAttribute('value'), $name);
            $this->assertSame('new-password', $input->getAttribute('autocomplete'), $name);
            $this->assertFalse($input->hasAttribute('required'), $name);
            $this->assertSame(1, $xpath->query("//label[@for='{$id}']")->length, $name . ' label');
            $toggle = $xpath->query("//*[@data-vue-component='PasswordToggle'][contains(@data-props, '\"{$id}\"')]");
            $this->assertSame(1, $toggle->length, $name . ' toggle');
        }

        $user = $document->getElementById('setting-' . $settings->where('name', 'smtp-user')->first()->id);
        $this->assertSame('text', $user->getAttribute('type'));
        $this->assertSame('off', $user->getAttribute('autocomplete'));
    }

    public function testOnlyTheFounderSeesAndChangesServiceCredentials(): void
    {
        $this->assertSame(UserModel::FOUNDER_ID, $this->adminId);
        $settings = model(SettingModel::class);
        $set = static function (string $name, string $value) use ($settings): int {
            $row = $settings->where('name', $name)->first();
            if ($row === null) {
                return (int) $settings->insert(['name' => $name, 'value' => $value]);
            }
            $settings->updateValue((int) $row->id, $value);

            return (int) $row->id;
        };
        $smtpPass = $set('smtp-pass', 'smtp-secret');
        $google   = $set('google_client_secret', 'google-secret');
        $captcha  = $set('recaptchaprivate', 'captcha-secret');
        $titleId  = (int) $settings->where('name', 'title')->first()->id;

        $otherId = (int) model(UserModel::class)->createUser('Second Admin', 'second@example.com', 'secret123', 10, 3);
        $other   = ['isLoggedIn' => true, 'userid' => $otherId, 'username' => 'Second Admin', 'email' => 'second@example.com', 'isadmin' => 3, 'role_id' => 1];

        $page = $this->withSession($other)->get('admin/system');
        $page->assertOK();
        $body = $page->response()->getBody();
        foreach (['smtp-secret', 'google-secret', 'captcha-secret', 'setting-' . $smtpPass . '"'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $body);
        }
        $page->assertSee('only shown to, and changed by, the founder account');
        $this->assertStringContainsString('name="setting-' . $titleId . '"', $body);

        $this->withSession($other)->post('adminaction/editsettings', [
            'setting-' . $titleId  => 'Renamed by another admin',
            'setting-' . $smtpPass => 'hijacked',
            'setting-' . $google   => 'hijacked',
            'setting-' . $captcha  => 'hijacked',
        ]);
        $this->assertSame('Renamed by another admin', $settings->find($titleId)->value);
        foreach ([$smtpPass => 'smtp-secret', $google => 'google-secret', $captcha => 'captcha-secret'] as $id => $value) {
            $this->assertSame($value, $settings->find($id)->value);
        }

        $this->withSession($this->adminSession())->get('admin/system')->assertDontSee('only shown to, and changed by, the founder account');
        $this->withSession($this->adminSession())->post('adminaction/editsettings', ['setting-' . $smtpPass => 'new-smtp-secret']);
        $this->assertSame('new-smtp-secret', $settings->find($smtpPass)->value);
    }

    public function testSettingsAreGroupedWithTheCaptchaTogether(): void
    {
        $settings = model(SettingModel::class);
        foreach (['recaptchapublic' => 'site', 'recaptchaprivate' => 'secret', 'captcha_provider' => 'turnstile', 'custom-flag' => 'x'] as $name => $value) {
            $row = $settings->where('name', $name)->first();
            $row === null ? $settings->insert(['name' => $name, 'value' => $value]) : $settings->updateValue((int) $row->id, $value);
        }
        $idOf = static fn (string $name): string => 'setting-' . $settings->where('name', $name)->first()->id;

        $fieldsIn = function (array $session, string $legend): array {
            $document = new DOMDocument();
            $document->loadHTML($this->withSession($session)->get('admin/system')->response()->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $nodes = (new DOMXPath($document))->query("//fieldset[normalize-space(legend)='{$legend}']//*[self::input or self::select][starts-with(@id, 'setting-')]");

            return array_map(static fn ($node) => $node->getAttribute('id'), iterator_to_array($nodes));
        };

        $this->assertSame([$idOf('captcha_provider'), $idOf('recaptchapublic'), $idOf('recaptchaprivate')], $fieldsIn($this->adminSession(), 'CAPTCHA'));
        $this->assertSame([$idOf('custom-flag')], $fieldsIn($this->adminSession(), 'Other'));
        $this->withSession($this->adminSession())->get('admin/system')->assertSee('Private: stays on the server');

        $otherId = (int) model(UserModel::class)->createUser('Second Admin', 'second@example.com', 'secret123', 10, 3);
        $other   = ['isLoggedIn' => true, 'userid' => $otherId, 'username' => 'Second Admin', 'email' => 'second@example.com', 'isadmin' => 3, 'role_id' => 1];
        $this->assertSame([$idOf('captcha_provider')], $fieldsIn($other, 'CAPTCHA'));
    }

    /** @return array<string, int> setting name => id, creating the rows that are missing */
    private function emailSettings(array $values): array
    {
        $settings = model(SettingModel::class);
        $ids      = [];
        foreach ($values as $name => $value) {
            $row = $settings->where('name', $name)->first();
            $ids[$name] = $row === null ? (int) $settings->insert(['name' => $name, 'value' => $value]) : (int) $row->id;
            if ($row !== null) {
                $settings->updateValue((int) $row->id, $value);
            }
        }

        return $ids;
    }

    public function testFounderSavesAndSendsATestEmail(): void
    {
        $this->captureMail();
        $ids = $this->emailSettings(['mainmail' => 'team@example.com', 'smtp-host' => '', 'smtp-port' => '587', 'smtp-user' => 'mailer', 'smtp-pass' => 'secret']);

        $result = $this->withSession($this->adminSession())->post('adminaction/editsettings', [
            'setting-' . $ids['smtp-host'] => 'smtp.example.org',
            'setting-' . $ids['smtp-port'] => '465',
            'send_test_email'              => '1',
        ]);

        $result->assertSessionHas('emailTest', ['ok' => true, 'message' => 'Test email sent to admin@example.com. Check the inbox and the spam folder.']);
        $this->assertSame('smtp.example.org', model(SettingModel::class)->find($ids['smtp-host'])->value, 'saved before testing');
        $this->assertCount(1, $this->mails);
        $this->assertSame('admin@example.com', $this->mails[0]['to']);
        $this->assertSame('ssl', model(SettingModel::class)->emailConfig()['SMTPCrypto'], 'port 465 uses SSL');
        Services::resetSingle('email');
    }

    public function testAFailedTestEmailShowsTheServerReply(): void
    {
        $mail = $this->createMock(Email::class);
        foreach (['clear', 'initialize', 'setFrom', 'setTo', 'setSubject', 'setMessage'] as $method) {
            $mail->method($method)->willReturn($mail);
        }
        $mail->method('send')->willReturn(false);
        $mail->method('printDebugger')->willReturn('<pre>hello: 250 smtp.example.org</pre><pre>535 5.7.8 Username and Password not accepted</pre>');
        Services::injectMock('email', $mail);
        $this->emailSettings(['smtp-host' => 'smtp.example.org']);

        $this->withSession($this->adminSession())->post('adminaction/editsettings', ['send_test_email' => '1']);
        $page = $this->withSession()->get('admin/system');
        $page->assertSee('The test email could not be sent.');
        $page->assertSee('535 5.7.8 Username and Password not accepted');
        $page->assertSee('the SMTP user or password is empty');
        Services::resetSingle('email');
    }

    public function testARefusedConnectionSaysWhy(): void
    {
        Services::resetSingle('email');
        // Port 1 on the loopback address refuses at once, the way a closed SMTP port does.
        $this->emailSettings(['smtp-host' => '127.0.0.1', 'smtp-port' => '1', 'smtp-user' => 'mailer', 'smtp-pass' => 'secret']);

        $this->withSession($this->adminSession())->post('adminaction/editsettings', ['send_test_email' => '1']);
        $result = session('emailTest');
        $this->assertFalse($result['ok']);
        $this->assertStringStartsWith('The test email could not be sent.', $result['message']);
        $this->assertStringContainsString('The following SMTP error was encountered', $result['message']);
        $this->assertStringContainsString('Unable to connect to 127.0.0.1:1', $result['message']);
        $this->assertStringNotContainsString('secret', $result['message']);
        Services::resetSingle('email');
    }

    public function testALongFailedConversationKeepsTheFinalReply(): void
    {
        $mail = $this->createMock(Email::class);
        foreach (['clear', 'initialize', 'setFrom', 'setTo', 'setSubject', 'setMessage'] as $method) {
            $mail->method($method)->willReturn($mail);
        }
        $mail->method('send')->willReturn(false);
        $mail->method('printDebugger')->willReturn('<pre>hello: ' . str_repeat('250-EXTENSION ', 80) . '</pre><pre>554 5.7.1 Sending as this sender is not allowed</pre>');
        Services::injectMock('email', $mail);
        $this->emailSettings(['smtp-host' => 'smtp.example.org', 'smtp-user' => 'mailer', 'smtp-pass' => 'secret']);

        $this->withSession($this->adminSession())->post('adminaction/editsettings', ['send_test_email' => '1']);
        $page = $this->withSession()->get('admin/system');
        $page->assertSee('554 5.7.1 Sending as this sender is not allowed');
        $page->assertDontSee('the SMTP user or password is empty');
        Services::resetSingle('email');
    }

    public function testOnlyTheFounderSeesAndUsesTheTestButton(): void
    {
        $this->captureMail();
        $ids = $this->emailSettings(['mainmail' => 'team@example.com', 'smtp-host' => 'smtp.example.org', 'smtp-port' => '587', 'smtp-user' => 'mailer', 'smtp-pass' => 'secret']);

        $document = new DOMDocument();
        $document->loadHTML($this->withSession($this->adminSession())->get('admin/system')->response()->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $box   = "//fieldset[normalize-space(legend)='Email (SMTP)']";
        $this->assertSame(
            array_map(static fn (string $name): string => 'setting-' . $ids[$name], ['mainmail', 'smtp-host', 'smtp-port', 'smtp-user', 'smtp-pass']),
            array_map(static fn ($node) => $node->getAttribute('id'), iterator_to_array($xpath->query($box . "//input[starts-with(@id, 'setting-')]")))
        );
        $this->assertSame(1, $xpath->query($box . "//button[@name='send_test_email']")->length);

        $otherId = (int) model(UserModel::class)->createUser('Second Admin', 'second@example.com', 'secret123', 10, 3);
        $other   = ['isLoggedIn' => true, 'userid' => $otherId, 'username' => 'Second Admin', 'email' => 'second@example.com', 'isadmin' => 3, 'role_id' => 1];
        $this->assertStringNotContainsString('send_test_email', $this->withSession($other)->get('admin/system')->response()->getBody());
        $this->withSession($other)->post('adminaction/editsettings', ['send_test_email' => '1'])->assertSessionMissing('emailTest');
        $this->assertSame([], $this->mails);
        Services::resetSingle('email');
    }
}
