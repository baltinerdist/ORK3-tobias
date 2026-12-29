<?php

declare(strict_types=1);

use Ork\Api\Kernel\Response;

require_once dirname(__DIR__, 3) . '/Support/IdTokenFactory.php';

/**
 * Signing a player in with their Amtgard account (POST /v2/idp/sessions), through the real kernel. The provider's keys and
 * the trusted client list are the only things replaced; ApiIdToken's own rules are in tests/Unit/Api/IdTokenTest.php.
 */
final class IdpSessionTest extends ApiTestCase
{
    private const KEY = ['key_type' => 'secret', 'scopes' => ['idp:sign_in', 'account']];

    private ApiFactsFixture $fx;
    private IdTokenFactory $idp;
    private string $account;
    /** @var list<int> */
    private array $players = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fx = new ApiFactsFixture($this->pdo);
        $this->idp = new IdTokenFactory();
        $this->account = 'idps-' . bin2hex(random_bytes(6));
        $this->through($this->idp->keys());
    }

    protected function tearDown(): void
    {
        foreach ($this->players as $id) {
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'session WHERE mundane_id = ?')->execute([$id]);
            $this->pdo->prepare('DELETE FROM ' . DB_PREFIX . 'idp_auth WHERE mundane_id = ?')->execute([$id]);
        }
        $this->fx->cleanup();
        parent::tearDown();
    }

    /** Runs the real handler body with these provider keys (null: unreachable) and trusted clients. */
    private function through(?array $keys, array $clients = [IdTokenFactory::CLIENT], ?array $rotated = null): void
    {
        $data = new class ($keys, $clients, $rotated) extends ApiDataIdp {
            public function __construct(private ?array $keys, private array $clients, private ?array $rotated)
            {
                parent::__construct();
            }

            protected function trusted_clients(): array
            {
                return $this->clients;
            }

            protected function provider_keys(bool $refetch): ?array
            {
                return $refetch && $this->rotated !== null ? $this->rotated : $this->keys;
            }
        };
        $this->kernelOverrides['handlerFactory'] = static function (array $handler) use ($data): callable {
            [$class, $method] = $handler;
            if ($method === 'signIn') {
                $via = new ReflectionMethod($class, 'signInVia');
                return static fn ($request, $ctx) => $via->invoke(null, $request, $ctx, $data);
            }
            return [new $class(), $method];
        };
    }

    private function player(array $more = [], bool $linked = true): int
    {
        $id = $this->players[] = $this->fx->player($more);
        if ($linked) {
            $this->pdo->prepare('INSERT INTO ' . DB_PREFIX . "idp_auth (mundane_id, idp_user_id, access_token, refresh_token, created_at) VALUES (?, ?, '', '', NOW())")->execute([$id, $this->account]);
        }
        return $id;
    }

    private function token(array $claims = [], ?string $account = null): string
    {
        return $this->idp->token($account ?? $this->account, ['iss' => rtrim(IDP_BASE_URL, '/')] + $claims);
    }

    private function signIn(string $token, array $more = [], array $key = self::KEY): Response
    {
        return $this->call('POST', '/v2/idp/sessions', $more + ['key' => $key, 'body' => ['id_token' => $token, 'nonce' => IdTokenFactory::NONCE, 'client' => 'Amtgard MCP']]);
    }

    private function sessions(int $player): array
    {
        $st = $this->pdo->prepare('SELECT user_agent FROM ' . DB_PREFIX . 'session WHERE mundane_id = ?');
        $st->execute([$player]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testTheLinkedPlayerGetsAWorkingSession(): void
    {
        $id = $this->player();
        $token = $this->token();
        $r = $this->signIn($token);
        $this->assertSame(201, $r->status, (string) $r->body);
        $this->assertMatchesSchema($r, 'Session');
        $this->assertStringContainsString('no-store', (string) $this->header($r, 'Cache-Control'));
        $data = $this->json($r)['data'];
        $this->assertSame($id, $data['player_id']);
        $this->assertCount(1, $this->sessions($id));
        $this->assertMatchesRegularExpression('/^Amtgard MCP via [0-9A-Za-z]{12}$/', $this->sessions($id)[0]);

        // Neither the ID token nor the session token is in the audit trail.
        $audit = json_encode($this->auditRows((string) $this->lastRequest->requestId));
        $this->assertStringNotContainsString($token, $audit);
        $this->assertStringNotContainsString($data['token'], $audit);

        $me = $this->call('GET', '/v2/me', ['key' => self::KEY, 'headers' => ['Authorization' => 'Bearer ' . $data['token']]]);
        $this->assertSame(200, $me->status, (string) $me->body);
        $this->assertSame($id, $this->json($me)['data']['player_id']);
    }

    public function testEveryFaultInTheTokenIsTheSame401(): void
    {
        $id = $this->player();
        $bodies = [];
        foreach ([
            'another app' => $this->token(['aud' => 'some-other-app']),
            'expired' => $this->token(['exp' => time() - 5]),
            'another sign-in' => $this->token(['nonce' => 'nonce-fedcba9876543210']),
            'an access token' => $this->token(['jti' => 'x']),
            'signed by someone else' => (new IdTokenFactory())->token($this->account, ['iss' => rtrim(IDP_BASE_URL, '/')]),
        ] as $why => $token) {
            $r = $this->signIn($token);
            $this->assertProblem($r, 401, 'invalid_credentials');
            $bodies[$why] = $this->json($r)['detail'] ?? null;
            $this->assertContains('auth.login_failed', array_column($this->auditRows((string) $this->lastRequest->requestId), 'event'), $why);
        }
        $this->assertCount(1, array_unique($bodies));
        $this->assertSame([], $this->sessions($id));
    }

    public function testAnUnlinkedAccountIsToldSoAndNeverLinked(): void
    {
        $id = $this->player([], false);
        $this->assertProblem($this->signIn($this->token()), 409, 'conflict');
        $this->assertSame([], $this->sessions($id));
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM ' . DB_PREFIX . 'idp_auth WHERE idp_user_id = ?');
        $st->execute([$this->account]);
        $this->assertSame(0, (int) $st->fetchColumn());
    }

    public function testACaseVariantOfTheAccountIsNotTheAccount(): void
    {
        $id = $this->player();
        $this->assertProblem($this->signIn($this->token([], strtoupper($this->account))), 409, 'conflict');
        $this->assertSame([], $this->sessions($id));
    }

    public function testRestrictedPlayersAreRefused(): void
    {
        foreach ([['suspended' => 1], ['suspended' => 1, 'suspended_until' => '2020-01-01'], ['penalty_box' => 1], ['is_legend' => 1, 'legend_year' => 2020]] as $state) {
            $this->account = 'idps-' . bin2hex(random_bytes(6));
            $id = $this->player($state);
            $this->assertProblem($this->signIn($this->token()), 403, 'account_restricted');
            $this->assertSame([], $this->sessions($id));
        }
    }

    public function testRotatedKeysAreFetchedAgain(): void
    {
        $this->player();
        $old = (new IdTokenFactory())->keys();
        $old = array_map(static fn (array $k): array => ['kid' => 'old-' . $k['kid']] + $k, $old);
        $this->through($old, [IdTokenFactory::CLIENT], $this->idp->keys());
        $this->assertSame(201, $this->signIn($this->token())->status);
    }

    public function testUnavailableWithoutKeysOrTrustedApps(): void
    {
        $id = $this->player();
        $this->through(null);
        $this->assertProblem($this->signIn($this->token()), 503, 'unavailable');
        $this->through($this->idp->keys(), []);
        $this->assertProblem($this->signIn($this->token()), 503, 'unavailable');
        unset($this->kernelOverrides['handlerFactory']);
        $this->assertProblem($this->signIn($this->token()), 503, 'unavailable'); // as configured here: no app is trusted
        $this->assertSame([], $this->sessions($id));
    }

    public function testOnlyAnAppsOwnSecretKey(): void
    {
        $id = $this->player();
        $token = $this->token();
        $this->assertProblem($this->signIn($token, [], ['key_type' => 'secret', 'scopes' => ['account', 'idp:integration']]), 403, 'insufficient_scope');
        $this->assertProblem($this->signIn($token, [], ['key_type' => 'publishable', 'scopes' => ['idp:sign_in']]), 403, 'insufficient_scope');
        $this->assertProblem($this->signIn($token, ['actor' => $id]), 403, 'forbidden');
        $r = $this->call('POST', '/v2/idp/sessions', ['key' => self::KEY, 'body' => ['id_token' => $token, 'nonce' => 'short']]);
        $this->assertProblem($r, 422, 'validation_failed');
        $this->assertBoundary('createIdpSession', [], ['id_token' => $token, 'nonce' => IdTokenFactory::NONCE]);
    }
}
