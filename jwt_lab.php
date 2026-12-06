<?php

/**
 * jwt_lab.php — JSON endpoint behind the JWT Lab panel.
 *
 * Actions (?action=):
 *   state    GET   the selected site's JWT client, the key-set clients, and the server's discovery
 *   assert   POST  the assertion checks against the Explorer's JWT client (kid, alg, claims,
 *                  time, replay, introspection client auth)
 *   setup    POST  register the rotation and short-key clients for the key-set checks, reusing
 *                  ones already set up for the site (&replace=1 registers new ones)
 *   keyset   POST  the key-set checks (rotation, kid-less with two keys, enc / mislabelled keys,
 *                  short key)
 *   tokens   GET   verify the session's id_token and access token against the server's JWKS
 *   clear    POST  delete the key-set clients and their keys
 *
 * @package   OpenEMR API
 * @link      http://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

// A notice emitted while bootstrapping would land ahead of the JSON and break the panel's parse.
ob_start();
session_start();
$ignoreAuth = true;
$sessionAllowWrite = true;
require_once '../../interface/globals.php';
require_once 'config.php';
require_once __DIR__ . '/jwt_lab_lib.php';

/** @param array<string, mixed> $payload */
function jwtLabJson(int $status, array $payload): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

$action = (string) ($_GET['action'] ?? 'state');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$postActions = ['assert', 'setup', 'keyset', 'clear'];

// Everything that registers clients or spends assertions is POST and carries the Explorer's
// per-session CSRF token, so a page on another origin cannot drive it through this browser.
if (in_array($action, $postActions, true)) {
    if ($method !== 'POST') {
        jwtLabJson(405, ['error' => "{$action} is POST only."]);
    }
    $csrf = $_SERVER['HTTP_X_EXPLORER_CSRF'] ?? '';
    if (!is_string($csrf) || empty($_SESSION['smart_qr_csrf']) || !hash_equals((string) $_SESSION['smart_qr_csrf'], $csrf)) {
        jwtLabJson(403, ['error' => 'Missing or invalid CSRF token. Reload the Explorer.']);
    }
}

try {
    switch ($action) {
        case 'state':
            $main = null;
            $mainError = null;
            try {
                $c = jwtLabMainClient();
                $main = ['client_id' => $c['client_id'], 'kid' => $c['kid'], 'token_scope' => jwtLabTokenScope($c['scope'])];
            } catch (Throwable $e) {
                $mainError = $e->getMessage();
            }
            $clients = [];
            foreach ((array) (jwtLabState()['clients'] ?? []) as $role => $client) {
                $clients[$role] = [
                    'client_id' => $client['client_id'] ?? null,
                    'name' => $client['name'] ?? null,
                    'keys' => array_map(static fn(array $k): array => array_intersect_key($k, array_flip(['kid', 'bits', 'use', 'alg'])), (array) ($client['keys'] ?? [])),
                ];
            }
            $discovery = jwtLabDiscovery();
            unset($discovery['raw_keys']);
            jwtLabJson(200, [
                'site' => labSite(),
                'remote' => labIsRemote(),
                'token_endpoint' => (string) $GLOBALS['ApiConfig']['TOKEN_ENDPOINT'],
                'main' => $main,
                'main_error' => $mainError,
                'keyset_clients' => $clients,
                'discovery' => $discovery,
            ]);

        case 'assert':
            jwtLabJson(200, ['site' => labSite(), 'results' => jwtLabAssertionChecks()]);

        case 'setup':
            jwtLabJson(200, ['site' => labSite(), 'remote' => labIsRemote(), 'clients' => jwtLabSetup(($_GET['replace'] ?? '') === '1')]);

        case 'keyset':
            jwtLabJson(200, ['site' => labSite(), 'results' => jwtLabKeySetChecks()]);

        case 'tokens':
            jwtLabJson(200, ['site' => labSite()] + jwtLabServerTokens());

        case 'clear':
            jwtLabJson(200, ['site' => labSite(), 'removed' => jwtLabDeleteClients()]);

        default:
            jwtLabJson(400, ['error' => "Unknown action {$action}."]);
    }
} catch (Throwable $e) {
    jwtLabJson(500, ['error' => $e->getMessage()]);
}
