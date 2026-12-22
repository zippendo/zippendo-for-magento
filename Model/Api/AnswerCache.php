<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\Api;

use Magento\Framework\App\CacheInterface;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Model\Config;

/**
 * Zippendo's checkout answers in Magento's cache: the rates for a cart and address, so a checkout that re-collects
 * totals on every step asks Zippendo once, the service points near an address, so the picker's search and the check of
 * the point the buyer then chooses ask once, and the picker's map key and pins, which a store asks for once whatever
 * the cart or address. An answer is kept for 10 minutes, a failure for 60 seconds, and so is a picker answer Zippendo
 * sent without some of its pins (`pinsComplete` false), so the store asks for them again. A rates call that Zippendo
 * itself did not answer (no answer, or a 5xx that is not a carrier's error, `ApiException::isOutage`) also pauses every
 * rates, service-point and picker call of the store's connection for 60 seconds (`pauseOnOutage`), as OrderNotifier
 * pauses notifications: otherwise each new cart, postcode or country would wait out the timeout once during an
 * outage. A service-point search never pauses: one carrier's finder failing says nothing about Zippendo or the other
 * rates.
 * Answers cached before a pause are still served. Keyed by the request body, the store's checkout token (hashed) and
 * API address, so a rotated token or another channel never reads an old answer. Stores the parsed answer under the
 * API's own fields (`rates`, `servicePoints`, `map` and `pins`), never Magento objects, and parses it again on the way
 * out with the parser for that answer, so one answer is never read as another.
 *
 * Fails open: a cache that cannot be read is a miss and one that cannot be written is skipped, so a down cache
 * backend costs an API call, never the checkout.
 *
 * @phpstan-import-type Point from \Zippendo\Shipping\Model\ServicePointSelection
 */
class AnswerCache
{
    public const CACHE_TAG = 'ZIPPENDO_CHECKOUT';

    private const KEY_PREFIX = 'zippendo_checkout_';
    private const ANSWER_LIFETIME = 600;
    private const FAILURE_LIFETIME = 60;
    private const PAUSE_KEY_PREFIX = self::KEY_PREFIX . 'paused_';
    /** The picker's answer is the same for every cart and address, so its key is the request alone. */
    private const PICKER_REQUEST = ['path' => '/checkout/picker'];

    /**
     * Takes the cache, the configuration each key reads the store's token and API address from, and the parser.
     *
     * @param CacheInterface $cache
     * @param Config $config
     * @param ResponseParser $parser
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly Config $config,
        private readonly ResponseParser $parser,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * The cached rates for this cart and address in the store, or a remembered recent failure.
     *
     * @param array<string,mixed> $payload
     * @param int|string|null $storeId
     * @return list<array{rateId: string, label: string, description: ?string, priceCents: int, currency: string,
     *     isServicePoint: bool}>|false|null The rates on a hit, false while a recent failure or the store's pause is
     *     remembered, null on a miss.
     */
    public function loadRates(array $payload, int|string|null $storeId): array|false|null
    {
        return $this->loadAnswer($payload, $storeId, fn (array $entry): ?array => $this->parser->rates($entry));
    }

    /**
     * The cached points near this address in the store, or a remembered recent failure.
     *
     * @param array<string,mixed> $payload The body of the `/checkout/service-points` request.
     * @param int|string|null $storeId
     * @return list<Point>|false|null The points on a hit, false while a recent failure or the store's
     *     pause is remembered, null on a miss.
     */
    public function loadServicePoints(array $payload, int|string|null $storeId): array|false|null
    {
        return $this->loadAnswer($payload, $storeId, fn (array $entry): ?array => $this->parser->servicePoints($entry));
    }

    /**
     * The cached map key and pins of the store, or a remembered recent failure.
     *
     * @param int|string|null $storeId
     * @return array{map: array{googleMapsApiKey: string}|null, pins: array<string, string>,
     *     pinsComplete: bool}|false|null The answer on a hit, false while a recent failure or the store's pause is
     *     remembered, null on a miss.
     */
    public function loadPicker(int|string|null $storeId): array|false|null
    {
        return $this->loadAnswer(
            self::PICKER_REQUEST,
            $storeId,
            fn (array $entry): ?array => $this->parser->picker($entry)
        );
    }

    /**
     * Keeps the map key and pins Zippendo answered for 10 minutes, or for 60 seconds when it left pins out.
     *
     * @param int|string|null $storeId
     * @param array $picker
     * @phpstan-param array{map: array{googleMapsApiKey: string}|null, pins: array<string, string>,
     *     pinsComplete: bool} $picker
     * @return void
     */
    public function savePicker(int|string|null $storeId, array $picker): void
    {
        $lifetime = $picker['pinsComplete'] ? self::ANSWER_LIFETIME : self::FAILURE_LIFETIME;
        $this->save($this->key(self::PICKER_REQUEST, $storeId), $picker, $lifetime);
    }

    /**
     * Remembers for 60 seconds that Zippendo failed to answer the map key and pins.
     *
     * @param int|string|null $storeId
     * @return void
     */
    public function savePickerFailure(int|string|null $storeId): void
    {
        $this->saveFailure(self::PICKER_REQUEST, $storeId);
    }

