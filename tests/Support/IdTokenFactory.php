<?php

declare(strict_types=1);

/** Mints ID tokens as the Amtgard identity provider does, with keys of its own. */
final class IdTokenFactory
{
    public const ISSUER = 'https://idp.test';
    public const CLIENT = 'ork-mcp';
    public const NONCE = 'nonce-0123456789abcdef';

    /** @var array<string,OpenSSLAsymmetricKey> */
    private array $private = [];

    public function __construct(int $rsaBits = 2048)
    {
        $this->private['ec'] = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->private['rsa'] = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $rsaBits]);
    }

    /** @return list<array<string,string>> the public key set */
    public function keys(): array
    {
        $ec = openssl_pkey_get_details($this->private['ec'])['ec'];
        $rsa = openssl_pkey_get_details($this->private['rsa'])['rsa'];
        return [
            ['kty' => 'EC', 'crv' => 'P-256', 'use' => 'sig', 'alg' => 'ES256', 'kid' => 'ec', 'x' => self::b64(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)), 'y' => self::b64(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))],
            ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => 'rsa', 'n' => self::b64($rsa['n']), 'e' => self::b64($rsa['e'])],
        ];
    }

    /** @param array<string,mixed> $claims overrides; null removes one */
    public function token(string $sub, array $claims = [], array $header = [], string $with = 'ec'): string
    {
        $claims = array_filter($claims + ['iss' => self::ISSUER, 'aud' => self::CLIENT, 'sub' => $sub, 'nonce' => self::NONCE, 'iat' => time(), 'exp' => time() + 3600], static fn ($v): bool => $v !== null);
        $header += ['typ' => 'JWT', 'alg' => $with === 'ec' ? 'ES256' : 'RS256', 'kid' => $with];
        $signed = self::b64(json_encode($header)) . '.' . self::b64(json_encode($claims));
        openssl_sign($signed, $signature, $this->private[$with], OPENSSL_ALGO_SHA256);
        return $signed . '.' . self::b64($with === 'ec' ? self::raw($signature) : $signature);
    }

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** DER ECDSA signature to the r || s form of JWS. */
    private static function raw(string $der): string
    {
        $r = substr($der, 4, ord($der[3]));
        $s = substr($der, 6 + strlen($r));
        return str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT) . str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    }
}
