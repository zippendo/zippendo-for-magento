<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Fake;

use Magento\Framework\App\CacheInterface;

/**
 * An in-memory cache that records every save with its tags and lifetime, and can be told to fail like a cache
 * backend that is down.
 */
class FakeCache implements CacheInterface
{
    /** @var array<string, string> */
    public array $entries = [];

    /** @var list<array{identifier: string, data: string, tags: array<string>, lifeTime: ?int}> */
    public array $saves = [];

    /**
     * Makes every read and write throw, as a cache backend that is down does.
     *
     * @var bool
     */
    public bool $failing = false;

    /**
     * Not used by the module, so it throws rather than hand out a fake frontend.
     *
     * @return never
     * @throws \LogicException
     */
    public function getFrontend()
    {
        throw new \LogicException('The fake cache has no frontend.');
    }

    /**
     * The entry saved under the identifier.
     *
     * @param string $identifier
     * @return string|false False on a miss, as Magento's cache frontends answer (`FrontendInterface::load`).
     * @throws \RuntimeException While failing.
     */
    public function load($identifier)
    {
        $this->failIfDown();
        return $this->entries[$identifier] ?? false;
    }

    /**
     * Keeps the entry and records the save with its tags and lifetime.
     *
     * @param string $data
     * @param string $identifier
     * @param list<string> $tags
     * @param int|null $lifeTime In seconds.
     * @return bool
     * @throws \RuntimeException While failing.
     */
    public function save($data, $identifier, $tags = [], $lifeTime = null)
    {
        $this->failIfDown();
        $this->entries[$identifier] = (string) $data;
        $this->saves[] = [
            'identifier' => $identifier,
            'data' => (string) $data,
            'tags' => $tags,
            'lifeTime' => $lifeTime,
        ];
        return true;
    }

    /**
     * Forgets the entry under the identifier.
     *
     * @param string $identifier
     * @return bool
     */
    public function remove($identifier)
    {
        unset($this->entries[$identifier]);
        return true;
    }

    /**
     * Forgets every entry, whatever the tags.
     *
     * @param list<string> $tags
     * @return bool
     */
    public function clean($tags = [])
    {
        $this->entries = [];
        return true;
    }

    /**
     * Throws the error a down Redis backend gives while the cache is failing.
     *
     * @return void
     * @throws \RuntimeException
     */
    private function failIfDown(): void
    {
        if ($this->failing) {
            throw new \RuntimeException('Connection to Redis failed');
        }
    }
}
