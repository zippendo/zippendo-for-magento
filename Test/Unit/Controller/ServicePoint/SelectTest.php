<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Controller\ServicePoint;

use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Controller\ServicePoint\Select;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\Rates\MethodCode;
use Zippendo\Shipping\Model\ServicePointSelection;
use Zippendo\Shipping\Test\Unit\Fake\FakeCheckoutQuote;
use Zippendo\Shipping\Test\Unit\Fake\FakeFormKeyValidator;
use Zippendo\Shipping\Test\Unit\Fake\FakeJsonFactory;
use Zippendo\Shipping\Test\Unit\Fake\FakeRequest;
use Zippendo\Shipping\Test\Unit\Fake\ServicePointFixtures as F;

class SelectTest extends TestCase
{
    private const FORM_KEY = 'k3yOfThisSession';

    private const BODY = [
        'methodCode' => F::METHOD_CODE,
        'pointId' => '95558',
        'countryCode' => 'DK',
        'postalCode' => '2100',
        'form_key' => self::FORM_KEY,
    ];

    private const NETTO = [
        'id' => '95558',
        'name' => 'Netto Østerbrogade',
        'address1' => 'Østerbrogade 120',
        'postalCode' => '2100',
        'city' => 'København Ø',
        'countryCode' => 'DK',
        'lat' => 55.7101,
        'lng' => 12.5781,
        'distance' => 320,
        'openingHours' => ['Man-Fre: 08:00-22:00', 'Lør-Søn: 08:00-21:00'],
    ];

    /**
     * A listed point is stored for the method and address and answered as the picker reads it.
     *
     * @return void
     * @test
     */
    #[Test]
    public function storesThePointAndAnswersItAsThePickerReadsIt(): void
    {
        $world = F::answering($this);
        $quote = $world->quote();

        $answer = $this->select($world, self::BODY, $quote);

        $this->assertSame(
            ['status' => 200, 'body' => ['selection' => ['rateId' => F::METHOD_CODE, 'point' => self::NETTO]]],
            $answer
        );
        $this->assertNotNull($world->selection()->current($quote, 'DK', '2100', F::METHOD_CODE));
    }

    /**
     * A point the search near the address does not list answers 422 with the buyer's message and stores nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesAPointTheSearchDoesNotFind(): void
    {
        $world = F::answering($this);
        $quote = $world->quote();

        $answer = $this->select($world, ['pointId' => '99999'] + self::BODY, $quote);

        $this->assertSame(
            ['status' => 422, 'body' => ['error' => 'This service point is no longer available. Choose another one.']],
            $answer
        );
        $this->assertNull($quote->getData(ServicePointSelection::QUOTE_COLUMN));
    }

    /**
     * The check searches near the postcode the request carried, not one the quote has saved.
     *
     * @return void
     * @test
     */
    #[Test]
    public function checksThePointNearTheAddressItCameWith(): void
    {
        $world = F::answering($this);

        $this->select($world, ['postalCode' => '8000'] + self::BODY, $world->quote());

        $body = json_decode((string) $world->http->lastRequest()['body'], true);
        $this->assertSame(['countryCode' => 'DK', 'postalCode' => '8000'], $body['destination'] ?? null);
    }

    /**
     * An unreachable Zippendo answers 503 with the buyer's message and stores nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersUnavailableWhenZippendoCannotBeAsked(): void
    {
        $world = F::unreachable($this);
        $quote = $world->quote();

        $this->assertSame(
            ['status' => 503, 'body' => ['error' => 'Your service point could not be checked. Try again in a moment.']],
            $this->select($world, self::BODY, $quote)
        );
        $this->assertNull($quote->getData(ServicePointSelection::QUOTE_COLUMN));
    }

    /**
     * An empty `pointId` clears the stored choice with one column write and no call to Zippendo.
     *
     * @return void
     * @test
     */
    #[Test]
    public function clearsForAnEmptyPoint(): void
    {
        $world = F::answering($this);
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        $answer = $this->select($world, ['pointId' => '', 'methodCode' => ''] + self::BODY, $quote);

        $this->assertSame(['status' => 200, 'body' => ['selection' => null]], $answer);
        $this->assertNull($quote->getData(ServicePointSelection::QUOTE_COLUMN));
        $this->assertSame([['quoteId' => 41, 'value' => null]], $world->storage->writes);
        $this->assertSame([], $world->http->requests);
    }

