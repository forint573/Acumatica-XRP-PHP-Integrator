<?php

/**
 * Example: sign an outbound webhook (sender side) and verify it (receiver side).
 *   php examples/webhook-sign-and-verify.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Megzo\Acumatica\Webhook\HmacSigner;
use Megzo\Acumatica\Webhook\HmacVerifier;

$keyId  = 'acumatica-cron';
$secret = 'replace-with-a-strong-shared-secret';
$body   = json_encode(['items' => [['sku' => 'GIFT-001', 'price' => 47.50, 'qty' => 118]]]);

// --- Sender (your ERP / middleware) ---
$headers = (new HmacSigner($secret))->headers($keyId, $body);
echo "Headers to send:\n";
foreach ($headers as $name => $value) {
    echo "  {$name}: {$value}\n";
}

// --- Receiver (your shop endpoint) ---
$verifier = new HmacVerifier([$keyId => $secret], 'sha256', 300);
$ok = $verifier->verify(
    $headers['X-Megzo-Key'],
    $headers['X-Megzo-Timestamp'],
    $headers['X-Megzo-Signature'],
    $body,
);

echo "\nVerification: " . ($ok ? 'PASS ✅' : 'FAIL ❌') . "\n";
