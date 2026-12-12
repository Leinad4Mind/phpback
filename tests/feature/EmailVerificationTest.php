<?php

namespace Tests\Feature;

use App\Models\CategoryModel;
use App\Models\CommentModel;
use App\Models\EmailVerificationModel;
use App\Models\IdeaFollowerModel;
use App\Models\IdeaModel;
use App\Models\RememberTokenModel;
use App\Models\SettingModel;
use App\Models\UserModel;
use App\Models\VoteModel;
use CodeIgniter\Config\Services;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\App;
use Tests\Support\CapturesMail;
use Tests\Support\QueuedMockCURLRequest;

/**
 * Email confirmation, and how it decides what linking Google to an existing
 * account does to that account.
 *
 * @internal
 */
final class EmailVerificationTest extends CIUnitTestCase
{
    use CapturesMail;
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $refresh   = true;
    protected $namespace = 'App';

    protected function setUp(): void
    {
        parent::setUp();
        Services::resetSingle('throttler');
        cache()->clean();
        $this->captureMail();
    }

    protected function tearDown(): void
    {
        Services::resetSingle('curlrequest');
        Services::resetSingle('email');
        parent::tearDown();
    }

    public function testRegistrationEmailsASingleUseConfirmationLink(): void
    {
        $this->post('action/register', [
            'name' => 'New Member', 'email' => 'new@example.com', 'password' => 'secret123', 'password2' => 'secret123',
        ])->assertRedirectTo(site_url('login/register'));

        $user = model(UserModel::class)->findByEmail('new@example.com');
        $this->assertFalse(UserModel::isEmailVerified($user));
        $this->assertCount(1, $this->mails);
        $this->assertSame('new@example.com', $this->mails[0]['to']);
        $this->assertSame(1, preg_match('~/verify-email/([0-9a-f]{32}-[0-9a-f]{64})~', $this->mails[0]['message'], $link));

        $this->withSession([])->get('verify-email/' . $link[1])->assertSessionHas('emailVerification', 'message_email_verified');
        $this->assertTrue(UserModel::isEmailVerified(model(UserModel::class)->find($user->id)));

        $this->withSession([])->get('verify-email/' . $link[1])->assertSessionHas('emailVerification', 'error_email_verification');
    }

    public function testExternalAccountConfirmationRequiresItsSignedInSession(): void
    {
        $users = model(UserModel::class);
        $user = $users->createPhpbbMember(42, 'Forum member', 'forum@example.com', 10);
        $id = (int) $user->id;
        $token = model(EmailVerificationModel::class)->issue($id);
        $this->withSession([])->get('verify-email/' . $token)
            ->assertSessionHas('emailVerification', 'error_verify_external_session');
        $this->assertFalse(UserModel::isEmailVerified($users->find($id)));

        $this->withSession(['userid' => $id, 'isLoggedIn' => true])->get('verify-email/' . $token)
            ->assertSessionHas('emailVerification', 'message_email_verified');
        $this->assertTrue(UserModel::isEmailVerified($users->find($id)));
    }

    public function testExpiredOrForgedLinksAreRejected(): void
    {
        $id     = (int) model(UserModel::class)->createUser('Member', 'member@example.com', 'secret123', 10);
        $tokens = model(EmailVerificationModel::class);
        $token  = $tokens->issue($id);

        $forged = substr($token, 0, 33) . str_repeat('0', 64);
        $this->assertNull($tokens->consume($forged));

        $tokens->where('user_id', $id)->set('expires', date('Y-m-d H:i:s', time() - 60))->update();
        $this->withSession([])->get('verify-email/' . $token)->assertSessionHas('emailVerification', 'error_email_verification');
        $this->assertFalse(UserModel::isEmailVerified(model(UserModel::class)->find($id)));
    }

    public function testUnconfirmedMembersSeeANoticeAndCanAskForANewLink(): void
    {
        $users   = model(UserModel::class);
        $id      = (int) $users->createUser('Member', 'member@example.com', 'secret123', 10);
        $session = $this->session($id, $users);

        $this->withSession($session)->get('/')->assertSee('Please confirm your email address: we sent a link to member@example.com.');

        for ($i = 1; $i <= 4; $i++) {
            $result = $this->withSession($session)->post('action/resend-verification');
        }
        $result->assertSessionHas('emailVerification', 'error_toomany');
        $this->assertCount(3, $this->mails);

        $users->markEmailVerified($id);
        $this->withSession($session)->get('/')->assertDontSee('Please confirm your email address');
    }

