<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\ServicePoint;

use Magento\Quote\Model\Quote;
use Magento\Quote\Model\ResourceModel\Quote as QuoteResource;
use Zippendo\Shipping\Model\ServicePointSelection;

/**
 * Writes the quote's service-point column, and only that column. Saving the quote instead would collect its totals
 * (and so ask Zippendo for rates) for an address the checkout has not saved yet, and write back every other field the
 * request loaded, over whatever another request of the same buyer changed meanwhile.
 */
class SelectionStorage
{
    /**
     * Takes the quote resource, whose connection writes the one column.
     *
     * @param QuoteResource $quoteResource
     */
    public function __construct(
        private readonly QuoteResource $quoteResource
    ) {
    }

    /**
     * Writes the quote's service-point column to its row, and nothing else.
     *
     * @param Quote $quote
     * @return void
     * @throws \RuntimeException
     */
    public function persist(Quote $quote): void
    {
        $connection = $this->quoteResource->getConnection();
        if ($connection === false) {
            throw new \RuntimeException('The quote table has no connection.');
        }
        $connection->update(
            $this->quoteResource->getMainTable(),
            [ServicePointSelection::QUOTE_COLUMN => $quote->getData(ServicePointSelection::QUOTE_COLUMN)],
            ['entity_id = ?' => (int) $quote->getId()]
        );
    }
}