    /**
     * Keeps the rates Zippendo answered for 10 minutes.
     *
     * @param array<string,mixed> $payload
     * @param int|string|null $storeId
     * @param array $rates
     * @phpstan-param list<array{rateId: string, label: string, description: ?string, priceCents: int, currency: string,
     *     isServicePoint: bool}> $rates
     * @return void
     */
    public function saveRates(array $payload, int|string|null $storeId, array $rates): void
    {
        $this->save($this->key($payload, $storeId), ['rates' => $rates], self::ANSWER_LIFETIME);
    }

    /**
     * Keeps the points Zippendo answered for 10 minutes.
     *
     * @param array<string,mixed> $payload
     * @param int|string|null $storeId
     * @param array $points
     * @phpstan-param list<Point> $points
     * @return void
     */
    public function saveServicePoints(array $payload, int|string|null $storeId, array $points): void
    {
        $this->save($this->key($payload, $storeId), ['servicePoints' => $points], self::ANSWER_LIFETIME);
    }

    /**
     * Remembers for 60 seconds that Zippendo failed this request, so the same request meanwhile skips the call.
     *
     * @param array<string,mixed> $payload
     * @param int|string|null $storeId
     * @return void
     */
    public function saveFailure(array $payload, int|string|null $storeId): void
    {
        $this->save($this->key($payload, $storeId), ['failed' => true], self::FAILURE_LIFETIME);
    }

    /**
     * Pauses the store's rates and searches for 60 seconds when a rates call found Zippendo down; anything else is not.
     *
     * @param int|string|null $storeId
     * @param \Throwable $error What the rates call threw.
     * @return void
     */
    public function pauseOnOutage(int|string|null $storeId, \Throwable $error): void
    {
        if ($error instanceof ApiException && $error->isOutage()) {
            $this->save($this->pauseKey($storeId), ['failed' => true], self::FAILURE_LIFETIME);
        }
    }

    /**
     * Reads an entry and parses it with that answer's parser; a cache that cannot be read is a miss.
     *
     * @template T of array
     * @param array<string,mixed> $payload
     * @param int|string|null $storeId
     * @param callable $parse
     * @phpstan-param callable(array<mixed>): (T|null) $parse
     * @return T|false|null
     */
    private function loadAnswer(array $payload, int|string|null $storeId, callable $parse): array|false|null
    {
        try {
            $stored = $this->cache->load($this->key($payload, $storeId));
        } catch (\Throwable $error) {
            $this->logCacheError('read', $error);
            return null;
        }
        $answer = $this->decode($stored, $parse);
        if ($answer !== null) {
            return $answer;
        }
        return $this->isPaused($storeId) ? false : null;
    }

    /**
     * A stored entry parsed with the answer's parser: false for a remembered failure, null for nothing usable.
     *
     * @template T of array
     * @param mixed $stored
     * @param callable $parse
     * @phpstan-param callable(array<mixed>): (T|null) $parse
     * @return T|false|null
     */
    private function decode(mixed $stored, callable $parse): array|false|null
    {
        if (!is_string($stored) || $stored === '') {
            return null;
        }
        $entry = json_decode($stored, true);
        if (!is_array($entry)) {
            return null;
        }
        if (($entry['failed'] ?? null) === true) {
            return false;
        }
        return $parse($entry);
    }

    /**
     * Whether an outage paused the store's connection in the last minute; an unreadable cache is no pause.
     *
     * @param int|string|null $storeId
     * @return bool
     */
    private function isPaused(int|string|null $storeId): bool
    {
        try {
            $stored = $this->cache->load($this->pauseKey($storeId));
        } catch (\Throwable $error) {
            $this->logCacheError('read', $error);
            return false;
        }
        return is_string($stored) && $stored !== '';
    }

    /**
     * Writes an entry under the `ZIPPENDO_CHECKOUT` tag; a cache that cannot be written is logged and skipped.
     *
     * @param string $key
     * @param array<string,mixed> $entry
     * @param int $lifetime In seconds.
     * @return void
     */
    private function save(string $key, array $entry, int $lifetime): void
    {
        try {
            $this->cache->save(
                json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $key,
                [self::CACHE_TAG],
                $lifetime
            );
        } catch (\Throwable $error) {
            $this->logCacheError('write', $error);
        }
    }

    /**
     * Hashes the request body, the store's token and its API address into the entry's key.
     *
     * @param array<string,mixed> $payload
     * @param int|string|null $storeId
     * @return string
     * @throws \JsonException
     */
    private function key(array $payload, int|string|null $storeId): string
    {
        return self::KEY_PREFIX . hash('sha256', implode("\n", [
            hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)),
            $this->config->connectionKey($storeId),
        ]));
    }

    /**
     * The key of the store's pause, by its token (hashed) and API address: a new token or address is not paused.
     *
     * @param int|string|null $storeId
     * @return string
     */
    private function pauseKey(int|string|null $storeId): string
    {
        return self::PAUSE_KEY_PREFIX . $this->config->connectionKey($storeId);
    }

    /**
     * Logs that the cache failed, as a warning; the checkout carries on without it.
     *
     * @param string $operation
     * @param \Throwable $error
     * @return void
     */
    private function logCacheError(string $operation, \Throwable $error): void
    {
        $this->logger->warning('The Zippendo answer cache could not be used.', [
            'operation' => $operation,
            'error' => $error::class . ': ' . $error->getMessage(),
        ]);
    }
}