    public function testOnlyConfirmedMembersPublish(): void
    {
        $users   = model(UserModel::class);
        $id      = (int) $users->createUser('Member', 'member@example.com', 'secret123', 10);
        $session = $this->session($id, $users);
        $catId   = model(CategoryModel::class)->addCategory('General', 'd');
        $ideas   = model(IdeaModel::class);
        $ideaId  = $ideas->addIdea('An idea written before', 'A description long enough to be accepted.', $id, $catId);
        $ideas->update($ideaId, ['status' => 'considered']);
        $idea = ['title' => 'A brand new idea here', 'description' => 'A description long enough to be accepted.', 'category' => $catId];

        $this->withSession($session)->get('postidea')->assertSessionHas('emailVerification', 'error_confirm_to_post');
        $this->withSession($session)->post('action/newidea', $idea)->assertSessionHas('emailVerification', 'error_confirm_to_post');
        $comment = $this->withSession($session)->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post('action/comment', ['idea_id' => $ideaId, 'content' => 'Hello']);
        $comment->assertStatus(403);
        $comment->assertJSONFragment(['success' => false, 'error' => 'Confirm your email address to post, comment, vote and follow ideas: open the link we sent you, or ask for a new one below.']);
        $this->withSession($session)->get('editidea/' . $ideaId)->assertStatus(403);
        $this->assertSame(1, $ideas->where('authorid', $id)->countAllResults());
        $this->assertSame(0, model(CommentModel::class)->countForIdea($ideaId));

        $users->markEmailVerified($id);
        $this->withSession($session)->get('postidea')->assertOK();
        $this->withSession($session)->post('action/newidea', $idea);
        $this->withSession($session)->post('action/comment', ['idea_id' => $ideaId, 'content' => 'Hello']);
        $this->withSession($session)->get('editidea/' . $ideaId)->assertOK();
        $this->assertSame(2, $ideas->where('authorid', $id)->countAllResults());
        $this->assertSame(1, model(CommentModel::class)->countForIdea($ideaId));
    }

    public function testUnconfirmedMembersCannotVoteOrFollowButCanUndo(): void
    {
        $users   = model(UserModel::class);
        $author  = (int) $users->createUser('Author', 'author@example.com', 'secret123', 10);
        $id      = (int) $users->createUser('Member', 'member@example.com', 'secret123', 10);
        $session = $this->session($id, $users);
        $ideas   = model(IdeaModel::class);
        $ideaId  = $ideas->addIdea('An idea to vote on here', 'A description long enough to be accepted.', $author, model(CategoryModel::class)->addCategory('General', 'd'));
        $ideas->update($ideaId, ['status' => 'considered']);
        $other   = $ideas->addIdea('Another idea to vote on', 'A description long enough to be accepted.', $author, 1);
        $ideas->update($other, ['status' => 'considered']);
        $followers = model(IdeaFollowerModel::class);

        $page = $this->withSession($session)->get('idea/' . $ideaId);
        $page->assertOK();
        $this->assertStringNotContainsString('data-vue-component="VoteButton"', $page->getBody());
        $page->assertDontSee('Follow idea', 'button');

        $vote = $this->withSession($session)->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post('action/vote', ['ideaid' => $ideaId, 'votes' => 2]);
        $vote->assertStatus(403);
        $vote->assertJSONFragment(['success' => false]);
        $this->withSession($session)->post('action/follow-idea/' . $ideaId, ['follow' => '1'])
            ->assertSessionHas('emailVerification', 'error_confirm_to_post');
        $this->assertSame(0, (int) $ideas->find($ideaId)->votes);
        $this->assertFalse($followers->isFollowing($ideaId, $id));

        // A vote and a follow from before the rule can still be withdrawn.
        model(VoteModel::class)->castVote($other, $id, 3);
        $followers->setFollowing($other, $id, true);
        $voteId = (int) model(VoteModel::class)->forUserAndIdea($id, $other)->id;
        $this->withSession($session)->get('idea/' . $other)->assertSee('Unfollow idea', 'button');
        $this->withSession($session)->post('action/unvote', ['id' => $voteId]);
        $this->withSession($session)->post('action/follow-idea/' . $other, ['follow' => '0']);
        $this->assertSame(10, (int) $users->find($id)->votes);
        $this->assertFalse($followers->isFollowing($other, $id));

        $users->markEmailVerified($id);
        $this->withSession($session)->post('action/vote', ['ideaid' => $ideaId, 'votes' => 2]);
        $this->withSession($session)->post('action/follow-idea/' . $ideaId, ['follow' => '1']);
        $this->assertSame(2, (int) $ideas->find($ideaId)->votes);
        $this->assertTrue($followers->isFollowing($ideaId, $id));
    }

    public function testAdministratorsPublishWithoutConfirming(): void
    {
        $users = model(UserModel::class);
        $id    = (int) $users->createUser('Team', 'team@example.com', 'secret123', 10, 1);
        $catId = model(CategoryModel::class)->addCategory('General', 'd');
        $ideaId = model(IdeaModel::class)->addIdea('An idea to answer here', 'A description long enough to be accepted.', $id, $catId);

        $this->withSession(['isadmin' => 1] + $this->session($id, $users))
            ->post('action/comment', ['idea_id' => $ideaId, 'content' => 'Team reply']);
        $this->assertSame(1, model(CommentModel::class)->countForIdea($ideaId));
    }

