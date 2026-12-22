<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model\Rates;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Rates\MethodCode;

class MethodCodeTest extends TestCase
{
    /**
     * A rate id encodes with its service-point flag and decodes back to the same id and flag.
     *
     * @return void
     * @test
     */
    #[Test]
    public function roundTrips(): void
    {
        $this->assertSame('p__gls_dk__SHOP__cm1', (new MethodCode())->encode('gls_dk:SHOP:cm1', true));
        $this->assertSame(
            ['rateId' => 'gls_dk:SHOP:cm1', 'servicePoint' => true],
            (new MethodCode())->decode('p__gls_dk__SHOP__cm1')
        );

        $this->assertSame(
            'h__postnord__PNL13__rule_01HZX9K2QF',
            (new MethodCode())->encode('postnord:PNL13:rule_01HZX9K2QF', false)
        );
        $this->assertSame(
            ['rateId' => 'postnord:PNL13:rule_01HZX9K2QF', 'servicePoint' => false],
            (new MethodCode())->decode('h__postnord__PNL13__rule_01HZX9K2QF')
        );
    }

    /**
     * A rate id holding `__` has no code, since `__` separates the parts.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesDoubleUnderscore(): void
    {
        $this->assertNull((new MethodCode())->encode('gls__dk:SHOP:cm1', true));
        $this->assertNull((new MethodCode())->encode('postnord:PNL13:rule__1', false));
    }

    /**
     * Each of these would encode to a code that decodes to a different rate id.
     *
     * @return array<string, array{string}>
     */
    public static function idsThatDoNotRoundTrip(): array
    {
        return [
            'underscore before a colon' => ['a_:b'],
            'carrier slug ending in an underscore' => ['gls_dk_:SHOP:cm1'],
            'product ending in an underscore' => ['postnord:PNL13_:rule_1'],
            'empty' => [''],
        ];
    }

    /**
     * An id whose code would decode to another id has no code, with or without a point.
     *
     * @param string $rateId
     * @return void
     * @test
     * @dataProvider idsThatDoNotRoundTrip
     */
    #[Test]
    #[DataProvider('idsThatDoNotRoundTrip')]
    public function refusesIdsThatWouldDecodeToAnotherId(string $rateId): void
    {
        $this->assertNull((new MethodCode())->encode($rateId, true));
        $this->assertNull((new MethodCode())->encode($rateId, false));
    }

    /**
     * An underscore right after a colon survives the round trip.
     *
     * @return void
     * @test
     */
    #[Test]
    public function keepsAnUnderscoreAfterAColon(): void
    {
        $code = (new MethodCode())->encode('a:_b', false);

        $this->assertSame('h__a___b', $code);
        $this->assertSame(['rateId' => 'a:_b', 'servicePoint' => false], (new MethodCode())->decode('h__a___b'));
    }

    /**
     * A code longer than the order's shipping method column holds is refused rather than cut.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesACodeTooLongForTheOrder(): void
    {
        $longest = str_repeat('x', 108);

        $this->assertSame('p__' . $longest, (new MethodCode())->encode($longest, true));
        $this->assertNull((new MethodCode())->encode($longest . 'x', true));
    }

    /**
     * Codes another carrier or an older format could leave on a quote.
     *
     * @return array<string, array{string}>
     */
    public static function codesNotMadeByEncode(): array
    {
        return [
            'the fallback rate' => ['fallback'],
            'another prefix' => ['x__gls_dk__SHOP__cm1'],
            'no rate id' => ['p__'],
            'a raw colon' => ['h__postnord:PNL13:rule_1'],
            'no prefix' => ['gls_dk__SHOP__cm1'],
        ];
    }

    /**
     * A code encode() could not have made decodes to nothing.
     *
     * @param string $code
     * @return void
     * @test
     * @dataProvider codesNotMadeByEncode
     */
    #[Test]
    #[DataProvider('codesNotMadeByEncode')]
    public function decodesOnlyCodesEncodeMakes(string $code): void
    {
        $this->assertNull((new MethodCode())->decode($code));
    }

    /**
     * A service-point method gives its rate id; home delivery, another carrier's code and a forged code give none.
     *
     * @return void
     * @test
     */
    #[Test]
    public function readsTheRateIdOfAServicePointMethodOnly(): void
    {
        $codes = new MethodCode();

        $this->assertSame('postnord:19:cm1', $codes->servicePointRateId('p__postnord__19__cm1'));
        foreach (['h__postnord__19__cm1', 'flatrate', 'p__', 'p__postnord:19:cm1'] as $code) {
            $this->assertNull($codes->servicePointRateId($code), $code);
        }
    }
}
