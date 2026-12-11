<?php

declare(strict_types=1);

namespace Crv\Api;

use Dotenv\Dotenv;
use RuntimeException;

/**
 * Settings from .env, read once.
 */
final class Config
{
    public static function load(string $rootDir): void
    {
        if (is_file($rootDir . '/.env')) {
            Dotenv::createImmutable($rootDir)->safeLoad();
        }

        $env = self::get('APP_ENV', 'dev');
        if (!in_array($env, ['dev', 'production'], true)) {
            throw new RuntimeException("APP_ENV must be \"dev\" or \"production\", got \"{$env}\"");
        }
    }

    public static function get(string $name, ?string $default = null): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
        return ($value === false || $value === '' || $value === null) ? $default : (string) $value;
    }

    public static function required(string $name): string
    {
        $value = self::get($name);
        if ($value === null) {
            throw new RuntimeException("Missing required setting {$name} in .env (see .env.example)");
        }
        return $value;
    }

    public static function bool(string $name, bool $default = false): bool
    {
        $value = self::get($name);
        return $value === null ? $default : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public static function isProduction(): bool
    {
        return self::get('APP_ENV', 'dev') === 'production';
    }
}
