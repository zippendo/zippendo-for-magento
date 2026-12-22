<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model;

use Magento\Framework\DB\Sql\Expression;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

/**
 * Moves an order's `updated_at` to now, and writes nothing else. Zippendo's pull selects orders by `updated_at`, and
 * Magento saves only the address row when an existing order's address is edited, so without this the edit is never
 * pulled. One column through the order resource's connection, as SelectionStorage writes the quote: saving the order
 * would run its totals, grid and email handling and write back every field the request loaded.
 */
class OrderUpdatedAt
{
    /**
     * Takes the order resource, whose connection writes the one column.
     *
     * @param OrderResource $orderResource
     */
    public function __construct(
        private readonly OrderResource $orderResource
    ) {
    }

    /**
     * Sets the order's `updated_at` to the database's now; an order that does not exist is left alone.
     *
     * @param int $orderId
     * @return void
     * @throws \RuntimeException
     */
    public function touch(int $orderId): void
    {
        $connection = $this->orderResource->getConnection();
        if ($connection === false) {
            throw new \RuntimeException('The order table has no connection.');
        }
        // NOW(), not a PHP time: `updated_at` is a TIMESTAMP, which MySQL converts from the session's time zone.
        $connection->update(
            $this->orderResource->getMainTable(),
            ['updated_at' => new Expression('NOW()')],
            ['entity_id = ?' => $orderId]
        );
    }
}
