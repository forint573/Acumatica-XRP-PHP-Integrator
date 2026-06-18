<?php

/**
 * Example: create a Sales Order in Acumatica from a shop order, idempotently.
 *   php examples/create-sales-order.php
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

$shopOrderNumber = 'WEB-10532';

try {
    // Idempotency: don't create a duplicate if it already exists.
    if ($existing = $acu->findSalesOrder($shopOrderNumber)) {
        echo "Already exists: " . ($existing['OrderNbr']['value'] ?? '?') . "\n";
        exit;
    }

    $order = $acu->createSalesOrder([
        'OrderType'        => 'SO',
        'CustomerID'       => 'WEBSHOP',
        'CustomerOrderNbr' => $shopOrderNumber,
        'Description'      => 'Webshop order ' . $shopOrderNumber,
        'Details'          => [
            ['InventoryID' => 'GIFT-001', 'OrderQty' => 2, 'UnitPrice' => 49.90],
        ],
    ]);

    echo "Created SalesOrder: " . ($order['OrderNbr']['value'] ?? '?') . "\n";
} catch (AcumaticaException $e) {
    fwrite(STDERR, "FAILED ({$e->statusCode}): {$e->getMessage()}\n{$e->responseBody}\n");
    exit(1);
}