    public function testAccountWithoutPasswordSetsOneWithoutTheOldOne(): void
    {
        $users = model(UserModel::class);
        $id    = (int) $users->createUser('Member', 'member@example.com', 'secret123', 10);
        $users->removePassword($id);
        $this->assertNull($users->attemptLogin('member@example.com', ''));

        $this->withSession($this->session($id, $users))->post('action/changepassword', ['new' => 'chosen123', 'rnew' => 'chosen123'])
            ->assertSessionHas('message', 'passwordchanged');
        $this->assertNotNull($users->attemptLogin('member@example.com', 'chosen123'));
    }

    public function testGoogleKeepsThePasswordOfAConfirmedAccount(): void
    {
        $users = model(UserModel::class);
        $id    = (int) $users->createUser('Member', 'member@example.com', 'secret123', 10);
        $users->markEmailVerified($id);

        $this->googleCallback('g-sub-1', 'member@example.com')->assertRedirectTo(site_url('/'));

        $this->assertSame('g-sub-1', $users->find($id)->google_id);
        $this->assertNotNull($users->attemptLogin('member@example.com', 'secret123'));
        $this->assertSame([], $this->mails);
    }

    public function testGoogleTakesOverAnUnconfirmedAccountFromWhoeverRegisteredIt(): void
    {
        $users = model(UserModel::class);
        $id    = (int) $users->createUser('Squatter', 'victim@example.com', 'squatter1', 10);
        $squatterToken   = model(RememberTokenModel::class)->issue($id);
        $squatterSession = $this->session($id, $users);

        $this->googleCallback('g-victim', 'victim@example.com')->assertRedirectTo(site_url('/'));

        $user = $users->find($id);
        $this->assertSame('g-victim', $user->google_id);
        $this->assertTrue(UserModel::isEmailVerified($user));
        $this->assertNull($users->attemptLogin('victim@example.com', 'squatter1'), 'the old password no longer works');
        $this->assertNull(model(RememberTokenModel::class)->verifyCookie($squatterToken));
        $this->withSession($squatterSession)->get('postidea')->assertRedirectTo(site_url('login'));

        $this->assertCount(1, $this->mails);
        $this->assertSame('victim@example.com', $this->mails[0]['to']);
        $this->assertStringContainsString('password was removed', $this->mails[0]['message']);
    }

    public function testGoogleRefusesAnEmailLinkedToAnotherGoogleAccount(): void
    {
        $users = model(UserModel::class);
        $id    = (int) $users->createUser('Member', 'member@example.com', 'secret123', 10);
        $users->linkGoogle($id, 'g-original');

        $this->googleCallback('g-other', 'member@example.com')->assertRedirectTo(site_url('login/googlefail'));
        $this->assertSame('g-original', $users->find($id)->google_id);
    }

    public function testGoogleRegistrationIsConfirmedAndHasNoPassword(): void
    {
        $this->googleCallback('g-new', 'fresh@example.com')->assertRedirectTo(site_url('/'));

        $user = model(UserModel::class)->findByEmail('fresh@example.com');
        $this->assertTrue(UserModel::isEmailVerified($user));
        $this->assertFalse(UserModel::hasPassword($user));
    }

    /** @return array<string, mixed> */
    private function session(int $id, UserModel $users): array
    {
        $user = $users->find($id);

        return [
            'isLoggedIn' => true, 'userid' => $id, 'username' => $user->name, 'email' => $user->email,
            'isadmin' => 0, 'auth_stamp' => phpback_auth_stamp($user),
        ];
    }

    private function googleCallback(string $sub, string $email): \CodeIgniter\Test\TestResponse
    {
        $settings = model(SettingModel::class);
        foreach (['google_client_id' => 'test-client-id', 'google_client_secret' => 'test-secret'] as $name => $value) {
            $settings->updateValue((int) $settings->where('name', $name)->first()->id, $value);
        }

        $mock = new QueuedMockCURLRequest(config(App::class), new URI(), new Response(config(App::class)));
        $mock->setOutputs([
            '{"access_token":"tok123","token_type":"Bearer"}',
            json_encode(['sub' => $sub, 'email' => $email, 'email_verified' => true, 'name' => 'Google User']),
        ]);
        Services::injectMock('curlrequest', $mock);

        return $this->withSession(['oauth2_state' => 's', 'oauth2_verifier' => 'v'])
            ->get('auth/google/callback', ['state' => 's', 'code' => 'abc']);
    }
}
