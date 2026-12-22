<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\OrderUpdatedAt;

class OrderUpdatedAtTest extends TestCase
{
    /**
     * Writes `updated_at` = NOW() to the order's row and no other column.
     *
     * @return void
     * @test
     */
    #[Test]
    public function writesOnlyUpdatedAtOfThatOrder(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects($this->once())
            ->method('update')
            ->with(
                'sales_order',
                $this->callback(
                    static fn (array $bind): bool => array_keys($bind) === ['updated_at']
                        && $bind['updated_at'] instanceof Expression
                        && (string) $bind['updated_at'] === 'NOW()'
                ),
                ['entity_id = ?' => 42]
            )
            ->willReturn(1);

        (new OrderUpdatedAt($this->resource($connection)))->touch(42);
    }

    /**
     * A resource without a connection fails loudly, for the observer to log.
     *
     * @return void
     * @test
     */
    #[Test]
    public function failsWithoutAConnection(): void
    {
        $this->expectException(\RuntimeException::class);

        (new OrderUpdatedAt($this->resource(false)))->touch(42);
    }

    /**
     * The order resource over this connection, with the order table as its main table.
     *
     * @param AdapterInterface|false $connection
     * @return OrderResource
     */
    private function resource(AdapterInterface|false $connection): OrderResource
    {
        $resource = $this->createMock(OrderResource::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getMainTable')->willReturn('sales_order');
        return $resource;
    }
}
