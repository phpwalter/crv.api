<?php

declare(strict_types=1);

namespace Crv\Api\Controller;

use Crv\Api\Database;
use Crv\Api\Http\ApiError;
use Crv\Api\Http\Respond;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * A person's IDs on outside sites (IMDb, Wikidata, Wikipedia, ...), shown as links on their page.
 *
 * PUT /v1/people/{slug}/identifiers/{source}   (write scope; the key must belong to a user)
 *   JSON or form body: external_id (required), notes
 *   One active ID per person and source: a different one replaces the old (switched off, not
 *   deleted). An ID already held by someone else is refused (409). IMDb ids look like nm0469608,
 *   Wikidata ids like Q11880745. Returns the stored id and its URL; changed = false when the person
 *   already had exactly this id.
 */
final class PersonIdentifiers
{
    public function __construct(private Database $db)
    {
    }

    public function set(Request $req, Response $res, array $args): Response
    {
        $slug = (string) $args['slug'];
        $source = (string) $args['source'];
        if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug)) {
            throw ApiError::badRequest("\"{$slug}\" is not a valid person slug");
        }
        if (!preg_match('/^[a-z_]{2,30}$/', $source)) {
            throw ApiError::badRequest("\"{$source}\" is not a valid source code");
        }
        $key = $req->getAttribute('apiKey');
        if (empty($key['user_id'])) {
            throw new ApiError(403, 'this key is not tied to a user, so it cannot change data');
        }
        $body = (array) ($req->getParsedBody() ?? []);
        $id = trim((string) ($body['external_id'] ?? ''));
        if ($id === '') {
            throw ApiError::badRequest('send external_id');
        }
        $notes = isset($body['notes']) ? (string) $body['notes'] : null;

        $row = $this->db->asUser((int) $key['user_id'], fn (Database $db) => $db->row(
            'api.set_person_identifier',
            [$slug, $source, $id, $notes],
        ));
        $row['changed'] = filter_var($row['changed'] ?? false, FILTER_VALIDATE_BOOLEAN);
        return Respond::data($res, $row, $row['changed'] ? 201 : 200);
    }
}
