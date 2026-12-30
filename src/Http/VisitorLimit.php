<?php

declare(strict_types=1);

namespace Crv\Api\Http;

use Throwable;

/**
 * At most $max successful runs a day (UTC) for each visitor, for forms that need no key.
 *
 * IP addresses are never stored: the count sits in this server's memory (APCu) under a hash made with a random secret
 * that is itself only in memory, and both are gone within a day.
 *
 * The visitor is REMOTE_ADDR. Behind a proxy, set the web server to restore the visitor's address there (nginx
 * real_ip, Apache mod_remoteip); otherwise all visitors share one count.
 */
final class VisitorLimit
{
    private const DAY = 86400;

    public function __construct(private string $name, private int $max)
    {
    }

    /** Runs $work, or answers 429 when the visitor has reached the limit. Work that fails doesn't count. */
    public function run(string $ip, callable $work): mixed
    {
        if (!apcu_enabled()) {
            error_log("VisitorLimit {$this->name}: APCu is off, so there is no limit per visitor");
            return $work();
        }
        $day = intdiv(time(), self::DAY);
        $secret = apcu_entry("{$this->name}:{$day}:secret", static fn () => random_bytes(32), self::DAY);
        $key = "{$this->name}:{$day}:" . hash_hmac('sha256', self::visitor($ip), $secret);

        // counted before the work, so requests sent at the same moment can't all slip through
        if (apcu_inc($key, 1, $ok, self::DAY) > $this->max) {
            apcu_dec($key);
            throw new ApiError(429, 'We have received several of these from you today. Please try again tomorrow.',
                ['Retry-After' => (string) (($day + 1) * self::DAY - time())]);
        }
        try {
            return $work();
        } catch (Throwable $e) {
            apcu_dec($key);
            throw $e;
        }
    }

    /** One IPv6 connection usually has a whole /64 of addresses, so those count as one visitor. */
    private static function visitor(string $ip): string
    {
        $bytes = filter_var($ip, FILTER_VALIDATE_IP) ? (string) inet_pton($ip) : $ip;
        if (strlen($bytes) !== 16) {
            return $bytes;
        }
        $ipv4InIpv6 = str_repeat("\0", 10) . "\xff\xff";
        return str_starts_with($bytes, $ipv4InIpv6) ? substr($bytes, 12) : substr($bytes, 0, 8);
    }
}
