<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\ServicePoint\PointNotListedException;
use Zippendo\Shipping\Model\ServicePoint\UnavailableException;
use Zippendo\Shipping\Model\ServicePointSelection;
use Zippendo\Shipping\Test\Unit\Fake\ServicePointFixtures as F;

class ServicePointSelectionTest extends TestCase
{
    /**
     * A listed point is stored on the quote with its method, rate and normalised address, in one column write.
     *
     * @return void
     * @test
     */
    #[Test]
    public function storesPointFoundInFreshSearch(): void
    {
        $world = F::answering($this);
        $quote = $world->quote();

        $selection = $world->selection()->select($quote, F::METHOD_CODE, '95561', 'dk', ' 2100 ');

        $this->assertSame(F::METHOD_CODE, $selection['methodCode']);
        $this->assertSame(F::RATE_ID, $selection['rateId']);
        $this->assertSame('95561', $selection['point']['servicePointId']);
        $this->assertSame('Føtex Trianglen', $selection['point']['name']);
        $this->assertSame(['postalCode' => '2100', 'countryCode' => 'DK'], [
            'postalCode' => $selection['postalCode'],
            'countryCode' => $selection['countryCode'],
        ]);
        $stored = json_decode((string) $quote->getData(ServicePointSelection::QUOTE_COLUMN), true);
        $this->assertSame($selection, $stored);
        $this->assertSame(['methodCode', 'rateId', 'point', 'postalCode', 'countryCode'], array_keys($stored));
        $this->assertSame(
            [['quoteId' => 41, 'value' => $quote->getData(ServicePointSelection::QUOTE_COLUMN)]],
            $world->storage->writes
        );
        $this->assertSame($selection, $world->selection()->current($quote, 'DK', '2100'));
    }

    /**
     * The check searches the decoded rate near the address, with the token of the quote's store.
     *
     * @return void
     * @test
     */
    #[Test]
    public function asksZippendoForThePointsOfTheDecodedRateWithTheQuotesStoreToken(): void
    {
        $world = F::answering($this);

        $world->selection()->select($world->quote(), F::METHOD_CODE, '95558', 'DK', '2100');

        $request = $world->http->lastRequest();
        $this->assertSame('https://api.zippendo.com/checkout/service-points', $request['url']);
        $this->assertSame('Bearer ' . F::TOKEN, $request['headers']['Authorization']);
        $this->assertSame(
            ['rateId' => F::RATE_ID, 'destination' => ['countryCode' => 'DK', 'postalCode' => '2100']],
            json_decode((string) $request['body'], true)
        );
    }

    /**
     * A point the search does not list is refused as no longer listed, and the stored choice is kept.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesPointNotInFreshSearch(): void
    {
        $world = F::answering($this);
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        try {
            $world->selection()->select($quote, F::METHOD_CODE, '99999', 'DK', '2100');
            $this->fail('A point the search did not find was stored.');
        } catch (PointNotListedException $error) {
            $this->assertSame(
                'This service point is no longer available. Choose another one.',
                $error->getRawMessage()
            );
        }
        $this->assertSame([], $world->storage->writes);
        $this->assertSame($world->storedSelection(), $quote->getData(ServicePointSelection::QUOTE_COLUMN));
    }

    /**
     * The buyer's cached search counts as fresh, so choosing costs no second call.
     *
     * @return void
     * @test
     */
    #[Test]
    public function countsTheBuyersOwnRecentSearchAsFresh(): void
    {
        $world = F::answering($this);
        $world->search()->find(F::STORE_ID, F::RATE_ID, 'DK', '2100');

        $world->selection()->select($world->quote(), F::METHOD_CODE, '95558', 'DK', '2100');

        $this->assertCount(1, $world->http->requests);
    }

