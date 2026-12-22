<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Fake;

use Magento\Quote\Model\Quote;
use Zippendo\Shipping\Model\ServicePoint\SelectionStorage;
use Zippendo\Shipping\Model\ServicePointSelection;

/**
 * Records what would be written to the quote's column, instead of writing it, or throws `$failure` when set.
 */
class FakeSelectionStorage extends SelectionStorage
{
    /** @var list<array{quoteId: mixed, value: mixed}> */
    public array $writes = [];

    /**
     * Thrown by every write instead of recording it, when set.
     *
     * @var \Throwable|null
     */
    public ?\Throwable $failure = null;

    /**
     * Needs no quote resource: nothing is written.
     */
    public function __construct()
    {
    }

    /**
     * Records the quote's id and column value, or throws the failure the test set.
     *
     * @param Quote $quote
     * @return void
     * @throws \Throwable The failure the test set.
     */
    public function persist(Quote $quote): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->writes[] = [
            'quoteId' => $quote->getId(),
            'value' => $quote->getData(ServicePointSelection::QUOTE_COLUMN),
        ];
    }
}
