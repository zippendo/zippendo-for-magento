<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Controller\ServicePoint;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;
use Zippendo\Shipping\Controller\ServicePoint;
use Zippendo\Shipping\Model\Config;
use Zippendo\Shipping\Model\Rates\MethodCode;
use Zippendo\Shipping\Model\ServicePoint\CheckoutQuote;
use Zippendo\Shipping\Model\ServicePoint\PickerConfig;
use Zippendo\Shipping\Model\ServicePoint\PickerFormat;
use Zippendo\Shipping\Model\ServicePoint\PointSearch;
use Zippendo\Shipping\Model\ServicePoint\UnavailableException;

/**
 * `POST /zippendo/servicepoint/search` (`methodCode`, `countryCode`, `postalCode`): the points of one service-point
 * method near an address, as the picker's `SearchOutcome`, with the merchant's map key and the carrier's pin when
 * Zippendo gives them (asked only once points were found; without them the points still show). `none` without points,
 * `off` while the carrier is off, `error` without a cart or when Zippendo fails (200, so the picker offers a retry and
 * "Next" holds no one back: a missing cart is no answer about the address); 400 `error` for a request that is not a
 * search.
 */
class Search extends ServicePoint
{
    /**
     * Adds the carrier switch, the point search, the map and pins and the picker's answer format to the endpoint.
     *
     * @param RequestInterface $request
     * @param JsonFactory $jsonFactory
     * @param FormKeyValidator $formKeyValidator
     * @param MethodCode $methodCode
     * @param CheckoutQuote $checkoutQuote
     * @param Config $config
     * @param PointSearch $search
     * @param PickerFormat $pickerFormat
     * @param PickerConfig $pickerConfig
     * @param LoggerInterface $logger
     */
    public function __construct(
        RequestInterface $request,
        JsonFactory $jsonFactory,
        FormKeyValidator $formKeyValidator,
        MethodCode $methodCode,
        CheckoutQuote $checkoutQuote,
        private readonly Config $config,
        private readonly PointSearch $search,
        private readonly PickerFormat $pickerFormat,
        private readonly PickerConfig $pickerConfig,
        LoggerInterface $logger
    ) {
        parent::__construct($request, $jsonFactory, $formKeyValidator, $methodCode, $checkoutQuote, $logger);
    }

    /**
     * Answers the points Zippendo lists for the method near the address, or the outcome the picker shows instead.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $rateId = $this->servicePointRateId();
        $destination = $this->destination();
        if ($rateId === null || $destination === null) {
            return $this->answer(400, $this->refusal());
        }

        try {
            $quote = $this->checkoutQuote->withItems();
            if ($quote === null) {
                return $this->answer(200, ['kind' => 'error']);
            }
            $storeId = $quote->getStoreId();
            if (!$this->config->isActive(ScopeInterface::SCOPE_STORE, $storeId)) {
                return $this->answer(200, ['kind' => 'off']);
            }
            $points = $this->search->find($storeId, $rateId, $destination['countryCode'], $destination['postalCode']);
        } catch (UnavailableException) {
            return $this->answer(200, ['kind' => 'error']);
        } catch (\Throwable $error) {
            $this->logFailure('search', $error);
            return $this->answer(500, ['kind' => 'error']);
        }
        if ($points === []) {
            return $this->answer(200, ['kind' => 'none']);
        }

        $picker = $this->pickerConfig->forRate($storeId, $rateId);
        return $this->answer(
            200,
            $this->pickerFormat->found($this->param('methodCode'), $points, $picker['map'], $picker['pin'])
        );
    }

    /**
     * The picker's `error` outcome, for a request that is not a search.
     *
     * @return array{kind: 'error'}
     */
    protected function refusal(): array
    {
        return ['kind' => 'error'];
    }
}
