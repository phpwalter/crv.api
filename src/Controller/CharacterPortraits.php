<?php

declare(strict_types=1);

namespace Crv\Api\Controller;

use Crv\Api\Config;
use Crv\Api\Database;
use Crv\Api\Http\ApiError;
use Crv\Api\Http\Respond;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Throwable;

/**
 * Character portraits, filed by show.
 *
 * POST /v1/characters/{id}/portrait   (write scope; the key must belong to a user)
 *   multipart/form-data: image (a WebP master), caption, credit, rights (default "original"), notes
 *   Stored unchanged as crv.assets/shows/<genre>/<show>/characters/<character-slug>_<image_id>.webp
 *   (the show's existing art folder if it has one). One portrait per character: a new one
 *   replaces the old, whose record is switched off and whose file is removed (git keeps it).
 *
 * GET /v1/shows/{slug}/character-portraits   (read scope): the show's active character portraits.
 */
final class CharacterPortraits
{
    private const MAX_BYTES = 25 * 1024 * 1024;

    public function __construct(private Database $db)
    {
    }

    public function upload(Request $req, Response $res, array $args): Response
    {
        $raw = (string) $args['id'];
        if (!preg_match('/^[1-9]\d{0,17}$/', $raw)) {
            throw ApiError::badRequest("\"{$raw}\" is not a valid id");
        }
        $characterId = (int) $raw;
        $key = $req->getAttribute('apiKey');
        if (empty($key['user_id'])) {
            throw new ApiError(403, 'this key is not tied to a user, so it cannot change data');
        }

        $file = $req->getUploadedFiles()['image'] ?? null;
        if (!$file instanceof UploadedFileInterface) {
            throw ApiError::badRequest('send the portrait as multipart/form-data field "image"');
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw ApiError::badRequest(match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'the image is larger than the server accepts',
                UPLOAD_ERR_NO_FILE => 'no image was sent',
                default => 'the upload failed (code ' . $file->getError() . ')',
            });
        }
        $bytes = (string) $file->getStream();
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw ApiError::badRequest('the image must be 1 byte to 25 MB');
        }
        $info = EpisodeImages::webpInfo($bytes);
        $body = (array) ($req->getParsedBody() ?? []);
        $sha = hash('sha256', $bytes);
        $imageId = self::uuid4();

        // The database names the file and says where it belongs; the file is written inside the same
        // transaction, so a refusal leaves nothing behind and a failed write records nothing.
        $written = null;
        $replaced = null;
        try {
            $row = $this->db->asUser((int) $key['user_id'], function (Database $db) use ($characterId, $imageId, $info, $bytes, $sha, $body, &$written, &$replaced) {
                $row = $db->row('api.set_character_portrait', [
                    $characterId, $imageId, 'image/webp', $info['width'], $info['height'], strlen($bytes), $sha,
                    self::text($body['caption'] ?? null, 500),
                    self::text($body['credit'] ?? null, 200),
                    self::text($body['rights'] ?? null, 40) ?? 'original',
                    self::text($body['notes'] ?? null, 2000),
                ]);
                $dir = $this->folder($row['show_slug'], $row['genre_slug'] ?? null);
                $path = $dir . '/' . $row['file_name'];
                if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) {
                    @unlink($path);
                    throw new RuntimeException("could not write {$path}");
                }
                $written = $path;
                if (!empty($row['replaced_file_name'])) {
                    $replaced = $dir . '/' . basename((string) $row['replaced_file_name']);
                }
                return $row;
            });
        } catch (Throwable $e) {
            if ($written) {
                @unlink($written);
            }
            throw $e;
        }
        if ($replaced && is_file($replaced)) {
            @unlink($replaced);   // one file per character; the old one stays in git history
        }

        $root = rtrim((string) Config::required('ASSETS_ROOT'), '/\\');
        return Respond::data($res, [
            'image_id' => $imageId,
            'character_id' => $characterId,
            'file_name' => $row['file_name'],
            'path' => str_replace('\\', '/', substr((string) $written, strlen($root) + 1)),
            'replaced' => $row['replaced_file_name'] ?: null,
            'width' => $info['width'],
            'height' => $info['height'],
            'bytes' => strlen($bytes),
            'sha256' => $sha,
        ], 201);
    }

    public function forShow(Request $req, Response $res, array $args): Response
    {
        $slug = strtolower(trim((string) $args['slug']));
        if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug)) {
            throw ApiError::badRequest("\"{$slug}\" is not a valid show slug");
        }
        if ($this->db->json('api.show_detail_by_slug', [$slug]) === null) {
            throw ApiError::notFound("Show \"{$slug}\"");
        }
        $rows = array_map(static fn ($r) => [
            'character_id' => (int) $r['character_id'],
            'name' => $r['character_name'],
            'image_id' => $r['image_id'],
            'file_name' => $r['file_name'],
            'width' => (int) $r['width'],
            'height' => (int) $r['height'],
            'caption' => $r['caption'],
            'credit' => $r['credit'],
            'may_publish' => (bool) $r['may_publish'],
        ], $this->db->rows('api.show_character_portraits', [$slug]));
        return Respond::data($res, $rows, meta: ['show' => $slug, 'total' => count($rows)]);
    }

    /** shows/<genre>/<show>/characters under ASSETS_ROOT; reuses the show's art folder wherever it is. */
    private function folder(string $show, ?string $genre): string
    {
        $root = rtrim((string) Config::required('ASSETS_ROOT'), '/\\');
        if (!is_dir($root)) {
            throw new RuntimeException('ASSETS_ROOT does not exist: ' . $root);
        }
        $existing = glob($root . '/shows/*/' . $show, GLOB_ONLYDIR) ?: [];
        $showDir = $existing[0] ?? ($root . '/shows/' . ($genre ?: 'unsorted') . '/' . $show);
        $dir = $showDir . '/characters';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("could not create {$dir}");
        }
        return $dir;
    }

    private static function uuid4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private static function text(mixed $v, int $max): ?string
    {
        $t = trim((string) ($v ?? ''));
        if ($t === '') {
            return null;
        }
        if (mb_strlen($t) > $max) {
            throw ApiError::badRequest("a text field is longer than {$max} characters");
        }
        return $t;
    }
}
