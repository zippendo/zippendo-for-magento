<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\ServicePoint;

use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\Api\AnswerCache;
use Zippendo\Shipping\Model\Api\Client;
use Zippendo\Shipping\Model\Api\FailureContext;

/**
 * The picker's map and carrier pins for a store: the merchant's own Google Maps key, when they saved one in Zippendo,
 * and the pin of a rate's carrier, the first part of its rate id. Asked with the store's checkout token and kept in
 * the checkout answer cache for 10 minutes; a failure, or an answer Zippendo sent without some pins (`pinsComplete`
 * false, as right after it restarts), for 60 seconds. Fails open: any failure, whatever was thrown,
 * is logged without the token and answers no map and no pin, so the picker lists the points as before.
 */
class PickerConfig
{
    /**
     * Takes the API client, the checkout answer cache and the log.
     *
     * @param Client $client
     * @param AnswerCache $cache
     * @param FailureContext $failureContext
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Client $client,
        private readonly AnswerCache $cache,
        private readonly FailureContext $failureContext,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * The map and the carrier pin for one rate of the store; nulls when Zippendo has none or cannot be asked.
     *
     * @param int|string|null $storeId
     * @param string $rateId The bare rate id, `{carrierSlug}:{productId}:{ruleId}`.
     * @return array{map: array{googleMapsApiKey: string}|null, pin: string|null}
     */
    public function forRate(int|string|null $storeId, string $rateId): array
    {
        $picker = $this->load($storeId);
        $slug = strstr($rateId, ':', true);
        return [
            'map' => $picker['map'] ?? null,
            'pin' => $slug === false ? null : ($picker['pins'][$slug] ?? null),
        ];
    }

    /**
     * The store's map key and pins from the cache or from Zippendo; null when neither has them.
     *
     * @param int|string|null $storeId
     * @return array{map: array{googleMapsApiKey: string}|null, pins: array<string, string>, pinsComplete: bool}|null
     */
    private function load(int|string|null $storeId): ?array
    {
        $cached = $this->cache->loadPicker($storeId);
        if ($cached === false) {
            return null;
        }
        if ($cached !== null) {
            return $cached;
        }

        try {
            $picker = $this->client->forStore($storeId)->picker();
        } catch (\Throwable $error) {
            $this->cache->savePickerFailure($storeId);
            $this->logger->warning(
                'The Zippendo service point map and carrier logos were not available.',
                $this->failureContext->of($error)
            );
            return null;
        }
        $this->cache->savePicker($storeId, $picker);
        return $picker;
    }
}
