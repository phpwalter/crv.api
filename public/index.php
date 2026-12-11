<?php

declare(strict_types=1);

use Crv\Api\Config;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Factory\AppFactory;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

Config::load($root);

$app = AppFactory::create();
$app->addRoutingMiddleware();
$app->addBodyParsingMiddleware();
$app->addErrorMiddleware(Config::bool('APP_DEBUG') && !Config::isProduction(), true, true);

$json = static function (Response $response, mixed $data, int $status = 200): Response {
    $response->getBody()->write(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    return $response->withHeader('Content-Type', 'application/json; charset=utf-8')->withStatus($status);
};

$app->group('/api', function ($api) use ($json) {
    $api->get('/health', fn (Request $req, Response $res) => $json($res, [
        'status' => 'ok',
        'env' => Config::get('APP_ENV', 'dev'),
    ]));
});

$app->run();
