<?php

declare(strict_types=1);

namespace Crv\Api\Mail;

interface Mailer
{
    public function send(string $to, string $subject, string $body): void;
}
