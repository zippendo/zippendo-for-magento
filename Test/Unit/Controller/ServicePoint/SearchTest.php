<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Controller\ServicePoint;

use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\Controller\Result\Json;
use Magento\Quote\Model\Quote;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Controller\ServicePoint\Search;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\Rates\MethodCode;
use Zippendo\Shipping\Test\Unit\Fake\FakeCheckoutQuote;
use Zippendo\Shipping\Test\Unit\Fake\FakeFormKeyValidator;
use Zippendo\Shipping\Test\Unit\Fake\FakeJsonFactory;
use Zippendo\Shipping\Test\Unit\Fake\FakeRequest;
use Zippendo\Shipping\Test\Unit\Fake\ServicePointFixtures as F;

class SearchTest extends TestCase
{
    private const FORM_KEY = 'k3yOfThisSession';

    private const BODY = [
        'methodCode' => F::METHOD_CODE,
        'countryCode' => 'DK',
        'postalCode' => '2100',
        'form_key' => self::FORM_KEY,
    ];

    /**
     * Two points with the map key and the GLS pin answer exactly `_files/search-found.json`.
     *
     * The picker package's host tests parse the same file.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersTheJointFixtureForTwoPoints(): void
    {
        $world = F::answering($this);

        $answer = $this->search($world, self::BODY);

        $this->assertSame(200, $answer['status']);
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/../../_files/search-found.json'), true);
        $this->assertSame($fixture, $answer['body']);
    }

    /**
     * A session without a cart gets `error`, which holds no one back, and costs no call to Zippendo.
     *
     * Not `none`: that would tell the buyer no point is near the address and stop "Next".
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersErrorWithoutACartAndAsksNothing(): void
    {
        $world = F::answering($this);

        $answer = $this->search($world, self::BODY, withCart: false);

        $this->assertSame(['status' => 200, 'body' => ['kind' => 'error']], $answer);
        $this->assertSame([], $world->http->requests);
    }

    /**
     * An empty point list from Zippendo reads as `none`, so the picker suggests another method.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersNoneWhenZippendoFindsNoPoints(): void
    {
        $world = F::answering($this, 200, '{"servicePoints":[]}');

        $this->assertSame(['status' => 200, 'body' => ['kind' => 'none']], $this->search($world, self::BODY));
        $this->assertSame([], $world->http->requestsTo('/checkout/picker'), 'No points, no map to ask for.');
    }

    /**
     * A picker call that fails or times out still answers the points, with no map and the line pin.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersThePointsWithoutAMapWhenThePickerFails(): void
    {
        $timeout = new \Exception('Operation timed out after 3001 milliseconds with 0 bytes received');
        foreach ([[500, '{}', null], [0, '', $timeout]] as $pickerAnswer) {
            $world = F::answering($this);
            $world->http->answeringPath('/checkout/picker', ...$pickerAnswer);

            $answer = $this->search($world, self::BODY);

            $this->assertSame(200, $answer['status']);
            $this->assertSame('found', $answer['body']['kind']);
            $this->assertCount(2, $answer['body']['rates'][0]['points']);
            $this->assertArrayNotHasKey('pin', $answer['body']['rates'][0]);
            $this->assertNull($answer['body']['map']);
        }
    }

    /**
     * An unreachable Zippendo and a 500 both answer 200 `error`, which the picker offers to retry.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersErrorWhenZippendoFails(): void
    {
        $this->assertSame(
            ['status' => 200, 'body' => ['kind' => 'error']],
            $this->search(F::unreachable($this), self::BODY)
        );
        $this->assertSame(
            ['status' => 200, 'body' => ['kind' => 'error']],
            $this->search(F::answering($this, 500, '{}'), self::BODY)
        );
    }

    /**
     * A store with the carrier off answers `off` without calling Zippendo.
     *
     * @return void
     * @test
     */
    #[Test]
    public function answersOffWhileTheCarrierIsOff(): void
    {
        $world = F::answering($this);
        $world->scopeConfig->set(Config::XML_PATH_ACTIVE, '0', 'store', F::STORE_ID);

        $this->assertSame(['status' => 200, 'body' => ['kind' => 'off']], $this->search($world, self::BODY));
        $this->assertSame([], $world->http->requests);
    }

