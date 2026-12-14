<?php

declare(strict_types=1);

namespace Crv\Api\Http;

use Psr\Http\Message\ResponseInterface as Response;

/**
 * Every response is JSON:
 *   success  {"data": ..., "meta": {...}}       (meta only when there is some)
 *   error    {"error": {"status": 404, "message": "..."}}
 */
final class Respond
{
    public static function data(Response $res, mixed $data, int $status = 200, ?array $meta = null): Response
    {
        $body = ['data' => $data];
        if ($meta !== null) {
            $body['meta'] = $meta;
        }
        return self::json($res, $body, $status);
    }

    public static function error(Response $res, int $status, string $message): Response
    {
        return self::json($res, ['error' => ['status' => $status, 'message' => $message]], $status);
    }

    public static function json(Response $res, mixed $body, int $status = 200): Response
    {
        $res->getBody()->write(json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return $res->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus($status);
    }
}
