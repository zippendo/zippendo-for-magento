<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Model\Api;

/**
 * The checkout token Zippendo mints for an order channel, `zck_{channelId}_{secret}`. The channel id holds no `_`
 * and the base64url secret may, so it splits on the first `_` after `zck_`, as the API's `parseCheckoutToken` does.
 */
class CheckoutKey
{
    /**
     * Narrower than the API, which accepts any character: every token it mints is a cuid plus base64url, and here
     * the channel id becomes a URL path segment and the token a header value, so `/`, `?` and line breaks must
     * never get through. `D` keeps `$` from matching before a trailing newline.
     */
    private const PATTERN = '/^zck_([A-Za-z0-9-]+)_([A-Za-z0-9_-]+)$/D';

    /**
     * The channel id a well-formed checkout token names; null for anything else.
     *
     * @param string $key
     * @return string|null
     */
    public function channelId(string $key): ?string
    {
        return preg_match(self::PATTERN, $key, $matches) === 1 ? $matches[1] : null;
    }
}
