<?php

namespace Tests\Unit;

use App\Libraries\UpdateCheck;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\URI;
use CodeIgniter\Test\CIUnitTestCase;
use Config\App;
use Config\Services;
use Config\UpdateCheck as UpdateCheckConfig;
use Tests\Support\QueuedMockCURLRequest;

final class UpdateCheckTest extends CIUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        cache()->clean();
    }

    protected function tearDown(): void
    {
        cache()->clean();
        parent::tearDown();
    }

    public function testANewerReleaseIsReportedOnceAndThenServedFromTheCache(): void
    {
        $mock = $this->github(['{"tag_name":"v2.4.0"}', '{"tag_name":"v9.9.9"}']);
        $check = new UpdateCheck($this->enabled());

        $this->assertSame('2.4.0', $check->newerThan('2.3.5'));
        $this->assertSame('2.4.0', $check->newerThan('2.3.5'));
        $this->assertSame('https://api.github.com/repos/Leinad4Mind/phpback/releases/latest', (string) $mock->curl_options[CURLOPT_URL]);
        $this->assertSame('https://github.com/Leinad4Mind/phpback/releases/tag/v2.4.0', $check->releaseUrl('2.4.0'));
        $this->assertNull($check->newerThan('2.4.0'));
        $this->assertNull($check->newerThan('2.10.0'));
    }

    public function testUnusableAnswersAndADisabledCheckReportNothing(): void
    {
        foreach (['{"tag_name":"latest"}', '{"tag_name":"v3.0.0-beta1"}', 'not json', '{}'] as $body) {
            cache()->clean();
            $this->github([$body]);
            $this->assertNull((new UpdateCheck($this->enabled()))->newerThan('2.3.5'), $body);
        }

        cache()->clean();
        $mock = $this->github(['{"tag_name":"v9.0.0"}']);
        $disabled = new UpdateCheckConfig();
        $disabled->enabled = false;
        $this->assertNull((new UpdateCheck($disabled))->newerThan('2.3.5'));
        $this->assertEmpty($mock->curl_options);
    }

    private function enabled(): UpdateCheckConfig
    {
        $config = new UpdateCheckConfig();
        $config->enabled = true;

        return $config;
    }

    /** @param list<string> $bodies */
    private function github(array $bodies): QueuedMockCURLRequest
    {
        $mock = new QueuedMockCURLRequest(config(App::class), new URI(), new Response(config(App::class)));
        $mock->setOutputs($bodies);
        Services::injectMock('curlrequest', $mock);

        return $mock;
    }
}
