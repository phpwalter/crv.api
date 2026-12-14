<?php

declare(strict_types=1);

namespace Crv\Api\Controller;

use Crv\Api\Database;
use Crv\Api\Http\ApiError;
use Crv\Api\Http\Respond;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The rebuild queue, for the site generator (needs the "build" scope):
 *   GET  /v1/build/changes?limit=     pages waiting to be rebuilt, oldest first
 *   POST /v1/build/changes/ack        {"ids": [..]} once those pages are written
 */
final class Build
{
    public function __construct(private Database $db)
    {
    }

    public function changes(Request $req, Response $res): Response
    {
        $raw = $req->getQueryParams()['limit'] ?? 500;
        $limit = filter_var($raw, FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 5000) {
            throw ApiError::badRequest('limit must be 1 to 5000');
        }
        $rows = $this->db->rows('api.rebuild_changes', [$limit]);
        $changes = array_map(static fn ($r) => [
            'id' => $r['queue_id'],
            'entity' => $r['entity'],
            'entity_id' => $r['entity_id'],
            'reason' => $r['reason'],
            'queued_at' => $r['queued_at'],
        ], $rows);
        return Respond::data($res, $changes, meta: ['count' => count($changes), 'limit' => $limit]);
    }

    public function ack(Request $req, Response $res): Response
    {
        $body = $req->getParsedBody();
        $ids = is_array($body) ? ($body['ids'] ?? null) : null;
        if (!is_array($ids) || $ids === [] || count($ids) > 5000) {
            throw ApiError::badRequest('send {"ids": [...]} with 1 to 5000 queue ids');
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw ApiError::badRequest('ids must be positive integers');
            }
        }
        $done = (int) $this->db->value('api.ack_rebuild', ['{' . implode(',', $ids) . '}']);
        return Respond::data($res, ['acknowledged' => $done]);
    }
}
