<?php

declare(strict_types=1);

namespace Crv\Api\Mail;

use RuntimeException;

/** Development: each message is written to var/mail/ as an .eml file instead of being sent. */
final class FileMailer implements Mailer
{
    public function __construct(private string $dir, private string $from)
    {
    }

    public function send(string $to, string $subject, string $body): void
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new RuntimeException("Can't create {$this->dir}");
        }
        $name = sprintf('%s/%s-%s.eml', $this->dir, date('Ymd-His'), bin2hex(random_bytes(3)));
        $message = "From: {$this->from}\r\nTo: {$to}\r\nSubject: {$subject}\r\nDate: " . date(DATE_RFC2822)
            . "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n" . str_replace("\n", "\r\n", $body) . "\r\n";
        if (file_put_contents($name, $message) === false) {
            throw new RuntimeException("Can't write {$name}");
        }
    }
}
