<?php

declare(strict_types=1);

namespace Crv\Api;

use Crv\Api\Controller\Build;
use Crv\Api\Controller\Catalog;
use Crv\Api\Controller\Curators;
use Crv\Api\Controller\EpisodeImages;
use Crv\Api\Controller\Keys;
use Crv\Api\Http\ApiError;
use Crv\Api\Http\Respond;
use Crv\Api\Mail\Mailer;
use Crv\Api\Middleware\Cors;
use Crv\Api\Middleware\RequireKey;
use Crv\Api\Controller\Audio;
use Crv\Api\Controller\CharacterPortraits;
use Crv\Api\Controller\PersonIdentifiers;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App as SlimApp;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Routing\RouteCollectorProxy;
use Throwable;

/**
 * Builds the Slim app. Routes:
 *
 *   no key   GET  /v1/health, /v1/openapi.json
 *            POST /v1/keys, GET /v1/keys/verify
 *   read     GET  /v1/key                        the caller's own key and limits
 *            GET  /v1/genres, /v1/genres/{slug}
 *            GET  /v1/shows, /v1/shows/{slug}, /v1/shows/{slug}/episodes, /v1/shows/{slug}/characters,
 *                 /v1/shows/{slug}/people,
 *                 /v1/shows/{slug}/aired/{date}
 *            GET  /v1/episodes/{id}, /v1/episodes/{id}/characters
 *            GET  /v1/people, /v1/people/{id or slug}, /v1/characters/{id}
 *            GET  /v1/search, /v1/stats
 *   build    GET  /v1/build/changes, POST /v1/build/changes/ack
 *   write    POST /v1/episodes/{id}/images      (key tied to a user)
 */
final class App
{
    public static function create(Database $db, Mailer $mailer, string $rootDir, bool $showErrorDetails = false): SlimApp
    {
        $app = AppFactory::create();
        $catalog = new Catalog($db);
        $keys = new Keys($db, $mailer);
        $curators = new Curators($db);
        $read = new RequireKey($db, 'read');
        $build = new Build($db);
        $buildKey = new RequireKey($db, 'build');
        $images = new EpisodeImages($db);
        $writeKey = new RequireKey($db, 'write');
        $audio = new Audio($db);
        $portraits = new CharacterPortraits($db);
        $identifiers = new PersonIdentifiers($db);
        $audioKey = new RequireKey($db, 'audio');

        $app->group('/v1', function (RouteCollectorProxy $v1) use ($catalog, $keys, $curators, $read, $build, $buildKey, $images, $writeKey, $audio, $audioKey, $portraits, $identifiers, $rootDir) {
            $v1->get('/health', fn (Request $req, Response $res) => Respond::data($res, [
                'status' => 'ok',
                'version' => 'v1',
                'env' => Config::get('APP_ENV', 'dev'),
            ]));
            $v1->get('/openapi.json', function (Request $req, Response $res) use ($rootDir) {
                $res->getBody()->write((string) file_get_contents($rootDir . '/docs/openapi.json'));
                return $res->withHeader('Content-Type', 'application/json; charset=utf-8');
            });

            $v1->post('/keys', [$keys, 'request']);
            $v1->get('/keys/verify', [$keys, 'verify']);
            $v1->post('/curators', [$curators, 'apply']);

            $v1->group('', function (RouteCollectorProxy $r) use ($catalog, $portraits) {
                $r->get('/key', [$catalog, 'key']);
                $r->get('/genres', [$catalog, 'genres']);
                $r->get('/genres/{slug}', [$catalog, 'genre']);
                $r->get('/shows', [$catalog, 'shows']);
                $r->get('/shows/{slug}', [$catalog, 'show']);
                $r->get('/shows/{slug}/episodes', [$catalog, 'showEpisodes']);
                $r->get('/shows/{slug}/characters', [$catalog, 'showCharacters']);
                $r->get('/shows/{slug}/people', [$catalog, 'showPeople']);
                $r->get('/shows/{slug}/plays', [$catalog, 'showPlays']);
                $r->get('/shows/{slug}/streams', [$catalog, 'showStreams']);
                $r->get('/shows/{slug}/aired/{date}', [$catalog, 'aired']);
                $r->get('/shows/{slug}/categories', [$catalog, 'showCategories']);
                $r->get('/shows/{slug}/episode-categories', [$catalog, 'showEpisodeCategories']);
                $r->get('/shows/{slug}/on-this-day/{monthDay}', [$catalog, 'onThisDay']);
                $r->get('/shows/{slug}/character-portraits', [$portraits, 'forShow']);
                $r->get('/episodes/{id}', [$catalog, 'episode']);
                $r->get('/episodes/{id}/characters', [$catalog, 'episodeCharacters']);
                $r->get('/people/names', [$catalog, 'peopleNames']);
                $r->get('/people', [$catalog, 'people']);
                $r->get('/people/{key}', [$catalog, 'person']);
                $r->get('/characters/{id}', [$catalog, 'character']);
                $r->get('/search', [$catalog, 'search']);
                $r->get('/stats', [$catalog, 'stats']);
            })->add($read);

            $v1->group('/build', function (RouteCollectorProxy $r) use ($build) {
                $r->get('/changes', [$build, 'changes']);
                $r->post('/changes/ack', [$build, 'ack']);
            })->add($buildKey);

            $v1->post('/episodes/{id}/images', [$images, 'upload'])->add($writeKey);
            $v1->get('/episodes/{id}/audio', [$audio, 'episode'])->add($audioKey);
            $v1->post('/episodes/{id}/plays', [$audio, 'played'])->add($audioKey);
            $v1->post('/characters/{id}/portrait', [$portraits, 'upload'])->add($writeKey);
            $v1->put('/people/{slug}/identifiers/{source}', [$identifiers, 'set'])->add($writeKey);
        });

        $app->addBodyParsingMiddleware();
        $app->addRoutingMiddleware();
        $errors = $app->addErrorMiddleware($showErrorDetails, true, false);
        $errors->setDefaultErrorHandler(self::errorHandler($app, $showErrorDetails));
        $app->add(new Cors($app->getResponseFactory()));   // outermost: error responses get CORS headers too

        return $app;
    }

    private static function errorHandler(SlimApp $app, bool $details): callable
    {
        return static function (Request $req, Throwable $e) use ($app, $details): Response {
            $res = $app->getResponseFactory()->createResponse();
            if ($e instanceof ApiError) {
                foreach ($e->headers as $name => $value) {
                    $res = $res->withHeader($name, $value);
                }
                return Respond::error($res, $e->status, $e->getMessage());
            }
            if ($e instanceof HttpNotFoundException) {
                return Respond::error($res, 404, 'no such endpoint; see /v1/openapi.json');
            }
            if ($e instanceof HttpMethodNotAllowedException) {
                return Respond::error($res->withHeader('Allow', implode(', ', $e->getAllowedMethods())), 405, 'method not allowed');
            }
            error_log(sprintf('[crv.api] %s: %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
            return Respond::error($res, 500, $details ? $e::class . ': ' . $e->getMessage() : 'internal error');
        };
    }
}
