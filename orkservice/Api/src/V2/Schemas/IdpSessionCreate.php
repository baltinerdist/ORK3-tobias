<?php

declare(strict_types=1);

namespace Ork\Api\V2\Schemas;

use OpenApi\Attributes as OA;

/** Body of POST /v2/idp/sessions. Attributes only. */
#[OA\Schema(
    schema: 'IdpSessionCreate',
    description: 'Proof that a player has just signed in to your app with their Amtgard account.',
    required: ['id_token', 'nonce'],
    additionalProperties: false,
    properties: [
        new OA\Property(property: 'id_token', type: 'string', minLength: 1, maxLength: 8192, pattern: '^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$', description: 'The `id_token` the identity provider returned to your app when it exchanged the authorization code (ask for the `openid` scope). Not the access token. It is checked and discarded.', example: 'eyJhbGciOiJFUzI1NiJ9.eyJzdWIiOiI3ZjljIn0.c2lnbmF0dXJl'),
        new OA\Property(property: 'nonce', type: 'string', minLength: 16, maxLength: 256, pattern: '^[!-~]+$', description: 'The random `nonce` your app sent with this player\'s authorization request; the token must carry the same one.', example: 'b1c7e0a94f6d4d0c8a52'),
        new OA\Property(property: 'client', type: 'string', minLength: 1, maxLength: 80, description: 'A stable label for the app, shown in the player\'s session list as `<client> via <key prefix>`. Labels beginning with `ApiKey/` are reserved and refused. Defaults to the `X-ORK-Client` header.', example: 'Amtgard MCP'),
    ],
    example: ['id_token' => 'eyJhbGciOiJFUzI1NiJ9.eyJzdWIiOiI3ZjljIn0.c2lnbmF0dXJl', 'nonce' => 'b1c7e0a94f6d4d0c8a52', 'client' => 'Amtgard MCP']
)]
final class IdpSessionCreate
{
}
