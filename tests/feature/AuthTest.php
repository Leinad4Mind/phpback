<?php

namespace Tests\Feature;

use App\Models\RememberTokenModel;
use App\Models\UserModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Services;

/**
 * @internal
 */
final class AuthTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $refresh   = true;
    protected $namespace = 'App';

    protected function setUp(): void
    {
        parent::setUp();
        cache()->clean(); // reset the login/register throttler between tests
    }

    public function testRegisterCreatesUser(): void
    {
        $result = $this->post('action/register', [
            'name'      => 'New User',
            'email'     => 'new@example.com',
            'password'  => 'secret123',
            'password2' => 'secret123',
        ]);

        $result->assertRedirectTo(site_url('login/register'));
        $this->assertNotNull(model(UserModel::class)->findByEmail('new@example.com'));
    }

    public function testRegisterRejectsDuplicateEmail(): void
    {
        model(UserModel::class)->createUser('Existing', 'dup@example.com', 'secret123', 10, 0);

        $result = $this->post('action/register', [
            'name'      => 'Another',
            'email'     => 'dup@example.com',
            'password'  => 'secret123',
            'password2' => 'secret123',
        ]);

        $result->assertRedirectTo(site_url('register/exists'));
    }

    public function testRegisterRejectsShortPassword(): void
    {
        $result = $this->post('action/register', [
            'name'      => 'Short',
            'email'     => 'short@example.com',
            'password'  => '123',
            'password2' => '123',
        ]);

        $result->assertRedirectTo(site_url('register/pass'));
        $this->assertNull(model(UserModel::class)->findByEmail('short@example.com'));
    }

    public function testLoginValidStartsSession(): void
    {
        model(UserModel::class)->createUser('Log In', 'login@example.com', 'secret123', 10, 0);

        $result = $this->post('action/login', [
            'email'    => 'login@example.com',
            'password' => 'secret123',
        ]);

        $result->assertRedirectTo(site_url('/'));
        $this->assertTrue((bool) session()->get('isLoggedIn'));
        $this->assertSame('login@example.com', session()->get('email'));
    }

    public function testLoginInvalidIsRejected(): void
    {
        model(UserModel::class)->createUser('Log In', 'login@example.com', 'secret123', 10, 0);

        $result = $this->post('action/login', [
            'email'    => 'login@example.com',
            'password' => 'wrong-password',
        ]);

        $result->assertRedirectTo(site_url('login/errorlogin'));
        $this->assertNull(session()->get('isLoggedIn'));
    }

    public function testLogoutDestroysSession(): void
    {
        $id = (int) model(UserModel::class)->createUser('Member', 'logout@example.com', 'secret123', 10);
        $result = $this->withSession([
            'isLoggedIn' => true, 'userid' => $id, 'username' => 'Member', 'isadmin' => 0,
        ])->post('action/logout');

        $result->assertRedirectTo(site_url('/'));
    }

    public function testRememberMeCookieSurvivesTheRedirects(): void
    {
        $id     = (int) model(UserModel::class)->createUser('Member', 'member@example.com', 'secret123', 10);
        $tokens = model(RememberTokenModel::class);

        $login = $this->post('action/login', ['email' => 'member@example.com', 'password' => 'secret123', 'rememberme' => '1']);
        $login->assertCookie('phpback_remember');
        $first = $login->response()->getCookie('phpback_remember')->getValue();
        $this->assertSame($id, $tokens->verifyCookie($first));

        // Signing in from the cookie rotates it, and the browser receives the new one.
        service('superglobals')->setCookie('phpback_remember', $first);
        try {
            $auto = $this->withSession([])->get('/');
        } finally {
            service('superglobals')->unsetCookie('phpback_remember');
        }
        $auto->assertCookie('phpback_remember');
        $rotated = $auto->response()->getCookie('phpback_remember')->getValue();
        $this->assertNull($tokens->verifyCookie($first));
        $this->assertSame($id, $tokens->verifyCookie($rotated));

        // Each real request gets a fresh response; the test reuses the shared one.
        Services::resetSingle('response');
        $session = ['isLoggedIn' => true, 'userid' => $id, 'username' => 'Member', 'isadmin' => 0];
        $logout = $this->withSession($session)->post('action/logout');
        $logout->assertCookie('phpback_remember');
        // TestResponse::assertCookieExpired() checks the opposite, so ask the cookie itself.
        $this->assertTrue($logout->response()->getCookie('phpback_remember')->isExpired());
    }

    public function testPasswordChangeSignsOutOtherSessionsAndDevices(): void
    {
        $users = model(UserModel::class);
        $id    = (int) $users->createUser('Member', 'member@example.com', 'secret123', 10);
        $tokens = model(RememberTokenModel::class);
        $otherDevice = $tokens->issue($id);
        $thisDevice  = $tokens->issue($id);
        $session = [
            'isLoggedIn' => true, 'userid' => $id, 'username' => 'Member', 'email' => 'member@example.com',
            'isadmin' => 0, 'auth_stamp' => phpback_auth_stamp($users->find($id)),
        ];

        service('superglobals')->setCookie('phpback_remember', $thisDevice);
        try {
            $result = $this->withSession($session)->post('action/changepassword', [
                'old' => 'secret123', 'new' => 'changed123', 'rnew' => 'changed123',
            ]);
        } finally {
            service('superglobals')->unsetCookie('phpback_remember');
        }

        $result->assertSessionHas('message', 'passwordchanged');
        $this->assertSame(phpback_auth_stamp($users->find($id)), session('auth_stamp'), 'this session stays signed in');
        $this->assertNull($tokens->verifyCookie($otherDevice));
        $this->assertNull($tokens->verifyCookie($thisDevice));
        $result->assertCookie('phpback_remember');
        $this->assertSame($id, $tokens->verifyCookie($result->response()->getCookie('phpback_remember')->getValue()));

        // A session opened with the old password is signed out on its next request.
        $this->withSession($session)->post('action/comment', ['idea_id' => 1, 'content' => 'Hi'])
            ->assertRedirectTo(site_url('login'));
        $this->withSession($session)->get('postidea')->assertRedirectTo(site_url('login'));
    }

    public function testSessionWithoutStampAdoptsTheCurrentOne(): void
    {
        $users = model(UserModel::class);
        $id    = (int) $users->createUser('Member', 'member@example.com', 'secret123', 10);

        $this->withSession(['isLoggedIn' => true, 'userid' => $id, 'username' => 'Member', 'isadmin' => 0])
            ->get('postidea')->assertOK();
        $this->assertSame(phpback_auth_stamp($users->find($id)), session('auth_stamp'));
    }
}
