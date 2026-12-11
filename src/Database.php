<?php

declare(strict_types=1);

namespace Crv\Api;

use InvalidArgumentException;
use PDO;

/**
 * Database access. The API never touches tables directly: every request goes
 * through a stored function (SELECT * FROM crv.fn(...)) or procedure (CALL crv.proc(...)).
 */
final class Database
{
    private ?PDO $pdo = null;

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $dsn = sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                Config::get('DB_HOST', 'localhost'),
                Config::get('DB_PORT', '5432'),
                Config::get('DB_NAME', 'crv'),
            );
            $this->pdo = new PDO($dsn, Config::get('DB_USER', 'crv_api'), Config::get('DB_PASSWORD', ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        }
        return $this->pdo;
    }

    /** Call a set-returning function and return all rows. */
    public function select(string $function, array $args = []): array
    {
        $stmt = $this->pdo()->prepare(sprintf('SELECT * FROM %s(%s)', $this->name($function), $this->placeholders($args)));
        $stmt->execute(array_values($args));
        return $stmt->fetchAll();
    }

    /** Call a procedure (writes). */
    public function call(string $procedure, array $args = []): void
    {
        $stmt = $this->pdo()->prepare(sprintf('CALL %s(%s)', $this->name($procedure), $this->placeholders($args)));
        $stmt->execute(array_values($args));
    }

    /** Schema-qualified, validated routine name. */
    private function name(string $routine): string
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $routine)) {
            throw new InvalidArgumentException("Invalid routine name: {$routine}");
        }
        return Config::get('DB_SCHEMA', 'crv') . '.' . $routine;
    }

    private function placeholders(array $args): string
    {
        return implode(', ', array_fill(0, count($args), '?'));
    }
}
