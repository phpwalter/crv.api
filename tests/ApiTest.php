<?php

declare(strict_types=1);

namespace Crv\Api\Tests;

use Crv\Api\App;
use Crv\Api\Config;
use Crv\Api\Database;
use Crv\Api\KeyMaker;
use Crv\Api\Mail\Mailer;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App as SlimApp;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

/**
 * Runs requests through the real app against the local crv database, as the
 * crv_api login, inside one transaction per test that is rolled back: test
 * keys and sign-ups never stay in the database.
 *
 * Needs .env with the crv_api login and ADMIN_USER_ID.
 */
final class ApiTest extends TestCase
{
    private Database $db;
    private SlimApp $app;
    private CapturingMailer $mail;

    protected function setUp(): void
    {
        $root = dirname(__DIR__);
        Config::load($root);
        $this->db = Database::fromConfig();
        $this->db->pdo()->beginTransaction();
        $this->mail = new CapturingMailer();
        $this->app = App::create($this->db, $this->mail, $root, true);
    }

    protected function tearDown(): void
    {
        $this->db->pdo()->rollBack();
    }

    private function key(array $scopes = ['read'], int $perMinute = 60, ?array $origins = null, ?int $userId = null): string
    {
        $k = KeyMaker::newKey();
        $this->db->setting('crv.user_id', (string) Config::required('ADMIN_USER_ID'), true);
        $this->db->value('api.issue_key', ['test', $k['prefix'], $k['hash'], Database::toPgArray($scopes), null, $userId,
            Database::toPgArray($origins), $perMinute, 5000, null, null]);
        $this->db->setting('crv.user_id', '', true);
        return $k['key'];
    }

    private function get(string $path, ?string $key = null, array $headers = []): ResponseInterface
    {
        $req = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost' . $path);
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $req = $req->withQueryParams($query);
        if ($key !== null) {
            $req = $req->withHeader('X-API-Key', $key);
        }
        foreach ($headers as $n => $v) {
            $req = $req->withHeader($n, $v);
        }
        return $this->app->handle($req);
    }

