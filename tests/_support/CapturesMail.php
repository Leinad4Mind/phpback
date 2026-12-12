<?php

namespace Tests\Support;

use CodeIgniter\Config\Services;
use CodeIgniter\Email\Email;

/**
 * Replaces the mailer with a mock that records every message instead of
 * sending it. Call captureMail() in setUp() and read $this->mails.
 */
trait CapturesMail
{
    /** @var list<array{to: string, subject: string, message: string}> */
    private array $mails = [];

    private function captureMail(): void
    {
        $this->mails = [];
        $mail        = $this->createMock(Email::class);
        $current     = [];
        foreach (['clear', 'initialize', 'setFrom', 'setBCC'] as $method) {
            $mail->method($method)->willReturn($mail);
        }
        $mail->method('setTo')->willReturnCallback(static function ($to) use (&$current, $mail) {
            $current['to'] = (string) $to;
            return $mail;
        });
        $mail->method('setSubject')->willReturnCallback(static function (string $subject) use (&$current, $mail) {
            $current['subject'] = $subject;
            return $mail;
        });
        $mail->method('setMessage')->willReturnCallback(static function (string $message) use (&$current, $mail) {
            $current['message'] = $message;
            return $mail;
        });
        $mail->method('send')->willReturnCallback(function () use (&$current): bool {
            $this->mails[] = $current;
            $current       = [];
            return true;
        });
        Services::injectMock('email', $mail);
    }
}
