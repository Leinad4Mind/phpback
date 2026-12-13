<?php

namespace Tests\Feature;

use App\Models\PasswordResetModel;
use App\Models\EmailVerificationModel;
use App\Models\RememberTokenModel;
use App\Models\SettingModel;
use App\Models\UserModel;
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
 * @internal
 */
final class PasswordResetTest extends CIUnitTestCase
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
        Services::resetSingle('email');
        Services::resetSingle('curlrequest');
        parent::tearDown();
    }

    public function testLoginPageLeadsToTheRecoveryForm(): void
    {
        $this->withSession([])->get('login')->assertSee('Forgot your password?');
        $this->withSession([])->get('forgot-password')->assertSee('we will send you a link to choose a new password');
    }

    public function testTheAnswerDoesNotRevealWhetherAnAccountExists(): void
    {
        $this->withSession([])->post('action/forgot-password', ['email' => 'nobody@example.com'])
            ->assertRedirectTo(site_url('login/resetsent'));
        $this->assertSame([], $this->mails);

        model(UserModel::class)->createUser('Member', 'member@example.com', 'secret123', 10);
        $this->withSession([])->post('action/forgot-password', ['email' => 'member@example.com'])
            ->assertRedirectTo(site_url('login/resetsent'));
        $this->assertCount(1, $this->mails);
        $this->withSession([])->get('login/resetsent')->assertSee('If an account uses that address');
    }

    public function testMailCarriesTheSiteTitleAndNotTheSoftwareName(): void
    {
        $settings = model(SettingModel::class);
        $settings->insert(['name' => 'title', 'value' => 'Ideias GoldTugAnime']);
        $settings->insert(['name' => 'language', 'value' => 'portuguese-european']);
        model(UserModel::class)->createUser('Member', 'member@example.com', 'secret123', 10);

        $this->withSession([])->post('action/forgot-password', ['email' => 'member@example.com']);
        $this->assertCount(1, $this->mails);
        $mail = $this->mails[0];
        $this->assertSame('Ideias GoldTugAnime', $mail['fromName']);
        $this->assertSame('Escolhe uma nova palavra-passe - Ideias GoldTugAnime', $mail['subject']);
        $this->assertStringContainsString('Abre esta ligação na próxima hora', $mail['message']);
        $this->assertStringNotContainsString('PHPBack', $mail['subject'] . $mail['message']);
    }

    public function testALinkSetsTheNewPasswordOnceAndEndsOtherSessions(): void
    {
        $users  = model(UserModel::class);
        $id     = (int) $users->createUser('Member', 'member@example.com', 'secret123', 10);
        $remember = model(RememberTokenModel::class)->issue($id);
        $oldSession = [
            'isLoggedIn' => true, 'userid' => $id, 'username' => 'Member', 'email' => 'member@example.com',
            'isadmin' => 0, 'auth_stamp' => phpback_auth_stamp($users->find($id)),
        ];
        $token = $this->requestLink('member@example.com');

        $this->withSession([])->get('reset-password/' . $token)->assertSee('Choose a new password');

        // Mistakes send the person back to the form without using up the link.
        $this->withSession([])->post('action/reset-password', ['token' => $token, 'new' => 'short', 'rnew' => 'short'])
            ->assertSessionHas('resetError', 'error_password');
        $this->withSession([])->post('action/reset-password', ['token' => $token, 'new' => 'chosen123', 'rnew' => 'chosen124'])
            ->assertSessionHas('resetError', 'error_passwords');
        $this->withSession()->get('reset-password/' . $token)->assertSee('Passwords do not match');

        $this->withSession([])->post('action/reset-password', ['token' => $token, 'new' => 'chosen123', 'rnew' => 'chosen123'])
            ->assertRedirectTo(site_url('login/passwordreset'));

        $this->assertNotNull($users->attemptLogin('member@example.com', 'chosen123'));
        $this->assertNull($users->attemptLogin('member@example.com', 'secret123'));
        $this->assertTrue(UserModel::isEmailVerified($users->find($id)), 'opening the link proves the address');
        $this->assertNull(model(RememberTokenModel::class)->verifyCookie($remember));
        $this->withSession($oldSession)->get('postidea')->assertRedirectTo(site_url('login'));

        $this->withSession([])->get('reset-password/' . $token)->assertRedirectTo(site_url('login/resetinvalid'));
        $this->withSession([])->post('action/reset-password', ['token' => $token, 'new' => 'again1234', 'rnew' => 'again1234'])
            ->assertRedirectTo(site_url('login/resetinvalid'));
        $this->assertNotNull($users->attemptLogin('member@example.com', 'chosen123'));
    }

    public function testExpiredLinksAreRefused(): void
    {
        $id    = (int) model(UserModel::class)->createUser('Member', 'member@example.com', 'secret123', 10);
        $token = $this->requestLink('member@example.com');
        model(PasswordResetModel::class)->where('user_id', $id)->set('expires', date('Y-m-d H:i:s', time() - 60))->update();

        $this->withSession([])->get('reset-password/' . $token)->assertRedirectTo(site_url('login/resetinvalid'));
        $this->withSession([])->post('action/reset-password', ['token' => $token, 'new' => 'chosen123', 'rnew' => 'chosen123'])
            ->assertRedirectTo(site_url('login/resetinvalid'));
        $this->assertNotNull(model(UserModel::class)->attemptLogin('member@example.com', 'secret123'));
    }

    public function testOnlyTheLatestEmailTokenCanBeConsumed(): void
    {
        $id = (int) model(UserModel::class)->createUser('Member', 'member@example.com', 'secret123', 10);
        foreach ([model(PasswordResetModel::class), model(EmailVerificationModel::class)] as $tokens) {
            $first = $tokens->issue($id);
            $latest = $tokens->issue($id);

            $this->assertSame(1, $tokens->where('user_id', $id)->countAllResults());
            $this->assertNull($tokens->consume($first));
            $this->assertSame($id, $tokens->consume($latest));
            $this->assertNull($tokens->consume($latest));
        }
    }

    public function testAnAccountWithoutPasswordCanChooseOne(): void
    {
        $users = model(UserModel::class);
        $id    = (int) $users->createUser('Google Member', 'google@example.com', 'secret123', 10);
        $users->removePassword($id);

        $token = $this->requestLink('google@example.com');
        $this->withSession([])->post('action/reset-password', ['token' => $token, 'new' => 'chosen123', 'rnew' => 'chosen123']);

        $this->assertNotNull($users->attemptLogin('google@example.com', 'chosen123'));
    }

    public function testRecoveryRevokesUnconfirmedExternalCredentials(): void
    {
        $users = model(UserModel::class);
        $user = $users->createPhpbbMember(42, 'Forum member', 'forum@example.com', 10);
        $id = (int) $user->id;
        $users->linkGoogle($id, 'google-pending');
        $confirmation = model(EmailVerificationModel::class)->issue($id);
        $token = $this->requestLink('forum@example.com');

        $this->withSession([])->post('action/reset-password', ['token' => $token, 'new' => 'chosen123', 'rnew' => 'chosen123'])
            ->assertRedirectTo(site_url('login/passwordreset'));

        $this->assertNull($users->findByPhpbbUserId(42));
        $this->assertNull($users->findByGoogleId('google-pending'));
        $this->assertNull(model(EmailVerificationModel::class)->peek($confirmation));
        $this->assertNotSame(phpback_auth_stamp($user), phpback_auth_stamp($users->find($id)));
        $this->assertTrue(UserModel::isEmailVerified($users->find($id)));
    }

    public function testRecoveryCanRevokeExternalCredentialsOnAConfirmedAccount(): void
    {
        $users = model(UserModel::class);
        $user = $users->createPhpbbMember(42, 'Forum member', 'forum@example.com', 10);
        $id = (int) $user->id;
        $users->markEmailVerified($id);
        $users->linkGoogle($id, 'google-linked');
        $token = $this->requestLink('forum@example.com');

        $this->withSession([])->post('action/reset-password', [
            'token' => $token, 'new' => 'chosen123', 'rnew' => 'chosen123', 'revoke_external' => '1',
        ])->assertRedirectTo(site_url('login/passwordreset'));

        $this->assertNull($users->findByPhpbbUserId(42));
        $this->assertNull($users->findByGoogleId('google-linked'));
        $this->assertNotNull($users->attemptLogin('forum@example.com', 'chosen123'));
    }

    public function testAMailboxGetsAtMostThreeLinksAnHour(): void
    {
        model(UserModel::class)->createUser('Member', 'member@example.com', 'secret123', 10);

        for ($i = 1; $i <= 4; $i++) {
            $this->withSession([])->post('action/forgot-password', ['email' => 'member@example.com'])
                ->assertRedirectTo(site_url('login/resetsent'));
        }

        $this->assertCount(3, $this->mails);
    }

    public function testRecoveryRequiresTheConfiguredCaptcha(): void
    {
        $this->configureCaptcha('turnstile');
        model(UserModel::class)->createUser('Member', 'member@example.com', 'secret123', 10);

        $page = $this->withSession([])->get('forgot-password');
        $page->assertOK();
        $this->assertStringContainsString('class="cf-turnstile" data-sitekey="site-key"', $page->getBody());

        $this->answerCaptcha(false);
        $this->withSession([])->post('action/forgot-password', ['email' => 'member@example.com', 'cf-turnstile-response' => 'bad'])
            ->assertSessionHas('forgotError', 'error_recaptcha');
        $this->assertSame([], $this->mails);
        $this->withSession()->get('forgot-password')->assertSee('Invalid Recaptcha code');

        $this->answerCaptcha(true);
        $this->withSession([])->post('action/forgot-password', ['email' => 'member@example.com', 'cf-turnstile-response' => 'good'])
            ->assertRedirectTo(site_url('login/resetsent'));
        $this->assertCount(1, $this->mails);
    }

    public function testIncompleteCaptchaRefusesRatherThanWavesThrough(): void
    {
        $this->configureCaptcha('turnstile', '');
        // The founder (#1) is the only administrator who sees and fixes the captcha keys.
        $founderId = (int) model(UserModel::class)->createUser('Founder', 'founder@example.com', 'secret123', 10, 3);
        model(UserModel::class)->createUser('Member', 'member@example.com', 'secret123', 10);

        $this->withSession([])->post('action/forgot-password', ['email' => 'member@example.com'])
            ->assertSessionHas('forgotError', 'error_recaptcha');
        $this->withSession([])->post('action/register', [
            'name' => 'Someone', 'email' => 'someone@example.com', 'password' => 'secret123', 'password2' => 'secret123',
        ])->assertRedirectTo(site_url('register/recaptcha'));
        $this->assertSame([], $this->mails);
        $this->assertNull(model(UserModel::class)->findByEmail('someone@example.com'));

        $this->assertSame(UserModel::FOUNDER_ID, $founderId);
        $founder = ['isLoggedIn' => true, 'userid' => $founderId, 'username' => 'Founder', 'email' => 'founder@example.com', 'isadmin' => 3];
        $this->withSession($founder)->get('admin/system')->assertSee('The captcha site key is set but its secret key is empty');

        $otherId = (int) model(UserModel::class)->createUser('Admin', 'admin@example.com', 'secret123', 10, 3);
        $other   = ['isLoggedIn' => true, 'userid' => $otherId, 'username' => 'Admin', 'email' => 'admin@example.com', 'isadmin' => 3];
        $this->withSession($other)->get('admin/system')->assertDontSee('The captcha site key is set but its secret key is empty');

        $this->configureCaptcha('turnstile');
        $this->withSession($founder)->get('admin/system')->assertDontSee('The captcha site key is set but its secret key is empty');
    }

    public function testCaptchaScriptsBindToTheirOwnForm(): void
    {
        $this->configureCaptcha('recaptcha_v3');

        foreach (['register', 'forgot-password'] as $page) {
            $body = $this->withSession([])->get($page)->getBody();
            $this->assertStringContainsString('api.js?render=site-key', $body, $page);
            $this->assertStringContainsString("document.currentScript.closest('form')", $body, $page);
            $this->assertStringNotContainsString("document.querySelector('form')", $body, $page);
        }
    }

    private function configureCaptcha(string $provider, string $secret = 'secret-key'): void
    {
        $settings = model(SettingModel::class);
        foreach (['recaptchapublic' => 'site-key', 'recaptchaprivate' => $secret, 'captcha_provider' => $provider] as $name => $value) {
            $row = $settings->where('name', $name)->first();
            $row === null ? $settings->insert(['name' => $name, 'value' => $value]) : $settings->updateValue((int) $row->id, $value);
        }
    }

    private function answerCaptcha(bool $success): void
    {
        $mock = new QueuedMockCURLRequest(config(App::class), new URI(), new Response(config(App::class)));
        $mock->setOutputs([json_encode(['success' => $success])]);
        Services::injectMock('curlrequest', $mock);
    }

    private function requestLink(string $email): string
    {
        $this->withSession([])->post('action/forgot-password', ['email' => $email]);
        $mail = end($this->mails);
        $this->assertSame($email, $mail['to']);
        $this->assertSame(1, preg_match('~/reset-password/([0-9a-f]{32}-[0-9a-f]{64})~', $mail['message'], $link));

        return $link[1];
    }
}
