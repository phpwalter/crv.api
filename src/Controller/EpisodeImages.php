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
 * POST /v1/episodes/{id}/images   (write scope; the key must belong to a user)
 *
 * multipart/form-data:
 *   image    the master: a WebP file (convert and verify before sending; see crv.assets/tools)
 *   primary  "1" to make it the episode's main image (the first image always is)
 *   caption  alt text / description        credit  e.g. "AI-generated artwork"
 *   rights   rights code, default "original"  notes   anything else
 *
 * The file is stored unchanged as crv.assets/shows/<genre>/<show>/episodes/<image_id>.webp
 * (the show's existing art folder if it has one) and recorded with api.add_episode_image,
 * as the key's user. If the database refuses it, the file is removed again.
 */
final class EpisodeImages
{
    private const MAX_BYTES = 25 * 1024 * 1024;

    public function __construct(private Database $db)
    {
    }

    public function upload(Request $req, Response $res, array $args): Response
    {
        $episodeId = self::id((string) $args['id']);
        $key = $req->getAttribute('apiKey');
        if (empty($key['user_id'])) {
            throw new ApiError(403, 'this key is not tied to a user, so it cannot change data');
        }

        $file = $req->getUploadedFiles()['image'] ?? null;
        if (!$file instanceof UploadedFileInterface) {
            throw ApiError::badRequest('send the image as multipart/form-data field "image"');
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
        $info = self::webpInfo($bytes);

        $ref = $this->db->row('api.episode_ref', [$episodeId]);
        if ($ref === null) {
            throw ApiError::notFound("Episode {$episodeId}");
        }

        $body = (array) ($req->getParsedBody() ?? []);
        $sha = hash('sha256', $bytes);
        if ($this->db->row('api.find_image_by_checksum', [$sha]) !== null) {
            throw new ApiError(409, "this image is already stored (checksum {$sha})");
        }

        $imageId = self::uuid4();
        $fileName = "{$imageId}.webp";
        $dir = $this->folder($ref['show_slug'], $ref['genre_slug'] ?? null);
        $path = $dir . '/' . $fileName;
        if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) {
            @unlink($path);
            throw new RuntimeException("could not write {$path}");
        }

        try {
            $row = $this->db->asUser((int) $key['user_id'], fn (Database $db) => $db->row('api.add_episode_image', [
                $episodeId, $imageId, $fileName, 'image/webp', $info['width'], $info['height'], strlen($bytes), $sha,
                self::bool($body['primary'] ?? false) ? 'true' : 'false',
                self::text($body['caption'] ?? null, 500),
                self::text($body['credit'] ?? null, 200),
                self::text($body['rights'] ?? null, 40) ?? 'original',
                self::text($body['notes'] ?? null, 2000),
            ]));
        } catch (Throwable $e) {
            @unlink($path);
            throw $e;
        }

        $relative = substr($path, strlen(rtrim((string) Config::required('ASSETS_ROOT'), '/\\')) + 1);
        return Respond::data($res, [
            'image_id' => $imageId,
            'episode_id' => $episodeId,
            'file_name' => $fileName,
            'path' => str_replace('\\', '/', $relative),
            'width' => $info['width'],
            'height' => $info['height'],
            'bytes' => strlen($bytes),
            'sha256' => $sha,
            'is_primary' => (bool) $row['is_primary'],
            'sort_order' => $row['sort_order'],
        ], 201);
    }

    /** shows/<genre>/<show>/episodes under ASSETS_ROOT; reuses the show's art folder wherever it is. */
    private function folder(string $show, ?string $genre): string
    {
        $root = rtrim((string) Config::required('ASSETS_ROOT'), '/\\');
        if (!is_dir($root)) {
            throw new RuntimeException('ASSETS_ROOT does not exist: ' . $root);
        }
        $existing = glob($root . '/shows/*/' . $show, GLOB_ONLYDIR) ?: [];
        $showDir = $existing[0] ?? ($root . '/shows/' . ($genre ?: 'unsorted') . '/' . $show);
        $dir = $showDir . '/episodes';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("could not create {$dir}");
        }
        return $dir;
    }

    /** Width and height of a WebP file; anything else is refused. */
    public static function webpInfo(string $bytes): array
    {
        if (strlen($bytes) < 30 || substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') {
            throw ApiError::badRequest('the image must be a WebP file (convert masters to lossless WebP before uploading)');
        }
        $size = @getimagesizefromstring($bytes);
        if (!$size || ($size['mime'] ?? '') !== 'image/webp' || $size[0] < 1 || $size[1] < 1) {
            throw ApiError::badRequest('the WebP file could not be read');
        }
        return ['width' => (int) $size[0], 'height' => (int) $size[1]];
    }

    private static function uuid4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private static function bool(mixed $v): bool
    {
        return in_array(strtolower(trim((string) $v)), ['1', 'true', 'yes', 'on'], true);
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

    private static function id(string $id): int
    {
        if (!preg_match('/^[1-9]\d{0,17}$/', $id)) {
            throw ApiError::badRequest("\"{$id}\" is not a valid id");
        }
        return (int) $id;
    }
}
