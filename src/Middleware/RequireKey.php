<?php

declare(strict_types=1);

namespace Crv\Api\Middleware;

use Crv\Api\Database;
use Crv\Api\Http\ApiError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Every data endpoint needs a key with the right scope (read, audio, write, build).
 * The key comes in the X-API-Key header or as "Authorization: Bearer <key>".
 * api.use_key checks it and counts the request against the key's limits; the
 * limits are reported in X-RateLimit-* headers on every response.
 */
final class RequireKey implements MiddlewareInterface
{
    public function __construct(private Database $db, private string $scope)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $key = self::extract($request);
        if ($key === null) {
            throw new ApiError(401, 'API key required: send it in the X-API-Key header. Request one with POST /v1/keys.');
        }

        $check = $this->db->row('api.use_key', [hash('sha256', $key), $this->scope, $request->getHeaderLine('Origin') ?: null]);
        $headers = self::limitHeaders($check);

        if (!$check || !$check['allowed']) {
            $status = (int) ($check['status'] ?? 401);
            if ($status === 429 && isset($headers['X-RateLimit-Reset'])) {
                $headers['Retry-After'] = (string) max(1, (int) $headers['X-RateLimit-Reset'] - time());
            }
            throw new ApiError($status, (string) ($check['reason'] ?? 'invalid API key'), $headers);
        }

        $check['scopes'] = Database::pgArray($check['scopes']);
        $response = $handler->handle($request->withAttribute('apiKey', $check));
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }
        return $response;
    }

    public static function extract(ServerRequestInterface $request): ?string
    {
        $key = trim($request->getHeaderLine('X-API-Key'));
        if ($key === '' && preg_match('/^Bearer\s+(\S+)$/i', $request->getHeaderLine('Authorization'), $m)) {
            $key = $m[1];
        }
        return $key === '' ? null : $key;
    }

    /** @return array<string, string> */
    private static function limitHeaders(?array $check): array
    {
        if (!$check || $check['limit_minute'] === null) {
            return [];
        }
        return [
            'X-RateLimit-Limit' => (string) $check['limit_minute'],
            'X-RateLimit-Remaining' => (string) max(0, (int) $check['remaining_minute']),
            'X-RateLimit-Reset' => (string) strtotime((string) $check['reset_at']),
            'X-RateLimit-Limit-Day' => (string) $check['limit_day'],
            'X-RateLimit-Remaining-Day' => (string) max(0, (int) $check['remaining_day']),
        ];
    }
}
