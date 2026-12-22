<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model\ServicePoint;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Api\AnswerCache;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\ServicePoint\UnavailableException;
use Zippendo\Shipping\Test\Unit\Fake\ServicePointFixtures as F;

class PointSearchTest extends TestCase
{
    /**
     * The points come back in Zippendo's order, the distance read as a float.
     *
     * @return void
     * @test
     */
    #[Test]
    public function findsThePointsZippendoSends(): void
    {
        $world = F::answering($this);

        $points = $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', '2100');

        $this->assertSame(['95558', '95561'], array_column($points, 'servicePointId'));
        $this->assertSame(320.0, $points[0]['distance']);
    }

    /**
     * A second search for the same store, rate and address is answered from the cache, kept 600 seconds.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keepsAnAnswerForTenMinutes(): void
    {
        $world = F::answering($this);

        $first = $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', '2100');
        $second = $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', '2100');

        $this->assertSame($first, $second);
        $this->assertCount(1, $world->http->requests);
        $this->assertSame(600, $world->cache->saves[0]['lifeTime']);
        $this->assertSame([AnswerCache::CACHE_TAG], $world->cache->saves[0]['tags']);
    }

    /**
     * Another postcode or another rate is a separate cache entry.
     *
     * @return void
     * @test
     */
    #[Test]
    public function asksAgainForAnotherDestinationOrRate(): void
    {
        $world = F::answering($this);

        $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', '2100');
        $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', '8000');
        $world->search()->find(F::STORE_ID, F::OTHER_RATE_ID, 'DK', '2100');

        $this->assertCount(3, $world->http->requests);
    }

    /**
     * A failure is cached for 60 seconds, so a down Zippendo is not asked on every page load.
     *
     * @return void
     * @test
     */
    #[Test]
    public function remembersAFailureForAMinute(): void
    {
        $world = F::unreachable($this);

        foreach ([1, 2] as $attempt) {
            try {
                $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', '2100');
                $this->fail("Attempt {$attempt} found points.");
            } catch (UnavailableException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertCount(1, $world->http->requests);
        $this->assertSame(60, $world->cache->saves[0]['lifeTime']);
    }

    /**
     * A failed search, a carrier's 503 or a timeout, pauses nothing: another postcode is searched, rates go on.
     *
     * @return void
     * @test
     */
    #[Test]
    public function pausesNothingWhenASearchFails(): void
    {
        foreach ([F::answering($this, 503, '{"code":"CARRIER_NOT_RESPONDING"}'), F::unreachable($this)] as $world) {
            foreach (['2100', '8000'] as $postcode) {
                try {
                    $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', $postcode);
                    $this->fail("The search near {$postcode} found points.");
                } catch (UnavailableException) {
                    $this->addToAssertionCount(1);
                }
            }

            $this->assertCount(2, $world->http->requests);
            $paused = array_filter(
                array_keys($world->cache->entries),
                static fn (string $key): bool => str_starts_with($key, 'zippendo_checkout_paused_')
            );
            $this->assertSame([], $paused);
        }
    }

    /**
     * A 404 and a point without an id both fail the search instead of showing a broken list.
     *
     * @return void
     * @test
     */
    #[Test]
    public function failsOnARefusalOrAnUnreadableAnswer(): void
    {
        $answers = [[404, '{"code":"SHIPPING_RULE_NOT_FOUND"}'], [200, '{"servicePoints":[{"name":"No id"}]}']];
        foreach ($answers as [$status, $body]) {
            $world = F::answering($this, $status, $body);
            try {
                $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', '2100');
                $this->fail("HTTP {$status} {$body} found points.");
            } catch (UnavailableException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * A refused search logs the rate, status and error code, never the token.
     *
     * @return void
     * @test
     */
    #[Test]
    public function logsAFailureWithoutTheToken(): void
    {
        $world = F::answering($this, 429, '{"code":"RATE_LIMITED"}');

        try {
            $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', '2100');
        } catch (UnavailableException) {
            $this->addToAssertionCount(1);
        }

        $warnings = $world->logger->warnings();
        $this->assertCount(1, $warnings);
        $this->assertSame(
            ['rateId' => F::RATE_ID, 'status' => 429, 'code' => 'RATE_LIMITED'],
            array_intersect_key($warnings[0]['context'], ['rateId' => true, 'status' => true, 'code' => true])
        );
        $this->assertStringNotContainsString(F::TOKEN, (string) json_encode($world->logger->records));
    }

    /**
     * The search sends the token of the store asked for, not another store's.
     *
     * @return void
     * @test
     */
    #[Test]
    public function usesTheGivenStoresConnection(): void
    {
        $world = F::answering($this);
        $world->scopeConfig
            ->set(Config::XML_PATH_API_URL, 'https://api.zippendo.com', 'store', 1)
            ->set(Config::XML_PATH_CHECKOUT_TOKEN, 'zck_cmdefault_0ther', 'store', 1);

        $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', '2100');

        $this->assertSame('Bearer ' . F::TOKEN, $world->http->lastRequest()['headers']['Authorization']);
    }

    /**
     * An empty list is a valid answer: no points, cached like any other.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsAnEmptyAnswerAsNoPoints(): void
    {
        $world = F::answering($this, 200, '{"servicePoints":[]}');

        $this->assertSame([], $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', '2100'));
        $this->assertSame([], $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', '2100'));
        $this->assertCount(1, $world->http->requests);
    }
}
