<?php

declare(strict_types=1);

namespace Megzo\Acumatica\Tests;

use Megzo\Acumatica\AcumaticaClient;
use PHPUnit\Framework\TestCase;

final class PayloadWrapTest extends TestCase
{
    private function client(): AcumaticaClient
    {
        return new AcumaticaClient([
            'base_url' => 'http://x', 'endpoint_name' => 'Default', 'version' => '1',
            'client_id' => 'a', 'client_secret' => 'b', 'username' => 'u', 'password' => 'p',
        ]);
    }

    public function testWrapsScalars(): void
    {
        $w = $this->client()->autoWrap(['InventoryID' => 'SKU1']);
        $this->assertSame(['value' => 'SKU1'], $w['InventoryID']);
    }

    public function testWrapsDetailLists(): void
    {
        $w = $this->client()->autoWrap(['Details' => [['OrderQty' => 2]]]);
        $this->assertSame(['value' => 2], $w['Details'][0]['OrderQty']);
    }

    public function testCustomBlockIsPassedThroughUntouched(): void
    {
        $w = $this->client()->autoWrap(['custom' => ['V' => ['F' => ['type' => 'CbBoolean', 'value' => true]]]]);
        $this->assertTrue($w['custom']['V']['F']['value']);
    }

    public function testUnwrapReversesWrap(): void
    {
        $w    = $this->client()->autoWrap(['InventoryID' => 'SKU1', 'Details' => [['OrderQty' => 2]]]);
        $flat = AcumaticaClient::unwrap($w);
        $this->assertSame('SKU1', $flat['InventoryID']);
        $this->assertSame(2, $flat['Details'][0]['OrderQty']);
    }
}
