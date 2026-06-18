<?php

declare(strict_types=1);

namespace Megzo\Acumatica\Webhook;

/**
 * Verifies HMAC-signed inbound webhook requests (ERP/middleware -> your shop).
 *
 * The caller signs each request with three headers:
 *   X-Megzo-Key       = key id
 *   X-Megzo-Timestamp = unix seconds
 *   X-Megzo-Signature = base64( hmac_sha256( timestamp + "." + rawBody, secret ) )
 *
 * This verifier checks the key is known, the timestamp is within the replay window,
 * and the signature matches — using a constant-time comparison.
 *
 * Supports multiple keys (rotation): pass a map of keyId => secret.
 *
 * @see HmacSigner for the sending side.
 */
final class HmacVerifier
{
    /**
     * @param array<string,string> $keys map of keyId => shared secret
     */
    public function __construct(
        private array $keys,
        private string $algo = 'sha256',
        private int $window = 300,
    ) {}

    public function verify(string $keyId, string $timestamp, string $signature, string $rawBody): bool
    {
        $secret = $this->keys[$keyId] ?? '';
        if ($secret === '' || $signature === '' || !ctype_digit($timestamp)) {
            return false;
        }

        if (abs(time() - (int) $timestamp) > $this->window) {
            return false; // stale or replayed
        }

        $expected = base64_encode(hash_hmac($this->algo, $timestamp . '.' . $rawBody, $secret, true));

        return hash_equals($expected, $signature);
    }
}
