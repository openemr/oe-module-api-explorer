<?php

/**
 * jwt_lab_card.php — the JWT Lab panel for the API Explorer.
 *
 * Tests JWT client authentication (private_key_jwt / SMART Backend Services) by sending
 * deliberately right and wrong client assertions to the token and introspection endpoints, and
 * checks the server's own OIDC tokens (id_token, access token) against its published JWKS.
 * All traffic goes through jwt_lab.php.
 *
 * @package   OpenEMR API
 * @link      http://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

?>
<?php explorer_panel_open('jwtLab', 'JWT Lab', ['subtitle' => 'client assertions, key sets, OIDC tokens']); ?>

        <p class="small text-muted mb-2">
            Sends right and deliberately wrong <b>client assertions</b> (RFC 7523, SMART Backend Services) to the token
            endpoint with the site's <b>JWT</b> client: missing, unknown and empty <code>kid</code>, a key that doesn't
            match, <code>alg</code> RS256 / RS512 / none, wrong <code>iss</code> / <code>sub</code> / <code>aud</code>,
            stale and future times, a reused <code>jti</code>, and JWT client auth at the introspection endpoint. Each line
            says what the server should do and what it did. <b>ℹ</b> lines are reported, not scored.
        </p>
        <p class="small text-muted mb-2">
            <b>Key sets</b> registers two throwaway clients: <i>rotation</i> (two signing keys, a <code>use=enc</code> key
            and an <code>alg=RS256</code> key) and <i>short key</i> (one 1024-bit key), then signs with each. Local sites are
            enabled in this install's database; enable a remote site's clients in Admin &gt; System &gt; API Clients.
            <b>Server tokens</b> checks the id_token and access token in this session (sign in with an Authorization Code
            client first) against the server's JWKS. Expected results follow OpenEMR #15734 / #15857; an older server
            fails the <code>kid</code> and key-set checks it predates.
        </p>

        <div class="mb-2">
            <button type="button" id="jlStateBtn" class="btn btn-outline-primary btn-sm">Discovery &amp; clients</button>
            <button type="button" id="jlAssertBtn" class="btn btn-primary btn-sm">Run assertion checks</button>
            <button type="button" id="jlSetupBtn" class="btn btn-outline-secondary btn-sm"
                    title="Register this site's rotation and short-key clients; ones already set up are reused">Set up key-set clients</button>
            <button type="button" id="jlReplaceBtn" class="btn btn-outline-secondary btn-sm"
                    title="Register new rotation and short-key clients; new clients must be enabled on the server again">Replace key-set clients</button>
            <button type="button" id="jlKeysetBtn" class="btn btn-primary btn-sm">Run key-set checks</button>
            <button type="button" id="jlTokensBtn" class="btn btn-outline-dark btn-sm"
                    title="Verify the session's id_token and access token against the server's JWKS">Check server tokens</button>
            <button type="button" id="jlClearBtn" class="btn btn-outline-danger btn-sm">Delete key-set clients</button>
            <div class="custom-control custom-checkbox custom-control-inline small ml-2">
                <input type="checkbox" class="custom-control-input" id="jlShowJwt">
                <label class="custom-control-label" for="jlShowJwt">show each assertion's header and claims</label>
            </div>
            <span id="jlSpinner" class="ml-2 small text-muted" style="display:none;">working…</span>
        </div>

        <pre id="jlOut" class="explorer-log mt-2 mb-0" style="display:none;"></pre>
<?php explorer_panel_close(); ?>
<script>
(function () {
    const CSRF = <?= json_encode((string) ($_SESSION['smart_qr_csrf'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const out = document.getElementById('jlOut');
    const spin = document.getElementById('jlSpinner');
    const buttons = Array.from(document.querySelectorAll('#jwtLabPanel button.btn'));

    function log (msg, reset) {
        out.style.display = 'block';
        out.textContent = (reset ? '' : out.textContent + '\n') + msg;
        out.scrollTop = out.scrollHeight;
    }

    async function api (action, post, query) {
        spin.style.display = 'inline';
        buttons.forEach(b => { b.disabled = true; });
        try {
            const init = { credentials: 'same-origin' };
            if (post) {
                init.method = 'POST';
                init.headers = { 'Content-Type': 'application/json', 'X-Explorer-CSRF': CSRF };
                init.body = '{}';
            }
            const res = await fetch('jwt_lab.php?action=' + encodeURIComponent(action) + (query || ''), init);
            return await res.json().catch(() => ({ error: 'non-JSON response (HTTP ' + res.status + ')' }));
        } catch (e) {
            return { error: String(e) };
        } finally {
            spin.style.display = 'none';
            buttons.forEach(b => { b.disabled = false; });
        }
    }

    function short (value, max) {
        const s = typeof value === 'string' ? value : JSON.stringify(value);
        return s && s.length > max ? s.slice(0, max) + '…' : (s || '');
    }

    function printResults (results) {
        const showJwt = document.getElementById('jlShowJwt').checked;
        let group = null, passed = 0, failed = 0, info = 0;
        (results || []).forEach(r => {
            if (r.group !== group) {
                group = r.group;
                log('\n  ' + group);
            }
            const mark = r.pass === true ? '✓' : (r.pass === false ? '✗' : 'ℹ');
            if (r.pass === true) passed++; else if (r.pass === false) failed++; else info++;
            const expect = r.expect === 'info' ? 'report' : 'should ' + r.expect;
            const got = r.accepted ? 'accepted (HTTP ' + r.status + ')' : 'rejected (HTTP ' + r.status + (r.error ? ': ' + short(r.error, 160) : '') + ')';
            log('    ' + mark + ' ' + r.name + ' — ' + expect + ', ' + got);
            if (r.pass === false || r.expect === 'info') {
                log('        ' + r.why);
            }
            if (showJwt && r.header) {
                log('        header ' + JSON.stringify(r.header));
                log('        claims ' + JSON.stringify(r.claims));
            }
        });
        log('\n  ' + passed + ' passed, ' + failed + ' failed, ' + info + ' reported');
        if (failed) {
            log('  A ✗ means the server did something other than OpenEMR #15734 / #15857 specify. Check the server\'s PHP log for the reason it gave.');
        }
    }

    function printDiscovery (d) {
        if (!d) return;
        log('  OIDC discovery HTTP ' + d.oidc_status + ', SMART configuration HTTP ' + d.smart_status);
        log('  issuer (OIDC): ' + (d.issuer || '(none)') + '   issuer (SMART): ' + (d.smart_issuer || '(none)'));
        log('  jwks_uri: ' + d.jwks_uri + ' (HTTP ' + d.jwks_status + ', ' + (d.keys || []).length + ' key(s))');
        (d.keys || []).forEach(k => log('    • ' + [k.kty, k.alg, k.use, k.kid ? 'kid ' + k.kid : 'no kid'].filter(Boolean).join('  ')));
        log('  token_endpoint_auth_methods_supported: ' + short(d.token_endpoint_auth_methods || '(not published)', 200));
        log('  token_endpoint_auth_signing_alg_values_supported: ' + short(d.token_endpoint_auth_signing_algs || '(not published)', 200));
        log('  id_token_signing_alg_values_supported: ' + short(d.id_token_signing_algs || '(not published)', 200));
        log('  introspection_endpoint: ' + (d.introspection_endpoint || '(not published)'));
    }

    document.getElementById('jlStateBtn').addEventListener('click', async () => {
        const d = await api('state');
        log('Discovery and clients', true);
        if (d.error) { log('  ✗ ' + d.error); return; }
        log('  site: ' + d.site + (d.remote ? ' (remote)' : '') + '   token endpoint: ' + d.token_endpoint);
        if (d.main) {
            log('  JWT client: ' + d.main.client_id + '   kid ' + d.main.kid + '   token requests ask for ' + d.main.token_scope);
        } else {
            log('  ✗ ' + d.main_error);
        }
        const roles = Object.keys(d.keyset_clients || {});
        if (!roles.length) log('  key-set clients: none yet (Set up key-set clients)');
        roles.forEach(role => {
            const c = d.keyset_clients[role];
            log('  key-set client "' + c.name + '": ' + c.client_id);
            Object.keys(c.keys || {}).forEach(label => {
                const k = c.keys[label];
                log('    • ' + label + ': ' + k.bits + '-bit  ' + [k.alg, k.use].filter(Boolean).join(' ') + '  kid ' + k.kid);
            });
        });
        printDiscovery(d.discovery);
    });

    document.getElementById('jlAssertBtn').addEventListener('click', async () => {
        log('Assertion checks against the site\'s JWT client…', true);
        const d = await api('assert', true);
        if (d.error) { log('  ✗ ' + d.error); return; }
        printResults(d.results);
        log('  The no-kid line should leave a warning naming the client in the server\'s PHP log.');
    });

    async function setupClients (replace) {
        log((replace ? 'Replacing' : 'Setting up') + ' the key-set clients…', true);
        const d = await api('setup', true, replace ? '&replace=1' : '');
        if (d.error) { log('  ✗ ' + d.error); return; }
        (d.clients || []).forEach(c => {
            if (c.reused) {
                log('  ✓ ' + c.name + ' already set up (' + c.client_id + '), reused. Use Replace key-set clients for new ones.');
            } else if (c.ok) {
                log('  ✓ ' + c.name + ' registered (' + Object.keys(c.keys || {}).length + ' key(s))' + (c.enabled ? ', enabled' : ''));
                if (c.note) log('    ' + c.note);
            } else {
                log('  ✗ ' + c.name + ': ' + (c.status ? 'HTTP ' + c.status + ' ' : '') + (c.error || ''));
                if (c.role === 'shortkey') log('    A server that refuses a 1024-bit JWKS at registration is behaving well.');
            }
        });
    }

    document.getElementById('jlSetupBtn').addEventListener('click', () => setupClients(false));
    document.getElementById('jlReplaceBtn').addEventListener('click', () => setupClients(true));

    document.getElementById('jlKeysetBtn').addEventListener('click', async () => {
        log('Key-set checks…', true);
        const d = await api('keyset', true);
        if (d.error) { log('  ✗ ' + d.error); return; }
        printResults(d.results);
    });

    document.getElementById('jlTokensBtn').addEventListener('click', async () => {
        const d = await api('tokens');
        log('Server tokens in this session', true);
        if (d.error) { log('  ✗ ' + d.error); return; }
        printDiscovery(d.discovery);
        (d.tokens || []).forEach(t => {
            log('\n  ' + t.kind);
            if (!t.present) {
                log('    ℹ none in this session' + (t.kind === 'id_token' ? ' (sign in with an Authorization Code client and the openid scope)' : ''));
                return;
            }
            if (t.header) log('    header ' + JSON.stringify(t.header));
            (t.checks || []).forEach(c => {
                const mark = c.pass === true ? '✓' : (c.pass === false ? '✗' : 'ℹ');
                log('    ' + mark + ' ' + c.name + ': ' + c.detail);
            });
            if (document.getElementById('jlShowJwt').checked && t.claims) {
                log('    claims ' + JSON.stringify(t.claims));
            }
        });
        if (!Object.keys(d.clients || {}).length) log('\n  ℹ no Explorer clients registered for this site, so aud is reported, not checked.');
    });

    document.getElementById('jlClearBtn').addEventListener('click', async () => {
        const d = await api('clear', true);
        log('Delete key-set clients', true);
        if (d.error) { log('  ✗ ' + d.error); return; }
        log((d.removed || []).length ? '  ✓ removed: ' + d.removed.join(', ') : '  nothing to remove');
    });
})();
</script>
