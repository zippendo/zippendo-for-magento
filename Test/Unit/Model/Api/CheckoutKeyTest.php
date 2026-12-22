<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Zippendo\Shipping\Model\Api\CheckoutKey;

class CheckoutKeyTest extends TestCase
{
    /**
     * The channel id is the part between `zck_` and the secret.
     *
     * @return void
     * @test
     */
    #[Test]
    public function parsesChannelId(): void
    {
        $this->assertSame('cmabc', (new CheckoutKey())->channelId('zck_cmabc_se_cret'));
    }

    /**
     * A malformed key has no channel id, so it never reaches a URL or a header.
     *
     * @param string $key
     * @return void
     * @test
     * @dataProvider malformedKeys
     */
    #[Test]
    #[DataProvider('malformedKeys')]
    public function rejectsMalformed(string $key): void
    {
        $this->assertNull((new CheckoutKey())->channelId($key));
    }

    /**
     * Keys an admin could paste that must never reach a request.
     *
     * @return array<string, array{string}>
     */
    public static function malformedKeys(): array
    {
        return [
            'empty' => [''],
            'prefix only' => ['zck_'],
            'empty channel id' => ['zck__x'],
            'no prefix' => ['abc'],
            'no secret' => ['zck_cmabc_'],
            'trailing line break' => ["zck_cmabc_secret\n"],
            'header injection' => ["zck_cmabc_secret\r\nX-Injected: 1"],
            'path in channel id' => ['zck_cm/../x_secret'],
        ];
    }
}
