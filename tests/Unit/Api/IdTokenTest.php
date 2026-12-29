<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

if (!class_exists('ApiIdToken', false)) {
    require_once dirname(__DIR__, 3) . '/system/lib/ork3/class.ApiIdToken.php';
}
require_once dirname(__DIR__, 2) . '/Support/IdTokenFactory.php';

/** ApiIdToken: only a fresh ID token, signed by the provider, for a trusted app and this sign-in, names a player. */
final class IdTokenTest extends TestCase
{
    private static IdTokenFactory $idp;

    public static function setUpBeforeClass(): void
    {
        self::$idp = new IdTokenFactory();
    }

    private function check(string $token, ?array $keys = null, array $clients = [IdTokenFactory::CLIENT], string $nonce = IdTokenFactory::NONCE, string $issuer = IdTokenFactory::ISSUER): array
    {
        return ApiIdToken::check_token($token, $nonce, $keys ?? self::$idp->keys(), $issuer, $clients, time());
    }

    public function testBothSigningAlgorithmsAreAccepted(): void
    {
        // Several EC signatures, so that r and s with a leading zero or high bit come up.
        for ($i = 0; $i < 300; $i++) {
            $this->assertSame(['subject' => "u$i"], $this->check(self::$idp->token("u$i")));
        }
        $this->assertSame(['subject' => 'u'], $this->check(self::$idp->token('u', [], [], 'rsa')));
        $this->assertSame(['subject' => 'u'], $this->check(self::$idp->token('u', ['aud' => [IdTokenFactory::CLIENT]])));
    }

    /** A vector this code did not make: RFC 7515 appendix A.3 (ES256), read as far as the signature allows. */
    public function testTheRfc7515SignatureVerifies(): void
    {
        $key = ['kty' => 'EC', 'crv' => 'P-256', 'alg' => 'ES256', 'x' => 'f83OJ3D2xF1Bg8vub9tLe1gHMzV76e8Tus9uPHvRVEU', 'y' => 'x_FEzRu9m36HLN_tue659LNpXW6pCyStikYjKIWI5a0'];
        $signed = 'eyJhbGciOiJFUzI1NiJ9.eyJpc3MiOiJqb2UiLA0KICJleHAiOjEzMDA4MTkzODAsDQogImh0dHA6Ly9leGFtcGxlLmNvbS9pc19yb290Ijp0cnVlfQ';
        $signature = base64_decode(strtr('DtEhU3ljbEg8L38VWAfUAqOyKAM6-Xx-F4GawxaepmXFCgfTjDxw5djxLa8ISlSApmWQxfKTUJqPP3-Kg6NU1Q', '-_', '+/'));
        $ok = new ReflectionMethod(ApiIdToken::class, 'signature_ok');
        $this->assertTrue($ok->invoke(null, $signed, $signature, $key));
        $this->assertFalse($ok->invoke(null, $signed . 'x', $signature, $key));
    }

    /** @return array<string,array{0:string,1:array,2?:array}> reason, claims, header */
    public static function badTokens(): array
    {
        $now = time();
        return [
            'another issuer' => ['issuer', ['iss' => 'https://evil.test']],
            'issued to another app' => ['audience', ['aud' => 'some-other-app']],
            'for two apps' => ['audience', ['aud' => [IdTokenFactory::CLIENT, 'some-other-app']]],
            'no audience' => ['audience', ['aud' => null]],
            'another authorised party' => ['authorised party', ['azp' => 'some-other-app']],
            'an access token' => ['not an ID token', ['jti' => 'abc', 'scopes' => ['openid']]],
            'no nonce (the provider\'s other tokens)' => ['nonce', ['nonce' => null]],
            'another sign-in\'s nonce' => ['nonce', ['nonce' => 'nonce-fedcba9876543210']],
            'expired' => ['expired', ['exp' => $now - 1]],
            'no expiry' => ['expired', ['exp' => null]],
            'issued long ago' => ['issued at', ['iat' => $now - 400]],
            'issued in the future' => ['issued at', ['iat' => $now + 400]],
            'no issue time' => ['issued at', ['iat' => null]],
            'no subject' => ['subject', ['sub' => null]],
            'a subject that is no string' => ['subject', ['sub' => 5]],
            'the host registry\'s type' => ['type', [], ['typ' => 'amtgard-host-registry+jws']],
            'a critical extension' => ['type', [], ['crit' => ['x']]],
            'an unknown key' => ['unknown key', [], ['kid' => 'nope']],
            'no algorithm' => ['unknown key', [], ['alg' => 'none']],
            'HMAC with the public key' => ['unknown key', [], ['alg' => 'HS256']],
            'the other key\'s algorithm' => ['unknown key', [], ['alg' => 'RS256']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badTokens')]
    public function testRefused(string $reason, array $claims, array $header = []): void
    {
        $this->assertSame(['refused' => $reason], $this->check(self::$idp->token('u', $claims, $header)));
    }

    public function testATamperedOrForeignTokenIsRefused(): void
    {
        [$h, , $s] = explode('.', self::$idp->token('u'));
        $other = explode('.', self::$idp->token('someone-else'))[1];
        $this->assertSame(['refused' => 'signature'], $this->check("$h.$other.$s"));
        $this->assertSame(['refused' => 'signature'], $this->check("$h.$other." . IdTokenFactory::b64(str_repeat("\0", 64))), 'r = s = 0');
        $this->assertSame(['refused' => 'signature'], $this->check((new IdTokenFactory())->token('u')), 'signed by someone else under the same key id');
        foreach (['', 'a.b', "$h.$other.", 'a.b.c.d', "$h.!!.$s"] as $junk) {
            $this->assertSame(['refused' => 'malformed'], $this->check($junk));
        }
    }

    public function testNothingIsTrustedByDefault(): void
    {
        $token = self::$idp->token('u');
        $this->assertSame(['refused' => 'audience'], $this->check($token, null, []));
        $this->assertSame(['refused' => 'unknown key'], $this->check($token, []));
        $this->assertSame(['refused' => 'nonce'], $this->check(self::$idp->token('u', ['nonce' => '']), null, [IdTokenFactory::CLIENT], ''));
        $this->assertSame(['refused' => 'issuer'], $this->check(self::$idp->token('u', ['iss' => '']), null, [IdTokenFactory::CLIENT], IdTokenFactory::NONCE, ''));
    }

    public function testAWeakRsaKeyIsRefused(): void
    {
        $weak = new IdTokenFactory(1024);
        $this->assertSame(['refused' => 'signature'], $this->check($weak->token('u', [], [], 'rsa'), $weak->keys()));
    }
}
