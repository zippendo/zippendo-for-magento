<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class CspWhitelistTest extends TestCase
{
    /**
     * The Google hosts the picker's map needs, per directive of the checkout's enforced policy.
     *
     * The e2e cannot catch a missing entry: its unknown key loads the map from two hosts only, and the local store's
     * other modules allow Google hosts too. A host added or dropped here is a change to check against a working map.
     *
     * @return void
     * @test
     */
    #[Test]
    public function listsTheMapsGoogleHostsPerDirective(): void
    {
        $this->assertSame(
            [
                'connect-src' => ['maps.googleapis.com'],
                'font-src' => ['fonts.gstatic.com'],
                'img-src' => ['maps.googleapis.com', 'maps.gstatic.com'],
                'script-src' => ['maps.googleapis.com'],
                'style-src' => ['fonts.googleapis.com'],
            ],
            $this->hostsByDirective()
        );
    }

    /**
     * Every value id carries the module's prefix.
     *
     * Magento merges every module's whitelist by policy and value id, so an id another module also uses would replace
     * that module's host or lose this one.
     *
     * @return void
     * @test
     */
    #[Test]
    public function namesEveryValueWithTheModulesPrefix(): void
    {
        foreach ($this->values() as $value) {
            $this->assertStringStartsWith('zippendo-', (string) $value['id']);
        }
    }

    /**
     * The shipped whitelist's host values, sorted, under each policy id sorted.
     *
     * @return array<string, list<string>>
     */
    private function hostsByDirective(): array
    {
        $hosts = [];
        foreach ($this->values() as $value) {
            $this->assertSame('host', (string) $value['type']);
            $policy = $value->xpath('ancestor::policy');
            $this->assertNotEmpty($policy);
            $hosts[(string) $policy[0]['id']][] = (string) $value;
        }
        ksort($hosts);
        return array_map(static function (array $list): array {
            sort($list);
            return $list;
        }, $hosts);
    }

    /**
     * Every `value` of the shipped `etc/csp_whitelist.xml`.
     *
     * @return list<\SimpleXMLElement>
     */
    private function values(): array
    {
        $whitelist = simplexml_load_file(dirname(__DIR__, 3) . '/etc/csp_whitelist.xml');
        $this->assertNotFalse($whitelist);
        $values = $whitelist->xpath('/csp_whitelist/policies/policy/values/value');
        $this->assertNotEmpty($values);
        return array_values($values);
    }
}
