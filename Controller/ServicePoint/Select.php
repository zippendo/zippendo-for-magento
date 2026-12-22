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
use Zippendo\Shipping\Model\ServicePoint\PickerFormat;
use Zippendo\Shipping\Model\ServicePoint\PointNotListedException;
use Zippendo\Shipping\Model\ServicePoint\UnavailableException;
use Zippendo\Shipping\Model\ServicePointSelection;

/**
 * `POST /zippendo/servicepoint/select` (`methodCode`, `pointId`, `countryCode`, `postalCode`): stores the buyer's
 * point once a search near that address lists it, and answers `{ selection }` as the picker reads it. An empty
 * `pointId` clears the choice whatever the method (the picker drops a choice when the address changes, with no
 * service-point method selected at that moment). 422 for a point the search does not list, 503 when Zippendo cannot
 * be asked, 400 for a request that is not a choice or while the carrier is off; each with a translated `error`.
 *
 * Luma saves the shipping address only when the buyer leaves the shipping step, so the address comes with the request;
 * the choice is checked against the saved address when the picker's checkout leaves that step (the `zippendo_picker`
 * marker) and when the order is placed, where a choice for another address counts as none.
 */
class Select extends ServicePoint
{
    /**
     * Adds the carrier switch, the stored choice and the picker's answer format to the shared endpoint.
     *
     * @param RequestInterface $request
     * @param JsonFactory $jsonFactory
     * @param FormKeyValidator $formKeyValidator
     * @param MethodCode $methodCode
     * @param CheckoutQuote $checkoutQuote
     * @param Config $config
     * @param ServicePointSelection $selection
     * @param PickerFormat $pickerFormat
     * @param LoggerInterface $logger
     */
    public function __construct(
        RequestInterface $request,
        JsonFactory $jsonFactory,
        FormKeyValidator $formKeyValidator,
        MethodCode $methodCode,
        CheckoutQuote $checkoutQuote,
        private readonly Config $config,
        private readonly ServicePointSelection $selection,
        private readonly PickerFormat $pickerFormat,
        LoggerInterface $logger
    ) {
        parent::__construct($request, $jsonFactory, $formKeyValidator, $methodCode, $checkoutQuote, $logger);
    }

    /**
     * Stores or clears the choice; 503 when Zippendo cannot be asked, 422 for a point it does not list.
     *
     * @return Json
     */
    public function execute(): Json
    {
        try {
            return $this->choose();
        } catch (UnavailableException $error) {
            return $this->answer(503, ['error' => $error->getMessage()]);
        } catch (PointNotListedException $error) {
            return $this->answer(422, ['error' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logFailure('select', $error);
            return $this->answer(500, $this->refusal());
        }
    }

    /**
     * Clears the choice for an empty `pointId`, else stores the point once a search near the address lists it.
     *
     * @return Json
     * @throws UnavailableException
     * @throws PointNotListedException
     */
    private function choose(): Json
    {
        $quote = $this->checkoutQuote->withItems();
        if ($quote === null) {
            return $this->answer(400, $this->refusal());
        }
        $pointId = $this->param('pointId');
        if ($pointId === '') {
            $this->selection->clear($quote);
            return $this->answer(200, ['selection' => null]);
        }
        $destination = $this->destination();
        if ($this->servicePointRateId() === null
            || $destination === null
            || !$this->config->isActive(ScopeInterface::SCOPE_STORE, $quote->getStoreId())
        ) {
            return $this->answer(400, $this->refusal());
        }
        $selection = $this->selection->select(
            $quote,
            $this->param('methodCode'),
            $pointId,
            $destination['countryCode'],
            $destination['postalCode']
        );
        return $this->answer(200, ['selection' => $this->pickerFormat->selection($selection)]);
    }

    /**
     * The translated message the picker shows when a choice cannot be saved.
     *
     * @return array{error: string}
     */
    protected function refusal(): array
    {
        return ['error' => (string) __('Your choice could not be saved. Reload the page and try again.')];
    }
}