    /**
     * An unreachable Zippendo stores nothing and answers the buyer's retry message.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesToStoreWhenZippendoCannotBeAsked(): void
    {
        $world = F::unreachable($this);
        $quote = $world->quote();

        try {
            $world->selection()->select($quote, F::METHOD_CODE, '95558', 'DK', '2100');
            $this->fail('A point was stored without a search.');
        } catch (UnavailableException $error) {
            $this->assertSame(
                'Your service point could not be checked. Try again in a moment.',
                $error->getRawMessage()
            );
        }
        $this->assertSame([], $world->storage->writes);
        $this->assertNull($quote->getData(ServicePointSelection::QUOTE_COLUMN));
    }

    /**
     * A home method, the fallback, a bare rate id and an empty code are refused without a call.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesAMethodThatIsNotAServicePointRate(): void
    {
        $world = F::answering($this);

        foreach ([F::HOME_METHOD_CODE, 'fallback', F::RATE_ID, ''] as $methodCode) {
            try {
                $world->selection()->select($world->quote(), $methodCode, '95558', 'DK', '2100');
                $this->fail("{$methodCode} was accepted.");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], $world->http->requests);
    }

    /**
     * A stored choice for another postcode or country, or without an address, reads as none.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsStaleSelectionAsNone(): void
    {
        $world = F::answering($this);
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        $this->assertNotNull($world->selection()->current($quote, 'DK', '2100'));
        $this->assertNull($world->selection()->current($quote, 'DK', '8000'));
        $this->assertNull($world->selection()->current($quote, 'SE', '2100'));
        $this->assertNull($world->selection()->current($quote, 'DK', null));
        $this->assertNull($world->selection()->current($quote, null, '2100'));
    }

    /**
     * A stored and a current address that differ only in spaces or case.
     *
     * @return array<string, array{string, string, string, string}>
     */
    public static function sameDestinations(): array
    {
        return [
            'spaces and case in the stored postcode' => ['sw1a 1aa', 'GB', 'SW1A1AA', 'gb'],
            'spaces in the address postcode' => ['2100', 'DK', ' 21 00 ', 'dk'],
            'tabs around the postcode' => ['2100', 'DK', "\t2100\n", 'DK'],
        ];
    }

    /**
     * Spaces, tabs and case do not make a stored choice stale.
     *
     * @param string $storedPostcode As the choice was stored.
     * @param string $storedCountry As the choice was stored.
     * @param string $postcode As the address has it now.
     * @param string $country As the address has it now.
     * @return void
     * @test
     * @dataProvider sameDestinations
     */
    #[Test]
    #[DataProvider('sameDestinations')]
    public function comparesPostcodesWithoutSpacesOrCase(
        string $storedPostcode,
        string $storedCountry,
        string $postcode,
        string $country
    ): void {
        $world = F::answering($this);
        $quote = $world->quote([
            'zippendo_service_point' => $world->storedSelection(
                postalCode: $storedPostcode,
                countryCode: $storedCountry
            ),
        ]);

        $this->assertNotNull($world->selection()->current($quote, $country, $postcode));
    }

    /**
     * A choice made for another rate reads as none for this one.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsASelectionForAnotherRateAsNoneForThisOne(): void
    {
        $world = F::answering($this);
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        $this->assertNotNull($world->selection()->current($quote, 'DK', '2100', F::METHOD_CODE));
        $this->assertNull($world->selection()->current($quote, 'DK', '2100', F::OTHER_METHOD_CODE));
    }

    /**
     * Stored values the module could not have written, each one field off a good one.
     *
     * @return array<string, array{mixed}>
     */
    public static function unreadableSelections(): array
    {
        $good = [
            'methodCode' => F::METHOD_CODE,
            'rateId' => F::RATE_ID,
            'point' => [
                'servicePointId' => '95558',
                'name' => 'Netto Østerbrogade',
                'lat' => 55.7101,
                'lng' => 12.5781,
            ],
            'postalCode' => '2100',
            'countryCode' => 'DK',
        ];
        return [
            'nothing' => [null],
            'not json' => ['{"methodCode":'],
            'a list' => ['[]'],
            'a home method' => [
                json_encode(['methodCode' => F::HOME_METHOD_CODE, 'rateId' => F::HOME_RATE_ID] + $good),
            ],
            'a rate id that is not the method code' => [json_encode(['rateId' => F::OTHER_RATE_ID] + $good)],
            'a point without an id' => [json_encode(['point' => ['name' => 'Netto', 'lat' => 1, 'lng' => 2]] + $good)],
            'a point id that is a number' => [
                json_encode(['point' => ['servicePointId' => 95558] + $good['point']] + $good),
            ],
            'no postcode' => [json_encode(array_diff_key($good, ['postalCode' => true]))],
            'a postcode that is a number' => [json_encode(['postalCode' => 2100] + $good)],
        ];
    }

    /**
     * Each unreadable stored value reads as none rather than failing checkout.
     *
     * @param mixed $stored The column value.
     * @return void
     * @test
     * @dataProvider unreadableSelections
     */
    #[Test]
    #[DataProvider('unreadableSelections')]
    public function readsAnUnreadableSelectionAsNone(mixed $stored): void
    {
        $world = F::answering($this);

        $quote = $world->quote(['zippendo_service_point' => $stored]);
        $this->assertNull($world->selection()->current($quote, 'DK', '2100'));
    }

    /**
     * Clearing empties the column with one write.
     *
     * @return void
     * @test
     */
    #[Test]
    public function clears(): void
    {
        $world = F::answering($this);
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        $world->selection()->clear($quote);

        $this->assertNull($quote->getData(ServicePointSelection::QUOTE_COLUMN));
        $this->assertSame([['quoteId' => 41, 'value' => null]], $world->storage->writes);
        $this->assertNull($world->selection()->current($quote, 'DK', '2100'));
    }
}
