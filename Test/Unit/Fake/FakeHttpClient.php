<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Fake;

use Magento\Framework\HTTP\ClientInterface;

/**
 * Records the request each call would send, whichever setters built it, and answers with a canned response: the one
 * given for the path the URL ends with (`answeringPath`), else the one it was made with.
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class FakeHttpClient implements ClientInterface
{
    /**
     * @var list<array{method: string, url: string, body: ?string, headers: array<string, string>, timeout: int,
     *     options: array<int|string, mixed>}>
     */
    public array $requests = [];

    /** @var array<string, string> */
    private array $headers = [];

    /**
     * The whole-request timeout the next request is sent with, in seconds.
     *
     * @var int
     */
    private int $timeout = 0;

    /** @var array<int|string, mixed> */
    private array $options = [];

    /**
     * Answers by the path a request's URL ends with, before the canned one.
     *
     * @var array<string, array{status: int, body: string, failure: ?\Exception}>
     */
    private array $paths = [];

    /**
     * The answer to the last request sent.
     *
     * @var array{status: int, body: string, failure: ?\Exception}
     */
    private array $answer;

    /**
     * Takes the canned answer: a status and body, or the transport failure every call throws.
     *
     * @param int $status
     * @param string $body
     * @param \Exception|null $failure
     */
    private function __construct(
        private readonly int $status,
        private readonly string $body,
        private readonly ?\Exception $failure
    ) {
        $this->answer = ['status' => $status, 'body' => $body, 'failure' => $failure];
    }

    /**
     * A client that answers every request with this status and body.
     *
     * @param int $status
     * @param string $body
     * @return self
     */
    public static function answering(int $status, string $body): self
    {
        return new self($status, $body, null);
    }

    /**
     * A client whose every request fails in transport with this curl error, before any answer.
     *
     * @param string $transportError
     * @return self
     */
    public static function failing(string $transportError): self
    {
        return new self(0, '', new \Exception($transportError));
    }

    /**
     * Answers requests whose URL ends with this path with this status and body, or fails them in transport.
     *
     * @param string $path
     * @param int $status
     * @param string $body
     * @param \Exception|null $failure
     * @return self
     */
    public function answeringPath(string $path, int $status, string $body, ?\Exception $failure = null): self
    {
        $this->paths[$path] = ['status' => $status, 'body' => $body, 'failure' => $failure];
        return $this;
    }

    /**
     * The requests sent to URLs ending with this path.
     *
     * @param string $path
     * @return list<array{method: string, url: string, body: ?string, headers: array<string, string>, timeout: int,
     *     options: array<int|string, mixed>}>
     */
    public function requestsTo(string $path): array
    {
        return array_values(array_filter(
            $this->requests,
            fn (array $request): bool => str_ends_with($request['url'], $path)
        ));
    }

    /**
     * The request the last call sent.
     *
     * @return array{method: string, url: string, body: ?string, headers: array<string, string>, timeout: int,
     *     options: array<int|string, mixed>}
     * @throws \LogicException When none was sent.
     */
    public function lastRequest(): array
    {
        if ($this->requests === []) {
            throw new \LogicException('No request was sent.');
        }
        return $this->requests[array_key_last($this->requests)];
    }

    /**
     * Sets the whole-request timeout the next request is sent with.
     *
     * @param int $value In seconds.
     * @return void
     */
    public function setTimeout($value)
    {
        $this->timeout = (int) $value;
    }

    /**
     * Replaces the headers the next request is sent with.
     *
     * @param array<string,string> $headers
     * @return void
     */
    public function setHeaders($headers)
    {
        $this->headers = $headers;
    }

    /**
     * Adds one header to the next request.
     *
     * @param string $name
     * @param string $value
     * @return void
     */
    public function addHeader($name, $value)
    {
        $this->headers[$name] = $value;
    }

    /**
     * Drops one header from the next request.
     *
     * @param string $name
     * @return void
     */
    public function removeHeader($name)
    {
        unset($this->headers[$name]);
    }

    /**
     * Ignored: the module authenticates with a bearer header.
     *
     * @param string $login
     * @param string $pass
     * @return void
     */
    public function setCredentials($login, $pass)
    {
    }

    /**
     * Ignored: the module sends no cookies.
     *
     * @param string $name
     * @param string $value
     * @return void
     */
    public function addCookie($name, $value)
    {
    }

    /**
     * Ignored: the module sends no cookies.
     *
     * @param string $name
     * @return void
     */
    public function removeCookie($name)
    {
    }

    /**
     * Ignored: the module sends no cookies.
     *
     * @param array<string,string> $cookies
     * @return void
     */
    public function setCookies($cookies)
    {
    }

    /**
     * Ignored: the module sends no cookies.
     *
     * @return void
     */
    public function removeCookies()
    {
    }

    /**
     * Records a GET to this address; the canned answer is read through getStatus() and getBody().
     *
     * @param string $uri
     * @return array{} ClientInterface documents an array; Curl returns nothing and answers through getStatus() and
     *     getBody(), which is all Client reads.
     * @throws \Exception The transport failure of a failing client.
     */
    public function get($uri)
    {
        $this->send('GET', $uri, null);
        return [];
    }

    /**
     * Records a POST of this body to this address; the canned answer is read as for get().
     *
     * @param string $uri
     * @param array<string,mixed>|string $params
     * @return void
     * @throws \Exception The transport failure of a failing client.
     */
    public function post($uri, $params)
    {
        $this->send('POST', $uri, is_array($params) ? http_build_query($params) : $params);
    }

    /**
     * No answer headers: the module reads none.
     *
     * @return array<string, string>
     */
    public function getHeaders()
    {
        return [];
    }

    /**
     * The canned answer's body.
     *
     * @return string
     */
    public function getBody()
    {
        return $this->answer['body'];
    }

    /**
     * The canned answer's HTTP status; 0 for a failing client.
     *
     * @return int
     */
    public function getStatus()
    {
        return $this->answer['status'];
    }

    /**
     * No answer cookies: the module reads none.
     *
     * @return array<string, string>
     */
    public function getCookies()
    {
        return [];
    }

    /**
     * Sets a curl option the next request is sent with.
     *
     * @param int|string $key
     * @param mixed $value
     * @return void
     */
    public function setOption($key, $value)
    {
        $this->options[$key] = $value;
    }

    /**
     * Replaces the curl options the next request is sent with.
     *
     * @param array<int|string,mixed> $arr
     * @return void
     */
    public function setOptions($arr)
    {
        $this->options = $arr;
    }

    /**
     * Records the request with the headers, timeout and options set so far; a failing client then throws.
     *
     * @param string $method
     * @param string $url
     * @param string|null $body
     * @return void
     * @throws \Exception The transport failure of a failing client.
     */
    private function send(string $method, string $url, ?string $body): void
    {
        $this->requests[] = [
            'method' => $method,
            'url' => $url,
            'body' => $body,
            'headers' => $this->headers,
            'timeout' => $this->timeout,
            'options' => $this->options,
        ];
        $this->answer = ['status' => $this->status, 'body' => $this->body, 'failure' => $this->failure];
        foreach ($this->paths as $path => $answer) {
            if (str_ends_with($url, $path)) {
                $this->answer = $answer;
            }
        }
        if ($this->answer['failure'] !== null) {
            throw $this->answer['failure'];
        }
    }
}
