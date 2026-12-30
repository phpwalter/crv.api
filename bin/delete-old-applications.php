<?php

declare(strict_types=1);

/*
 * Deletes curator applications sent 3 or more months ago, except accepted ones, as the privacy policy promises.
 * Schedule it once a day on the server:  php bin/delete-old-applications.php
 */

use Crv\Api\Config;
use Crv\Api\Database;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
Config::load($root);

$deleted = Database::fromConfig()->value('api.delete_old_applications');
printf("%s  %d old application(s) deleted\n", date('c'), $deleted);
