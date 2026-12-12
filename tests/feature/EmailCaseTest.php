<?php

namespace Tests\Feature;

use App\Database\Migrations\LowercaseUserEmails;
use App\Models\UserModel;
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

    public function testMigrationLowersAddressesAndLeavesCaseDuplicatesToAdministrators(): void
    {
        $solo  = $this->insertRaw('Solo', 'Solo@Example.com');
        $first = $this->insertRaw('First', 'Dup@Example.com');
        $this->insertRaw('Second', 'DUP@example.COM');
        $users = model(UserModel::class);

        (new LowercaseUserEmails())->up();

        $this->assertSame('solo@example.com', $users->find($solo)->email);
        $this->assertSame('Dup@Example.com', $users->find($first)->email, 'a case-duplicate group is left untouched');
        $this->assertSame($first, (int) $users->findByEmail('dup@example.com')->id, 'the oldest account answers');
        $this->assertSame(['dup@example.com'], array_keys($users->caseDuplicateEmails()));

        $adminId = (int) $users->createUser('Admin', 'admin@example.com', 'secret123', 10, 3);
        $page    = $this->withSession(['isLoggedIn' => true, 'userid' => $adminId, 'username' => 'Admin', 'isadmin' => 3])
            ->get('admin/users');
        $page->assertOK();
        $page->assertSee('Some addresses belong to more than one account');
        $page->assertSee('#' . $first . ' First (Dup@Example.com)');
    }

    public function testAdministratorsSeeNoNoticeWithoutDuplicates(): void
    {
        $users   = model(UserModel::class);
        $adminId = (int) $users->createUser('Admin', 'admin@example.com', 'secret123', 10, 3);
        $users->createUser('Member', 'member@example.com', 'secret123', 10);

        $this->assertSame([], $users->caseDuplicateEmails());
        $this->withSession(['isLoggedIn' => true, 'userid' => $adminId, 'username' => 'Admin', 'isadmin' => 3])
            ->get('admin/users')->assertDontSee('Some addresses belong to more than one account');
    }

    /** Inserts an account the way older versions did, keeping the letter case. */
    private function insertRaw(string $name, string $email): int
    {
        $this->db->table('users')->insert([
            'name' => $name, 'email' => $email, 'pass' => password_hash('secret123', PASSWORD_DEFAULT),
            'votes' => 10, 'isadmin' => 0, 'banned' => 0, 'role_id' => 2,
        ]);

        return (int) $this->db->insertID();
    }
}
