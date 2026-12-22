<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\Api\Client;

/**
 * Tells Zippendo an order changed, over the order's own store connection, for the stores that have a checkout token
 * (whether or not Zippendo's rates are on: the channel imports every order of the store). Collapses the saves of one
 * checkout: an order notified in the last 2 seconds is not notified again. The cost: a second save inside the window
 * whose change the first pull already missed waits for Zippendo's regular pull (15 minutes); Zippendo merges the
 * notifications of a channel into one delayed sync anyway, so the window only spares the store HTTP calls. The window
 * lives in this process and expires, so a queue consumer or a cron run still reports a later change of the same order.
 *
 * A failed notification pauses the notifications of that store connection (its checkout token, hashed, and API
 * address) for 60 seconds, shared between PHP processes through Magento's cache: the call is synchronous in the
 * buyer's place-order request and in admin mass actions (a 2 second worst case each), so during an outage one request
 * a minute pays for it and Zippendo's regular pull covers the rest. A token pasted after a refusal is a new connection
 * and is used at once. Fails open: a cache that cannot be read or written never stops a notification and never throws.
 */
class OrderNotifier
{
    private const WINDOW_SECONDS = 2.0;
    private const PAUSE_SECONDS = 60;
    private const PAUSE_KEY_PREFIX = 'zippendo_order_notify_paused_';

    /** @var array<int, float> When each order was last notified, by order id. */
    private array $notifiedAt = [];

    /**
     * Takes the API client, the saved token, the cache holding the pause, the clock and the log.
     *
     * @param Client $client
     * @param Config $config
     * @param CacheInterface $cache
     * @param Clock $clock
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly Client $client,
        private readonly Config $config,
        private readonly CacheInterface $cache,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Tells Zippendo the order changed, unless the store has no token, did so in 2 s, or is paused.
     *
     * @param int $orderId
     * @param int|string|null $storeId The order's store, whose token and connection are used.
     * @return void
     */
    public function notify(int $orderId, int|string|null $storeId): void
    {
        if ($this->config->getCheckoutToken(ScopeInterface::SCOPE_STORE, $storeId) === '') {
            return;
        }
        $now = $this->clock->now();
        if ($this->recentlyNotified($orderId, $now) || $this->isPaused($storeId)) {
            return;
        }
        $this->notifiedAt[$orderId] = $now;
        if (!$this->client->forStore($storeId)->notifyOrderChanged($orderId)) {
            $this->pause($storeId);
        }
    }

    /**
     * Whether this process notified the order in the last 2 seconds; forgets older entries.
     *
     * @param int $orderId
     * @param float $now
     * @return bool
     */
    private function recentlyNotified(int $orderId, float $now): bool
    {
        $this->notifiedAt = array_filter(
            $this->notifiedAt,
            static fn (float $at): bool => $now - $at < self::WINDOW_SECONDS
        );
        return isset($this->notifiedAt[$orderId]);
    }

    /**
     * Whether a failed notification paused the store's connection in the last minute; an unreadable cache is no pause.
     *
     * @param int|string|null $storeId
     * @return bool
     */
    private function isPaused(int|string|null $storeId): bool
    {
        try {
            return $this->cache->load($this->pauseKey($storeId)) !== false;
        } catch (\Throwable $error) {
            $this->logCacheError('read', $error);
            return false;
        }
    }

    /**
     * Pauses the store connection's notifications for 60 seconds in Magento's cache, shared by every PHP process.
     *
     * @param int|string|null $storeId
     * @return void
     */
    private function pause(int|string|null $storeId): void
    {
        try {
            $this->cache->save('1', $this->pauseKey($storeId), [], self::PAUSE_SECONDS);
        } catch (\Throwable $error) {
            $this->logCacheError('write', $error);
        }
    }

    /**
     * The cache key of the pause, by the store's token (hashed) and API address: a new token or address is not paused.
     *
     * @param int|string|null $storeId
     * @return string
     */
    private function pauseKey(int|string|null $storeId): string
    {
        return self::PAUSE_KEY_PREFIX . $this->config->connectionKey($storeId);
    }

    /**
     * Logs that the pause could not be read or written, as a warning; notifying carries on.
     *
     * @param string $operation
     * @param \Throwable $error
     * @return void
     */
    private function logCacheError(string $operation, \Throwable $error): void
    {
        $this->logger->warning('The Zippendo order notification pause could not be used.', [
            'operation' => $operation,
            'error' => $error::class . ': ' . $error->getMessage(),
        ]);
    }
}
