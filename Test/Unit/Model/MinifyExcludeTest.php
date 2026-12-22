<?php

declare(strict_types=1);

namespace Zippendo\Shipping\Test\Unit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\State;
use Magento\Framework\View\Asset\Minification;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MinifyExcludeTest extends TestCase
{
    /**
     * Core's minification, over the `dev/js/minify_exclude` entries the shipped config.xml sets.
     *
     * @var Minification
     */
    private Minification $minification;

    /**
     * Reads the shipped exclude list into core's minification.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $config = simplexml_load_file(dirname(__DIR__, 3) . '/etc/config.xml');
        $this->assertNotFalse($config);
        $excludes = [];
        foreach ($config->xpath('/config/default/dev/js/minify_exclude/*') ?: [] as $entry) {
            $excludes[$entry->getName()] = (string) $entry;
        }
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path): mixed => $path === 'dev/js/minify_exclude' ? $excludes : null
        );
        $this->minification = new Minification($scopeConfig, $this->createMock(State::class));
    }

    /**
     * The picker bundle and its map script are never minified again.
     *
     * As a deploy path, in any theme or locale, and as the URL RequireJS would rewrite to `.min.js`: the component asks
     * RequireJS for the map script's URL, so a rewrite would point the picker at a file the deploy never wrote.
     *
     * @return void
     * @test
     */
    #[Test]
    public function excludesThePickerBundle(): void
    {
        foreach ([
            'Zippendo_Shipping/js/service-point-picker.js',
            'frontend/Magento/luma/da_DK/Zippendo_Shipping/js/service-point-picker.js',
            'frontend/Magento/luma/en_US/Zippendo_Shipping/js/service-point-picker.min.js',
            'https://butik.dk/static/version1/frontend/Magento/luma/en_US/Zippendo_Shipping/js/service-point-picker.js',
            'frontend/Magento/luma/da_DK/Zippendo_Shipping/js/service-point-picker-map.js',
            'https://butik.dk/static/version1/frontend/Magento/luma/en_US/Zippendo_Shipping/js/'
                . 'service-point-picker-map.js',
        ] as $file) {
            $this->assertTrue($this->minification->isExcluded($file), $file);
        }
    }

    /**
     * The module's own checkout scripts are still minified.
     *
     * @return void
     * @test
     */
    #[Test]
    public function minifiesTheModulesOtherScripts(): void
    {
        foreach ([
            'frontend/Magento/luma/en_US/Zippendo_Shipping/js/model/service-point-host.js',
            'frontend/Magento/luma/en_US/Zippendo_Shipping/js/model/shipping-rates-validation-rules.js',
        ] as $file) {
            $this->assertFalse($this->minification->isExcluded($file), $file);
        }
    }
}
