<?php

declare(strict_types=1);

namespace Crv\Api\Controller;

use Crv\Api\Database;
use Crv\Api\Http\ApiError;
use Crv\Api\Http\Respond;
use Crv\Api\Http\VisitorLimit;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** The site's "Help curate this show" form. Stores the application; grants nothing. */
final class Curators
{
    private const HELPS_WITH = ['facts', 'cast', 'recordings', 'pictures'];
    private const LIMITS = ['name' => 100, 'email' => 254, 'shows' => 500, 'about' => 3000];
    private const PER_VISITOR_PER_DAY = 5;

    public function __construct(private Database $db)
    {
    }

    public function apply(Request $req, Response $res): Response
    {
        $body = $req->getParsedBody();
        if (!is_array($body)) {
            throw ApiError::badRequest('send JSON or a form with name, email and shows');
        }
        $in = [];
        foreach (self::LIMITS as $field => $max) {
            $value = $body[$field] ?? '';
            $in[$field] = is_string($value) ? trim($value) : '';
            if (mb_strlen($in[$field]) > $max) {
                throw ApiError::badRequest("{$field} is too long ({$max} characters at most)");
            }
        }
        // People never see this field; programs that fill in every field do.
        if (($body['website'] ?? '') === '') {
            $adult = in_array($body['adult'] ?? null, [true, 'yes'], true);
            $helps = array_values(array_intersect(self::HELPS_WITH, (array) ($body['helps_with'] ?? [])));
            // The database holds the limits per e-mail and for everyone together; this one stops a single visitor using those up.
            (new VisitorLimit('curators', self::PER_VISITOR_PER_DAY))->run(
                (string) ($req->getServerParams()['REMOTE_ADDR'] ?? ''),
                fn () => $this->db->row('api.apply_curator', [$in['name'], $in['email'], $in['shows'], Database::toPgArray($helps), $in['about'], $adult ? 'true' : 'false']),
            );
        }
        return Respond::data($res, ['message' => 'Application received.'], 201);
    }
}
