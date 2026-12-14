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

    private function key(array $scopes = ['read'], int $perMinute = 60, ?array $origins = null): string
    {
        $k = KeyMaker::newKey();
        $this->db->setting('crv.user_id', (string) Config::required('ADMIN_USER_ID'), true);
        $this->db->value('api.issue_key', ['test', $k['prefix'], $k['hash'], Database::toPgArray($scopes), null, null,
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

    private function post(string $path, array $body): ResponseInterface
    {
        $req = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost' . $path, ['REMOTE_ADDR' => '127.0.0.9'])
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode($body)));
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

    // ---- catalogue ------------------------------------------------------------

    public function testGenres(): void
    {
        $key = $this->key();
        $body = self::body($this->get('/v1/genres', $key));
        self::assertGreaterThan(0, $body['meta']['total']);
        $withShows = array_values(array_filter($body['data'], static fn ($g) => $g['show_count'] > 0));
        $g = $withShows[0];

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

    public function testShowDetailAndEpisode(): void
    {
        $key = $this->key();
        $show = self::body($this->get('/v1/shows/boston-blackie', $key))['data'];
        self::assertSame('Boston Blackie', $show['title']);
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
