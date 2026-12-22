<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model;

use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Phrase;
use Magento\Framework\Phrase\RendererInterface;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Api\ResponseParser;
use Zippendo\Shipping\Model\CheckoutConfigProvider;
use Zippendo\Shipping\Model\ServicePoint\CheckoutQuote;
use Zippendo\Shipping\Model\ServicePoint\PointNotListedException;
use Zippendo\Shipping\Model\ServicePointSelection;
use Zippendo\Shipping\Test\Unit\Fake\FakeCheckoutQuote;
use Zippendo\Shipping\Test\Unit\Fake\ServicePointFixtures as F;

class CheckoutConfigProviderTest extends TestCase
{
    /**
     * The texts match `_files/picker-strings.json`, which also pins the picker's own list.
     *
     * @return void
     * @test
     */
    #[Test]
    public function passesEveryPickerTextTheCheckoutMountShows(): void
    {
        $world = F::answering($this);

        $config = $this->config($world, $world->quote());

        // The same file pins the picker package's own list (inline-strings.test.ts).
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/../_files/picker-strings.json'), true);
        $this->assertSame($fixture, $config['strings']);
        $this->assertSame('Choose a service point for this delivery.', $config['requirePoint']);
        $this->assertSame(
            'There is no service point near this address. Choose another shipping method.',
            $config['noPoint']
        );
        $this->assertSame(PointNotListedException::CODE, $config['unavailableCode']);
    }

    /**
     * The words core shows too are asked for under the module's own phrases.
     *
     * Their translation when the store view has one; the picker's English when it keeps the phrase as written.
     *
     * @return void
     * @test
     */
    #[Test]
    public function asksForTheWordsCoreSharesUnderItsOwnPhrases(): void
    {
        $world = F::answering($this);
        $previous = Phrase::getRenderer();
        Phrase::setRenderer(new class implements RendererInterface {
            /**
             * Swedish for two of the module's phrases; any other phrase is kept as written.
             *
             * @param string[] $source
             * @param mixed[] $arguments
             * @return string
             */
            public function render(array $source, array $arguments)
            {
                $text = (string) end($source);
                return [
                    'Closed (service point opening hours)' => 'Stängt',
                    'Cancel (service point picker)' => 'Avbryt',
                    'Closed' => 'Stängd',
                ][$text] ?? $text;
            }
        });
        try {
            $strings = $this->config($world, $world->quote(), 'sv_SE')['strings'];
        } finally {
            Phrase::setRenderer($previous);
        }

        $this->assertSame(['Stängt', 'Avbryt', 'Close', 'Change'], [
            $strings['closed'],
            $strings['cancel'],
            $strings['close'],
            $strings['change'],
        ]);
    }

    /**
     * The store view's locale reaches the picker as a BCP 47 tag, `da-DK` for `da_DK`.
     *
     * @return void
     * @test
     */
    #[Test]
    public function passesTheStoreViewLanguageAsALanguageTag(): void
    {
        $world = F::answering($this);

        $this->assertSame('da-DK', $this->config($world, $world->quote(), 'da_DK')['locale']);
    }

    /**
     * A stored choice is passed with its postcode, read from the quote without calling Zippendo.
     *
     * @return void
     * @test
     */
    #[Test]
    public function passesTheStoredChoiceWithTheAddressItWasMadeFor(): void
    {
        $world = F::answering($this);
        $quote = $world->quote([ServicePointSelection::QUOTE_COLUMN => $world->storedSelection(postalCode: '2200')]);

        $stored = $this->config($world, $quote)['stored'];

        $point = (new ResponseParser())->servicePoints(['servicePoints' => [F::POINTS[0]]])[0] ?? null;
        $this->assertNotNull($point);
        $this->assertSame([
            'selection' => ['rateId' => F::METHOD_CODE, 'point' => $world->picker()->point($point)],
            'countryCode' => 'DK',
            'postalCode' => '2200',
        ], $stored);
        $this->assertSame([], $world->http->requests);
    }

    /**
     * No cart, no stored value and an unreadable one all pass no choice.
     *
     * @return void
     * @test
     */
    #[Test]
    public function passesNoChoiceWithoutACartOrAReadableStoredValue(): void
    {
        $world = F::answering($this);

        $this->assertNull($this->config($world, null)['stored']);
        $this->assertNull($this->config($world, $world->quote())['stored']);
        $unreadable = $world->quote([ServicePointSelection::QUOTE_COLUMN => '{"methodCode":"flatrate"}']);
        $this->assertNull($this->config($world, $unreadable)['stored']);
    }

    /**
     * A session that cannot be read logs a warning and still passes the texts, so checkout loads.
     *
     * @return void
     * @test
     */
    #[Test]
    public function neverStopsTheCheckoutPage(): void
    {
        $world = F::answering($this);
        $failing = new class extends CheckoutQuote {
            /**
             * Needs no session: withItems() fails before reading one.
             */
            public function __construct()
            {
            }

            /**
             * Fails as a broken session would.
             *
             * @return never
             * @throws \RuntimeException
             */
            public function withItems(): ?Quote
            {
                throw new \RuntimeException('The session could not be read.');
            }
        };
        $provider = new CheckoutConfigProvider(
            $this->locale('en_US'),
            $failing,
            $world->selection(),
            $world->picker(),
            $world->logger
        );

        $config = $provider->getConfig()['zippendoServicePoint'];

        $this->assertNull($config['stored']);
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/../_files/picker-strings.json'), true);
        $this->assertSame($fixture, $config['strings']);
        $this->assertCount(1, $world->logger->warnings());
        $this->assertStringContainsString('RuntimeException', $world->logger->warnings()[0]['context']['error']);
    }

    /**
     * The `zippendoServicePoint` config the provider passes for this cart and locale.
     *
     * @param F $world
     * @param Quote|null $quote
     * @param string $locale
     * @return array<string, mixed>
     */
    private function config(F $world, ?Quote $quote, string $locale = 'en_US'): array
    {
        $provider = new CheckoutConfigProvider(
            $this->locale($locale),
            new FakeCheckoutQuote($quote),
            $world->selection(),
            $world->picker(),
            $world->logger
        );
        return $provider->getConfig()['zippendoServicePoint'];
    }

    /**
     * A locale resolver answering this Magento locale code.
     *
     * @param string $locale
     * @return ResolverInterface
     */
    private function locale(string $locale): ResolverInterface
    {
        $resolver = $this->createStub(ResolverInterface::class);
        $resolver->method('getLocale')->willReturn($locale);
        return $resolver;
    }
}
