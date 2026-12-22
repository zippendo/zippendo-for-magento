<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\ServicePoint;

use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\Api\AnswerCache;
use Zippendo\Shipping\Model\Api\Client;
use Zippendo\Shipping\Model\Api\FailureContext;

/**
 * The service points Zippendo offers for one of its rates near a country and postcode, as many as the channel's own
 * setting lists, asked with the checkout token of the given store and kept in the checkout answer cache: the picker's
 * search and the check of the point chosen from it are one call, and a failure is remembered for a minute for that
 * search alone, so a failing finder is not asked on every click and never pauses the store's rates. Any failure,
 * whatever was thrown, is an `UnavailableException`, logged without the token.
 *
 * @phpstan-import-type Point from \Zippendo\Shipping\Model\ServicePointSelection
 */
class PointSearch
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
     * The points for this rate near the address, from the cache or from Zippendo.
     *
     * @param int|string|null $storeId
     * @param string $rateId
     * @param string $countryCode
     * @param string $postalCode
     * @return list<Point>
     * @throws UnavailableException
     */
    public function find(int|string|null $storeId, string $rateId, string $countryCode, string $postalCode): array
    {
        $destination = ['countryCode' => strtoupper(trim($countryCode)), 'postalCode' => trim($postalCode)];
        $payload = ['rateId' => $rateId, 'destination' => $destination];
        $cached = $this->cache->loadServicePoints($payload, $storeId);
        if ($cached === false) {
            throw new UnavailableException();
        }
        if ($cached !== null) {
            return $cached;
        }

        try {
            $points = $this->client->forStore($storeId)->servicePoints($rateId, $destination);
        } catch (\Throwable $error) {
            $this->cache->saveFailure($payload, $storeId);
            $this->logFailure($rateId, $error);
            throw new UnavailableException($error instanceof \Exception ? $error : null);
        }
        $this->cache->saveServicePoints($payload, $storeId, $points);
        return $points;
    }

    /**
     * Logs why the points were not available, with Zippendo's status and error code, never the token.
     *
     * @param string $rateId
     * @param \Throwable $error
     * @return void
     */
    private function logFailure(string $rateId, \Throwable $error): void
    {
        $this->logger->warning(
            'Zippendo service points were not available.',
            ['rateId' => $rateId] + $this->failureContext->of($error)
        );
    }
}
