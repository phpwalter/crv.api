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
        return Respond::data($res, $page, meta: self::pageMeta($total, $limit, $offset));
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

    /**
     * GET /v1/shows/{slug}/episodes?sort=number|title|released&order=asc|desc&limit=&offset=
     * With detail=full: the complete record of each episode (as /v1/episodes/{id}), by number,
     * up to 500 per page.
     */
    public function showEpisodes(Request $req, Response $res, array $args): Response
    {
        $slug = self::slug($args['slug']);
        $q = $req->getQueryParams();
        if (($q['detail'] ?? '') === 'full') {
            [$limit, $offset] = self::page($q + ['limit' => 200], 500);
            $rows = $this->db->rows('api.show_episode_details', [$slug, $limit, $offset]);
            $total = $rows ? (int) $rows[0]['total'] : count($this->db->rows('api.show_episode_details', [$slug, 1, 0]));
            $episodes = array_map(static fn ($r) => json_decode((string) $r['detail'], true, 512, JSON_THROW_ON_ERROR), $rows);
            return Respond::data($res, $episodes, meta: self::pageMeta($total, $limit, $offset) + ['detail' => 'full']);
        }
        if (isset($q['detail']) && $q['detail'] !== 'summary') {
            throw ApiError::badRequest('detail must be summary or full');
        }
        $sort = (string) ($q['sort'] ?? 'number');
        $order = strtolower((string) ($q['order'] ?? 'asc'));
        if (!in_array($order, ['asc', 'desc'], true)) {
            throw ApiError::badRequest('order must be asc or desc');
        }
        [$limit, $offset] = self::page($q);
        $rows = $this->db->rows('api.show_episodes', [$slug, $sort, $order === 'desc' ? 'true' : 'false', $limit, $offset]);
        $total = $rows ? (int) $rows[0]['total'] : count($this->db->rows('api.show_episodes', [$slug, $sort, 'false', 1, 0]));
        $episodes = array_map(static function (array $e): array {
            $id = $e['episode_id'];
            unset($e['episode_id'], $e['total']);
            return ['id' => $id] + $e;
        }, $rows);
        return Respond::data($res, $episodes, meta: self::pageMeta($total, $limit, $offset) + ['sort' => $sort, 'order' => $order]);
    }

    /** GET /v1/shows/{slug}/characters */
    public function showCharacters(Request $req, Response $res, array $args): Response
    {
        $slug = self::slug($args['slug']);
        $show = $this->db->json('api.show_detail_by_slug', [$slug]);
        if ($show === null) {
            throw ApiError::notFound("Show \"{$slug}\"");
        }
        $chars = $show['characters'] ?? [];
        return Respond::data($res, $chars, meta: ['show' => $slug, 'total' => count($chars)]);
    }

    /** GET /v1/shows/{slug}/people: cast and crew, performers first, then by episodes. */
    public function showPeople(Request $req, Response $res, array $args): Response
    {
        $slug = self::slug($args['slug']);
        $people = array_map(static fn ($p) => [
            'id' => $p['person_id'],
            'slug' => $p['slug'],
            'name' => $p['full_name'],
            'sort_name' => $p['sort_name'],
            'folder' => $p['folder_name'],
            'role' => ['code' => $p['role_code'], 'name' => $p['role_name'], 'performer' => $p['is_performer']],
            'episodes' => $p['episodes'],
            'years' => $p['first_year'] === null ? null : ['first' => $p['first_year'], 'last' => $p['last_year']],
            'show_credit' => $p['show_credit'],
            'characters' => Database::pgArrayText($p['characters']),
            'portrait' => $p['portrait_file'],
        ], $this->db->rows('api.show_people', [$slug]));
        return Respond::data($res, $people, meta: ['show' => $slug, 'total' => count($people)]);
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

    /** GET /v1/shows/{slug}/categories: the show's own browse categories, with episode counts. */
    public function showCategories(Request $req, Response $res, array $args): Response
    {
        $slug = $this->existingShow($args['slug']);
        $rows = array_map(static fn ($c) => [
            'slug' => $c['slug'],
            'name' => $c['category_name'],
            'description' => $c['description'],
            'sort_order' => $c['sort_order'],
            'episode_count' => $c['episode_count'],
        ], $this->db->rows('api.show_categories', [$slug]));
        return Respond::data($res, $rows, meta: ['show' => $slug, 'total' => count($rows)]);
    }

    /** GET /v1/shows/{slug}/episode-categories: every episode's categories (best fit first). */
    public function showEpisodeCategories(Request $req, Response $res, array $args): Response
    {
        $slug = $this->existingShow($args['slug']);
        $by = [];
        foreach ($this->db->rows('api.show_episode_categories', [$slug]) as $r) {
            $by[(string) $r['episode_id']][] = $r['category_slug'];
        }
        $rows = [];
        foreach ($by as $id => $cats) {
            $rows[] = ['episode_id' => (int) $id, 'categories' => $cats];
        }
        return Respond::data($res, $rows, meta: ['show' => $slug, 'total' => count($rows)]);
    }

    /** GET /v1/shows/{slug}/on-this-day/{MM-DD}: episodes first aired on that day, any year. */
    public function onThisDay(Request $req, Response $res, array $args): Response
    {
        $slug = $this->existingShow($args['slug']);
        $md = (string) $args['monthDay'];
        if (!preg_match('/^(\d{2})-(\d{2})$/', $md, $m) || !checkdate((int) $m[1], (int) $m[2], 2024)) {
            throw ApiError::badRequest('day must be MM-DD');
        }
        $rows = array_map(static fn ($e) => [
            'id' => $e['episode_id'],
            'episode_number' => $e['episode_number'],
            'title' => $e['title'],
            'released' => $e['released'],
        ], $this->db->rows('api.aired_on_day', [$slug, (int) $m[1], (int) $m[2]]));
        return Respond::data($res, $rows, meta: ['show' => $slug, 'day' => $md, 'total' => count($rows)]);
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

    /** GET /v1/people/{id or slug} */
    public function person(Request $req, Response $res, array $args): Response
    {
        $key = (string) $args['key'];
        if (ctype_digit($key)) {
            return $this->byId($res, 'api.person_detail_by_id', $key, 'Person');
        }
        $slug = self::slug($key);
        $person = $this->db->json('api.person_detail_by_slug', [$slug]);
        if ($person === null) {
            throw ApiError::notFound("Person \"{$slug}\"");
        }
        return Respond::data($res, $person);
    }

    /** GET /v1/people?limit=&offset= : every person by sort name. */
    public function people(Request $req, Response $res): Response
    {
        [$limit, $offset] = self::page($req->getQueryParams());
        $rows = $this->db->rows('api.list_people', [$limit, $offset]);
        $total = $rows ? (int) $rows[0]['total'] : $this->countPeople();
        $people = array_map(static fn ($p) => [
            'id' => $p['person_id'],
            'slug' => $p['slug'],
            'name' => $p['full_name'],
            'sort_name' => $p['sort_name'],
            'folder' => $p['folder_name'],
            'born' => $p['born'] === null ? null : ['date' => $p['born'], 'precision' => $p['born_precision']],
            'died' => $p['died'] === null ? null : ['date' => $p['died'], 'precision' => $p['died_precision']],
            'portrait' => $p['portrait_file'],
            'credits' => $p['credits'],
            'modified_at' => $p['modified_at'],
        ], $rows);
        return Respond::data($res, $people, meta: self::pageMeta($total, $limit, $offset));
    }

    private function countPeople(): int
    {
        $row = $this->db->row('api.list_people', [1, 0]);
        return $row ? (int) $row['total'] : 0;
    }

    /**
     * GET /v1/people/names : every active person with aliases, the shows they are credited on and their credited
     * years. For the research tools' name matching (crv.db docs/RESEARCH.md sections 7 and 10.7).
     */
    public function peopleNames(Request $req, Response $res): Response
    {
        $rows = array_map(static fn (array $r) => [
            'id' => (int) $r['person_id'],
            'slug' => $r['slug'],
            'name' => $r['full_name'],
            'aliases' => \Crv\Api\Database::pgArrayText($r['aliases']) ?? [],
            'shows' => \Crv\Api\Database::pgArrayText($r['shows']) ?? [],
            'first_year' => $r['first_year'] === null ? null : (int) $r['first_year'],
            'last_year' => $r['last_year'] === null ? null : (int) $r['last_year'],
        ], $this->db->rows('api.people_names', []));
        return Respond::data($res, $rows, meta: ['total' => count($rows)]);
    }

    /**
     * GET /v1/shows/{slug}/streams : the show's episodes that have a stream to play (a web address that
     * the last check did not mark broken). The site's builds use it to put a player on those episode pages.
     */
    public function showStreams(Request $req, Response $res, array $args): Response
    {
        $slug = self::slug($args['slug']);
        $ids = array_map(static fn (array $r) => (int) $r['episode_id'], $this->db->rows('api.show_streams', [$slug]));
        if ($ids === [] && $this->db->json('api.show_detail_by_slug', [$slug]) === null) {
            throw ApiError::notFound('Show');
        }
        return Respond::data($res, $ids, meta: ['episodes' => count($ids)]);
    }

    /**
     * GET /v1/shows/{slug}/plays : lifetime plays per episode (stats.episode_total), the rank within the show
     * and on the whole site (25+ plays only). meta: the show total, the show's rank among all shows and how many
     * episodes and shows are ranked; meta.sample says the numbers are test data.
     */
    public function showPlays(Request $req, Response $res, array $args): Response
    {
        $slug = self::slug($args['slug']);
        $rows = $this->db->rows('api.show_play_stats', [$slug]);
        if ($rows === []) {
            throw ApiError::notFound('Show');
        }
        $total = 0;
        $sample = false;
        $episodes = array_map(static function (array $r) use (&$total, &$sample) {
            $total += (int) $r['plays'];
            $sample = $sample || $r['is_sample'] === true || $r['is_sample'] === 't';
            return [
                'id' => (int) $r['episode_id'],
                'number' => $r['episode_number'] === null ? null : (int) $r['episode_number'],
                'title' => $r['title'],
                'plays' => (int) $r['plays'],
                'completes' => (int) $r['completes'],
                'listeners' => (int) $r['listeners'],
                'rank' => $r['show_rank'] === null ? null : (int) $r['show_rank'],
                'site_rank' => $r['site_rank'] === null ? null : (int) $r['site_rank'],
            ];
        }, $rows);
        $show = $this->db->row('api.show_play_summary', [$slug]);
        return Respond::data($res, $episodes, meta: [
            'plays' => $total,
            'episodes' => count($episodes),
            'site_ranked_episodes' => (int) $rows[0]['site_ranked'],
            'site_rank' => $show && $show['site_rank'] !== null ? (int) $show['site_rank'] : null,
            'site_ranked_shows' => $show ? (int) $show['ranked_shows'] : 0,
            'sample' => $sample,
        ]);
    }

    /** GET /v1/stats : home-page counts. */
    public function stats(Request $req, Response $res): Response
    {
        return Respond::data($res, $this->db->row('api.site_stats'));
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
        return [
            'id' => $g['genre_id'],
            'name' => $g['name'],
            'slug' => $g['slug'],
            'description' => $g['description'],
            'show_count' => $g['show_count'],
        ];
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
            // Only where the original run differs from the dates above; database V0140 adds these columns.
            'original_first_aired' => isset($s['original_first_aired']) ? ['date' => $s['original_first_aired'], 'precision' => $s['original_first_aired_precision']] : null,
            'original_last_aired' => isset($s['original_last_aired']) ? ['date' => $s['original_last_aired'], 'precision' => $s['original_last_aired_precision']] : null,
            'episodes' => [
                'produced' => $s['episodes_produced'],
                'logged' => $s['episodes_logged'] ?? 0,
                'on_hand' => $s['episodes_on_hand'] ?? 0,
            ],
        ];
    }

    /** @return array{0:int,1:int} */
    private static function page(array $q, int $max = self::MAX_LIMIT): array
    {
        $limit = isset($q['limit']) ? filter_var($q['limit'], FILTER_VALIDATE_INT) : 100;
        $offset = isset($q['offset']) ? filter_var($q['offset'], FILTER_VALIDATE_INT) : 0;
        if ($limit === false || $limit < 1 || $limit > $max) {
            throw ApiError::badRequest('limit must be 1 to ' . $max);
        }
        if ($offset === false || $offset < 0) {
            throw ApiError::badRequest('offset must be 0 or more');
        }
        return [$limit, $offset];
    }

    /** total, limit, offset and the next offset (null on the last page). */
    private static function pageMeta(int $total, int $limit, int $offset): array
    {
        return [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'next_offset' => $offset + $limit < $total ? $offset + $limit : null,
        ];
    }

    private function existingShow(string $raw): string
    {
        $slug = self::slug($raw);
        if ($this->db->json('api.show_detail_by_slug', [$slug]) === null) {
            throw ApiError::notFound("Show \"{$slug}\"");
        }
        return $slug;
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
