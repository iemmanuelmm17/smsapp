<?php
declare(strict_types=1);

namespace SmsApp\Tests\Fakes;

use RuntimeException;
use SmsApp\Messaging\SmtpTransport;

final class FakeSmtpTransport implements SmtpTransport
{
    /** @var list<array{recipient:string,subject:string,text:string,html:string}> */
    public array $sent = [];

    /** @var list<string> */
    public array $failures = [];

    public function send(array $settings, string $recipient, string $subject, string $textBody, string $htmlBody): void
    {
        if ($this->failures !== []) {
            throw new RuntimeException(array_shift($this->failures));
        }
        $this->sent[] = [
            'recipient' => $recipient,
            'subject' => $subject,
            'text' => $textBody,
            'html' => $htmlBody,
        ];
    }
}
