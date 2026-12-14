<?php

declare(strict_types=1);

namespace Crv\Api\Mail;

use Crv\Api\Config;
use RuntimeException;

/** Picks the mailer from MAIL_TRANSPORT in .env. */
final class Mailers
{
    public static function fromConfig(string $rootDir): Mailer
    {
        return match (Config::get('MAIL_TRANSPORT', 'file')) {
            'file' => new FileMailer($rootDir . '/var/mail', Config::get('MAIL_FROM', 'Classic Radio Vault <no-reply@localhost>')),
            default => throw new RuntimeException('MAIL_TRANSPORT must be "file" for now (SMTP is not set up yet)'),
        };
    }
}
