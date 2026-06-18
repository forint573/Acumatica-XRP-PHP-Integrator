<?php

declare(strict_types=1);

namespace Megzo\Acumatica\Webhook;

/**
 * Signs outbound webhook requests (your ERP/middleware -> a shop endpoint).
 * The complement of {@see HmacVerifier}: same algorithm, opposite direction.
 *
 * @example
 *   $signer = new HmacSigner($secret);
 *   $headers = $signer->headers('my-key-id', $jsonBody);
 *   // -> ['X-Megzo-Key' => ..., 'X-Megzo-Timestamp' => ..., 'X-Megzo-Signature' => ...]
 */
final class HmacSigner
{
    public function __construct(
        private string $secret,
        private string $algo = 'sha256',
    ) {}

    /** Raw signature for a body + timestamp. */
    public function signature(string $rawBody, int $timestamp): string
    {
        return base64_encode(hash_hmac($this->algo, $timestamp . '.' . $rawBody, $this->secret, true));
    }

    /**
     * The three signed headers, ready to attach to an HTTP request.
     *
     * @return array{X-Megzo-Key:string, X-Megzo-Timestamp:string, X-Megzo-Signature:string}
     */
    public function headers(string $keyId, string $rawBody, ?int $timestamp = null): array
    {
        $ts = $timestamp ?? time();

        return [
            'X-Megzo-Key'       => $keyId,
            'X-Megzo-Timestamp' => (string) $ts,
            'X-Megzo-Signature' => $this->signature($rawBody, $ts),
        ];
    }
}
