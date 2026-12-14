<?php

declare(strict_types=1);

use Crv\Api\App;
use Crv\Api\Config;
use Crv\Api\Database;
use Crv\Api\Mail\Mailers;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

Config::load($root);

App::create(
    Database::fromConfig(),
    Mailers::fromConfig($root),
    $root,
    Config::bool('APP_DEBUG') && !Config::isProduction(),
)->run();
