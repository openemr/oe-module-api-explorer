<?php

/**
 * jwt_lab_lib.php — the JWT Lab's checks: client assertions, key sets, and the server's own tokens.
 *
 * Every assertion here is assembled by hand (base64url + openssl_sign) rather than through
 * lcobucci, because most of them are deliberately wrong: a missing kid, a kid that names a
 * different key, alg none, RS256, a stale exp, a reused jti. Each check sends one assertion to
 * the token endpoint (client_credentials) and compares what the server did with what it should
 * do under SMART Backend Services / RFC 7523 and OpenEMR's JWT stack (openemr #15734, #15857).
 *
 * The key-set checks need clients whose JWKS holds more than one key, so the lab registers two
 * throwaway clients per site: "rotation" (two good keys, one use=enc key, one alg=RS256 key) and
 * "short key" (a single 1024-bit key). Their private keys stay in clients_keys/.
 *
 * @package   OpenEMR API
 * @link      http://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require_once __DIR__ . '/scope_lab_lib.php';

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Math\BigInteger;

const JWT_LAB_ASSERTION_TYPE = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';
const JWT_LAB_ALGOS = ['RS256' => OPENSSL_ALGO_SHA256, 'RS384' => OPENSSL_ALGO_SHA384, 'RS512' => OPENSSL_ALGO_SHA512];

// ------------------------------------------------------------------ JWT building

function jwtLabB64(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function jwtLabB64Decode(string $value): string
{
    $decoded = base64_decode(strtr($value, '-_', '+/'), true);
    return $decoded === false ? '' : $decoded;
}

/**
 * Signs header + claims. `alg` in the header is whatever the caller put there; `$signWith`
 * picks the real algorithm (null = no signature, the alg-none case).
 *
 * @param array<string, mixed> $header
 * @param array<string, mixed> $claims
 */
function jwtLabSign(array $header, array $claims, ?string $privatePem, ?string $signWith): string
{
    $input = jwtLabB64((string) json_encode($header, JSON_UNESCAPED_SLASHES))
        . '.' . jwtLabB64((string) json_encode($claims, JSON_UNESCAPED_SLASHES));
    if ($signWith === null || $privatePem === null) {
        return $input . '.';
    }
    $signature = '';
    if (!openssl_sign($input, $signature, $privatePem, JWT_LAB_ALGOS[$signWith])) {
        throw new RuntimeException('openssl_sign failed: ' . (string) openssl_error_string());
    }
    return $input . '.' . jwtLabB64($signature);
}

/**
 * The claims a correct client assertion carries; checks override single members.
 *
 * @return array<string, mixed>
 */
function jwtLabClaims(string $clientId, int $now): array
{
    return [
        'iss' => $clientId,
        'sub' => $clientId,
        'aud' => (string) $GLOBALS['ApiConfig']['TOKEN_ENDPOINT'],
        'jti' => bin2hex(random_bytes(16)),
        'iat' => $now,
        'exp' => $now + 300,
    ];
}

/**
 * @return array{header: array<string, mixed>, claims: array<string, mixed>}|null
 */
function jwtLabDecode(string $jwt): ?array
{
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        return null;
    }
    $header = json_decode(jwtLabB64Decode($parts[0]), true);
    $claims = json_decode(jwtLabB64Decode($parts[1]), true);
    return is_array($header) && is_array($claims) ? ['header' => $header, 'claims' => $claims] : null;
}

// ------------------------------------------------------------------ keys

/**
 * @return array{pem: string, jwk: array<string, string>}
 */
