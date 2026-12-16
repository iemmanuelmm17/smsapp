<?php
declare(strict_types=1);

namespace SmsApp\Messaging;

interface SmtpTransport
{
    /** @param array{host:string,port:int,encryption:string,username:string,password:string,timeout:int,from_email:string,from_name:string} $settings */
    public function send(array $settings, string $recipient, string $subject, string $textBody, string $htmlBody): void;
}
