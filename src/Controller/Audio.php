<?php

declare(strict_types=1);

namespace Crv\Api\Controller;

use Crv\Api\Database;
use Crv\Api\Http\ApiError;
use Crv\Api\Http\Respond;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Audio, for keys with the "audio" scope (the site's player uses an audio-only key).
 *
 * The API does not stream the file itself: it answers with the address of the
 * episode's public stream, which the browser then plays directly. That keeps
 * long downloads off the API, and range requests (seeking) go to the stream host.
 */
final class Audio
{
    public function __construct(private Database $db)
    {
    }

    /** GET /v1/episodes/{id}/audio */
    public function episode(Request $req, Response $res, array $args): Response
    {
        $raw = (string) $args['id'];
        if (!preg_match('/^[1-9]\d{0,17}$/', $raw)) {
            throw ApiError::badRequest("\"{$raw}\" is not a valid id");
        }
        $id = (int) $raw;
        if ($this->db->json('api.episode_detail', [$id]) === null) {
            throw ApiError::notFound("Episode {$id}");
        }
        $row = $this->db->row('api.episode_audio', [$id]);
        if (!$row || !$row['url']) {
            throw ApiError::notFound("Audio for episode {$id}");
        }
        return Respond::data($res, [
            'episode_id' => $id,
            'url' => $row['url'],
            'mime_type' => $row['mime_type'],
            'duration_seconds' => $row['duration_seconds'] === null ? null : (int) $row['duration_seconds'],
            'source' => $row['source_name'],
        ])->withHeader('Cache-Control', 'private, max-age=300');
    }

    /**
     * POST /v1/episodes/{id}/plays : adds one play to the episode's total for today. The player sends it once
     * per page visit, after 60 seconds heard. Nothing about the visitor is read or stored.
     */
    public function played(Request $req, Response $res, array $args): Response
    {
        $raw = (string) $args['id'];
        if (!preg_match('/^[1-9]\d{0,17}$/', $raw)) {
            throw ApiError::badRequest("\"{$raw}\" is not a valid id");
        }
        if (!$this->db->value('api.record_play', [(int) $raw])) {
            throw ApiError::notFound("Episode {$raw}");
        }
        return $res->withStatus(204);
    }
}