function jwtLabNewKey(int $bits, string $kid, array $extra = ['use' => 'sig', 'alg' => 'RS384']): array
{
    $key = openssl_pkey_new(['private_key_bits' => $bits, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if ($key === false || !openssl_pkey_export($key, $pem)) {
        throw new RuntimeException("Could not generate a {$bits}-bit RSA key: " . (string) openssl_error_string());
    }
    $details = openssl_pkey_get_details($key);
    if (!is_array($details) || !isset($details['rsa']['n'], $details['rsa']['e'])) {
        throw new RuntimeException('Could not read the generated RSA key.');
    }
    return [
        'pem' => (string) $pem,
        'jwk' => ['kty' => 'RSA', 'kid' => $kid] + $extra + [
            'n' => jwtLabB64($details['rsa']['n']),
            'e' => jwtLabB64($details['rsa']['e']),
        ],
    ];
}

/** PEM public key for an RSA JWK, for checking the server's own signatures. */
function jwtLabJwkToPem(array $jwk): ?string
{
    if (($jwk['kty'] ?? '') !== 'RSA' || !is_string($jwk['n'] ?? null) || !is_string($jwk['e'] ?? null)) {
        return null;
    }
    try {
        $key = PublicKeyLoader::load([
            'n' => new BigInteger(jwtLabB64Decode($jwk['n']), 256),
            'e' => new BigInteger(jwtLabB64Decode($jwk['e']), 256),
        ]);
        return $key->toString('PKCS8');
    } catch (Throwable) {
        return null;
    }
}

// ------------------------------------------------------------------ the site's own JWT client

/**
 * The Explorer's registered JWT client and the site key pair from Register Clients.
 *
 * @return array{client_id: string, scope: string, kid: string, pem: string}
 */
function jwtLabMainClient(): array
{
    $site = labSite();
    $file = __DIR__ . "/clients_keys/client_{$site}_JWT.json";
    $pemFile = __DIR__ . "/clients_keys/{$site}_private.pem";
    $jwksFile = __DIR__ . "/clients_keys/{$site}_jwks.json";
    if (!is_file($file) || !is_file($pemFile) || !is_file($jwksFile)) {
        throw new RuntimeException("No JWT client for site '{$site}' yet. Run Register Clients first.");
    }
    $client = json_decode((string) file_get_contents($file), true);
    $jwks = json_decode((string) file_get_contents($jwksFile), true);
    $kid = is_array($jwks) ? ($jwks['keys'][0]['kid'] ?? '') : '';
    if (!is_array($client) || empty($client['client_id']) || !is_string($kid) || $kid === '') {
        throw new RuntimeException("The JWT client or JWKS for site '{$site}' is unreadable. Run Register Clients again.");
    }
    return [
        'client_id' => (string) $client['client_id'],
        'scope' => (string) ($client['scope'] ?? ''),
        'kid' => $kid,
        'pem' => (string) file_get_contents($pemFile),
    ];
}

/** One system read scope the client is registered for, so token requests stay small. */
function jwtLabTokenScope(string $registered): string
{
    $scopes = preg_split('/\s+/', trim($registered)) ?: [];
    foreach (['system/Patient.rs', 'system/Patient.read'] as $preferred) {
        if (in_array($preferred, $scopes, true)) {
            return $preferred;
        }
    }
    foreach ($scopes as $scope) {
        if (str_starts_with($scope, 'system/')) {
            return $scope;
        }
    }
    return 'system/Patient.rs';
}

// ------------------------------------------------------------------ key-set clients

function jwtLabStateFile(): string
{
    return __DIR__ . '/clients_keys/jwtlab_' . labSlug(labSite()) . '.json';
}

/** @return array<string, mixed> */
function jwtLabState(): array
{
    $file = jwtLabStateFile();
    $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    return is_array($state) ? $state : ['clients' => []];
}

/** @param array<string, mixed> $state */
function jwtLabSaveState(array $state): void
{
    file_put_contents(jwtLabStateFile(), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

function jwtLabClientName(string $role): string
{
    return labSite() . ' JWT Lab ' . $role;
}

/**
 * The key sets the lab registers. `keys` maps a label to [bits, extra JWK members].
 *
 * @return array<string, array{label: string, keys: array<string, array{int, array<string, string>}>}>
 */
function jwtLabKeySetClients(): array
{
    return [
        'rotation' => [
            'label' => 'rotation',
            'keys' => [
                'k1' => [2048, ['use' => 'sig', 'alg' => 'RS384']],
                'k2' => [2048, ['use' => 'sig', 'alg' => 'RS384']],
                'enc' => [2048, ['use' => 'enc']],
                'rs256' => [2048, ['use' => 'sig', 'alg' => 'RS256']],
            ],
        ],
        'shortkey' => [
            'label' => 'short key',
            'keys' => [
                'short' => [1024, ['use' => 'sig', 'alg' => 'RS384']],
            ],
        ],
    ];
}

/**
 * Registers the lab's key-set clients for the selected site. A client already set up for the
 * site is reused, so enabling it on the server once is enough; `$replace` registers new ones.
 *
 * @return list<array<string, mixed>>
 */
function jwtLabSetup(bool $replace = false): array
{
    $main = jwtLabMainClient();
    $site = labSite();
    $remote = labIsRemote();
    $state = jwtLabState();
    $results = [];

    foreach (jwtLabKeySetClients() as $role => $definition) {
        $name = jwtLabClientName($definition['label']);
        $existing = $state['clients'][$role] ?? null;
        if (!$replace && is_array($existing) && !empty($existing['client_id']) && jwtLabKeysOnDisk((array) ($existing['keys'] ?? []))) {
            // Registering again would leave the client the user already enabled on the server
            // behind and hand the checks a new, disabled one.
            $results[] = [
                'role' => $role,
                'name' => $name,
                'ok' => true,
                'reused' => true,
                'client_id' => (string) $existing['client_id'],
                'keys' => array_map(static fn(array $k): string => (string) ($k['kid'] ?? ''), (array) $existing['keys']),
            ];
            continue;
        }
        if (!$remote) {
            sqlStatementNoLog('DELETE FROM oauth_clients WHERE client_name = ?', [$name]);
        }
        $keys = [];
        $jwks = ['keys' => []];
        try {
            foreach ($definition['keys'] as $label => [$bits, $extra]) {
                $kid = 'jwtlab-' . $label . '-' . bin2hex(random_bytes(4));
                $generated = jwtLabNewKey($bits, $kid, $extra);
                $pemFile = 'jwtlab_' . labSlug($site) . "_{$role}_{$label}.pem";
                file_put_contents(__DIR__ . '/clients_keys/' . $pemFile, $generated['pem']);
                $keys[$label] = ['kid' => $kid, 'pem_file' => $pemFile, 'bits' => $bits] + $extra;
                $jwks['keys'][] = $generated['jwk'];
            }
        } catch (Throwable $e) {
            $results[] = ['role' => $role, 'name' => $name, 'ok' => false, 'error' => $e->getMessage()];
            unset($state['clients'][$role]);
            continue;
        }

        $payload = [
            'client_name' => $name,
            'application_type' => 'private',
            'token_endpoint_auth_method' => 'client_secret_post',
            'client_secret' => '',
            'grant_types' => ['client_credentials'],
            'redirect_uris' => [$GLOBALS['ApiConfig']['REDIRECT_URI']],
            'post_logout_redirect_uris' => [$GLOBALS['ApiConfig']['LOGOUT_REDIRECT_URI']],
            'contacts' => ['jwt-lab@example.com'],
            'scope' => jwtLabTokenScope($main['scope']),
            'jwks' => $jwks,
        ];
        $response = labHttp('POST', (string) $GLOBALS['ApiConfig']['REGISTER_CLIENT_ENDPOINT'], [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], (string) json_encode($payload, JSON_UNESCAPED_SLASHES));
        $json = is_array($response['json']) ? $response['json'] : [];
        $ok = $response['status'] >= 200 && $response['status'] < 300 && !empty($json['client_id']);
        $result = [
            'role' => $role,
            'name' => $name,
            'ok' => $ok,
            'status' => $response['status'],
            'error' => $ok ? null : labErrorText($response),
            'keys' => array_map(static fn(array $k): string => $k['kid'], $keys),
            'enabled' => null,
        ];
        if (!$ok) {
            unset($state['clients'][$role]);
            $results[] = $result;
            continue;
        }
        if ($remote) {
            $result['note'] = 'Remote site: enable this client on that server (Admin > System > API Clients).';
        } else {
            sqlStatementNoLog('UPDATE oauth_clients SET is_enabled = 1 WHERE client_id = ?', [(string) $json['client_id']]);
            $result['enabled'] = true;
            $result['note'] = 'Enabled in this Explorer install\'s database. If the site\'s server uses a different database, '
                . 'enable it there (Admin > System > API Clients); otherwise every key-set check reports inconclusive.';
        }
        $state['clients'][$role] = [
            'client_id' => (string) $json['client_id'],
            'name' => $name,
            'scope' => (string) $payload['scope'],
            'keys' => $keys,
        ];
        $results[] = $result;
    }
    jwtLabSaveState($state);
    return $results;
}

/** @param array<string, array<string, mixed>> $keys */
function jwtLabKeysOnDisk(array $keys): bool
{
    if ($keys === []) {
        return false;
    }
    foreach ($keys as $key) {
        if (!is_file(__DIR__ . '/clients_keys/' . basename((string) ($key['pem_file'] ?? '')))) {
            return false;
        }
    }
    return true;
}

/** @return list<string> names of the clients removed */
function jwtLabDeleteClients(): array
{
    $state = jwtLabState();
    $removed = [];
    foreach (jwtLabKeySetClients() as $role => $definition) {
        $name = jwtLabClientName($definition['label']);
        if (!labIsRemote()) {
            sqlStatementNoLog('DELETE FROM oauth_clients WHERE client_name = ?', [$name]);
        }
        foreach ((array) ($state['clients'][$role]['keys'] ?? []) as $key) {
            $path = __DIR__ . '/clients_keys/' . basename((string) ($key['pem_file'] ?? ''));
            if (is_file($path)) {
                @unlink($path);
            }
        }
        if (isset($state['clients'][$role])) {
            $removed[] = $name;
        }
    }
    @unlink(jwtLabStateFile());
    return $removed;
}

/** @return array{client_id: string, scope: string, pem: callable(string): string, kid: callable(string): string}|null */
function jwtLabKeySetClient(string $role): ?array
{
    $client = jwtLabState()['clients'][$role] ?? null;
    if (!is_array($client) || empty($client['client_id'])) {
        return null;
    }
    $keys = (array) $client['keys'];
    return [
        'client_id' => (string) $client['client_id'],
        'scope' => (string) $client['scope'],
        'pem' => static fn(string $label): string => (string) file_get_contents(__DIR__ . '/clients_keys/' . basename((string) $keys[$label]['pem_file'])),
        'kid' => static fn(string $label): string => (string) $keys[$label]['kid'],
    ];
}

// ------------------------------------------------------------------ checks

/**
 * One token-endpoint call with a client assertion.
 *
 * @param array<string, string> $override form fields to replace or add (null value = drop)
 * @return array{accepted: bool, status: int, error: ?string, ms: int, access_token: ?string}
 */
function jwtLabTokenCall(string $clientId, string $assertion, string $scope, array $override = []): array
{
    $fields = [
        'grant_type' => 'client_credentials',
        'client_id' => $clientId,
        'scope' => $scope,
        'client_assertion_type' => JWT_LAB_ASSERTION_TYPE,
        'client_assertion' => $assertion,
    ];
    foreach ($override as $name => $value) {
        if ($value === null) {
            unset($fields[$name]);
        } else {
            $fields[$name] = $value;
        }
    }
    $response = labPostForm((string) $GLOBALS['ApiConfig']['TOKEN_ENDPOINT'], $fields);
    $json = is_array($response['json']) ? $response['json'] : [];
    $accepted = $response['status'] === 200 && !empty($json['access_token']);
    return [
        'accepted' => $accepted,
        'status' => $response['status'],
        'error' => $accepted ? null : labErrorText($response),
        'ms' => $response['ms'],
        'access_token' => $accepted ? (string) $json['access_token'] : null,
    ];
}

/**
 * Scores a call: `accept` / `reject` checks pass or fail; `info` checks only report.
 *
 * @param array{accepted: bool, status: int, error: ?string, ms: int, access_token: ?string} $call
 * @param array<string, mixed> $check
 * @return array<string, mixed>
 */
function jwtLabResult(array $check, array $call, ?string $assertion): array
{
    $expect = (string) $check['expect'];
    $pass = match ($expect) {
        'accept' => $call['accepted'],
        'reject' => !$call['accepted'],
        default => null,
    };
    $decoded = $assertion !== null ? jwtLabDecode($assertion) : null;
    return [
        'group' => $check['group'],
        'name' => $check['name'],
        'why' => $check['why'],
        'expect' => $expect,
        'pass' => $pass,
        'accepted' => $call['accepted'],
        'status' => $call['status'],
        'error' => $call['error'],
        'ms' => $call['ms'],
        'header' => $decoded['header'] ?? null,
        'claims' => $decoded['claims'] ?? null,
    ];
}

/**
 * The assertion checks against the Explorer's own JWT client (single-key JWKS).
 *
 * @return list<array<string, mixed>>
 */
function jwtLabAssertionChecks(): array
{
    $c = jwtLabMainClient();
    $id = $c['client_id'];
    $pem = $c['pem'];
    $kid = $c['kid'];
    $scope = jwtLabTokenScope($c['scope']);
    $rs384 = ['alg' => 'RS384', 'typ' => 'JWT', 'kid' => $kid];
    $results = [];

    $checks = [
        ['g' => 'Baseline', 'n' => 'valid assertion with kid', 'e' => 'accept',
            'w' => 'RS384, kid names the registered key, every claim right.',
            'h' => $rs384, 'c' => []],
        ['g' => 'kid', 'n' => 'no kid, JWKS has one key', 'e' => 'accept',
            'w' => 'Transition rule (#15734): accepted while the JWKS holds exactly one usable key; the server logs a warning naming the client. #15799 makes kid mandatory later.',
            'h' => ['alg' => 'RS384', 'typ' => 'JWT'], 'c' => []],
        ['g' => 'kid', 'n' => 'kid not in the client JWKS', 'e' => 'reject',
            'w' => 'An unknown kid must not fall back to another key.',
            'h' => ['kid' => 'no-such-kid-' . bin2hex(random_bytes(3))] + $rs384, 'c' => []],
        ['g' => 'kid', 'n' => 'empty kid', 'e' => 'reject',
            'w' => 'An empty kid names no key.',
            'h' => ['kid' => ''] + $rs384, 'c' => []],
        ['g' => 'Signature', 'n' => 'registered kid, signed by an unregistered key', 'e' => 'reject',
            'w' => 'The signature has to verify against the key kid names.',
            'h' => $rs384, 'c' => [], 'pem' => 'fresh'],
        ['g' => 'Signature', 'n' => 'payload changed after signing', 'e' => 'reject',
            'w' => 'A tampered token must fail signature verification.',
            'h' => $rs384, 'c' => [], 'tamper' => true],
        ['g' => 'Algorithm', 'n' => 'alg RS256 (signed RS256)', 'e' => 'reject',
            'w' => 'Only RS384 is accepted for client assertions; no downgrade.',
            'h' => ['alg' => 'RS256'] + $rs384, 'c' => [], 'signWith' => 'RS256'],
        ['g' => 'Algorithm', 'n' => 'alg RS512 (signed RS512)', 'e' => 'reject',
            'w' => 'Only RS384 is accepted for client assertions.',
            'h' => ['alg' => 'RS512'] + $rs384, 'c' => [], 'signWith' => 'RS512'],
        ['g' => 'Algorithm', 'n' => 'alg none, no signature', 'e' => 'reject',
            'w' => 'Unsigned tokens are never client authentication.',
            'h' => ['alg' => 'none'] + $rs384, 'c' => [], 'signWith' => null],
        ['g' => 'Algorithm', 'n' => 'header says RS384, signed RS256', 'e' => 'reject',
            'w' => 'The signature algorithm must match the header.',
            'h' => $rs384, 'c' => [], 'signWith' => 'RS256'],
        ['g' => 'Claims', 'n' => 'iss is not the client', 'e' => 'reject',
            'w' => 'RFC 7523: iss and sub are the client_id.',
            'h' => $rs384, 'c' => ['iss' => 'someone-else']],
        ['g' => 'Claims', 'n' => 'sub is not the client', 'e' => 'reject',
            'w' => 'OpenEMR finds the client by sub; a sub for no client must fail.',
            'h' => $rs384, 'c' => ['sub' => 'someone-else']],
        ['g' => 'Claims', 'n' => 'aud is the FHIR base, not the token URL', 'e' => 'reject',
            'w' => 'aud must be the token endpoint.',
            'h' => $rs384, 'c' => ['aud' => (string) $GLOBALS['ApiConfig']['FHIR_SERVER_URL']]],
        ['g' => 'Claims', 'n' => 'aud as an array holding the token URL', 'e' => 'info',
            'w' => 'RFC 7519 allows an aud array; servers differ on accepting it.',
            'h' => $rs384, 'c' => ['aud' => [(string) $GLOBALS['ApiConfig']['TOKEN_ENDPOINT']]]],
        ['g' => 'Claims', 'n' => 'no jti', 'e' => 'reject',
            'w' => 'jti is required for replay protection.',
            'h' => $rs384, 'c' => ['jti' => null]],
        ['g' => 'Time', 'n' => 'no exp', 'e' => 'reject',
            'w' => 'exp is required (#15761).',
            'h' => $rs384, 'c' => ['exp' => null]],
        ['g' => 'Time', 'n' => 'expired 5 minutes ago', 'e' => 'reject',
            'w' => 'Past exp, beyond the 1-minute drift allowance.',
            'h' => $rs384, 'c' => ['iat' => -600, 'exp' => -300], 'relative' => true],
        ['g' => 'Time', 'n' => 'expired 30 seconds ago', 'e' => 'reject',
            'w' => 'Inside the drift window, but the server checks exp again with no leeway.',
            'h' => $rs384, 'c' => ['iat' => -200, 'exp' => -30], 'relative' => true],
        ['g' => 'Time', 'n' => 'nbf 10 minutes ahead', 'e' => 'reject',
            'w' => 'Not valid yet.',
            'h' => $rs384, 'c' => ['nbf' => 600], 'relative' => true],
        ['g' => 'Time', 'n' => 'iat 10 minutes ahead', 'e' => 'reject',
            'w' => 'Issued in the future beyond the drift allowance.',
            'h' => $rs384, 'c' => ['iat' => 600, 'exp' => 900], 'relative' => true],
        ['g' => 'Time', 'n' => 'iat 30 seconds ahead (clock skew)', 'e' => 'accept',
            'w' => 'Within the 1-minute drift allowance.',
            'h' => $rs384, 'c' => ['iat' => 30, 'exp' => 300], 'relative' => true],
        ['g' => 'Time', 'n' => 'iat 10 minutes old', 'e' => 'reject',
            'w' => 'OpenEMR refuses an iat more than 5 minutes old.',
            'h' => $rs384, 'c' => ['iat' => -600, 'exp' => 240], 'relative' => true],
        ['g' => 'Time', 'n' => 'exp 25 hours ahead', 'e' => 'reject',
            'w' => 'OpenEMR caps exp at 24 hours.',
            'h' => $rs384, 'c' => ['exp' => 25 * 3600], 'relative' => true],
        ['g' => 'Time', 'n' => 'exp 1 hour ahead', 'e' => 'info',
            'w' => 'SMART asks for exp no more than 5 minutes out; OpenEMR allows up to 24 hours.',
            'h' => $rs384, 'c' => ['exp' => 3600], 'relative' => true],
        ['g' => 'Request', 'n' => 'wrong client_assertion_type', 'e' => 'reject',
            'w' => 'Only the jwt-bearer type authenticates.',
            'h' => $rs384, 'c' => [], 'form' => ['client_assertion_type' => 'urn:example:not-jwt-bearer']],
        ['g' => 'Request', 'n' => 'client_id field names another client', 'e' => 'reject',
            'w' => 'The form client_id and the assertion must agree.',
            'h' => $rs384, 'c' => [], 'form' => ['client_id' => 'not-the-asserting-client']],
        ['g' => 'Request', 'n' => 'client_id field omitted', 'e' => 'info',
            'w' => 'RFC 7523 makes client_id optional when the assertion identifies the client.',
            'h' => $rs384, 'c' => [], 'form' => ['client_id' => null]],
    ];

    foreach ($checks as $check) {
        $now = time();
        $claims = jwtLabClaims($id, $now);
        foreach ($check['c'] as $name => $value) {
            if ($value === null) {
                unset($claims[$name]);
            } elseif (!empty($check['relative']) && is_int($value)) {
                $claims[$name] = $now + $value;
            } else {
                $claims[$name] = $value;
            }
        }
        try {
            $signPem = ($check['pem'] ?? null) === 'fresh' ? jwtLabNewKey(2048, 'unused')['pem'] : $pem;
            $signWith = array_key_exists('signWith', $check) ? $check['signWith'] : 'RS384';
            $assertion = jwtLabSign($check['h'], $claims, $signPem, $signWith);
            if (!empty($check['tamper'])) {
                [$h, , $s] = explode('.', $assertion);
                $assertion = $h . '.' . jwtLabB64((string) json_encode(['sub' => $id, 'scope' => 'system/*.*'] + $claims, JSON_UNESCAPED_SLASHES)) . '.' . $s;
            }
            $call = jwtLabTokenCall($id, $assertion, $scope, $check['form'] ?? []);
        } catch (Throwable $e) {
            $call = ['accepted' => false, 'status' => 0, 'error' => 'client error: ' . $e->getMessage(), 'ms' => 0, 'access_token' => null];
            $assertion = null;
        }
        $results[] = jwtLabResult(['group' => $check['g'], 'name' => $check['n'], 'why' => $check['w'], 'expect' => $check['e']], $call, $assertion);
    }

    // Replay: one assertion, presented twice.
    $assertion = jwtLabSign($rs384, jwtLabClaims($id, time()), $pem, 'RS384');
    $first = jwtLabTokenCall($id, $assertion, $scope);
    $second = jwtLabTokenCall($id, $assertion, $scope);
    $results[] = jwtLabResult(['group' => 'Replay', 'name' => 'first use of an assertion', 'why' => 'A fresh jti is accepted.', 'expect' => 'accept'], $first, $assertion);
    $results[] = jwtLabResult(['group' => 'Replay', 'name' => 'same assertion again (same jti)', 'why' => 'A jti is single-use, even before exp.', 'expect' => 'reject'], $second, $assertion);

    // The same jti in a new, otherwise valid assertion.
    $claims = jwtLabClaims($id, time());
    $claims['jti'] = jwtLabDecode($assertion)['claims']['jti'] ?? $claims['jti'];
    $reused = jwtLabSign($rs384, $claims, $pem, 'RS384');
    $results[] = jwtLabResult(
        ['group' => 'Replay', 'name' => 'new assertion reusing that jti', 'why' => 'Replay protection keys on client + jti, not the whole token.', 'expect' => 'reject'],
        jwtLabTokenCall($id, $reused, $scope),
        $reused
    );

    return jwtLabNeedsBaseline(array_merge($results, jwtLabIntrospectionChecks($c, $first['access_token'])), 'Baseline');
}

/**
 * When the known-good assertion is refused, every "should reject" line passes for the wrong
 * reason (a missing or disabled client refuses everything). Mark them inconclusive instead.
 *
 * @param list<array<string, mixed>> $results
 * @return list<array<string, mixed>>
 */
function jwtLabNeedsBaseline(array $results, string $baselineGroup): array
{
    $baseline = null;
    foreach ($results as $result) {
        if ($result['group'] === $baselineGroup && $result['expect'] === 'accept') {
            $baseline = $result;
            break;
        }
    }
    if ($baseline === null || $baseline['accepted']) {
        return $results;
    }
    foreach ($results as $i => $result) {
        if ($result['expect'] === 'reject' && $result['pass'] === true) {
            $results[$i]['pass'] = null;
            $results[$i]['why'] = 'Inconclusive: the valid assertion was refused too, so this rejection proves nothing. '
                . 'Is the client registered and enabled on that server? The server log names the reason (often "client was not enabled").';
        }
    }
    return $results;
}

/**
 * JWT client authentication at the introspection endpoint (the CWE-287 fail-closed gate).
 *
 * @param array{client_id: string, scope: string, kid: string, pem: string} $c
 * @return list<array<string, mixed>>
 */
function jwtLabIntrospectionChecks(array $c, ?string $accessToken): array
{
    if ($accessToken === null) {
        return [[
            'group' => 'Introspection', 'name' => 'skipped', 'why' => 'The baseline replay call got no access token to introspect.',
            'expect' => 'info', 'pass' => null, 'accepted' => false, 'status' => 0, 'error' => null, 'ms' => 0,
        ]];
    }
    $endpoint = (string) preg_replace('~/token$~', '/introspect', (string) $GLOBALS['ApiConfig']['TOKEN_ENDPOINT']);
    $valid = jwtLabSign(['alg' => 'RS384', 'typ' => 'JWT', 'kid' => $c['kid']], jwtLabClaims($c['client_id'], time()), $c['pem'], 'RS384');
    $cases = [
        ['valid client assertion', 'accept', 'Introspection authenticates the client with the same assertion rules.',
            ['client_assertion_type' => JWT_LAB_ASSERTION_TYPE, 'client_assertion' => $valid]],
        ['garbage assertion, wrong type', 'reject', 'Either field present means JWT auth was attempted; a bad shape must fail closed (CWE-287).',
            ['client_assertion_type' => 'urn:example:wrong', 'client_assertion' => 'not.a.jwt']],
        ['assertion with no type', 'reject', 'client_assertion alone must not fall through to unauthenticated introspection.',
            ['client_assertion' => 'not.a.jwt']],
        ['type with no assertion', 'reject', 'client_assertion_type alone must not fall through either.',
            ['client_assertion_type' => JWT_LAB_ASSERTION_TYPE]],
    ];
    $results = [];
    foreach ($cases as [$name, $expect, $why, $auth]) {
        $response = labPostForm($endpoint, ['client_id' => $c['client_id'], 'token' => $accessToken, 'token_type_hint' => 'access_token'] + $auth);
        $json = is_array($response['json']) ? $response['json'] : [];
        // "Accepted" here means the server answered as if the client were authenticated:
        // a 200 that reveals the token is active.
        $accepted = $response['status'] === 200 && ($json['active'] ?? false) === true;
        $call = [
            'accepted' => $accepted,
            'status' => $response['status'],
            'error' => $accepted ? null : ($response['status'] === 200 ? 'active: false' : labErrorText($response)),
            'ms' => $response['ms'],
            'access_token' => null,
        ];
        $results[] = jwtLabResult(['group' => 'Introspection', 'name' => $name, 'why' => $why, 'expect' => $expect], $call, null);
    }
    return $results;
}

/**
 * The key-set checks: rotation, kid-less with several keys, enc and mislabelled keys, short key.
 *
 * @return list<array<string, mixed>>
 */
function jwtLabKeySetChecks(): array
{
    $results = [];
    $rotation = jwtLabKeySetClient('rotation');
    $short = jwtLabKeySetClient('shortkey');
    if ($rotation === null && $short === null) {
        throw new RuntimeException('No key-set clients for this site yet. Use "Set up key-set clients" first.');
    }

    $run = static function (array $client, string $group, string $name, string $expect, string $why, array $header, string $signLabel, string $signWith = 'RS384') use (&$results): void {
        try {
            $assertion = jwtLabSign($header, jwtLabClaims($client['client_id'], time()), ($client['pem'])($signLabel), $signWith);
            $call = jwtLabTokenCall($client['client_id'], $assertion, jwtLabTokenScope($client['scope']));
        } catch (Throwable $e) {
            $assertion = null;
            $call = ['accepted' => false, 'status' => 0, 'error' => 'client error: ' . $e->getMessage(), 'ms' => 0, 'access_token' => null];
        }
        $results[] = jwtLabResult(['group' => $group, 'name' => $name, 'why' => $why, 'expect' => $expect], $call, $assertion);
    };

    if ($rotation !== null) {
        $kid = $rotation['kid'];
        $h = static fn(string $label): array => ['alg' => 'RS384', 'typ' => 'JWT', 'kid' => $kid($label)];
        $run($rotation, 'Rotation', 'kid names key 1, signed by key 1', 'accept', 'The first published key.', $h('k1'), 'k1');
        $run($rotation, 'Rotation', 'kid names key 2, signed by key 2', 'accept', 'Signing with any published key works, not just the first (the RsaSha384Signer bug #15857 fixes).', $h('k2'), 'k2');
        $run($rotation, 'Rotation', 'kid names key 1, signed by key 2', 'reject', 'The key kid names must be the one that verifies.', $h('k1'), 'k2');
        $run($rotation, 'Rotation', 'no kid, two usable keys', 'reject', 'With more than one usable key there is no way to know which signed.', ['alg' => 'RS384', 'typ' => 'JWT'], 'k1');
        $run($rotation, 'Key metadata', 'kid names a use=enc key', 'reject', 'An encryption key is skipped for verification.', $h('enc'), 'enc');
        $run($rotation, 'Key metadata', 'kid names an alg=RS256 key, signed RS384', 'reject', 'A key labelled for another alg does not verify RS384.', $h('rs256'), 'rs256');
        $run($rotation, 'Key metadata', 'kid names an alg=RS256 key, signed RS256', 'reject', 'RS256 is refused whatever the key says.', ['alg' => 'RS256'] + $h('rs256'), 'rs256', 'RS256');
    } else {
        $results[] = ['group' => 'Rotation', 'name' => 'rotation client missing', 'why' => 'Its registration failed or it was never set up.', 'expect' => 'info', 'pass' => null, 'accepted' => false, 'status' => 0, 'error' => null, 'ms' => 0];
    }

    if ($short !== null) {
        $run($short, 'Short key', '1024-bit key with kid', 'reject', 'RSA keys under 2048 bits are refused; the server log names the bit count.', ['alg' => 'RS384', 'typ' => 'JWT', 'kid' => ($short['kid'])('short')], 'short');
        $run($short, 'Short key', '1024-bit key without kid', 'reject', 'A short sole key does not qualify for the kid-less transition either.', ['alg' => 'RS384', 'typ' => 'JWT'], 'short');
    } else {
        $results[] = ['group' => 'Short key', 'name' => 'short-key client missing', 'why' => 'The server may refuse a 1024-bit JWKS at registration, which is also a pass.', 'expect' => 'info', 'pass' => null, 'accepted' => false, 'status' => 0, 'error' => null, 'ms' => 0];
    }
    // Both lab clients are registered and enabled together. If the rotation baseline is
    // refused (usually "client was not enabled" on the server), the short-key rejections
    // prove nothing either.
    return jwtLabNeedsBaseline($results, 'Rotation');
}

// ------------------------------------------------------------------ the server's tokens (OIDC)

/** @return array<string, mixed> */
function jwtLabDiscovery(): array
{
    $tokenUrl = (string) $GLOBALS['ApiConfig']['TOKEN_ENDPOINT'];
    $oauthBase = (string) preg_replace('~/token$~', '', $tokenUrl);
    $oidc = labHttp('GET', $oauthBase . '/.well-known/openid-configuration', ['Accept' => 'application/json']);
    $smart = labHttp('GET', rtrim((string) $GLOBALS['ApiConfig']['FHIR_SERVER_URL'], '/') . '/.well-known/smart-configuration', ['Accept' => 'application/json']);
    $oidcJson = is_array($oidc['json']) ? $oidc['json'] : [];
    $smartJson = is_array($smart['json']) ? $smart['json'] : [];
    $jwksUri = (string) ($oidcJson['jwks_uri'] ?? $smartJson['jwks_uri'] ?? ($oauthBase . '/jwk'));
    $jwks = labHttp('GET', $jwksUri, ['Accept' => 'application/json']);
    $keys = is_array($jwks['json']) && is_array($jwks['json']['keys'] ?? null) ? $jwks['json']['keys'] : [];
    return [
        'oidc_status' => $oidc['status'],
        'smart_status' => $smart['status'],
        'issuer' => $oidcJson['issuer'] ?? null,
        'smart_issuer' => $smartJson['issuer'] ?? null,
        'jwks_uri' => $jwksUri,
        'jwks_status' => $jwks['status'],
        'keys' => array_map(static fn(array $k): array => array_intersect_key($k, array_flip(['kty', 'kid', 'alg', 'use'])), array_filter($keys, 'is_array')),
        'raw_keys' => array_values(array_filter($keys, 'is_array')),
        'token_endpoint_auth_methods' => $smartJson['token_endpoint_auth_methods_supported'] ?? $oidcJson['token_endpoint_auth_methods_supported'] ?? null,
        'token_endpoint_auth_signing_algs' => $smartJson['token_endpoint_auth_signing_alg_values_supported'] ?? $oidcJson['token_endpoint_auth_signing_alg_values_supported'] ?? null,
        'id_token_signing_algs' => $oidcJson['id_token_signing_alg_values_supported'] ?? null,
        'introspection_endpoint' => $smartJson['introspection_endpoint'] ?? $oidcJson['introspection_endpoint'] ?? null,
    ];
}

/**
 * Verifies one of the server's JWTs against its published JWKS and checks the claims.
 *
 * @param array<string, mixed> $discovery
 * @param array<string, string> $clients the site's Explorer clients, type => client_id
 * @return array{kind: string, present: bool, header?: array<string, mixed>, claims?: array<string, mixed>, checks?: list<array{name: string, pass: ?bool, detail: string}>}
 */
function jwtLabVerifyServerToken(string $kind, ?string $jwt, array $discovery, array $clients): array
{
    if ($jwt === null || $jwt === '') {
        return ['kind' => $kind, 'present' => false];
    }
    $decoded = jwtLabDecode($jwt);
    if ($decoded === null) {
        return ['kind' => $kind, 'present' => true, 'checks' => [['name' => 'shape', 'pass' => false, 'detail' => 'not a three-part JWT']]];
    }
    $header = $decoded['header'];
    $claims = $decoded['claims'];
    $checks = [];
    $now = time();

    $alg = (string) ($header['alg'] ?? '');
    $checks[] = ['name' => 'alg', 'pass' => isset(JWT_LAB_ALGOS[$alg]), 'detail' => $alg === '' ? 'no alg' : $alg];
    $kid = isset($header['kid']) && is_string($header['kid']) ? $header['kid'] : null;
    $keys = (array) $discovery['raw_keys'];
    $candidates = $kid !== null ? array_values(array_filter($keys, static fn(array $k): bool => ($k['kid'] ?? null) === $kid)) : $keys;
    $checks[] = [
        'name' => 'kid',
        'pass' => $kid === null ? null : $candidates !== [],
        'detail' => $kid === null
            ? 'no kid header; tried each of the ' . count($keys) . ' published key(s)'
            : ($candidates !== [] ? "kid {$kid} is in the server JWKS" : "kid {$kid} is NOT in the server JWKS"),
    ];

    $verifiedBy = null;
    [$h64, $c64, $s64] = explode('.', $jwt);
    if (isset(JWT_LAB_ALGOS[$alg])) {
        foreach ($candidates as $key) {
            $pem = jwtLabJwkToPem($key);
            if ($pem !== null && openssl_verify($h64 . '.' . $c64, jwtLabB64Decode($s64), $pem, JWT_LAB_ALGOS[$alg]) === 1) {
                $verifiedBy = (string) ($key['kid'] ?? '(no kid)');
                break;
            }
        }
    }
    $checks[] = ['name' => 'signature', 'pass' => $verifiedBy !== null, 'detail' => $verifiedBy !== null ? "verifies with server key {$verifiedBy}" : 'does not verify with any published key'];

    $issuer = $kind === 'id_token' ? ($discovery['issuer'] ?? null) : null;
    if ($issuer !== null) {
        $checks[] = ['name' => 'iss', 'pass' => ($claims['iss'] ?? null) === $issuer, 'detail' => 'iss ' . json_encode($claims['iss'] ?? null) . ', discovery issuer ' . json_encode($issuer)];
    } else {
        $checks[] = ['name' => 'iss', 'pass' => null, 'detail' => 'iss ' . json_encode($claims['iss'] ?? null)];
    }
    $aud = $claims['aud'] ?? null;
    $audList = is_array($aud) ? $aud : ($aud === null ? [] : [$aud]);
    // The session's client_type follows the client picked in the UI, not the one that got
    // this token, so match aud against every Explorer client registered for the site.
    $matched = array_keys(array_filter($clients, static fn(string $id): bool => in_array($id, $audList, true)));
    $checks[] = [
        'name' => 'aud',
        'pass' => $clients === [] ? null : $matched !== [],
        'detail' => 'aud ' . json_encode($aud) . ($clients === []
            ? ' (no Explorer clients registered for this site to compare with)'
            : ($matched !== [] ? ', the site\'s ' . implode('/', $matched) . ' client' : ', not one of this site\'s Explorer clients (a token from another site or an older registration?)')),
    ];
    $exp = $claims['exp'] ?? null;
    $checks[] = ['name' => 'exp', 'pass' => is_numeric($exp) ? (int) $exp > $now : false, 'detail' => is_numeric($exp) ? 'expires in ' . ((int) $exp - $now) . 's' : 'no exp'];
    $iat = $claims['iat'] ?? null;
    $checks[] = ['name' => 'iat', 'pass' => is_numeric($iat) ? (int) $iat <= $now + 60 : null, 'detail' => is_numeric($iat) ? 'issued ' . ($now - (int) $iat) . 's ago' : 'no iat'];
    $checks[] = ['name' => 'sub', 'pass' => !empty($claims['sub']), 'detail' => 'sub ' . json_encode($claims['sub'] ?? null)];
    if ($kind === 'id_token') {
        $checks[] = ['name' => 'nonce', 'pass' => null, 'detail' => isset($claims['nonce']) ? 'nonce present' : 'no nonce (the Explorer sends none, so none is expected)'];
        $checks[] = ['name' => 'fhirUser', 'pass' => null, 'detail' => isset($claims['fhirUser']) ? (string) json_encode($claims['fhirUser']) : 'no fhirUser (requested only with the fhirUser scope)'];
    }

    return ['kind' => $kind, 'present' => true, 'header' => $header, 'claims' => $claims, 'checks' => $checks];
}

/**
 * The session's token response, checked: id_token and access token.
 *
 * @return array<string, mixed>
 */
function jwtLabServerTokens(): array
{
    $discovery = jwtLabDiscovery();
    $response = is_array($_SESSION['token_response'] ?? null) ? $_SESSION['token_response'] : [];
    $clients = [];
    foreach (['JWT', 'confidential', 'public', 'smart'] as $type) {
        $file = __DIR__ . '/clients_keys/client_' . labSite() . '_' . $type . '.json';
        $client = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($client) && !empty($client['client_id'])) {
            $clients[$type] = (string) $client['client_id'];
        }
    }
    return [
        'discovery' => array_diff_key($discovery, ['raw_keys' => true]),
        'clients' => $clients,
        'tokens' => [
            jwtLabVerifyServerToken('id_token', is_string($response['id_token'] ?? null) ? $response['id_token'] : null, $discovery, $clients),
            jwtLabVerifyServerToken('access_token', is_string($response['access_token'] ?? null) ? $response['access_token'] : null, $discovery, $clients),
        ],
    ];
}
