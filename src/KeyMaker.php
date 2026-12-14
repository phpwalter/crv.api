<?php

declare(strict_types=1);

namespace Crv\Api;

/**
 * API keys look like  crv_Ab3dE6gH_<32 more letters and digits>.
 * The first 12 characters (crv_ + 8) are the key's public prefix, shown in
 * lists and logs; the database stores only the SHA-256 of the whole key.
 * E-mail verification tokens are 43 URL-safe characters, also stored hashed.
 */
final class KeyMaker
{
    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    /** @return array{key: string, prefix: string, hash: string} */
    public static function newKey(): array
    {
        $prefix = 'crv_' . self::random(8);
        $key = $prefix . '_' . self::random(32);
        return ['key' => $key, 'prefix' => $prefix, 'hash' => hash('sha256', $key)];
    }

    /** @return array{token: string, hash: string} */
    public static function newToken(): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        return ['token' => $token, 'hash' => hash('sha256', $token)];
    }

    private static function random(int $length): string
    {
        $out = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < $length; $i++) {
            $out .= self::ALPHABET[random_int(0, $max)];
        }
        return $out;
    }
}
