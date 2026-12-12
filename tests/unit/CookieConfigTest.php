<?php

namespace Tests\Unit;

use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Cookie;

/**
 * @internal
 */
final class CookieConfigTest extends CIUnitTestCase
{
    private string $baseURL;

    protected function setUp(): void
    {
        parent::setUp();
        $this->baseURL = config(App::class)->baseURL;
    }

    protected function tearDown(): void
    {
        config(App::class)->baseURL = $this->baseURL;
        putenv('cookie.secure');
        parent::tearDown();
    }

    public function testCookiesAreSecureWhenTheSiteIsServedOverHttps(): void
    {
        config(App::class)->baseURL = 'https://feedback.example.com/';
        $this->assertTrue((new Cookie())->secure);
    }

    public function testCookiesStayPlainOverHttp(): void
    {
        config(App::class)->baseURL = 'http://localhost:8080/';
        $this->assertFalse((new Cookie())->secure);
    }

    public function testExplicitSettingWins(): void
    {
        config(App::class)->baseURL = 'https://feedback.example.com/';
        putenv('cookie.secure=false');
        $this->assertFalse((new Cookie())->secure);
    }
}
