<?php

declare(strict_types=1);

namespace Megzo\Acumatica\Contracts;

/**
 * The ERP operations an e-commerce integration depends on.
 *
 * AcumaticaClient is the reference implementation. Coding your integration
 * against this interface lets you swap the driver (a different ERP, or a mock in
 * tests) without touching the rest of your code.
 */
interface ErpConnector
{
    /** @return array{ok:bool,message:string,warning?:bool} */
    public function testConnection(): array;

    public function upsertStockItem(array $fields): array;

    public function createSalesOrder(array $fields): array;

    public function upsertCustomer(array $fields): array;

    /** Find an existing sales order by the external order number, or null. */
    public function findSalesOrder(string $customerOrderNbr): ?array;

    /** Stock items modified since the given time (unix ts / ISO-8601 / strtotime). */
    public function getStockItemsModifiedSince(string $since, array $expand = []): array;
}
