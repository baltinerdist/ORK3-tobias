<?php

/**
 * Checks an OpenID Connect ID token from the Amtgard identity provider. No I/O: the caller brings the provider's
 * published keys and the clock. PHP's own OpenSSL does the cryptography; no JWT library is installed in production.
 *
 * The provider signs other tokens with the same keys (access tokens, authorization JWTs, the host registry), some for the
 * same client and player. Only an ID token carries the `nonce` the app sent when the player signed in, so the nonce is
 * required, and a token with a `jti` (an access token) is refused.
 */
class ApiIdToken
{
    /** An ID token is exchanged as soon as it is issued; an older one is more likely stolen than slow. */
    public const MAX_AGE = 300;
    /** Seconds the provider's clock may run ahead of ours. */
    public const CLOCK_SKEW = 60;

    private const MIN_RSA_BITS = 2048;
    /** DER of a P-256 public key up to its point: SEQUENCE { ecPublicKey, prime256v1 }, BIT STRING, uncompressed. */
    private const P256_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d03010703420004';

    /**
     * @param list<array<string,mixed>> $keys the provider's JWK set
     * @param list<string> $clients client ids whose tokens are accepted
     * @return array{subject?:string,refused?:string} `refused` is for the server log only
     */
    public static function check_token(string $token, string $nonce, array $keys, string $issuer, array $clients, int $now): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return ['refused' => 'malformed'];
        }
        $header = self::json_part($parts[0]);
        $claims = self::json_part($parts[1]);
        $signature = self::decode($parts[2]);
        if ($header === null || $claims === null || $signature === null) {
            return ['refused' => 'malformed'];
        }
        if (($header['typ'] ?? 'JWT') !== 'JWT' || isset($header['crit'])) {
            return ['refused' => 'type'];
        }
        $key = self::find_key($keys, $header);
        if ($key === null) {
            return ['refused' => 'unknown key'];
        }
        if (!self::signature_ok($parts[0] . '.' . $parts[1], $signature, $key)) {
            return ['refused' => 'signature'];
        }

        // One audience only: a token meant for several apps is not proof that ours asked for it.
        $aud = $claims['aud'] ?? null;
        $aud = is_array($aud) && count($aud) === 1 ? reset($aud) : $aud;
        $sub = $claims['sub'] ?? null;
        $iat = $claims['iat'] ?? null;
        $exp = $claims['exp'] ?? null;
        $given = $claims['nonce'] ?? null;
        return match (true) {
            $issuer === '' || ($claims['iss'] ?? null) !== $issuer => ['refused' => 'issuer'],
            !is_string($aud) || $aud === '' || !in_array($aud, $clients, true) => ['refused' => 'audience'],
            isset($claims['azp']) && $claims['azp'] !== $aud => ['refused' => 'authorised party'],
            isset($claims['jti']) => ['refused' => 'not an ID token'],
            $nonce === '' || !is_string($given) || !hash_equals($given, $nonce) => ['refused' => 'nonce'],
            !is_numeric($exp) || (float)$exp <= $now => ['refused' => 'expired'],
            !is_numeric($iat) || (float)$iat > $now + self::CLOCK_SKEW || (float)$iat < $now - self::MAX_AGE => ['refused' => 'issued at'],
            !is_string($sub) || $sub === '' => ['refused' => 'subject'],
            default => ['subject' => $sub],
        };
    }

    /** The key a token names, or null. The algorithm must be the key's own, so a token cannot choose a weaker one. */
    private static function find_key(array $keys, array $header): ?array
    {
        $kid = $header['kid'] ?? null;
        if (!is_string($kid) || $kid === '') {
            return null;
        }
        foreach ($keys as $key) {
            if (is_array($key) && ($key['kid'] ?? null) === $kid && ($key['use'] ?? 'sig') === 'sig') {
                $alg = $key['alg'] ?? null;
                return in_array($alg, ['ES256', 'RS256'], true) && $alg === ($header['alg'] ?? null) ? $key : null;
            }
        }
        return null;
    }

    private static function signature_ok(string $signed, string $signature, array $key): bool
    {
        if ($key['alg'] === 'ES256') {
            if (strlen($signature) !== 64) {
                return false;
            }
            // JWS carries r and s end to end; OpenSSL wants them as DER integers.
            $signature = self::der(0x30, self::der_integer(substr($signature, 0, 32)) . self::der_integer(substr($signature, 32)));
        }
        $public = self::public_key($key);
        return $public !== null && openssl_verify($signed, $signature, $public, OPENSSL_ALGO_SHA256) === 1;
    }

    private static function public_key(array $key): ?OpenSSLAsymmetricKey
    {
        if ($key['alg'] === 'ES256') {
            $x = self::decode($key['x'] ?? null);
            $y = self::decode($key['y'] ?? null);
            if (($key['kty'] ?? null) !== 'EC' || ($key['crv'] ?? null) !== 'P-256' || strlen((string)$x) !== 32 || strlen((string)$y) !== 32) {
                return null;
            }
            $der = hex2bin(self::P256_PREFIX) . $x . $y;
        } else {
            $n = self::decode($key['n'] ?? null);
            $e = self::decode($key['e'] ?? null);
            if (($key['kty'] ?? null) !== 'RSA' || (string)$n === '' || (string)$e === '') {
                return null;
            }
            $rsa = self::der(0x30, self::der_integer($n) . self::der_integer($e));
            $der = self::der(0x30, hex2bin('300d06092a864886f70d0101010500') . self::der(0x03, "\0" . $rsa));
        }
        $public = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
        if ($public === false) {
            return null;
        }
        return $key['alg'] === 'RS256' && (openssl_pkey_get_details($public)['bits'] ?? 0) < self::MIN_RSA_BITS ? null : $public;
    }

    private static function der(int $tag, string $body): string
    {
        $length = strlen($body);
        if ($length < 128) {
            return chr($tag) . chr($length) . $body;
        }
        $bytes = ltrim(pack('N', $length), "\0");
        return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $body;
    }

    private static function der_integer(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        // A leading 1 bit would make it negative.
        return self::der(0x02, $bytes === '' || ord($bytes[0]) > 127 ? "\0" . $bytes : $bytes);
    }

    private static function json_part(string $part): ?array
    {
        $value = json_decode((string)self::decode($part), true, 16);
        return is_array($value) ? $value : null;
    }

    private static function decode(mixed $text): ?string
    {
        if (!is_string($text) || !preg_match('/^[A-Za-z0-9_-]+\z/', $text)) {
            return null;
        }
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);
        return $bytes === false ? null : $bytes;
    }
}
