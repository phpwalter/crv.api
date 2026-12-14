<?php

declare(strict_types=1);

namespace Crv\Api\Controller;

use Crv\Api\Database;
use Crv\Api\Http\ApiError;
use Crv\Api\Http\Respond;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Read-only catalogue: genres, shows, episodes, people, characters, search. Needs the "read" scope. */
final class Catalog
{
    private const MAX_LIMIT = 1000;

    public function __construct(private Database $db)
    {
    }

    // ---- genres ----------------------------------------------------------

    public function genres(Request $req, Response $res): Response
    {
        $genres = array_map(self::genreSummary(...), $this->db->rows('api.list_genres'));
        return Respond::data($res, $genres, meta: ['total' => count($genres)]);
    }

    public function genre(Request $req, Response $res, array $args): Response
    {
        $slug = self::slug($args['slug']);
        $match = array_values(array_filter($this->db->rows('api.list_genres'), static fn ($g) => $g['slug'] === $slug));
        if (!$match) {
            throw ApiError::notFound("Genre \"{$slug}\"");
        }
        $genre = self::genreSummary($match[0]);
        $genre['shows'] = array_values(array_map(
            self::showSummary(...),
            array_filter($this->db->rows('api.list_shows'), static fn ($s) => $s['genre_slug'] === $slug),
        ));
        return Respond::data($res, $genre);
    }

    // ---- shows -----------------------------------------------------------

    public function shows(Request $req, Response $res): Response
    {
        $q = $req->getQueryParams();
        $shows = $this->db->rows('api.list_shows');
        if (isset($q['genre']) && $q['genre'] !== '') {
            $genre = self::slug((string) $q['genre']);
            $shows = array_values(array_filter($shows, static fn ($s) => $s['genre_slug'] === $genre));
        }
        [$limit, $offset] = self::page($q);
        $total = count($shows);
        $page = array_map(self::showSummary(...), array_slice($shows, $offset, $limit));
        return Respond::data($res, $page, meta: ['total' => $total, 'limit' => $limit, 'offset' => $offset]);
    }

    public function show(Request $req, Response $res, array $args): Response
    {
        $slug = self::slug($args['slug']);
        $show = $this->db->json('api.show_detail_by_slug', [$slug]);
        if ($show === null) {
            throw ApiError::notFound("Show \"{$slug}\"");
        }
        return Respond::data($res, $show);
    }

