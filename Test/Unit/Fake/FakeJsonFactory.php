<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Fake;

use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\HTTP\PhpEnvironment\Response;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\Framework\Translate\InlineInterface;

/**
 * Makes real JSON results (Magento's serializer, no inline translation) and renders one into an HTTP response, so a
 * test reads the status and body a browser would.
 */
class FakeJsonFactory extends JsonFactory
{
    /**
     * Needs no object manager: create() builds the result itself.
     */
    public function __construct()
    {
    }

    /**
     * A real JSON result with Magento's serializer and inline translation off.
     *
     * @param array<string,mixed> $data
     * @return Json
     */
    public function create(array $data = []): Json
    {
        return new Json(new class implements InlineInterface {
            /**
             * No inline translation attribute: inline translation is off.
             *
             * @param string|null $tagName
             * @return null
             */
            public function getAdditionalHtmlAttribute($tagName = null)
            {
                return null;
            }

            /**
             * Inline translation is off in tests.
             *
             * @return bool
             */
            public function isAllowed()
            {
                return false;
            }

            /**
             * Leaves the body untranslated.
             *
             * @param array<mixed>|string $body
             * @param bool $isJson
             * @return $this
             */
            public function processResponseBody(&$body, $isJson = false)
            {
                return $this;
            }

            /**
             * Inline translation is off, so there is no parser to give.
             *
             * @return never
             * @throws \LogicException
             */
            public function getParser()
            {
                throw new \LogicException('Inline translation is off in tests.');
            }
        }, new JsonSerializer());
    }

    /**
     * The HTTP status and decoded body a browser would receive for the result.
     *
     * @param Json $result
     * @return array{status: int, body: mixed}
     */
    public static function render(Json $result): array
    {
        $response = new Response();
        $result->renderResult($response);
        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true)];
    }
}
