<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model\ServicePoint;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Test\Unit\Fake\ServicePointFixtures as F;

class PickerConfigTest extends TestCase
{
    private const PICKER_PATH = '/checkout/picker';

    /**
     * A GLS rate gets the merchant's map key and the GLS pin; the carrier is the rate id's first part.
     *
     * @return void
     * @test
     */
    #[Test]
    public function givesTheMapKeyAndTheRatesCarrierPin(): void
    {
        $world = F::answering($this);

        $this->assertSame(
            ['map' => ['googleMapsApiKey' => 'AIzaSyD-shop-key'], 'pin' => F::GLS_PIN],
            $world->pickerConfig()->forRate(F::STORE_ID, F::RATE_ID)
        );
        $this->assertSame('Bearer ' . F::TOKEN, $world->http->lastRequest()['headers']['Authorization']);
    }

    /**
     * A carrier without a pin keeps the map and gets none, so its points show the line pin.
     *
     * @return void
     * @test
     */
    #[Test]
    public function givesNoPinToACarrierWithoutOne(): void
    {
        $world = F::answering($this);

        $this->assertSame(
            ['map' => ['googleMapsApiKey' => 'AIzaSyD-shop-key'], 'pin' => null],
            $world->pickerConfig()->forRate(F::STORE_ID, F::OTHER_RATE_ID)
        );
    }

    /**
     * Every rate of the store is answered from one call, kept 600 seconds.
     *
     * @return void
     * @test
     */
    #[Test]
    public function asksOnceForTenMinutes(): void
    {
        $world = F::answering($this);

        $world->pickerConfig()->forRate(F::STORE_ID, F::RATE_ID);
        $world->pickerConfig()->forRate(F::STORE_ID, F::OTHER_RATE_ID);

        $this->assertCount(1, $world->http->requestsTo(self::PICKER_PATH));
        $this->assertSame(600, $world->cache->saves[0]['lifeTime']);
    }

    /**
     * An answer without some pins is used but kept 60 seconds; a complete one, or one without the field, 600.
     *
     * So the store asks again for the pins Zippendo left out; an API that predates `pinsComplete` sends every pin.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keepsAnAnswerWithoutSomePinsForAMinute(): void
    {
        $answers = [
            'complete' => [F::PICKER, 600],
            'without some pins' => [array_replace(F::PICKER, ['pinsComplete' => false]), 60],
            'without the field' => [['map' => F::PICKER['map'], 'pins' => F::PICKER['pins']], 600],
        ];
        foreach ($answers as $case => [$answer, $lifetime]) {
            $world = F::answering($this);
            $world->http->answeringPath(self::PICKER_PATH, 200, (string) json_encode($answer, JSON_UNESCAPED_SLASHES));

            $this->assertSame(
                ['map' => ['googleMapsApiKey' => 'AIzaSyD-shop-key'], 'pin' => F::GLS_PIN],
                $world->pickerConfig()->forRate(F::STORE_ID, F::RATE_ID),
                $case
            );
            $this->assertSame($lifetime, $world->cache->saves[0]['lifeTime'], $case);
        }
    }

    /**
     * A failed or slow call gives no map and no pin, is logged without the token and is not repeated for a minute.
     *
     * @return void
     * @test
     */
    #[Test]
    public function failsOpenAndRemembersAFailureForAMinute(): void
    {
        $failures = [
            'a timeout' => [0, '', new \Exception('Operation timed out after 3001 milliseconds with 0 bytes received')],
            'a 404' => [404, '{"code":"NOT_FOUND"}', null],
        ];
        foreach ($failures as $case => $answer) {
            $world = F::answering($this);
            $world->http->answeringPath(self::PICKER_PATH, ...$answer);

            foreach ([1, 2] as $attempt) {
                $this->assertSame(
                    ['map' => null, 'pin' => null],
                    $world->pickerConfig()->forRate(F::STORE_ID, F::RATE_ID),
                    "{$case}, attempt {$attempt}"
                );
            }

            $this->assertCount(1, $world->http->requestsTo(self::PICKER_PATH), $case);
            $this->assertSame(60, $world->cache->saves[0]['lifeTime'], $case);
            $this->assertCount(1, $world->logger->warnings(), $case);
            $this->assertStringNotContainsString(F::TOKEN, (string) json_encode($world->logger->records), $case);
        }
    }

    /**
     * A key the merchant removed in Zippendo is no map once the kept answer is gone; the pins stay.
     *
     * @return void
     * @test
     */
    #[Test]
    public function showsNoMapWithoutAKey(): void
    {
        $world = F::answering($this);
        $world->http->answeringPath(
            self::PICKER_PATH,
            200,
            (string) json_encode(['map' => null, 'pins' => F::PICKER['pins']], JSON_UNESCAPED_SLASHES)
        );

        $this->assertSame(
            ['map' => null, 'pin' => F::GLS_PIN],
            $world->pickerConfig()->forRate(F::STORE_ID, F::RATE_ID)
        );
    }

    /**
     * A rotated token never reads the answer another token was given.
     *
     * @return void
     * @test
     */
    #[Test]
    public function asksAgainForANewToken(): void
    {
        $world = F::answering($this);

        $world->pickerConfig()->forRate(F::STORE_ID, F::RATE_ID);
        $world->scopeConfig->set(Config::XML_PATH_CHECKOUT_TOKEN, F::TOKEN . '2', 'store', F::STORE_ID);
        $world->pickerConfig()->forRate(F::STORE_ID, F::RATE_ID);

        $this->assertCount(2, $world->http->requestsTo(self::PICKER_PATH));
    }
}
