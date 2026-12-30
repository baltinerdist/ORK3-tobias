<?php

declare(strict_types=1);

namespace Ork\Api\V2\Support;

use Ork\Api\Kernel\Context;
use Ork\Api\Kernel\ErrorCodes;
use Ork\Api\Kernel\Problem;
use Ork\Api\Kernel\Request;

/** What every operation that hands out a session token shares: the device label and the `Session` body. */
final class SessionIssue
{
    private const LABEL_MAX = 255;

    /**
     * `<client> via <key prefix>`, from the body's `client`, else the X-ORK-Client header.
     *
     * @throws Problem 422 on a reserved label
     */
    public static function label(Request $request, Context $ctx): string
    {
        $client = trim((string) ($request->input['body']['client'] ?? ''));
        if ($client === '') {
            $client = trim((string) ($request->header('x-ork-client') ?? ''));
        }
        $client = $client === '' ? 'api' : $client;
        if (stripos($client, 'ApiKey/') === 0) {
            throw Problem::field('body.client', 'reserved', 'Labels beginning with ApiKey/ are reserved.');
        }
        $prefix = (string) ($ctx->principal->key['key_prefix'] ?? '');
        return substr($prefix === '' ? $client : $client . ' via ' . $prefix, 0, self::LABEL_MAX);
    }

    /** @return array{token:string,expires_at:string,absolute_expires_at:?string,player_id:int} */
    public static function data(Context $ctx, string $token, int $playerId): array
    {
        $summary = $ctx->domain(\ApiDataAccount::class)->session_summary($token);
        if ($summary === null) {
            throw new Problem(500, ErrorCodes::INTERNAL_ERROR, 'session row missing after creation');
        }
        $days = defined('ORK_API_SESSION_MAX_AGE_DAYS') ? (int) ORK_API_SESSION_MAX_AGE_DAYS : 180;
        $created = strtotime($summary['created']);
        return [
            'token' => $token,
            'expires_at' => $summary['expires'],
            'absolute_expires_at' => $days > 0 && $created !== false ? date('Y-m-d H:i:s', $created + $days * 86400) : null,
            'player_id' => $playerId,
        ];
    }
}
