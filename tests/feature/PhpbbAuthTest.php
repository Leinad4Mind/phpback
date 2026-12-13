<?php

namespace Tests\Feature;

use App\Models\UserModel;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\App;
use Config\PhpbbSso;
use Config\Services;
use Tests\Support\CapturesMail;
use Tests\Support\QueuedMockCURLRequest;

final class PhpbbAuthTest extends CIUnitTestCase
{
    use CapturesMail;
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $refresh = true;
    protected $namespace = 'App';
    private const BOARD_ID = '12345678123456781234567812345678';

    protected function setUp(): void
    {
        parent::setUp();
        Services::resetSingle('throttler');
        cache()->clean();
        $this->captureMail();
        $settings = config(PhpbbSso::class);
        $settings->forumUrl = 'https://forum.example.test/boards';
        $settings->clientSecret = str_repeat('a', 64);
        $settings->allowHttp = true;
        model(UserModel::class)->createUser('Founder', 'founder@example.test', 'local-password', 10, 3);
    }

    public function testFirstLoginCreatesOneUnverifiedMemberAndKeepsTheSameIdentityOnReturn(): void
    {
        $start = $this->get('auth/phpbb');
        $url = (string) $start->getRedirectUrl();
        $this->assertStringStartsWith('https://forum.example.test/boards/app.php/phpback/authorize?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $authorize);
        $flow = session()->get('phpbb_auth_flow');
        $this->assertSame($flow['state'], $authorize['state']);
        $this->assertSame(site_url('auth/phpbb/callback'), $authorize['redirect_uri']);
        $this->assertSame('S256', $authorize['code_challenge_method']);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $flow['verifier'], true)), '+/', '-_'), '='), $authorize['code_challenge']);

        $this->completeFlow([], ['email' => 'forum-member@example.test'], $flow)->assertRedirectTo(site_url('/'));
        $users = model(UserModel::class);
        $user = $users->findByPhpbbUserId(12);
        $this->assertSame(0, (int) $user->isadmin);
        $this->assertSame('', $user->pass);
        $this->assertNull($user->email_verified_at);
        $this->assertSame((int) $user->id, current_user_id());
        $this->assertSame(['forum-member@example.test'], array_column($this->mails, 'to'));

        session()->destroy();
        $this->completeFlow([], ['email' => 'new@example.test'])->assertRedirectTo(site_url('/'));
        $this->assertSame((int) $user->id, current_user_id());
        $this->assertSame(2, $users->countAllResults());
        $this->assertNull($users->findByEmail('new@example.test'));
    }

    public function testAnAddressTheForumConfirmedNeedsNoSecondConfirmation(): void
    {
        $this->completeFlow([], ['email' => 'Forum-Member@example.test', 'email_verified' => true])->assertRedirectTo(site_url('/'));
        $user = model(UserModel::class)->findByPhpbbUserId(12);
        $this->assertTrue(UserModel::isEmailVerified($user));
        $this->assertSame([], $this->mails);

        // A truthy value that is not the boolean true does not vouch for the address.
        $this->completeFlow([], ['user_id' => 13, 'email' => 'other@example.test', 'email_verified' => 'yes']);
        $this->assertFalse(UserModel::isEmailVerified(model(UserModel::class)->findByPhpbbUserId(13)));
        $this->assertSame(['other@example.test'], array_column($this->mails, 'to'));
    }

    public function testAReturningMemberIsConfirmedOnceTheForumVouchesForTheSameAddress(): void
    {
        $this->completeFlow()->assertRedirectTo(site_url('/'));
        $users = model(UserModel::class);
        $this->assertFalse(UserModel::isEmailVerified($users->findByPhpbbUserId(12)));

        // A forum address that differs from the PHPBack one confirms nothing.
        session()->destroy();
        $this->completeFlow([], ['email' => 'changed@example.test', 'email_verified' => true]);
        $this->assertFalse(UserModel::isEmailVerified($users->findByPhpbbUserId(12)));

        session()->destroy();
        $this->completeFlow([], ['email_verified' => true])->assertRedirectTo(site_url('/'));
        $this->assertTrue(UserModel::isEmailVerified($users->findByPhpbbUserId(12)));
    }

    public function testMatchingEmailRequiresExplicitLinkingAndKeepsTheLocalAccount(): void
    {
        $users = model(UserModel::class);
        $id = (int) $users->createUser('Existing member', 'forum-member@example.test', 'local-password', 7);
        $this->completeFlow()->assertRedirectTo(site_url('login'));
        $this->assertNull($users->find($id)->phpbb_user_id);
        $this->assertNull(current_user_id());
        $this->assertSame('error_phpbb_existing_account', session()->getFlashdata('phpbbSsoMessage'));

        $owner = ['isLoggedIn' => true, 'userid' => $id, 'username' => 'Existing member'];
        $this->withSession($owner)->post('auth/phpbb/link')->assertRedirect();
        $this->completeFlow($owner, [], session()->get('phpbb_auth_flow'))->assertRedirectTo(site_url('profile/' . $id));
        $this->assertNull($users->find($id)->phpbb_user_id);
        $this->withSession($owner + ['phpbb_auth_link' => session()->get('phpbb_auth_link')])
            ->post('auth/phpbb/confirm-link')->assertRedirectTo(site_url('profile/' . $id));

        $user = $users->findByPhpbbUserId(12);
        $this->assertSame($id, (int) $user->id);
        $this->assertSame(7, (int) $user->votes);
        $this->assertTrue(password_verify('local-password', $user->pass));
    }

    public function testCallbackRejectsWrongSessionExpiredFlowAndInvalidIdentity(): void
    {
        $this->completeFlow([], ['user_id' => 0])->assertRedirectTo(site_url('login'));
        $this->completeFlow([], [], $this->flow(['expires' => time() - 1]))->assertRedirectTo(site_url('login'));
        $this->withSession(['phpbb_auth_flow' => $this->flow()])->get('auth/phpbb/callback', [
            'state' => str_repeat('f', 64),
            'code' => str_repeat('c', 64),
        ])->assertRedirectTo(site_url('login'));
        $this->assertNull(session()->get('phpbb_auth_flow'));
        $this->assertSame(1, model(UserModel::class)->countAllResults());
        $this->assertNull(current_user_id());
    }

    public function testAdministratorReauthenticatesToLinkAndCanRevokeTheForumCredential(): void
    {
        $users = model(UserModel::class);
        $id = UserModel::FOUNDER_ID;
        $admin = ['isLoggedIn' => true, 'userid' => $id, 'auth_stamp' => phpback_auth_stamp($users->find($id))];
        $this->withSession($admin)->post('auth/phpbb/link')->assertRedirect();
        $this->completeFlow($admin, [], session()->get('phpbb_auth_flow'));
        $pending = $admin + ['phpbb_auth_link' => session()->get('phpbb_auth_link')];

        $this->withSession($pending)->post('auth/phpbb/confirm-link', ['current_password' => 'wrong'])
            ->assertSessionHas('phpbbSsoMessage', 'error_confirm_local_password');
        $this->assertNull($users->findByPhpbbUserId(12));
        $this->withSession($pending)->post('auth/phpbb/confirm-link', ['current_password' => 'local-password'])
            ->assertSessionHas('phpbbSsoMessage', 'message_phpbb_linked');
        $this->assertSame($id, (int) $users->findByPhpbbUserId(12)->id);

        $this->withSession($admin)->post('auth/phpbb/unlink')
            ->assertSessionHas('phpbbSsoMessage', 'error_confirm_local_password');
        $this->withSession($admin)->post('auth/phpbb/unlink', ['current_password' => 'local-password'])
            ->assertSessionHas('phpbbSsoMessage', 'message_phpbb_unlinked');
        $this->assertNull($users->findByPhpbbUserId(12));
        $this->assertNotSame($admin['auth_stamp'], session()->get('auth_stamp'));
        $this->withSession($admin)->get('postidea')->assertRedirectTo(site_url('login'));
    }

    public function testBannedLinkedMemberCannotSignInAndForumErrorsDoNotCreateUsers(): void
    {
        $users = model(UserModel::class);
        $member = $users->createPhpbbMember(12, 'Banned member', 'forum-member@example.test', 10);
        $users->setBan((int) $member->id, -1);
        config(PhpbbSso::class)->expectedBoardId = self::BOARD_ID;
        $this->completeFlow()->assertRedirectTo(site_url('login/banned/-1'));
        $this->assertNull(current_user_id());

        $this->completeFlow([], ['user_id' => null])->assertRedirectTo(site_url('login'));
        $this->assertSame(2, $users->countAllResults());
    }

    public function testExistingForumLinkRequiresAnExplicitPinBeforeMigration(): void
    {
        model(UserModel::class)->createPhpbbMember(12, 'Forum member', 'forum-member@example.test', 10);
        $this->completeFlow()->assertSessionHas('phpbbSsoMessage', 'error_phpbb_board');
        $this->assertNull(current_user_id());

        config(PhpbbSso::class)->expectedBoardId = self::BOARD_ID;
        $this->completeFlow()->assertRedirectTo(site_url('/'));
        $this->assertNotNull(current_user_id());
    }

    public function testAForeignForumCannotReuseTheSameNumericId(): void
    {
        $this->completeFlow()->assertRedirectTo(site_url('/'));
        session()->destroy();
        $foreign = str_repeat('f', 32);
        config(PhpbbSso::class)->expectedBoardId = $foreign;
        $this->completeFlow([], ['board_id' => $foreign])->assertSessionHas('phpbbSsoMessage', 'error_phpbb_board');
        $this->assertNull(current_user_id());
        $this->assertSame(2, model(UserModel::class)->countAllResults());
    }

    private function completeFlow(array $session = [], array $identity = [], ?array $flow = null): TestResponse
    {
        $flow ??= $this->flow();
        $response = $identity + [
            'user_id' => 12, 'board_id' => self::BOARD_ID, 'name' => 'Forum member', 'email' => 'forum-member@example.test',
        ];
        $mock = new QueuedMockCURLRequest(config(App::class), new URI(), new Response(config(App::class)));
        $mock->setOutputs([json_encode($response, JSON_THROW_ON_ERROR)]);
        Services::injectMock('curlrequest', $mock);

        return $this->withSession($session + ['phpbb_auth_flow' => $flow])->get('auth/phpbb/callback', [
            'state' => $flow['state'],
            'code' => str_repeat('c', 64),
        ]);
    }

    private function flow(array $overrides = []): array
    {
        return $overrides + [
            'state' => str_repeat('a', 64),
            'verifier' => str_repeat('b', 64),
            'owner' => null,
            'expires' => time() + 60,
        ];
    }
}
