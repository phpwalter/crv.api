<?php

declare(strict_types=1);

/*
 * Key administration, through the API's own database login.
 *
 *   php bin/keys.php list
 *   php bin/keys.php issue --name "Site generator" --scopes read,build [--email you@example.com]
 *                          [--user <app_user id>] [--origins https://site,https://other]
 *                          [--per-minute 600] [--per-day 100000] [--expires 2027-12-31] [--notes "..."]
 *   php bin/keys.php revoke crv_Ab3dE6gH
 *
 * Changes are recorded as the app user ADMIN_USER_ID from .env.
 * A new key is printed once; only its hash is stored.
 */

use Crv\Api\Config;
use Crv\Api\Database;
use Crv\Api\Http\ApiError;
use Crv\Api\KeyMaker;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
Config::load($root);

$args = array_slice($argv, 1);
$command = array_shift($args) ?? 'help';
$opts = [];
$positional = [];
for ($i = 0; $i < count($args); $i++) {
    if (str_starts_with($args[$i], '--')) {
        $opts[substr($args[$i], 2)] = $args[++$i] ?? '';
    } else {
        $positional[] = $args[$i];
    }
}

$db = Database::fromConfig();
$asAdmin = static function () use ($db): void {
    $id = Config::get('ADMIN_USER_ID');
    if ($id === null || !ctype_digit($id)) {
        fwrite(STDERR, "Set ADMIN_USER_ID in .env (your crv.app_user id) to issue or revoke keys.\n");
        exit(2);
    }
    $db->setting('crv.user_id', $id);
};

try {
    switch ($command) {
        case 'list':
            $rows = $db->rows('api.list_keys');
            if (!$rows) {
                echo "No keys yet.\n";
                break;
            }
            printf("%-13s %-6s %-22s %-24s %-10s %8s %10s  %s\n", 'PREFIX', 'ACTIVE', 'SCOPES', 'NAME', 'LIMITS', 'TODAY', 'TOTAL', 'LAST USED');
            foreach ($rows as $k) {
                printf(
                    "%-13s %-6s %-22s %-24s %-10s %8d %10d  %s\n",
                    $k['key_prefix'],
                    $k['is_active'] ? 'yes' : 'no',
                    implode(',', Database::pgArray($k['scopes'])),
                    mb_strimwidth($k['name'], 0, 24, '…'),
                    $k['per_minute'] . '/' . $k['per_day'],
                    $k['requests_today'],
                    $k['requests_total'],
                    $k['last_used_at'] ? substr((string) $k['last_used_at'], 0, 16) : '-',
                );
            }
            break;

        case 'issue':
            if (empty($opts['name'])) {
                throw new InvalidArgumentException('--name is required');
            }
            $scopes = array_values(array_filter(explode(',', $opts['scopes'] ?? 'read')));
            $origins = isset($opts['origins']) ? array_values(array_filter(explode(',', $opts['origins']))) : null;
            $asAdmin();
            $key = KeyMaker::newKey();
            $db->value('api.issue_key', [
                $opts['name'],
                $key['prefix'],
                $key['hash'],
                Database::toPgArray($scopes),
                $opts['email'] ?? null,
                isset($opts['user']) ? (int) $opts['user'] : null,
                Database::toPgArray($origins),
                (int) ($opts['per-minute'] ?? 60),
                (int) ($opts['per-day'] ?? 5000),
                $opts['expires'] ?? null,
                $opts['notes'] ?? null,
            ]);
            echo "Issued {$key['prefix']} (" . implode(',', $scopes) . ")\n\n";
            echo "  {$key['key']}\n\n";
            echo "This is the only time the key is shown. Store it now.\n";
            break;

        case 'revoke':
            $prefix = $positional[0] ?? '';
            if (!preg_match('/^crv_[0-9A-Za-z]{8}$/', $prefix)) {
                throw new InvalidArgumentException('give the key prefix, e.g. crv_Ab3dE6gH');
            }
            $asAdmin();
            echo $db->value('api.revoke_key', [$prefix]) ? "Revoked {$prefix}\n" : "No active key {$prefix}\n";
            break;

        default:
            echo "Usage: php bin/keys.php list | issue --name ... [--scopes read,audio,write,build] ... | revoke <prefix>\n";
            exit($command === 'help' ? 0 : 2);
    }
} catch (ApiError | InvalidArgumentException | PDOException $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
