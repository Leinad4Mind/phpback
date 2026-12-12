<?php

namespace Tests\Feature;

use App\Models\CategoryModel;
use App\Models\CommentModel;
use App\Models\FlagModel;
use App\Models\IdeaModel;
use App\Models\LogModel;
use App\Models\SettingModel;
use App\Models\UserModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use DOMDocument;
use DOMXPath;

/**
 * @internal
 */
final class AdminTest extends CIUnitTestCase
{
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
            $session['isadmin'] = $level;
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

    public function testAccountsWithAdministrationPrivilegesCannotBeBanned(): void
    {
        $users = model(UserModel::class);
        $session = $this->adminSession();
        $moderator = (int) $users->createUser('Moderator', 'moderator@example.com', 'secret123', 10, 1);
        $manager = (int) $users->createUser('Manager', 'manager@example.com', 'secret123', 10, 2);
        $member = (int) $users->createUser('Member', 'member@example.com', 'secret123', 10);
        $protected = [$moderator, $manager, $this->adminId];
        $logsBefore = model(LogModel::class)->countAllResults();

        foreach ($protected as $id) {
            $this->withSession($session)->get('profile/' . $id)->assertDontSee('Ban user');
            $this->withSession($session)->get('admin/users/' . $id)->assertRedirectTo(site_url('admin/users'));
            $this->withSession($session)->post('adminaction/banuser', ['id' => $id, 'days' => 0])
                ->assertRedirectTo(site_url('admin/users'));
            $this->assertSame(0, (int) $users->find($id)->banned);
        }

        $this->assertSame($logsBefore, model(LogModel::class)->countAllResults());

        $category = model(CategoryModel::class)->addCategory('General', 'Description');
        $idea = model(IdeaModel::class)->addIdea('An idea with flagged comments', 'A description long enough for an idea.', $member, $category);
        foreach ([$moderator, $member] as $author) {
            $comment = model(CommentModel::class)->add($idea, 'Flagged comment', $author);
            model(FlagModel::class)->flag($comment, $this->adminId);
        }

        $document = new DOMDocument();
        foreach (['admin/users', 'admin/ideas'] as $path) {
            $page = $this->withSession($session)->get($path);
            $page->assertOK();
            $document->loadHTML($page->response()->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $this->assertSame(1, $xpath->query('//a[@href="' . base_url('admin/users/' . $member) . '"]')->length);
            foreach ($protected as $id) {
                $this->assertSame(0, $xpath->query('//a[@href="' . base_url('admin/users/' . $id) . '"]')->length);
            }
        }
    }

    public function testBanShortcutAppearsOnOtherUsersProfilesWithUserManagementPermissions(): void
    {
        $author = (int) model(UserModel::class)->createUser('Author', 'author@example.com', 'secret123', 10);
        $category = model(CategoryModel::class)->addCategory('General', 'Description');
        $idea = model(IdeaModel::class)->addIdea('An idea by the author', 'A description long enough for an idea.', $author, $category);
        $session = $this->adminSession();
        $session['isadmin'] = 2;
        $profile = 'profile/' . $author;

        $this->withSession($session)->get('idea/' . $idea)->assertDontSee('Ban user');
        $this->withSession($session)->get($profile)->assertSeeLink('Ban user');
        $this->withSession($session)->get('profile/' . $this->adminId)->assertDontSee('Ban user');

        $session['isadmin'] = 1;
        $this->withSession($session)->get($profile)->assertDontSee('Ban user');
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
}