    /**
     * A failed column write answers 500 with the generic message and logs one warning naming the endpoint.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersAnErrorWhenTheChoiceCannotBeWritten(): void
    {
        $world = F::answering($this);
        $world->storage->failure = new LocalizedException(__('SQLSTATE[40001]: Deadlock found'));

        $this->assertSame(
            ['status' => 500, 'body' => ['error' => 'Your choice could not be saved. Reload the page and try again.']],
            $this->select($world, self::BODY, $world->quote())
        );
        $warnings = $world->logger->warnings();
        $this->assertCount(1, $warnings);
        $this->assertSame('select', $warnings[0]['context']['endpoint'] ?? null);
    }

    /**
     * A session without a cart answers 400 without calling Zippendo.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesWithoutACart(): void
    {
        $world = F::answering($this);

        $this->assertSame(
            ['status' => 400, 'body' => ['error' => 'Your choice could not be saved. Reload the page and try again.']],
            $this->select($world, self::BODY, null)
        );
        $this->assertSame([], $world->http->requests);
    }

    /**
     * A store with the carrier off answers 400 to a choice, calls nothing and stores nothing.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesAChoiceWhileTheCarrierIsOff(): void
    {
        $world = F::answering($this);
        $world->scopeConfig->set(Config::XML_PATH_ACTIVE, '0', 'store', F::STORE_ID);
        $quote = $world->quote();

        $this->assertSame(
            ['status' => 400, 'body' => ['error' => 'Your choice could not be saved. Reload the page and try again.']],
            $this->select($world, self::BODY, $quote)
        );
        $this->assertSame([], $world->http->requests);
        $this->assertNull($quote->getData(ServicePointSelection::QUOTE_COLUMN));
    }

    /**
     * Clearing works with the carrier off, so a stale choice can always be dropped.
     *
     * @return void
     * @test
     */
    #[Test]
    public function stillClearsWhileTheCarrierIsOff(): void
    {
        $world = F::answering($this);
        $world->scopeConfig->set(Config::XML_PATH_ACTIVE, '0', 'store', F::STORE_ID);
        $quote = $world->quote(['zippendo_service_point' => $world->storedSelection()]);

        $answer = $this->select($world, ['pointId' => '', 'methodCode' => ''] + self::BODY, $quote);

        $this->assertSame(['status' => 200, 'body' => ['selection' => null]], $answer);
        $this->assertNull($quote->getData(ServicePointSelection::QUOTE_COLUMN));
    }

    /**
     * Requests that name no service-point method, or no address a check can use.
     *
     * @return array<string, array{array<string, string>}>
     */
    public static function badRequests(): array
    {
        return [
            'a home method' => [['methodCode' => F::HOME_METHOD_CODE]],
            'the fallback method' => [['methodCode' => 'fallback']],
            'a bare rate id' => [['methodCode' => F::RATE_ID]],
            'no method' => [['methodCode' => '']],
            'no postcode' => [['postalCode' => '']],
            'a country that is no code' => [['countryCode' => 'DNK']],
        ];
    }

    /**
     * Each bad request answers 400 without calling Zippendo or writing the quote.
     *
     * @param array<string,string> $change Replaces fields of a good request.
     * @return void
     * @test
     * @dataProvider badRequests
     */
    #[Test]
    #[DataProvider('badRequests')]
    public function refusesARequestItCannotCheck(array $change): void
    {
        $world = F::answering($this);
        $quote = $world->quote();

        $this->assertSame(
            ['status' => 400, 'body' => ['error' => 'Your choice could not be saved. Reload the page and try again.']],
            $this->select($world, $change + self::BODY, $quote)
        );
        $this->assertSame([], $world->http->requests);
        $this->assertSame([], $world->storage->writes);
    }

    /**
     * A forged form key fails the CSRF check, and the refusal is 403 with the endpoint's own message.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesAForgedRequestWithAnError(): void
    {
        $world = F::answering($this);
        $controller = $this->controller($world, self::BODY, $world->quote());

        $this->assertFalse($controller->validateForCsrf(new FakeRequest(['form_key' => 'f0rged'] + self::BODY)));
        $this->assertTrue($controller->validateForCsrf(new FakeRequest(self::BODY)));
        $refusal = $controller->createCsrfValidationException(new FakeRequest());
        $this->assertInstanceOf(InvalidRequestException::class, $refusal);
        $result = $refusal->getReplaceResult();
        $this->assertInstanceOf(Json::class, $result);
        $this->assertSame(
            ['status' => 403, 'body' => ['error' => 'Your choice could not be saved. Reload the page and try again.']],
            FakeJsonFactory::render($result)
        );
    }

    /**
     * Runs a select request against the world with this cart in the session.
     *
     * @param F $world
     * @param array<string,string> $body
     * @param Quote|null $quote
     * @return array{status: int, body: mixed}
     */
    private function select(F $world, array $body, ?Quote $quote): array
    {
        return FakeJsonFactory::render($this->controller($world, $body, $quote)->execute());
    }

    /**
     * The select endpoint over the world, the request carrying this body.
     *
     * @param F $world
     * @param array<string,string> $body The POST parameters.
     * @param Quote|null $quote
     * @return Select
     */
    private function controller(F $world, array $body, ?Quote $quote): Select
    {
        return new Select(
            new FakeRequest($body),
            new FakeJsonFactory(),
            new FakeFormKeyValidator(self::FORM_KEY),
            new MethodCode(),
            new FakeCheckoutQuote($quote),
            $world->config(),
            $world->selection(),
            $world->picker(),
            $world->logger
        );
    }
}
