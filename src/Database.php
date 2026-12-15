<?php

declare(strict_types=1);

namespace Crv\Api;

use Crv\Api\Http\ApiError;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Database access. The API never touches tables: every call is a stored
 * function in the api schema (SELECT * FROM api.fn(...) / SELECT api.fn(...)).
 * The database login (crv_api) can't do anything else anyway.
 *
 * Errors raised with SQLSTATE CV400/CV404/CV409/CV429 become ApiError with
 * that HTTP status and the database's message.
 */
final class Database
{
    private int $savepoint = 0;

    public function __construct(private ?PDO $pdo = null)
    {
    }

    public static function fromConfig(): self
    {
        return new self();
    }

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
            $this->pdo->exec("SET application_name = 'crv.api'");
        }
        return $this->pdo;
    }

    /** All rows of a set-returning function. */
    public function rows(string $function, array $args = []): array
    {
        return $this->run(sprintf('SELECT * FROM %s(%s)', $this->name($function), $this->marks($args)), $args)->fetchAll();
    }

    /** First row of a set-returning function, or null. */
    public function row(string $function, array $args = []): ?array
    {
        $row = $this->run(sprintf('SELECT * FROM %s(%s)', $this->name($function), $this->marks($args)), $args)->fetch();
        return $row === false ? null : $row;
    }

    /** Scalar result of a function. */
    public function value(string $function, array $args = []): mixed
    {
        return $this->run(sprintf('SELECT %s(%s) AS v', $this->name($function), $this->marks($args)), $args)->fetchColumn();
    }

    /** jsonb result of a function, decoded (null when the function returns null). */
    public function json(string $function, array $args = []): mixed
    {
        $v = $this->value($function, $args);
        return $v === null ? null : json_decode((string) $v, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Run writes as an app user, in one transaction: crv.user_id is set for this
     * transaction only, so every change is recorded against that user.
     */
    public function asUser(int $userId, callable $work): mixed
    {
        $pdo = $this->pdo();
        $outer = $pdo->inTransaction();          // tests wrap everything in their own transaction
        if (!$outer) {
            $pdo->beginTransaction();
        }
        try {
            $this->setting('crv.user_id', (string) $userId, true);
            $result = $work($this);
            if (!$outer) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if (!$outer && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Session setting, e.g. crv.user_id for the key CLI. */
    public function setting(string $name, string $value, bool $local = false): void
    {
        $this->run('SELECT set_config(?, ?, ?)', [$name, $value, $local ? 'true' : 'false']);
    }

    /** Postgres text[] ('{a,b}') to a PHP array. Values here never contain commas or quotes. */
    public static function pgArray(?string $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $inner = trim($value, '{}');
        return $inner === '' ? [] : array_map(static fn ($v) => trim($v, '"'), explode(',', $inner));
    }

    /** Postgres text[] with quoted values (names with spaces, commas, quotes) to a PHP array. */
    public static function pgArrayText(?string $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $inner = substr($value, 1, -1);
        if ($inner === '') {
            return [];
        }
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"|([^,]+)/', $inner, $m, PREG_SET_ORDER);
        return array_map(static fn ($x) => isset($x[2]) && $x[2] !== '' ? $x[2] : stripcslashes($x[1]), $m);
    }

    /** PHP array to a Postgres text[] literal. */
    public static function toPgArray(?array $values): ?string
    {
        if ($values === null) {
            return null;
        }
        foreach ($values as $v) {
            if (!preg_match('/^[A-Za-z0-9:\/._-]+$/', (string) $v)) {
                throw new InvalidArgumentException("Unsupported array value: {$v}");
            }
        }
        return '{' . implode(',', $values) . '}';
    }

    private function run(string $sql, array $args): PDOStatement
    {
        $pdo = $this->pdo();
        // Inside a transaction (tests), keep one failed call from aborting the rest.
        $sp = null;
        if ($pdo->inTransaction()) {
            $sp = 'sp' . (++$this->savepoint);
            $pdo->exec("SAVEPOINT {$sp}");
        }
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute(array_values($args));
            if ($sp !== null) {
                $pdo->exec("RELEASE SAVEPOINT {$sp}");
            }
            return $stmt;
        } catch (PDOException $e) {
            if ($sp !== null) {
                $pdo->exec("ROLLBACK TO SAVEPOINT {$sp}");
            }
            $state = $e->errorInfo[0] ?? (string) $e->getCode();
            if (is_string($state) && preg_match('/^CV(\d{3})$/', $state, $m)) {
                throw new ApiError((int) $m[1], self::message($e), previous: $e);
            }
            throw $e;
        }
    }

    private static function message(PDOException $e): string
    {
        $text = $e->errorInfo[2] ?? $e->getMessage();
        $text = preg_replace('/^ERROR:\s+/', '', strtok((string) $text, "\n"));
        return trim((string) $text);
    }

    /** Schema-qualified, validated routine name (api.fn). */
    private function name(string $routine): string
    {
        if (!preg_match('/^api\.[a-z_][a-z0-9_]*$/', $routine)) {
            throw new InvalidArgumentException("Invalid routine name: {$routine} (expected api.<function>)");
        }
        return $routine;
    }

    private function marks(array $args): string
    {
        return implode(', ', array_fill(0, count($args), '?'));
    }
}