    /** GET /v1/shows/{slug}/aired/{date}: what the show broadcast that day. */
    public function aired(Request $req, Response $res, array $args): Response
    {
        $slug = self::slug($args['slug']);
        $date = (string) $args['date'];
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) {
            throw ApiError::badRequest('date must be YYYY-MM-DD');
        }
        $show = $this->db->json('api.show_detail_by_slug', [$slug]);
        if ($show === null) {
            throw ApiError::notFound("Show \"{$slug}\"");
        }
        $rows = $this->db->rows('api.what_aired', [$show['title'], $date]);
        return Respond::data($res, $rows, meta: ['show' => $slug, 'date' => $date, 'total' => count($rows)]);
    }

    // ---- episodes, people, characters --------------------------------------

    public function episode(Request $req, Response $res, array $args): Response
    {
        return $this->byId($res, 'api.episode_detail', $args['id'], 'Episode');
    }

    public function episodeCharacters(Request $req, Response $res, array $args): Response
    {
        $id = self::id($args['id']);
        if ($this->db->json('api.episode_detail', [$id]) === null) {
            throw ApiError::notFound("Episode {$id}");
        }
        $chars = $this->db->json('api.episode_characters', [$id]) ?? [];
        return Respond::data($res, $chars, meta: ['total' => count($chars)]);
    }

    public function person(Request $req, Response $res, array $args): Response
    {
        return $this->byId($res, 'api.person_detail_by_id', $args['id'], 'Person');
    }

    public function character(Request $req, Response $res, array $args): Response
    {
        return $this->byId($res, 'api.character_detail', $args['id'], 'Character');
    }

    // ---- search ------------------------------------------------------------

    /**
     * GET /v1/search?q=...&type=show,person,episode,plot&show=<slug>
     * Fuzzy name/title matches, plus full-text plot search when type includes "plot".
     */
    public function search(Request $req, Response $res): Response
    {
        $p = $req->getQueryParams();
        $q = trim((string) ($p['q'] ?? ''));
        if (mb_strlen($q) < 2 || mb_strlen($q) > 100) {
            throw ApiError::badRequest('q must be 2 to 100 characters');
        }
        $types = array_filter(explode(',', (string) ($p['type'] ?? 'show,person,episode')));
        $unknown = array_diff($types, ['show', 'person', 'episode', 'plot']);
        if ($unknown) {
            throw ApiError::badRequest('type may be show, person, episode and/or plot');
        }
        $show = isset($p['show']) && $p['show'] !== '' ? self::slug((string) $p['show']) : null;
        $limit = 20;

        $out = [];
        if (in_array('show', $types, true)) {
            $out['shows'] = array_slice($this->db->rows('api.find_show', [$q, 0.3]), 0, $limit);
        }
        if (in_array('person', $types, true)) {
            $out['people'] = array_slice($this->db->rows('api.find_person', [$q, 0.3]), 0, $limit);
        }
        if (in_array('episode', $types, true)) {
            $out['episodes'] = array_slice($this->db->rows('api.find_episode', [$q, $show, 0.3]), 0, $limit);
        }
        if (in_array('plot', $types, true)) {
            $out['plots'] = array_slice($this->db->rows('api.search_plots', [$q, $show]), 0, $limit);
        }
        return Respond::data($res, $out, meta: ['q' => $q, 'limit_per_type' => $limit]);
    }

    // ---- the caller's own key ---------------------------------------------

    public function key(Request $req, Response $res): Response
    {
        $k = $req->getAttribute('apiKey');
        return Respond::data($res, [
            'key_prefix' => $k['key_prefix'],
            'scopes' => $k['scopes'],
            'limits' => [
                'per_minute' => $k['limit_minute'],
                'remaining_minute' => $k['remaining_minute'],
                'per_day' => $k['limit_day'],
                'remaining_day' => $k['remaining_day'],
            ],
        ]);
    }

    // ---- helpers ------------------------------------------------------------

    private function byId(Response $res, string $function, string $rawId, string $what): Response
    {
        $id = self::id($rawId);
        $data = $this->db->json($function, [$id]);
        if ($data === null) {
            throw ApiError::notFound("{$what} {$id}");
        }
        return Respond::data($res, $data);
    }

    private static function genreSummary(array $g): array
    {
        return ['id' => $g['genre_id'], 'name' => $g['name'], 'slug' => $g['slug'], 'show_count' => $g['show_count']];
    }

    private static function showSummary(array $s): array
    {
        return [
            'id' => $s['show_id'],
            'title' => $s['title'],
            'sort_title' => $s['sort_title'],
            'slug' => $s['slug'],
            'format' => $s['format'],
            'genre' => $s['genre_slug'] === null ? null : ['name' => $s['genre_name'], 'slug' => $s['genre_slug']],
            'description' => $s['description'],
            'first_aired' => $s['first_aired'] === null ? null : ['date' => $s['first_aired'], 'precision' => $s['first_aired_precision']],
            'last_aired' => $s['last_aired'] === null ? null : ['date' => $s['last_aired'], 'precision' => $s['last_aired_precision']],
            'episodes' => [
                'produced' => $s['episodes_produced'],
                'logged' => $s['episodes_logged'] ?? 0,
                'on_hand' => $s['episodes_on_hand'] ?? 0,
            ],
        ];
    }

    /** @return array{0:int,1:int} */
    private static function page(array $q): array
    {
        $limit = isset($q['limit']) ? filter_var($q['limit'], FILTER_VALIDATE_INT) : 100;
        $offset = isset($q['offset']) ? filter_var($q['offset'], FILTER_VALIDATE_INT) : 0;
        if ($limit === false || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw ApiError::badRequest('limit must be 1 to ' . self::MAX_LIMIT);
        }
        if ($offset === false || $offset < 0) {
            throw ApiError::badRequest('offset must be 0 or more');
        }
        return [$limit, $offset];
    }

    private static function slug(string $slug): string
    {
        if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) || strlen($slug) > 200) {
            throw ApiError::badRequest("\"{$slug}\" is not a valid slug (lowercase letters, digits and hyphens)");
        }
        return $slug;
    }

    private static function id(string $id): int
    {
        if (!preg_match('/^[1-9]\d{0,17}$/', $id)) {
            throw ApiError::badRequest("\"{$id}\" is not a valid id");
        }
        return (int) $id;
    }
}
