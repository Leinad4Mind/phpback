<?php

namespace Tests\Feature;

use App\Database\Migrations\LowercaseUserEmails;
use App\Database\Migrations\MergeCaseDuplicateAccounts;
use App\Models\CategoryModel;
use App\Models\CommentModel;
use App\Models\FlagModel;
use App\Models\IdeaFollowerModel;
use App\Models\IdeaModel;
use App\Models\LogModel;
use App\Models\RememberTokenModel;
use App\Models\UserModel;
use App\Models\VoteModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Addresses are stored in lower case; the tests database (SQLite) compares
 * text case-sensitively, like PostgreSQL, which is where this matters.
 *
 * @internal
 */
final class EmailCaseTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $refresh   = true;
    protected $namespace = 'App';

    public function testAddressesAreStoredAndFoundInLowerCase(): void
    {
        $users = model(UserModel::class);
        $id    = (int) $users->createUser('Mixed', '  Mixed@Example.COM ', 'secret123', 10);

        $this->assertSame('mixed@example.com', $users->find($id)->email);
        $this->assertSame($id, (int) $users->findByEmail('MIXED@example.com')->id);
        $this->assertFalse($users->createUser('Again', 'mixed@EXAMPLE.com', 'secret123', 10), 'same mailbox, other case');
        $this->assertNotNull($users->attemptLogin('Mixed@Example.com', 'secret123'));
    }

    public function testRegistrationAndLoginIgnoreLetterCase(): void
    {
        cache()->clean();
        $this->post('action/register', [
            'name' => 'New Member', 'email' => 'New.Member@Example.com', 'password' => 'secret123', 'password2' => 'secret123',
        ])->assertRedirectTo(site_url('login/register'));
        $this->assertSame('new.member@example.com', model(UserModel::class)->findByEmail('new.member@example.com')->email);

        $this->withSession([])->post('action/login', ['email' => 'NEW.MEMBER@example.com', 'password' => 'secret123'])
            ->assertRedirectTo(site_url('/'));
    }

    public function testMigrationsLowerAddressesAndMergeCaseDuplicatesIntoTheOldest(): void
    {
        $solo   = $this->insertRaw('Solo', 'Solo@Example.com');
        $oldest = $this->insertRaw('Original', 'Dup@Example.com');
        $google = $this->insertRaw('Google Copy', 'dup@example.com', ['pass' => '', 'google_id' => 'g-sub', 'isadmin' => 1, 'email_verified_at' => '2026-01-01 10:00:00']);
        $users  = model(UserModel::class);
        $ideas  = model(IdeaModel::class);
        $votes  = model(VoteModel::class);

        $catId  = model(CategoryModel::class)->addCategory('General', 'd');
        $shared = $this->votableIdea('Both accounts voted here', $solo, $catId);
        $only   = $this->votableIdea('Only the copy voted here', $solo, $catId);
        $own    = $ideas->addIdea('An idea posted by the copy', 'A description long enough to be accepted.', $google, $catId);
        $votes->castVote($shared, $oldest, 1);
        $votes->castVote($shared, $google, 3);
        $votes->castVote($only, $google, 2);
        $commentId = model(CommentModel::class)->add($shared, 'Written by the copy', $google);
        $followers = model(IdeaFollowerModel::class);
        $followers->setFollowing($shared, $oldest, true);
        $followers->setFollowing($shared, $google, true);
        $followers->setFollowing($only, $google, true);
        model(FlagModel::class)->flag($commentId, $google);
        model(LogModel::class)->add('Activity of the copy', 'user', $google);
        model(RememberTokenModel::class)->issue($google);

        (new LowercaseUserEmails())->up();
        (new MergeCaseDuplicateAccounts())->up();

        $this->assertSame('solo@example.com', $users->find($solo)->email);
        $this->assertNull($users->find($google), 'the newer account is gone');
        $survivor = $users->find($oldest);
        $this->assertSame('dup@example.com', $survivor->email);
        $this->assertSame('Original', $survivor->name);
        $this->assertSame('g-sub', $survivor->google_id);
        $this->assertSame('2026-01-01 10:00:00', $survivor->email_verified_at);
        $this->assertSame(1, (int) $survivor->isadmin);
        $this->assertNotNull($users->attemptLogin('dup@example.com', 'secret123'), 'the original password stays');

        $this->assertSame($oldest, (int) $ideas->find($own)->authorid);
        $this->assertSame($oldest, (int) model(CommentModel::class)->find($commentId)->userid);
        $this->assertSame(3, (int) $votes->forUserAndIdea($oldest, $shared)->number, 'the larger of two votes on one idea is kept');
        $this->assertSame(3, (int) $ideas->find($shared)->votes);
        $this->assertSame(2, (int) $votes->forUserAndIdea($oldest, $only)->number);
        $this->assertSame(2, (int) $ideas->find($only)->votes);
        $this->assertSame(0, $votes->where('userid', $google)->countAllResults());
        $this->assertSame(9, (int) $survivor->votes, 'the balance is the survivor\'s');
        $this->assertTrue($followers->isFollowing($shared, $oldest));
        $this->assertTrue($followers->isFollowing($only, $oldest));
        $this->assertSame(0, $followers->where('user_id', $google)->countAllResults());
        $this->assertSame(1, model(FlagModel::class)->where('userid', $oldest)->countAllResults());
        $this->assertSame(1, model(LogModel::class)->where('toid', $oldest)->countAllResults());
        $this->assertSame(0, model(RememberTokenModel::class)->where('user_id', $google)->countAllResults());
        $this->assertSame($oldest, (int) $users->findByGoogleId('g-sub')->id, 'Google sign-in now reaches the merged account');
    }

    public function testMergeLeavesUniqueAccountsAlone(): void
    {
        $users = model(UserModel::class);
        $a     = (int) $users->createUser('A', 'a@example.com', 'secret123', 10);
        $b     = (int) $users->createUser('B', 'b@example.com', 'secret123', 10);

        (new MergeCaseDuplicateAccounts())->up();

        $this->assertSame('a@example.com', $users->find($a)->email);
        $this->assertSame('b@example.com', $users->find($b)->email);
    }

    private function votableIdea(string $title, int $authorId, int $catId): int
    {
        $id = model(IdeaModel::class)->addIdea($title, 'A description long enough to be accepted.', $authorId, $catId);
        model(IdeaModel::class)->update($id, ['status' => 'considered']);

        return $id;
    }

    /** Inserts an account the way older versions did, keeping the letter case. */
    private function insertRaw(string $name, string $email, array $extra = []): int
    {
        $this->db->table('users')->insert($extra + [
            'name' => $name, 'email' => $email, 'pass' => password_hash('secret123', PASSWORD_DEFAULT),
            'votes' => 10, 'isadmin' => 0, 'banned' => 0, 'role_id' => 2,
        ]);

        return (int) $this->db->insertID();
    }
}
