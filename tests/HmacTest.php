<?php

declare(strict_types=1);

namespace Megzo\Acumatica\Tests;

use Megzo\Acumatica\Webhook\HmacSigner;
use Megzo\Acumatica\Webhook\HmacVerifier;
use PHPUnit\Framework\TestCase;

final class HmacTest extends TestCase
{
    private string $secret = 'S3cr3t';

    private function verifier(): HmacVerifier
    {
        return new HmacVerifier(['k' => $this->secret], 'sha256', 300);
    }

    public function testSignerAndVerifierRoundTrip(): void
    {
        $body    = '{"items":[{"sku":"GIFT-001"}]}';
        $headers = (new HmacSigner($this->secret))->headers('k', $body);

        $this->assertTrue($this->verifier()->verify(
            $headers['X-Megzo-Key'],
            $headers['X-Megzo-Timestamp'],
            $headers['X-Megzo-Signature'],
            $body,
        ));
    }

    public function testRejectsTamperedBody(): void
    {
        $headers = (new HmacSigner($this->secret))->headers('k', '{"a":1}');
        $this->assertFalse($this->verifier()->verify(
            $headers['X-Megzo-Key'],
            $headers['X-Megzo-Timestamp'],
            $headers['X-Megzo-Signature'],
            '{"a":2}', // tampered
        ));
    }

    public function testRejectsStaleTimestamp(): void
    {
        $signer = new HmacSigner($this->secret);
        $ts     = time() - 1000;
        $sig    = $signer->signature('{"a":1}', $ts);
        $this->assertFalse($this->verifier()->verify('k', (string) $ts, $sig, '{"a":1}'));
    }

    public function testRejectsUnknownKey(): void
    {
        $headers = (new HmacSigner($this->secret))->headers('k', '{"a":1}');
        $this->assertFalse($this->verifier()->verify('nope', $headers['X-Megzo-Timestamp'], $headers['X-Megzo-Signature'], '{"a":1}'));
    }
}
