<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\Rates;

use Zippendo\Shipping\Model\Carrier\Zippendo;

/**
 * A Zippendo rate as a Magento method code and back: `p__` for a service-point rate, `h__` for home delivery, then
 * the rate id (`{carrier}:{product}:{ruleId}`) with each `:` written as `__`. The prefix is the only place the
 * checkout and the order keep whether a method delivers to a service point.
 *
 * `__` stands for `:`, so an id holding `__`, or a `_` right before a `:`, would decode to another id: `encode`
 * refuses every id that does not decode back to itself, and `decode` accepts only codes `encode` makes.
 */
class MethodCode
{
    public const SERVICE_POINT_PREFIX = 'p__';
    public const HOME_PREFIX = 'h__';

    private const COLON = '__';

    /**
     * `quote_address.shipping_method` and `sales_order.shipping_method` are varchar(120) and hold `zippendo_` and
     * this code; a longer one would be cut and no longer name its rate.
     */
    private const MAX_LENGTH = 111;

    /**
     * The method code for a rate; null when the id would not decode back to itself or is too long.
     *
     * @param string $rateId
     * @param bool $servicePoint
     * @return string|null
     */
    public function encode(string $rateId, bool $servicePoint): ?string
    {
        $code = $this->join($rateId, $servicePoint);
        if (strlen($code) > self::MAX_LENGTH || $this->split($code) !== $this->parts($rateId, $servicePoint)) {
            return null;
        }
        return $code;
    }

    /**
     * The method code in a quote's or order's `shipping_method` (`zippendo_{code}`); null for another carrier's.
     *
     * @param mixed $shippingMethod
     * @return string|null
     */
    public function fromShippingMethod(mixed $shippingMethod): ?string
    {
        $prefix = Zippendo::CODE . '_';
        return is_string($shippingMethod) && str_starts_with($shippingMethod, $prefix)
            ? substr($shippingMethod, strlen($prefix))
            : null;
    }

    /**
     * The rate id and delivery kind a method code names; null for a code `encode` would not make.
     *
     * @param string $methodCode
     * @return array{rateId: string, servicePoint: bool}|null
     */
    public function decode(string $methodCode): ?array
    {
        $parts = $this->split($methodCode);
        if ($parts === null || $this->join($parts['rateId'], $parts['servicePoint']) !== $methodCode) {
            return null;
        }
        return $parts;
    }

    /**
     * The rate id of a service-point method code; null for home delivery or a code `encode` would not make.
     *
     * @param string $methodCode
     * @return string|null
     */
    public function servicePointRateId(string $methodCode): ?string
    {
        $decoded = $this->decode($methodCode);
        return $decoded !== null && $decoded['servicePoint'] ? $decoded['rateId'] : null;
    }

    /**
     * Writes the prefix and the rate id with each `:` as `__`, without checking it decodes back.
     *
     * @param string $rateId
     * @param bool $servicePoint
     * @return string
     */
    private function join(string $rateId, bool $servicePoint): string
    {
        $prefix = $servicePoint ? self::SERVICE_POINT_PREFIX : self::HOME_PREFIX;
        return $prefix . str_replace(':', self::COLON, $rateId);
    }

    /**
     * Reads the prefix and the rate id out of a code, without checking `encode` would make it.
     *
     * @param string $methodCode
     * @return array{rateId: string, servicePoint: bool}|null
     */
    private function split(string $methodCode): ?array
    {
        foreach ([self::SERVICE_POINT_PREFIX => true, self::HOME_PREFIX => false] as $prefix => $servicePoint) {
            if (str_starts_with($methodCode, $prefix)) {
                $rateId = str_replace(self::COLON, ':', substr($methodCode, strlen($prefix)));
                return $rateId === '' ? null : $this->parts($rateId, $servicePoint);
            }
        }
        return null;
    }

    /**
     * The decoded shape `encode` compares and `decode` returns.
     *
     * @param string $rateId
     * @param bool $servicePoint
     * @return array{rateId: string, servicePoint: bool}
     */
    private function parts(string $rateId, bool $servicePoint): array
    {
        return ['rateId' => $rateId, 'servicePoint' => $servicePoint];
    }
}
