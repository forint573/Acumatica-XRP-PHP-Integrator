<?php

/**
 * Example: create/update a Stock Item in Acumatica.
 *   composer install && php examples/push-stock-item.php
 * Fill the config (or load it from your own .env).
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Megzo\Acumatica\AcumaticaClient;
use Megzo\Acumatica\Exceptions\AcumaticaException;

$acu = new AcumaticaClient([
    'base_url'      => getenv('ACUMATICA_BASE_URL') ?: 'https://your.acumatica.com',
    'endpoint_name' => getenv('ACUMATICA_ENDPOINT') ?: 'Default',
    'version'       => getenv('ACUMATICA_VERSION') ?: '24.200.001',
    'client_id'     => getenv('ACUMATICA_CLIENT_ID') ?: '',
    'client_secret' => getenv('ACUMATICA_CLIENT_SECRET') ?: '',
    'username'      => getenv('ACUMATICA_USERNAME') ?: '',
    'password'      => getenv('ACUMATICA_PASSWORD') ?: '',
]);

try {
    $result = $acu->upsertStockItem([
        'InventoryID' => 'GIFT-001',
        'Descr'       => 'Personalised mug',
        'ItemClass'   => 'STOCKITEM',
        'DefaultPrice' => 49.90,
        // Custom (Usr-) fields go in a 'custom' block:
        // 'custom' => ['ItemSettings' => ['UsrShopItem' => ['type' => 'CbBoolean', 'value' => true]]],
    ]);

    echo "OK — InventoryID: " . ($result['InventoryID']['value'] ?? '?') . "\n";
} catch (AcumaticaException $e) {
    fwrite(STDERR, "FAILED ({$e->statusCode}): {$e->getMessage()}\n{$e->responseBody}\n");
    exit(1);
}