    /**
     * A second search for the same address, the postcode padded with spaces, is answered from the cache.
     *
     * @return void
     * @test
     */
    #[Test]
    public function asksOncePerCartAndAddressForTenMinutes(): void
    {
        $world = F::answering($this);

        $this->search($world, self::BODY);
        $this->search($world, ['postalCode' => ' 2100 '] + self::BODY);

        $this->assertCount(1, $world->http->requestsTo('/checkout/service-points'));
        $this->assertCount(1, $world->http->requestsTo('/checkout/picker'));
    }

    /**
     * Requests that name no service-point method, or no address a search can use.
     *
     * @return array<string, array{array<string, string>}>
     */
    public static function badRequests(): array
    {
        return [
            'a home method' => [['methodCode' => F::HOME_METHOD_CODE]],
            'the fallback method' => [['methodCode' => 'fallback']],
            'a carrier and method' => [['methodCode' => 'zippendo_' . F::METHOD_CODE]],
            'a bare rate id' => [['methodCode' => F::RATE_ID]],
            'no method' => [['methodCode' => '']],
            'no postcode' => [['postalCode' => ' ']],
            'a country that is no code' => [['countryCode' => 'Danmark']],
            'no country' => [['countryCode' => '']],
            'a postcode longer than any country uses' => [['postalCode' => str_repeat('9', 21)]],
        ];
    }

    /**
     * Each bad request answers 400 `error` without calling Zippendo.
     *
     * @param array<string,string> $change Replaces fields of a good request.
     * @return void
     * @test
     * @dataProvider badRequests
     */
    #[Test]
    #[DataProvider('badRequests')]
    public function refusesARequestItCannotSearchFor(array $change): void
    {
        $world = F::answering($this);

        $this->assertSame(
            ['status' => 400, 'body' => ['kind' => 'error']],
            $this->search($world, $change + self::BODY)
        );
        $this->assertSame([], $world->http->requests);
    }

    /**
     * The CSRF check passes the session's form key and fails a forged or missing one.
     *
     * @return void
     * @test
     */
    #[Test]
    public function acceptsOnlyThisSessionsFormKey(): void
    {
        $world = F::answering($this);
        $controller = $this->controller($world, self::BODY, $world->quote());

        $this->assertTrue($controller->validateForCsrf(new FakeRequest(self::BODY)));
        $this->assertFalse($controller->validateForCsrf(new FakeRequest(['form_key' => 'f0rged'] + self::BODY)));
        $withoutKey = array_diff_key(self::BODY, ['form_key' => 1]);
        $this->assertFalse($controller->validateForCsrf(new FakeRequest($withoutKey)));
    }

    /**
     * A request failing the CSRF check gets 403 `error` in the picker's shape, with no session message.
     *
     * @return void
     * @test
     */
    #[Test]
    public function refusesAForgedRequestWithAnError(): void
    {
        $world = F::answering($this);
        $controller = $this->controller($world, self::BODY, $world->quote());

        $refusal = $controller->createCsrfValidationException(new FakeRequest());

        $this->assertInstanceOf(InvalidRequestException::class, $refusal);
        $this->assertSame([], $refusal->getMessages());
        $result = $refusal->getReplaceResult();
        $this->assertInstanceOf(Json::class, $result);
        $this->assertSame(['status' => 403, 'body' => ['kind' => 'error']], FakeJsonFactory::render($result));
    }

    /**
     * Runs a search request against the world, with or without the session's cart.
     *
     * @param F $world
     * @param array<string,string> $body
     * @param bool $withCart
     * @return array{status: int, body: mixed}
     */
    private function search(F $world, array $body, bool $withCart = true): array
    {
        return FakeJsonFactory::render($this->controller($world, $body, $withCart ? $world->quote() : null)->execute());
    }

    /**
     * The search endpoint over the world, the request carrying this body.
     *
     * @param F $world
     * @param array<string,string> $body The POST parameters.
     * @param Quote|null $quote
     * @return Search
     */
    private function controller(F $world, array $body, ?Quote $quote): Search
    {
        return new Search(
            new FakeRequest($body),
            new FakeJsonFactory(),
            new FakeFormKeyValidator(self::FORM_KEY),
            new MethodCode(),
            new FakeCheckoutQuote($quote),
            $world->config(),
            $world->search(),
            $world->picker(),
            $world->pickerConfig(),
            $world->logger
        );
    }
}
