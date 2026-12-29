<?php

/**
 * The Amtgard identity provider's published signing keys, for ApiDataIdp::sign_in. The one outbound call of that flow, in a
 * class of its own because tools/api-spec/gates.sh (gate 3) allows outbound fetches in named files only: the address is
 * the server's own IDP_API_URL and nothing a caller sends reaches it.
 */
class ApiIdpKeys extends Ork3
{
    /** Seconds the keys are kept, as the provider's own Cache-Control says. */
    private const KEYS_TTL = 3600;
    /** A token naming an unknown key fetches the keys again (they rotate), at most this often. */
    private const KEYS_REFETCH = 60;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * The keys, from the cache or, when a token names one we do not know, afresh; null when there are none to be had.
     *
     * @return list<array<string,mixed>>|null
     */
    public function signing_keys(bool $refetch): ?array
    {
        $cache = Ork3::$Lib->ghettocache;
        $keys = $cache->get('ApiIdpKeys', 'jwks', self::KEYS_TTL);
        if (is_array($keys) && $keys !== []) {
            if (!$refetch || $cache->get('ApiIdpKeys', 'refetched', self::KEYS_REFETCH)) {
                return $keys;
            }
            $cache->cache('ApiIdpKeys', 'refetched', 1);
        }
        $fresh = $this->fetch();
        if (!$fresh) {
            return is_array($keys) && $keys !== [] ? $keys : null;
        }
        return $cache->cache('ApiIdpKeys', 'jwks', $fresh);
    }

    /** @return list<array<string,mixed>>|null the provider's published JWK set, from its configured address only */
    private function fetch(): ?array
    {
        $base = defined('IDP_API_URL') ? rtrim(trim((string)IDP_API_URL), '/') : '';
        $dev = in_array(getenv('ENVIRONMENT') ?: '', ['DEV', 'TEST'], true);
        if ($base === '' || !(str_starts_with($base, 'https://') || ($dev && str_starts_with($base, 'http://')))) {
            return null;
        }
        // Cloudflare challenges an unidentified server; see IdpIntegration::validateSendNonceWithIdp.
        $headers = ['Accept: application/json', 'X-ORK-Client: ' . (defined('ORK_CLIENT_NAME') ? ORK_CLIENT_NAME : 'AmtgardORK')];
        if (defined('IDP_API_KEY') && trim((string)IDP_API_KEY) !== '') {
            $headers[] = 'X-Ork-Key: ' . IDP_API_KEY;
        }
        $ch = curl_init($base . '/.well-known/jwks.json');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_USERAGENT => 'AmtgardIDP/1.0',
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = is_string($raw) && $status === 200 ? json_decode($raw, true) : null;
        if (!is_array($data) || !is_array($data['keys'] ?? null) || $data['keys'] === []) {
            error_log('ApiIdpKeys::fetch: the identity provider gave no signing keys (HTTP ' . $status . ')');
            return null;
        }
        return array_values($data['keys']);
    }
}
