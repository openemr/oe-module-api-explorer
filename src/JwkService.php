<?php

namespace OpenEMR\Auth;

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha384;

class JwkService
{
    private $dir;
    private $privateKeyPath;
    private $publicKeyPath;
    private $jwksPath;
    private string $api_site;

    public function __construct(string $baseDir, $api_site = 'localhost')
    {
        $this->dir = rtrim($baseDir, '/\\');
        if (!is_dir($this->dir . '/clients_keys') && !mkdir($this->dir . '/clients_keys', 0700, true) && !is_dir($this->dir . '/clients_keys')) {
            throw new \RuntimeException('Unable to create clients_keys directory.');
        }
        $this->privateKeyPath = $this->dir . "/clients_keys/{$api_site}_private.pem";
        $this->publicKeyPath = $this->dir . "/clients_keys/{$api_site}_public.pem";
        $this->jwksPath = $this->dir . "/clients_keys/{$api_site}_jwks.json";
        $this->api_site = $api_site;
    }

    /**
     * @param bool $regen
     * @return void
     */
    public function ensureKeys(bool $regen = false): void
    {
        if (!file_exists($this->privateKeyPath) || !file_exists($this->publicKeyPath) || $regen) {
            $config = ["private_key_bits" => 2048, "private_key_type" => OPENSSL_KEYTYPE_RSA];
            $res = openssl_pkey_new($config);
            if (!$res) {
                throw new \RuntimeException("Failed to generate RSA key pair.");
            }
            if (!openssl_pkey_export($res, $privKey)) {
                throw new \RuntimeException('Failed to export RSA private key.');
            }
            file_put_contents($this->privateKeyPath, $privKey);
            $this->out("Private key generated and saved to {$this->privateKeyPath}");
            $pubDetails = openssl_pkey_get_details($res);
            if (!is_array($pubDetails) || empty($pubDetails['key'])) {
                throw new \RuntimeException('Failed to export RSA public key.');
            }
            file_put_contents($this->publicKeyPath, $pubDetails['key']);
            $this->out("Public key generated and saved to {$this->publicKeyPath}");
        } else {
            $this->out("Using existing keys: {$this->privateKeyPath} and {$this->publicKeyPath}");
        }

        if (!file_exists($this->jwksPath) || $regen) {
            $details = openssl_pkey_get_details(openssl_pkey_get_public(file_get_contents($this->publicKeyPath)));
            $n = rtrim(strtr(base64_encode($details['rsa']['n']), '+/', '-_'), '=');
            $e = rtrim(strtr(base64_encode($details['rsa']['e']), '+/', '-_'), '=');
            $kid = substr(sha1($n . $e), 0, 32);

            $jwks = ['keys' => [[
                'kty' => 'RSA',
                'use' => 'sig',
                'kid' => $kid,
                'alg' => 'RS384',
                'n' => $n,
                'e' => $e
            ]]];
            file_put_contents($this->jwksPath, json_encode($jwks, JSON_PRETTY_PRINT));
            $this->out("JWKS generated and saved to {$this->jwksPath}");
        }
    }

    /**
     * @return array
     */
    public function loadJwks(): array
    {
        if (!file_exists($this->jwksPath)) {
            throw new \RuntimeException("JWKS file not found at {$this->jwksPath}");
        }
        $decoded = json_decode((string)file_get_contents($this->jwksPath), true, 512, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Build a signed RS384 client assertion (RFC 7523) for this site's key pair.
     *
     * The JWT header carries the registered key's `kid`, which OpenEMR uses to
     * pick the verifying key from the client's JWKS. Uses only lcobucci/jwt
     * calls that exist in both 4.x and 5.x.
     */
    public function createClientAssertion(string $clientId, string $audience): string
    {
        $config = Configuration::forAsymmetricSigner(
            new Sha384(),
            InMemory::file($this->privateKeyPath),
            InMemory::file($this->publicKeyPath),
        );
        $now = new \DateTimeImmutable();
        return $config->builder()
            ->issuedBy($clientId)
            ->relatedTo($clientId)
            ->permittedFor($audience)
            ->identifiedBy(bin2hex(random_bytes(16)))
            ->issuedAt($now)
            ->expiresAt($now->modify('+5 minutes'))
            ->withHeader('kid', $this->keyId())
            ->getToken($config->signer(), $config->signingKey())
            ->toString();
    }

    private function keyId(): string
    {
        $kid = $this->loadJwks()['keys'][0]['kid'] ?? null;
        if (!is_string($kid) || $kid === '') {
            throw new \RuntimeException("JWKS at {$this->jwksPath} has no kid; run Register Clients again.");
        }
        return $kid;
    }

    /**
     * @param string $msg
     * @return void
     */
    public function out(string $msg): void
    {
        if (php_sapi_name() === 'cli') {
            echo $msg . "\n";
        } else {
            $msg = "→ [$this->api_site]" . $msg;
            echo nl2br(text($msg)) . "<br/>";
        }
        @ob_flush();
        @flush();
    }
}
