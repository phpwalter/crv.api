<?php

declare(strict_types=1);

namespace Crv\Api\Controller;

use Crv\Api\Config;
use Crv\Api\Database;
use Crv\Api\Http\ApiError;
use Crv\Api\Http\Respond;
use Crv\Api\KeyMaker;
use Crv\Api\Mail\Mailer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Self-service keys:
 *   POST /v1/keys            {email, name, purpose}  -> e-mails a verification link (valid 24 hours)
 *   GET  /v1/keys/verify?token=...                    -> issues a read-only key, shown once
 * Audio, write and build keys are issued by an administrator (bin/keys.php).
 */
final class Keys
{
    public function __construct(private Database $db, private Mailer $mailer)
    {
    }

    public function request(Request $req, Response $res): Response
    {
        $body = $req->getParsedBody();
        if (!is_array($body)) {
            throw ApiError::badRequest('send JSON or a form with email, name and purpose');
        }
        $email = trim((string) ($body['email'] ?? ''));
        $name = trim((string) ($body['name'] ?? ''));
        $purpose = trim((string) ($body['purpose'] ?? ''));
        if (mb_strlen($name) > 100 || mb_strlen($purpose) > 1000 || mb_strlen($email) > 254) {
            throw ApiError::badRequest('name (100), purpose (1000) or email (254) is too long');
        }

        $token = KeyMaker::newToken();
        $ip = $req->getServerParams()['REMOTE_ADDR'] ?? null;
        $signup = $this->db->row('api.request_key', [$email, $name, $purpose, $token['hash'], $ip, 24]);

        $link = rtrim((string) Config::get('PUBLIC_API_URL', 'http://localhost:8081'), '/')
            . '/v1/keys/verify?token=' . $token['token'];
        $this->mailer->send($email, 'Your Classic Radio Vault API key', implode("\n", [
            "Hello {$name},",
            '',
            'Someone (hopefully you) asked for a Classic Radio Vault API key for this address.',
            'Open this link within 24 hours to get your key:',
            '',
            $link,
            '',
            "If you didn't ask for a key, ignore this message; nothing will be issued.",
        ]));

        return Respond::data($res, [
            'message' => 'Check your e-mail for a link to get your key. The link works for 24 hours.',
            'expires_at' => $signup['expires_at'] ?? null,
        ], 202);
    }

    public function verify(Request $req, Response $res): Response
    {
        $token = (string) ($req->getQueryParams()['token'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            throw ApiError::notFound('Verification link');
        }
        $key = KeyMaker::newKey();
        $issued = $this->db->row('api.verify_signup', [hash('sha256', $token), $key['prefix'], $key['hash']]);

        return Respond::data($res, [
            'api_key' => $key['key'],
            'key_prefix' => $issued['key_prefix'],
            'name' => $issued['name'],
            'scopes' => Database::pgArray($issued['scopes']),
            'limits' => ['per_minute' => $issued['per_minute'], 'per_day' => $issued['per_day']],
        ], 201, meta: [
            'notice' => 'This is the only time the key is shown. Store it somewhere safe; send it in the X-API-Key header.',
        ]);
    }
}