    private function post(string $path, array $body, string $ip = '127.0.0.9'): ResponseInterface
    {
        $req = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost' . $path, ['REMOTE_ADDR' => $ip])
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode($body)));
        return $this->app->handle($req);
    }

    private function put(string $path, ?string $key, array $body): ResponseInterface
    {
        $req = (new ServerRequestFactory())->createServerRequest('PUT', 'http://localhost' . $path)
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode($body)));
        if ($key !== null) {
            $req = $req->withHeader('X-API-Key', $key);
        }
        return $this->app->handle($req);
    }

    private static function body(ResponseInterface $res): array
    {
        return json_decode((string) $res->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    // ---- no key needed ----------------------------------------------------

    public function testHealthNeedsNoKey(): void
    {
        $res = $this->get('/v1/health');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('ok', self::body($res)['data']['status']);
        self::assertSame('*', $res->getHeaderLine('Access-Control-Allow-Origin'));
    }

    public function testOpenApiDocument(): void
    {
        $doc = self::body($this->get('/v1/openapi.json'));
        self::assertStringStartsWith('3.', $doc['openapi']);
        self::assertArrayHasKey('/shows/{slug}', $doc['paths']);
    }

    public function testPreflight(): void
    {
        $req = (new ServerRequestFactory())->createServerRequest('OPTIONS', 'http://localhost/v1/shows')
            ->withHeader('Origin', 'https://example.org');
        $res = $this->app->handle($req);
        self::assertSame(204, $res->getStatusCode());
        self::assertStringContainsString('X-API-Key', $res->getHeaderLine('Access-Control-Allow-Headers'));
    }

    // ---- keys ----------------------------------------------------------------

    public function testDataNeedsAKey(): void
    {
        $res = $this->get('/v1/genres');
        self::assertSame(401, $res->getStatusCode());
        self::assertStringContainsString('X-API-Key', self::body($res)['error']['message']);

        self::assertSame(401, $this->get('/v1/genres', 'crv_NotAKey0_' . str_repeat('x', 32))->getStatusCode());
    }

    public function testBearerHeaderWorksToo(): void
    {
        $key = $this->key();
        self::assertSame(200, $this->get('/v1/genres', null, ['Authorization' => "Bearer {$key}"])->getStatusCode());
    }

    public function testScopeIsEnforced(): void
    {
        $res = $this->get('/v1/genres', $this->key(['build']));
        self::assertSame(403, $res->getStatusCode());
        self::assertStringContainsString('"read"', self::body($res)['error']['message']);
    }

    public function testOriginRestriction(): void
    {
        $key = $this->key(['read'], 60, ['https://classicradiovault.com']);
        self::assertSame(403, $this->get('/v1/genres', $key, ['Origin' => 'https://elsewhere.example'])->getStatusCode());
        self::assertSame(200, $this->get('/v1/genres', $key, ['Origin' => 'https://classicradiovault.com'])->getStatusCode());
    }

    public function testRateLimit(): void
    {
        $key = $this->key(['read'], 2);
        $first = $this->get('/v1/genres', $key);
        self::assertSame('2', $first->getHeaderLine('X-RateLimit-Limit'));
        self::assertSame('1', $first->getHeaderLine('X-RateLimit-Remaining'));
        self::assertSame(200, $this->get('/v1/genres', $key)->getStatusCode());
        $third = $this->get('/v1/genres', $key);
        self::assertSame(429, $third->getStatusCode());
        self::assertGreaterThan(0, (int) $third->getHeaderLine('Retry-After'));
        self::assertSame('0', $third->getHeaderLine('X-RateLimit-Remaining'));
    }

    public function testOwnKeyInfo(): void
    {
        $data = self::body($this->get('/v1/key', $this->key(['read', 'audio'])))['data'];
        self::assertSame(['read', 'audio'], $data['scopes']);
        self::assertSame(60, $data['limits']['per_minute']);
    }

    public function testSelfServiceSignup(): void
    {
        $res = $this->post('/v1/keys', ['email' => 'fan@example.com', 'name' => 'A Fan', 'purpose' => 'testing']);
        self::assertSame(202, $res->getStatusCode());
        self::assertCount(1, $this->mail->sent);
        self::assertSame('fan@example.com', $this->mail->sent[0]['to']);
        self::assertMatchesRegularExpression('#/v1/keys/verify\?token=([A-Za-z0-9_-]{43})#', $this->mail->sent[0]['body']);
        preg_match('#token=([A-Za-z0-9_-]{43})#', $this->mail->sent[0]['body'], $m);

        $issued = $this->get('/v1/keys/verify?token=' . $m[1]);
        self::assertSame(201, $issued->getStatusCode());
        $data = self::body($issued)['data'];
        self::assertSame(['read'], $data['scopes']);
        self::assertSame(200, $this->get('/v1/genres', $data['api_key'])->getStatusCode());

        self::assertSame(404, $this->get('/v1/keys/verify?token=' . $m[1])->getStatusCode(), 'a link works once');
    }

    public function testSignupValidation(): void
    {
        self::assertSame(400, $this->post('/v1/keys', ['email' => 'nope', 'name' => 'x'])->getStatusCode());
        self::assertSame(404, $this->get('/v1/keys/verify?token=short')->getStatusCode());
        self::assertCount(0, $this->mail->sent);
    }

    public function testCuratorApplication(): void
    {
        $form = ['name' => 'A Fan', 'email' => 'Fan@example.com', 'shows' => 'The Goon Show', 'helps_with' => ['facts', 'nonsense'], 'about' => 'I have the scripts.', 'adult' => 'yes'];
        self::assertSame(400, $this->post('/v1/curators', ['email' => 'nope'] + $form)->getStatusCode());
        self::assertSame(400, $this->post('/v1/curators', ['shows' => ' '] + $form)->getStatusCode());
        self::assertSame(400, $this->post('/v1/curators', array_diff_key($form, ['adult' => 1]))->getStatusCode());
        self::assertSame(400, $this->post('/v1/curators', ['adult' => 'no'] + $form)->getStatusCode());
        self::assertSame(400, $this->post('/v1/curators', ['about' => str_repeat('x', 3001)] + $form)->getStatusCode());
        // a filled hidden field is answered like any other but not stored, so it doesn't count toward the limit
        self::assertSame(201, $this->post('/v1/curators', ['website' => 'http://spam.example'] + $form)->getStatusCode());
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(201, $this->post('/v1/curators', $form)->getStatusCode());
        }
        self::assertSame(429, $this->post('/v1/curators', $form)->getStatusCode());
    }

    public function testCuratorApplicationsPerVisitor(): void
    {
        if (!apcu_enabled()) {
            self::markTestSkipped('Needs APCu on the command line: apc.enable_cli=1');
        }
        $send = fn (int $n, string $ip, array $change = []) => $this->post('/v1/curators',
            $change + ['name' => 'A Fan', 'email' => "fan{$n}@example.com", 'shows' => 'The Goon Show', 'adult' => 'yes'], $ip);
        // a refused form doesn't use up the limit
        for ($i = 0; $i < 6; $i++) {
            self::assertSame(400, $send($i, '192.0.2.1', ['adult' => 'no'])->getStatusCode());
        }
        // a new e-mail address each time gets past the limit per e-mail, but not this one
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(201, $send($i, '192.0.2.1')->getStatusCode());
        }
        $res = $send(5, '192.0.2.1');
        self::assertSame(429, $res->getStatusCode());
        self::assertGreaterThan(0, (int) $res->getHeaderLine('Retry-After'));
        self::assertSame(429, $send(5, '::ffff:192.0.2.1')->getStatusCode(), 'the same address written as IPv6');
        self::assertSame(201, $send(5, '192.0.2.2')->getStatusCode(), 'someone else');

        // one IPv6 connection has a whole /64 of addresses
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(201, $send(10 + $i, "2001:db8:0:1::{$i}")->getStatusCode());
        }
        self::assertSame(429, $send(15, '2001:db8:0:1:ffff::9')->getStatusCode());
        self::assertSame(201, $send(15, '2001:db8:0:2::1')->getStatusCode());
    }

    // ---- catalogue ------------------------------------------------------------

    public function testGenres(): void
    {
        $key = $this->key();
        $body = self::body($this->get('/v1/genres', $key));
        self::assertGreaterThan(0, $body['meta']['total']);
        $withShows = array_values(array_filter($body['data'], static fn ($g) => $g['show_count'] > 0));
        $g = $withShows[0];
        self::assertArrayHasKey('description', $g);
        $mystery = array_values(array_filter($body['data'], static fn ($x) => $x['slug'] === 'mystery'))[0];
        self::assertNotEmpty($mystery['description']);

        $one = self::body($this->get('/v1/genres/' . $g['slug'], $key))['data'];
        self::assertCount($g['show_count'], $one['shows']);
        self::assertSame(404, $this->get('/v1/genres/no-such-genre', $key)->getStatusCode());
    }

    public function testShowsListPagingAndFilter(): void
    {
        $key = $this->key();
        $all = self::body($this->get('/v1/shows?limit=1000', $key));
        self::assertSame($all['meta']['total'], count($all['data']));

        $page = self::body($this->get('/v1/shows?limit=5&offset=5', $key));
        self::assertCount(5, $page['data']);
        self::assertSame($all['data'][5]['slug'], $page['data'][0]['slug']);

        $genre = array_values(array_filter($all['data'], static fn ($s) => $s['genre'] !== null))[0]['genre']['slug'];
        foreach (self::body($this->get('/v1/shows?genre=' . $genre . '&limit=1000', $key))['data'] as $s) {
            self::assertSame($genre, $s['genre']['slug']);
        }
        self::assertSame(400, $this->get('/v1/shows?limit=0', $key)->getStatusCode());
    }

    public function testOriginalRunDates(): void
    {
        $key = $this->key();
        $shows = array_column(self::body($this->get('/v1/shows?limit=1000', $key))['data'], null, 'slug');
        self::assertSame(['date' => '1945-01-06', 'precision' => 'day'], $shows['the-saint']['original_first_aired']);
        self::assertSame(['date' => '1951-10-14', 'precision' => 'day'], $shows['the-saint']['original_last_aired']);
        self::assertSame('1995-09-11', $shows['the-saint']['last_aired']['date'], 'the full range stays');
        self::assertNull($shows['dragnet']['original_first_aired'], 'empty when the run had no revival');

        $detail = self::body($this->get('/v1/shows/the-saint', $key))['data'];
        self::assertSame('1951-10-14', $detail['original_last_aired']);
    }

    public function testShowDetailAndEpisode(): void
    {
        $key = $this->key();
        $show = self::body($this->get('/v1/shows/boston-blackie', $key))['data'];
        self::assertSame('Boston Blackie', $show['title']);
        self::assertArrayHasKey('summary', $show, 'show detail carries summary, null until written');
        $abm = self::body($this->get('/v1/shows/adventures-by-morse', $key))['data'];
        self::assertStringContainsString('Carlton E. Morse', (string) $abm['summary']);
        self::assertSame(404, $this->get('/v1/shows/no-such-show', $key)->getStatusCode());
        self::assertSame(400, $this->get('/v1/shows/Bad_Slug', $key)->getStatusCode());

        $episodeId = self::firstId($show['episodes'] ?? [], 'episode_id');
        self::assertNotNull($episodeId, 'show detail lists episodes with ids');
        $ep = self::body($this->get("/v1/episodes/{$episodeId}", $key))['data'];
        self::assertSame($episodeId, $ep['episode_id']);
        self::assertSame(200, $this->get("/v1/episodes/{$episodeId}/characters", $key)->getStatusCode());
        self::assertSame(404, $this->get('/v1/episodes/999999999', $key)->getStatusCode());
        self::assertSame(400, $this->get('/v1/episodes/abc', $key)->getStatusCode());
    }

    public function testPeopleAndSearch(): void
    {
        $key = $this->key();
        $found = self::body($this->get('/v1/search?q=blackie&type=show,person', $key))['data'];
        self::assertContains('Boston Blackie', array_column($found['shows'], 'title'));

        $person = self::body($this->get('/v1/search?q=chester+morris&type=person', $key))['data']['people'][0] ?? null;
        self::assertNotNull($person);
        $p = self::body($this->get('/v1/people/' . $person['person_id'], $key))['data'];
        self::assertSame($person['person_id'], $p['person_id']);
        self::assertSame(404, $this->get('/v1/people/999999999', $key)->getStatusCode());

        self::assertSame(400, $this->get('/v1/search?q=a', $key)->getStatusCode());
        self::assertSame(400, $this->get('/v1/search?q=abc&type=nope', $key)->getStatusCode());
    }

    public function testShowEpisodesSortedAndPaged(): void
    {
        $key = $this->key();
        $first = self::body($this->get('/v1/shows/boston-blackie/episodes?limit=3', $key));
        self::assertSame([1, 2, 3], array_column($first['data'], 'episode_number'));
        self::assertSame(3, $first['meta']['next_offset']);
        self::assertGreaterThan(3, $first['meta']['total']);

        $last = self::body($this->get('/v1/shows/boston-blackie/episodes?order=desc&limit=1', $key))['data'][0];
        self::assertSame($first['meta']['total'], $last['episode_number']);

        // Title order (first letters only: the database's collation decides punctuation).
        $letters = array_map(
            static fn ($t) => strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string) $t)[0] ?? ''),
            array_column(self::body($this->get('/v1/shows/escape/episodes?sort=title&limit=50', $key))['data'], 'sort_title'),
        );
        $sorted = $letters;
        sort($sorted);
        self::assertSame($sorted, $letters);

        self::assertSame(404, $this->get('/v1/shows/no-such-show/episodes', $key)->getStatusCode());
        self::assertSame(400, $this->get('/v1/shows/escape/episodes?sort=colour', $key)->getStatusCode());
        self::assertSame(400, $this->get('/v1/shows/escape/episodes?order=up', $key)->getStatusCode());
    }

    public function testShowEpisodesFullDetail(): void
    {
        $key = $this->key();
        $page = self::body($this->get('/v1/shows/boston-blackie/episodes?detail=full&limit=3', $key));
        self::assertCount(3, $page['data']);
        self::assertSame('full', $page['meta']['detail']);
        self::assertSame(3, $page['meta']['next_offset']);
        $first = $page['data'][0];
        self::assertSame(1, $first['episode_number']);
        self::assertArrayHasKey('cast', $first);
        self::assertSame('boston-blackie', $first['show']['slug']);
        $single = self::body($this->get('/v1/episodes/' . $first['episode_id'], $key))['data'];
        self::assertSame($single, $first, 'same record as /v1/episodes/{id}');

        self::assertSame(400, $this->get('/v1/shows/boston-blackie/episodes?detail=full&limit=501', $key)->getStatusCode());
        self::assertSame(400, $this->get('/v1/shows/boston-blackie/episodes?detail=everything', $key)->getStatusCode());
        self::assertSame(404, $this->get('/v1/shows/no-such-show/episodes?detail=full', $key)->getStatusCode());
    }

    public function testShowCharacters(): void
    {
        $res = $this->get('/v1/shows/boston-blackie/characters', $this->key());
        self::assertSame(200, $res->getStatusCode());
        self::assertIsArray(self::body($res)['data']);
    }

    public function testShowPeople(): void
    {
        $key = $this->key();
        $people = self::body($this->get('/v1/shows/boston-blackie/people', $key))['data'];
        self::assertNotEmpty($people);
        $lead = $people[0];
        self::assertTrue($lead['role']['performer']);
        self::assertGreaterThanOrEqual($people[1]['episodes'], $lead['episodes']);
        self::assertContains('Boston Blackie', $lead['characters']);
        self::assertSame(404, $this->get('/v1/shows/no-such-show/people', $key)->getStatusCode());
    }

    public function testShowPlays(): void
    {
        $key = $this->key();
        $body = self::body($this->get('/v1/shows/escape/plays', $key));
        self::assertNotEmpty($body['data']);
        self::assertSame(array_sum(array_column($body['data'], 'plays')), $body['meta']['plays']);
        $ranked = array_values(array_filter($body['data'], static fn ($e) => $e['rank'] !== null));
        if ($ranked !== []) {
            self::assertSame(1, $ranked[0]['rank']);
            self::assertGreaterThanOrEqual(25, $ranked[0]['plays']);
            self::assertNotNull($ranked[0]['site_rank']);
            self::assertLessThanOrEqual($body['meta']['site_ranked_episodes'], $ranked[0]['site_rank']);
        }
        self::assertArrayHasKey('site_rank', $body['meta']);
        self::assertSame(404, $this->get('/v1/shows/no-such-show/plays', $key)->getStatusCode());
    }

    public function testShowStreams(): void
    {
        $key = $this->key();
        $body = self::body($this->get('/v1/shows/cbs-radio-mystery-theater/streams', $key));
        self::assertNotEmpty($body['data']);
        self::assertSame(count($body['data']), $body['meta']['episodes']);
        self::assertIsInt($body['data'][0]);
        self::assertSame(404, $this->get('/v1/shows/no-such-show/streams', $key)->getStatusCode());
    }

    public function testPeopleNames(): void
    {
        $body = self::body($this->get('/v1/people/names', $this->key()));
        self::assertGreaterThan(1000, $body['meta']['total']);
        $p = $body['data'][0];
        self::assertIsInt($p['id']);
        self::assertIsArray($p['aliases']);
        self::assertIsArray($p['shows']);
    }

    public function testPgArrayText(): void
    {
        self::assertSame(['Shorty', 'Boston Blackie', 'Mr. "X", Jr.'], \Crv\Api\Database::pgArrayText('{Shorty,"Boston Blackie","Mr. \\"X\\", Jr."}'));
        self::assertSame([], \Crv\Api\Database::pgArrayText('{}'));
        self::assertNull(\Crv\Api\Database::pgArrayText(null));
    }

    public function testPeopleListAndSlugs(): void
    {
        $key = $this->key();
        $page = self::body($this->get('/v1/people?limit=10&offset=0', $key));
        self::assertCount(10, $page['data']);
        self::assertSame(10, $page['meta']['next_offset']);
        $p = $page['data'][0];
        self::assertMatchesRegularExpression('/^[a-z0-9]+(-[a-z0-9]+)*$/', $p['slug']);

        $bySlug = self::body($this->get('/v1/people/' . $p['slug'], $key))['data'];
        $byId = self::body($this->get('/v1/people/' . $p['id'], $key))['data'];
        self::assertSame($bySlug, $byId);
        self::assertSame($p['slug'], $byId['slug']);

        self::assertSame('chester-morris', self::body($this->get('/v1/people/chester-morris', $key))['data']['slug']);
        self::assertSame(404, $this->get('/v1/people/no-such-person', $key)->getStatusCode());
    }

    public function testStats(): void
    {
        $s = self::body($this->get('/v1/stats', $this->key()))['data'];
        foreach (['shows', 'episodes', 'people', 'recordings'] as $k) {
            self::assertGreaterThan(0, $s[$k]);
        }
    }

    public function testRebuildQueueNeedsBuildScope(): void
    {
        self::assertSame(403, $this->get('/v1/build/changes', $this->key(['read']))->getStatusCode());
        self::assertSame(403, $this->get('/v1/genres', $this->key(['build']))->getStatusCode());

        // Adding a person queues their page.
        $this->db->setting('crv.user_id', (string) Config::required('ADMIN_USER_ID'), true);
        $this->db->row('api.add_person', ['Testy', null, 'Queueperson', null, 'api test']);
        $this->db->setting('crv.user_id', '', true);

        $build = $this->key(['build'], 600);
        $changes = self::body($this->get('/v1/build/changes', $build))['data'];
        self::assertNotEmpty($changes);

        // The queue is served a page at a time: acknowledge until it is empty.
        for ($round = 0; $changes && $round < 100; $round++) {
            $ids = array_column($changes, 'id');
            $ack = $this->app->handle((new ServerRequestFactory())->createServerRequest('POST', 'http://localhost/v1/build/changes/ack')
                ->withHeader('X-API-Key', $build)->withHeader('Content-Type', 'application/json')
                ->withBody((new StreamFactory())->createStream(json_encode(['ids' => $ids]))));
            self::assertSame(200, $ack->getStatusCode());
            self::assertSame(count($ids), self::body($ack)['data']['acknowledged']);
            $changes = self::body($this->get('/v1/build/changes', $build))['data'];
        }
        self::assertSame([], $changes);
    }

    // ---- writes: episode images ---------------------------------------------

    private const WEBP_RED = 'UklGRh4AAABXRUJQVlA4TBEAAAAvB4AAAAdQjyLXo/+BiOh/AAA=';
    private const WEBP_BLUE = 'UklGRh4AAABXRUJQVlA4TBEAAAAvB4AAAAdQj3oUuf+BiOh/AAA=';

    private function upload(int $episodeId, ?string $key, string $bytes, array $fields = []): ResponseInterface
    {
        return $this->uploadTo("/v1/episodes/{$episodeId}/images", $key, $bytes, $fields);
    }

    private function uploadTo(string $path, ?string $key, string $bytes, array $fields = []): ResponseInterface
    {
        $stream = (new StreamFactory())->createStream($bytes);
        $req = (new ServerRequestFactory())->createServerRequest('POST', "http://localhost{$path}")
            ->withUploadedFiles(['image' => new UploadedFile($stream, 'art.webp', 'image/webp', strlen($bytes), UPLOAD_ERR_OK)])
            ->withParsedBody($fields);
        if ($key !== null) {
            $req = $req->withHeader('X-API-Key', $key);
        }
        return $this->app->handle($req);
    }

    private function episodeId(): int
    {
        return self::body($this->get('/v1/shows/boston-blackie/episodes?limit=1', $this->key()))['data'][0]['id'];
    }

    public function testEpisodeImageUpload(): void
    {
        $assets = sys_get_temp_dir() . '/crv-assets-test-' . bin2hex(random_bytes(4));
        mkdir($assets . '/shows/detective/boston-blackie', 0775, true);
        $_ENV['ASSETS_ROOT'] = $assets;
        $writer = $this->key(['read', 'write'], 60, null, (int) Config::required('ADMIN_USER_ID'));
        $id = $this->episodeId();

        $res = $this->upload($id, $writer, base64_decode(self::WEBP_RED), ['caption' => 'Test art', 'credit' => 'AI-generated artwork']);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $img = self::body($res)['data'];
        self::assertTrue($img['is_primary']);
        self::assertSame([8, 3], [$img['width'], $img['height']]);
        self::assertSame("shows/detective/boston-blackie/episodes/{$img['image_id']}.webp", $img['path'], 'goes into the show\'s art folder');
        self::assertSame(base64_decode(self::WEBP_RED), file_get_contents($assets . '/' . $img['path']), 'stored unchanged');

        $ep = self::body($this->get("/v1/episodes/{$id}", $this->key()))['data'];
        self::assertSame($img['image_id'], $ep['images'][0]['image_id']);
        self::assertSame('Test art', $ep['images'][0]['caption']);
        self::assertSame('original', $ep['images'][0]['rights']);

        self::assertSame(409, $this->upload($id, $writer, base64_decode(self::WEBP_RED))->getStatusCode(), 'duplicate');
        $second = self::body($this->upload($id, $writer, base64_decode(self::WEBP_BLUE), ['primary' => '1']))['data'];
        self::assertTrue($second['is_primary']);
        $ep = self::body($this->get("/v1/episodes/{$id}", $this->key()))['data'];
        self::assertSame([$second['image_id'], $img['image_id']], array_column($ep['images'], 'image_id'));

        array_map('unlink', glob($assets . '/shows/detective/boston-blackie/episodes/*'));
    }

    public function testEpisodeImageUploadIsGuarded(): void
    {
        $_ENV['ASSETS_ROOT'] = sys_get_temp_dir();
        $id = $this->episodeId();
        $png = "\x89PNG\r\n\x1a\n" . str_repeat('x', 40);
        self::assertSame(401, $this->upload($id, null, base64_decode(self::WEBP_RED))->getStatusCode());
        self::assertSame(403, $this->upload($id, $this->key(['read']), base64_decode(self::WEBP_RED))->getStatusCode(), 'read key');
        $writer = $this->key(['write'], 60, null, (int) Config::required('ADMIN_USER_ID'));
        self::assertSame(400, $this->upload($id, $writer, $png)->getStatusCode(), 'not WebP');
        self::assertSame(404, $this->upload(999999999, $writer, base64_decode(self::WEBP_BLUE))->getStatusCode());
        self::assertSame(400, $this->upload($id, $writer, base64_decode(self::WEBP_BLUE), ['rights' => 'nope'])->getStatusCode());
    }

    public function testShowCategories(): void
    {
        $key = $this->key(['read']);
        $body = self::body($this->get('/v1/shows/cbs-radio-mystery-theater/categories', $key));
        $slugs = array_column($body['data'], 'slug');
        self::assertContains('supernatural', $slugs);
        self::assertContains('sherlock-holmes', $slugs);
        foreach ($body['data'] as $c) {
            self::assertGreaterThan(0, $c['episode_count']);
        }
        self::assertSame(404, $this->get('/v1/shows/no-such-show/categories', $key)->getStatusCode());

        $tags = self::body($this->get('/v1/shows/cbs-radio-mystery-theater/episode-categories', $key));
        self::assertSame(1399, $tags['meta']['total']);
        foreach ($tags['data'] as $t) {
            self::assertGreaterThanOrEqual(1, count($t['categories']));
            self::assertLessThanOrEqual(3, count($t['categories']));
        }
    }

    public function testOnThisDay(): void
    {
        $key = $this->key(['read']);
        $body = self::body($this->get('/v1/shows/cbs-radio-mystery-theater/on-this-day/01-06', $key));
        self::assertGreaterThan(0, $body['meta']['total']);
        foreach ($body['data'] as $e) {
            self::assertSame('01-06', substr($e['released'], 5, 5));
        }
        self::assertSame(400, $this->get('/v1/shows/cbs-radio-mystery-theater/on-this-day/02-30', $key)->getStatusCode());
        self::assertSame(400, $this->get('/v1/shows/cbs-radio-mystery-theater/on-this-day/1-6', $key)->getStatusCode());
    }

    public function testEpisodeAudioNeedsAudioScope(): void
    {
        $eps = self::body($this->get('/v1/shows/cbs-radio-mystery-theater/episodes?sort=number&limit=1', $this->key(['read'])));
        $id = $eps['data'][0]['id'];

        self::assertSame(403, $this->get("/v1/episodes/{$id}/audio", $this->key(['read']))->getStatusCode());

        $audioKey = $this->key(['audio'], 60, ['http://localhost:8080']);
        $res = $this->get("/v1/episodes/{$id}/audio", $audioKey, ['Origin' => 'http://localhost:8080']);
        self::assertSame(200, $res->getStatusCode());
        $a = self::body($res)['data'];
        self::assertSame($id, $a['episode_id']);
        self::assertMatchesRegularExpression('#^https?://#', $a['url']);
        self::assertSame(403, $this->get("/v1/episodes/{$id}/audio", $audioKey, ['Origin' => 'https://elsewhere.example'])->getStatusCode());
        self::assertSame(404, $this->get('/v1/episodes/999999999/audio', $audioKey)->getStatusCode());
    }

    public function testPersonIdentifierSetReplaceAndRefuse(): void
    {
        $writer = $this->key(['read', 'write'], 60, null, (int) Config::required('ADMIN_USER_ID'));
        $path = '/v1/people/mandel-kramer/identifiers/imdb';

        $set = $this->put($path, $writer, ['external_id' => 'nm0469608']);
        self::assertSame(201, $set->getStatusCode(), (string) $set->getBody());
        self::assertSame('https://www.imdb.com/name/nm0469608/', self::body($set)['data']['url']);

        $again = $this->put($path, $writer, ['external_id' => 'nm0469608']);
        self::assertSame(200, $again->getStatusCode());
        self::assertFalse(self::body($again)['data']['changed']);

        $person = self::body($this->get('/v1/people/mandel-kramer', $this->key(['read'])))['data'];
        self::assertContains('https://www.imdb.com/name/nm0469608/', array_column($person['links'] ?? [], 'url'));

        self::assertSame(409, $this->put('/v1/people/don-maclaughlin/identifiers/imdb', $writer, ['external_id' => 'nm0469608'])->getStatusCode());
        self::assertSame(400, $this->put($path, $writer, ['external_id' => '12345'])->getStatusCode());
        self::assertSame(400, $this->put('/v1/people/mandel-kramer/identifiers/nosuchsource', $writer, ['external_id' => 'x'])->getStatusCode());
        self::assertSame(404, $this->put('/v1/people/nobody-here/identifiers/imdb', $writer, ['external_id' => 'nm0469608'])->getStatusCode());
        self::assertSame(403, $this->put($path, $this->key(['read']), ['external_id' => 'nm0469608'])->getStatusCode());   // a write key always has a user (database rule)
    }

    public function testCharacterPortraitUploadReplacesAndLists(): void
    {
        $assets = sys_get_temp_dir() . '/crv-assets-' . bin2hex(random_bytes(4));
        mkdir($assets . '/shows', 0777, true);
        $_ENV['ASSETS_ROOT'] = $assets;
        putenv('ASSETS_ROOT=' . $assets);

        $read = $this->key(['read']);
        $chars = self::body($this->get('/v1/shows/adventures-by-morse/characters', $read))['data'];
        $friday = array_values(array_filter($chars, fn ($c) => ($c['name'] ?? '') === 'Captain Bart Friday'))[0];
        $id = $friday['character_id'] ?? $friday['id'];
        $writer = $this->key(['read', 'write'], 60, null, (int) Config::required('ADMIN_USER_ID'));

        try {
            $first = $this->uploadTo("/v1/characters/{$id}/portrait", $writer, base64_decode(self::WEBP_RED), ['credit' => 'AI-generated artwork']);
            self::assertSame(201, $first->getStatusCode(), (string) $first->getBody());
            $a = self::body($first)['data'];
            self::assertStringStartsWith('captain-bart-friday_', $a['file_name']);
            self::assertFileExists($assets . '/' . $a['path']);
            self::assertStringContainsString('/adventures-by-morse/characters/', $a['path']);

            $second = $this->uploadTo("/v1/characters/{$id}/portrait", $writer, base64_decode(self::WEBP_BLUE));
            self::assertSame(201, $second->getStatusCode(), (string) $second->getBody());
            $b = self::body($second)['data'];
            self::assertSame($a['file_name'], $b['replaced']);
            self::assertFileDoesNotExist($assets . '/' . $a['path']);
            self::assertFileExists($assets . '/' . $b['path']);

            $list = self::body($this->get('/v1/shows/adventures-by-morse/character-portraits', $read))['data'];
            $mine = array_values(array_filter($list, fn ($p) => $p['character_id'] === (int) $id));
            self::assertCount(1, $mine);
            self::assertSame($b['file_name'], $mine[0]['file_name']);

            self::assertSame(409, $this->uploadTo("/v1/characters/{$id}/portrait", $writer, base64_decode(self::WEBP_BLUE))->getStatusCode());
            self::assertSame(404, $this->uploadTo('/v1/characters/999999999/portrait', $writer, base64_decode(self::WEBP_RED))->getStatusCode());
            self::assertSame(403, $this->uploadTo("/v1/characters/{$id}/portrait", $read, base64_decode(self::WEBP_RED))->getStatusCode());
        } finally {
            array_map('unlink', glob($assets . '/shows/*/*/characters/*') ?: []);
        }
    }

    public function testUnknownEndpoint(): void
    {
        $res = $this->get('/v1/nothing-here', $this->key());
        self::assertSame(404, $res->getStatusCode());
        self::assertSame(404, self::body($res)['error']['status']);
    }

    /** First integer found under $field anywhere in a nested array. */
    private static function firstId(array $data, string $field): ?int
    {
        foreach ($data as $k => $v) {
            if ($k === $field && is_int($v)) {
                return $v;
            }
            if (is_array($v) && ($found = self::firstId($v, $field)) !== null) {
                return $found;
            }
        }
        return null;
    }
}

final class CapturingMailer implements Mailer
{
    /** @var list<array{to: string, subject: string, body: string}> */
    public array $sent = [];

    public function send(string $to, string $subject, string $body): void
    {
        $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
    }
}
